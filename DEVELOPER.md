# Stock Package — Developer Reference

How the package actually works today; this file only tracks current behaviour.

See also: `liberty/MANUAL.md` for the xref machinery underpinning this package.

## File naming convention

Entry points follow `verb_contenttype.php`:
- `view_assembly.php`, `edit_assembly.php`
- `view_component.php`, `edit_component.php`
- `view_movement.php`, `edit_movement.php`
- `list_assemblies.php`, `list_components.php`, `list_movements.php`
- `add_order.php` — draft ORDER movement from shortages list; pre-populates lines with
  shortage qty, supplier autocomplete, editable qty/delete per line before creating movement
- `add_prebuild.php` — creates PBLD movement (assembly-only, BOM exploded, optional note)

`list_stock.php` — stock levels from movement xrefs. Shortages filter (`?shortages=1`) works
on both main list (level < 0) and BOM view (remaining < 0). Shortages view has floaticon icons
for Print, CSV export and Create Order. The CSV (`?shortages=1&format=csv`) has one section per supplier: `<SCREF or title or Unknown>,REF,<dd/mm/yy>`,
then `<part_number>,<quantity>`; a component goes under its first `#SUP` row (`xorder`, then `xref_id`, the same row for the part number and the
supplier), and one with no part number is skipped. the quantity is `order` (packs or pieces to buy). `importCsv()` takes a single movement per file and, for a
`PURCHASE_TYPES` movement, converts each line from the ordered quantity to stock units with `StockComponent::unitsFromOrder()` (PCK, PRT; MULTI as given). Both come from
`StockComponent::orderQuantity()`: shortfall = BOM quantity x kits - level when a kit is chosen, else -level; a `PRT` is ordered in whole
pieces of its part size, an `SGL` with a `MULTI` ("Multiples of", sold singly in multiples, plugs by 5) in singles rounded up to a multiple (order and
units are the same number), an `SGL` with a `PCK` above 1 in whole packs of it, an `SGL` without either in whole units, `SHT` and `VOL` as they
are. `add_order.php` uses the same function for its line quantities.

## Template structure

- `stock_simple_list_inc.tpl` — assembly view header; includes `assembly_icons_inc.tpl`
  (floaticons) and `assembly_nav.tpl` (just a link back to `list_assemblies.php` — see "BOM
  storage" below for why there's no ancestor breadcrumb trail)
- `user_galleries.tpl` — kitelf assembly grid (3-col panels, parsed_data, counts)
- `list_assemblies.tpl` — default flat list (formerly `list_assemblies_simple.tpl`)
- `view_kitlocker.tpl` — kitlocker group gallery (formerly `stock_fixed_grid_inc.tpl`)

## Multi-user (kitelf) filtering

`list_movements.php`, `list_stock.php`, `list_assemblies.php` all accept `?user_id=X`.
- Creator names in `list_movements` are clickable filter links
- `list_assemblies.php?user_id=X` → `user_galleries.tpl` grid; else → `list_assemblies.tpl`
- Breadcrumb shows kitelf name linking to their filtered list

`list_movements.php` uses `part_content_id` (replaces separate `assembly_content_id` /
`component_content_id`); looks up `content_type_guid` and routes to the right `getList()` key.

## `StockAssembly::getList()` enriched fields

Every row includes correlated subqueries for:
- `parsed_data` — via `LibertyContent::parseDataHash()` on `lc.data`
- `part_number` — first `#SUP` xref xkey
- `klid` — first `KLID` xref xkey
- `component_count` — count of BOM quantity xrefs (SGL/PRT/SHT/VOL)
- `prebuild_count` — sum of PBLD kit counts for assembly owner (`mc.user_id = lc.user_id`)

## Movement model

Movement = pure `liberty_content` record (`content_type_guid='stockmovement'`). No
`stock_movement` table.

**Direction** inferred from `reference` xref group (`x_group='reference'`, `sort_order=1`):
- `REQN` = outbound (kit delivered to kitlocker)
- `PBLD` = outbound (prebuild — assembly built from components, stays with kitelf)
- `TRANS` = inbound from another elf
- `BPURCH` / `PPURCH` = inbound from supplier, business / personal purchase (package default)
- `ORDER` = inbound from supplier, for a site that defines it instead (via its local scheme)

The code lists are `StockMovement::IN_TYPES`, `OUT_TYPES`, `PURCHASE_TYPES` and `TYPE_LABELS`; use them, never a
literal list. `getDefinedTypes()` returns those the site's `liberty_xref_item` rows define.

**Kitlocker features** (Kit Elves, Kitlocker imports, the hide filter, ID/price columns, the Kitlocker-only
component picker on build movements) follow `STOCK_HAS_KITLOCKER`: true when the site's scheme defines the
`kitlocker` xref group. `xref_schemes/kitlocker.php` is the example add-on that defines it (not run by the installer). Without it the group gallery is titled Stock Groups.

**PBLD workflow**: kitelf creates via `add_prebuild.php`. `edit_movement.php`'s
`fConvertToRequisition` action (button only shown when `$isPbld`) converts PBLD → REQN on
delivery to the kitlocker: changes the reference xref's `item` from `PBLD` to `REQN` and its
`xkey` from the prebuild name to the real RQ number, syncs `lc.title` to match. Deliberately
does **not** touch `user_id`/ownership — the stock-total implications of reassigning ownership
on delivery haven't been worked out, left as-is.

**Status** = `lc.event_time` (BIGINT, Unix seconds) — `0` = placed/open, positive =
received/fulfilled. `StockMovement::markReceived()` sets it to `time()`. `isReceived()` uses
`!empty()` so 0 = not received. PBLD uses "Completed"/"In progress" labels; other types use
"Received"/"Pending".

**Reference xref** (`x_group='reference'`, `sort_order=1`), one row per movement:
- `item` = REQN/PBLD/TRANS/ORDER
- `xkey` = reference number/key
- `data` = free-text "from" (fallback if no contact linked); for PBLD holds optional RQ note
- `xref` = contact content_id (linked supplier/source — looked up via SCREF xkey)
- `start_date` (TIMESTAMP) = order/build date

**`ASSEMBLY` xref** (`x_group='assembly'`, `item='ASSEMBLY'`, `multiple=9`: many and versioned) on REQN and PBLD
movements:
- `xref` = assembly content_id
- `xkey` = kit count (number of assemblies built/requested)
- `xkey_ext` = assembly title

**Items = `quantity` xref group** (`x_group='quantity'`, `sort_order=2`), `multiple=1`:
- `item` = SGL/PCK/SHT/VOL
- `xref` = component content_id
- `xkey` = quantity value
- `xorder` = line sequence (managed explicitly)

**Multi-assembly movements, `entry_date` batching**: `ASSEMBLY` being `multiple=1` allows more
than one assembly per movement — quantity xrefs need a back-reference to which `ASSEMBLY` xref
produced them, or two assemblies sharing a component would clobber each other's line on adjust.
Solved by repurposing `liberty_xref.entry_date` as a batch marker: every quantity line
`explodeFromAssembly()`/`fAddAssembly`'s component branch inserts gets stamped with the *same*
`entry_date` as its source `ASSEMBLY` xref (or `null`, preserved consistently, for
pre-migration rows that never got one). `rescaleFromAssembly()` and `syncComponentQuantity()`
match existing lines by component id **scoped to that entry_date**, keeping two assemblies
sharing a component correctly isolated.

**Per-assembly BOM tabs**: `edit_movement.php`/`view_movement.php` build one `{jstab}` per real
assembly (`ASSEMBLY` xref with `data='stockassembly'`) on the movement, via
`templates/view_assembly_bom_tab.tpl`, showing only that assembly's own `entry_date`-matched
quantity lines — same matching mechanism as above. These tabs are read-only: the kit count on the
Assembly tab is the only control. Standalone components (`data='stockcomponent'`)
stay on the main "Assembly" tab, not split into their own tab.

**Group headings**: a heading over a group of an assembly's parts list is a `HEAD` row (`stockassembly`, `x_group='quantity'`, `multiple=1`,
template `head`) at `xorder` = group x 1000 with the text in `xkey`. It lives in the quantity group so it sorts in with the lines
(`StockAssembly::loadXrefInfo()` orders by `xorder`, then item, and `HEAD` comes before the quantity types); every query that sums or
copies lines filters on `SGL/PRT/SHT/VOL`, so a heading is never counted or exploded onto a movement. `StockAssembly::getHeadings()` and
`setHeading()` read and write them; `component_order.php` saves the order numbers and headings together, and `print_bom.tpl`,
`component_order.tpl` and `list_stock` show the text, or "Group N" when there is none. Templates that loop over the quantity rows
skip `HEAD` (the order and print pages) or render it as a heading row (`xref/stockassembly/view_head_item.tpl`).

**Kit count, versioned**: because `ASSEMBLY` is versioned, a count change (`fAdjustAssembly`) stores a new row and
archives the old one (`end_date`). The new row must keep the old row's `entry_date`, null included, or its component
lines are no longer found; `LibertyXref::store()` honours a given `entry_date` for exactly this. `fRemoveAssembly`
(`StockMovement::removeAssembly()`) deletes the kit's live row and its history rows with its component lines, and refuses when
another live kit shares the same `entry_date` (undated legacy rows). Both handlers answer JSON to `LibertyInlineSave`
and redirect otherwise.

**Where the movement logic lives**: `edit_movement.php`, `add_prebuild.php` and `add_requisition.php` only read the request and call
`StockMovement`: `addAssembly()` (an assembly or a single component, with its lines and the Assembly row's `entry_date`),
`adjustKitCount()`, `removeAssembly()`, `convertToRequisition()` and `getAssemblyTabs()`; `getAssemblyRow()` reads a live
Assembly row. The rules about `entry_date` therefore exist once.

**Inline line add**: the `ComponentLines` trait (used by `StockMovement`, `StockAssembly`) provides `addComponentLine()`
(quantity must be numeric and over zero, `xorder` is the next position, step from `lineStep()`) and `LINE_TYPES`; the add line
is `add_component_line_inc.tpl`, posted as `fAddComponent` to `edit_movement.php` or `edit_assembly.php`. `edit_movement.php`'s
CSV upload is separate and unchanged.

**No Archive on movement lines**: `StockMovement::xrefAllowsArchive()` returns false for the quantity items (`SGL/PRT/SHT/VOL`), and liberty's
row icons (`xref/action_icons.tpl`) skip the Archive icon when a content class says so; Restore and Delete are unaffected. A component's
stock history is to be archived per component, not per movement.

**Live rows only**: every query that sums a stock level or reads an `ASSEMBLY` row ends with
`LibertyXref::currentSql( alias )`, so an archived line neither counts nor repeats a movement in a list.

**CSV format** (one movement per file): line 1 = `from(SCREF), ref, order_date(dd/mm/yy),
received_date(dd/mm/yy optional)`; lines 2+ = `component_title, quantity, [optional qty
type]`. Uploaded CSVs saved to `STOCK_IMPORT_PATH` (`storage/stock/`) as
`<origname>_move_<content_id>.csv`.

**Standalone component quantity sync**: a directly-added component (`fAddAssembly`'s
non-assembly branch) is represented by a single SGL quantity line, not a BOM.
`StockMovement::syncComponentQuantity()` keeps that line's `xkey` matching the `ASSEMBLY`
item's own kit-count field on adjust — `list_stock.php` reads the SGL/PRT/SHT/VOL xrefs
directly, not the `ASSEMBLY` xref's `xkey`, so letting the two drift apart silently breaks
stock totals. Only handles `item='SGL'` today — components using other quantity item types
(PRT/SHT/VOL) aren't supported by the standalone-add path.

**Tab visibility by movement type** (`edit_movement.tpl`/`view_movement.tpl`): the `assembly`
and `quantity` (flat "Items") xref-group tabs are mutually exclusive on `$isBuild` —
REQN/PBLD get the Assembly tab (+ per-assembly BOM tabs above), ORDER/TRANS get the flat Items
tab instead (no BOM to break out). The `supplier`/`stgrp`/`kitlocker` xref groups are always
hidden on a movement regardless of type — they're package-level assembly/component catalogue
metadata (dual-guid xref schema, see `liberty/MANUAL.md`), not something a movement itself has.
A movement's own supplier/contact link is the `reference` xref's `ref_contact_id` (the "From"
field), a completely separate thing from the `supplier` xref group.

**`edit_movement.php` flags**: `$isReqn` (`ref_type === 'REQN'`), `$isPbld`
(`ref_type === 'PBLD'`), `$isBuild` (REQN or PBLD — controls assembly picker visibility, xref
tab, CSV upload suppression).

## `isValid()` — checks for a real record, not just a valid-looking id

`StockMovement`/`StockAssembly`/`StockComponent::isValid()` all query `liberty_content`
directly for a matching `content_id` + `content_type_guid`, not just `verifyId($mContentId)` —
so a syntactically-valid-but-nonexistent `content_id` correctly 404s ("No X exists with the
given ID") on all six `view_*.php`/`edit_*.php` entry points, rather than rendering a
blank/broken page or silently falling into create-new mode. This is implemented per-package
rather than once on the shared `LibertyContent` base — `contact` uses the same pattern.

## BOM storage — `liberty_xref` only

BOM data lives entirely as `liberty_xref` rows under the `quantity`/`bom` group
(`sort_order=4`, items `SGL`/`PRT`/`PCK`/`SHT`/`VOL`) — same no-map-table pattern Food's own
`FoodAssembly` uses. `import/load_merg_bom.php` (the actual, currently-used BOM import tool)
clears and rebuilds a component's lines via `LibertyContent::deleteXrefByItem()` — see "Xref
writes" below; raw `SELECT`s against `liberty_xref` for its own lookups are fine, only writes go
through the generic helpers.

**No other component/assembly relationship table exists.** A separate `stock_assembly_map`
table — a leftover fisheye-gallery-hierarchy relic from the package's original port, never
actually used for real BOM data — has been dropped from the schema (via the `5.0.2` upgrade).
None of the package's code reads or writes it any more — no ancestor breadcrumbs, no nested
gallery-hierarchy tree/checkbox picker, no thumbnail picking via this path, no flat BOM checkbox
list, no `child_count`. BOM/assembly relationships are entirely `liberty_xref`-based, per above.

## Xref writes — the generic content_id+item helper family, not raw SQL

Stock used to hand-roll `INSERT`/`UPDATE`/`DELETE` (and a couple of existence-check/reverse-lookup
`SELECT`s) directly against `liberty_xref` across its import scripts and movement editing — real,
messy duplication across several files (a stopgap from the package's original port, not a
deliberate design). All of it has been converted to `LibertyContent`'s generic content_id+item
helper family instead — see `liberty/MANUAL.md`'s "Access boundaries" section for the full helper
list (`upsertXrefByContentId()`, `deleteXrefByItem()`, `hasXrefItem()`, `lookupXrefByItem()`,
`lookupContentIdByXrefValue()`); Stock is that family's heaviest real-world consumer. Current
call sites: `view_component.php`/`edit_component.php` (KLID existence check via `hasXrefItem()`),
`edit_movement.php`/`StockMovement.php` (reference-row updates via `upsertXrefByContentId()`),
`import/load_merg_bom.php`/`ImportSimpleAssembly.php`/`ImportSimpleComponent.php`/
`load_merg_stubs.php`/`ImportKitlockerAssemblies.php`/`ImportKitlockerStockPredict.php` (BOM/stub/
Kitlocker upsert-or-insert and delete, plus `ImportSimpleComponent.php`'s and
`ImportKitlockerStockPredict.php`'s supplier/KLID reverse lookups via
`lookupContentIdByXrefValue()`).

**One known exception, not yet converted**: `edit_stgrp_item.php` still queries and updates
`liberty_xref_item` (the *structure* table — a group-tag description field, not `liberty_xref`
data) directly with raw SQL, which the same access-boundary rule also covers ("only
`LibertyXrefType` queries these"). Flagged, not fixed — this thread was deliberately stopped after
covering every `liberty_xref` (data-table) site; re-opening it for the structure table is a
separate, fresh decision, not an automatic continuation.

**Known pre-existing risk carried over, not introduced by this conversion**: the case-insensitive
`lookupContentIdByXrefValue()` lookup used for supplier matching (`SCREF`) means two real
suppliers differing only by letter case would silently collapse to whichever the DB happens to
return first — flagged in the helper's own docblock, not fixed.

## Firebird gotchas specific to this package

**`SIMILAR TO` has no implicit backslash escape** — `\.` in a pattern matches a literal
backslash-then-dot, not an escaped dot (needs an explicit `ESCAPE` clause to work that way).
Use `[.]` for a literal dot instead (bracket expression, no `ESCAPE` needed). Any numeric-xkey
filter pattern in this package (`explodeFromAssembly()`, `view_component.php`,
`list_stock.php`, `add_order.php`) should read `'[0-9]+([.][0-9]+)?'`, not
`'[0-9]+(\.[0-9]+)?'` — the latter silently drops every decimal-valued `xkey` (fractional SHT
quantities) while passing whole-number values.

**`{smartlink isort="..."}` needs the bare field name** — `function.smartlink.php` appends
`_asc`/`_desc` itself to build the toggle link; passing a pre-suffixed value (e.g.
`isort="created_desc"`) produces `sort_mode=created_desc_asc`, and `BitDb::
convertSortmodeOneItem()` only strips the *trailing* `_asc`/`_desc`, leaving an unknown column
name and a Firebird error. Any sortable `list_movements.tpl` column must use the bare name.

**Single-input forms need an explicit hidden action field, not a submit-button name** —
`edit_movement.php`-style handlers that branch on `!empty($_REQUEST['fSomeAction'])` where
`fSomeAction` is a submit button's `name` break silently on Enter-to-submit (Firefox omits the
button's name/value when the form has only one text/number input and Enter triggers the
submit, not a click). Carry the action flag as `<input type="hidden" name="fSomeAction"
value="1" />` instead — used by the per-row adjust form (`view_xref_assembly_item.tpl`) and the
"Add item" form (`view_xref_assembly_group.tpl`). Any new single-input stock form should follow
this from the start.

## Kitlocker items and sync tooling

Kitlocker-specific xref items (`role_id 3`, `x_group='kitlocker'`), defined in
`admin/schema_inc.php`, set on both `StockAssembly` and `StockComponent`:
- `KLID` — Kitlocker ID code (e.g. `36A`) — the match key against the live site's exports
- `KLPR` — Kitlocker Price (currently unused — don't confuse with KLID)
- `KL3M` — 3-month sales count
- `KLSGL` — current stock count
- `KLG01`–`KLG99` — group tag (`stgrp` group), one per product section; name↔number map
  lives in `storage/stock/KitlockerGroups.csv` (28 groups, `G1`=General Kits...`G28`=POSTAGE)

`stock/import/` holds one-off/repeatable CSV and HTML importers (ad hoc data-loading tools, not
part of the package's core code path):
- `ImportKitlockerAssemblies.php` / `load_kitlocker_assemblies.php` — full catalogue CSV
  import (title, KLID, description, KLSGL, KL3M, group, type A/C), creates records if missing
- `ImportKitlockerStockPredict.php` / `load_kitlocker_stock_predict.php` — parses the raw
  "MERG Kitlocker - Stock predict" HTML export directly (DOMDocument, no CSV conversion
  needed), matches by KLID, upserts KLSGL/KL3M only. Unmatched codes are reported, not
  silently created — each has an "Add as Assembly/Component" link
  (`?create=CODE:A`/`?create=CODE:C`) since the export has no assembly/component column so
  type must be given explicitly. Doesn't set `KLGxx` group — derivable from each row's
  enclosing `<h2>` section heading if this ever needs revisiting (section order/names match
  `KitlockerGroups.csv`), but not built. Reachable from the Stock admin menu ("Sync Kitlocker
  Stock Predict") — the page has a browser upload form (`html_file`) that always writes to a
  fixed working path (`storage/stock/KitlockerStockPredict.html`), parsed from there same as
  before. Once parsed, that working file is archived to `storage/stock/archive/` under its own
  original uploaded filename (sanitized) — same convention health's importers use, so
  successive dated exports don't overwrite each other in the archive — and the working copy is
  then deleted; the next upload recreates it fresh. Only processes on a fresh upload or an
  explicit `?create=` retry, never on a bare page visit. Since the working file is already gone
  by the time a skipped row's link is clicked, each "Add as Assembly/Component" link also
  carries that row's own name/KLSGL/KL3M through as query params — retry never needs to reopen
  any file.

**Not a pattern to extend**: the CSV/HTML importers are a stopgap — the stated direction is
adding new kitlocker items through the normal `edit_assembly.php`/`edit_component.php` UI flow
instead and retiring the import scripts. Don't build more import tooling proactively.

## Xref display notes

**Floaticon placement** — floaticons for assembly views live in `assembly_icons_inc.tpl`,
included from `stock_simple_list_inc.tpl`. Forms in floaticon use `class="minifind"`.

**Kitlocker tab visibility** — `edit_component.php` and `view_component.php` detect kitlocker
components via KLID xref and assign `$isKitlocker`. Stash `kitlocker` and `stgrp` groups
during the normal foreach and render at the end only when `$isKitlocker` is true.

**`edit_movement.php`** filters the 'reference' group in template:
`{if $xrefGroup->mXGroup neq 'reference'}` — reference is rendered directly in the form.

## Supplier list (`stock` list)

The supplier pickers (the component Supplier tab, `add_order.php`, `edit_movement.php`) offer only contacts holding the `stock` list entry
`STOCK` (or an entry below it): `contactLookupUrl` is `contact/includes/lookup_contact.php?list=stock`. The `stock` item (template
`list`, `contactbusiness`, group `lists`) and the entry `STOCK` are seeded by `admin/schema_inc.php`; further entries (kinds of supplier)
are added on liberty's Xref Lists page, and a picker that wants one kind passes `list=stock:<code>`. Requires liberty 5.1.6 and contact.

## Supplier add dialog

A component's Supplier tab adds a supplier row through liberty's `add_xref.php`, in its dialog. The group template `sup`
resolves to `templates/xref/stockcomponent/add_sup_group.tpl` (supplier picker, part number, price, note; the item is fixed
as `#SUP`), and `StockBase::xrefAddInDialog()` returns true for it so the dialog shows that form instead of opening a page.
`StockBase::enrichXrefDisplay()` gives the picker its lookup (`lookup_contact.php`, `list=stock`);
`edit_sup_fields.tpl` carries the same fields for edit. `StockBase::storeXref()` refuses a `#SUP` row without a supplier.
