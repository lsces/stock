# Stock

A [Bitweaver](https://github.com/lsces/bitweaver) package for tracking parts inventory, kit
builds, and movements — components, bills-of-materials, and a full receive/build/deliver
movement ledger, built for [MERG](https://www.merg.org.uk) (the Model Electronic Railway Group)'s
own kit sales and distribution workflow.

**Status: active, in production use.** The core is generic: components, kits, bills of materials and
a movement ledger. The Kitlocker way of working that it grew out of is an optional add-on, see below.

## Why this exists

Off-the-shelf inventory tools don't model "a kit is a bill of materials that gets built from
components, then delivered to a member's own kitlocker for onward distribution" well — that's a
specific enough workflow that a generic stock system fights it at every step. This package models
it directly: components and assemblies (kits) are both real content, a bill-of-materials is just
a set of component quantities attached to an assembly, and every stock movement (an order coming
in, a kit being built, a delivery going out) is its own recorded event, not just a running total.

## What it does

- **Components and assemblies (kits)** — both real, editable content, with a genuine
  bill-of-materials on an assembly (a set of quantity xref rows against its component parts, not
  a separate structural-hierarchy table)
- **Movements** — the actual ledger. Inbound: `BPURCH` / `PPURCH` (business or personal purchase
  from a supplier) and `TRANS` (from another holder). Outbound: `PBLD` (a kit built from
  components, stays with the builder) and `REQN` (a requisition, a kit delivered on) — a prebuild
  can be converted to a requisition in place once delivered, without re-entering it
  - Multi-assembly movements (several kits built/received in one movement) keep each assembly's
    own component lines correctly isolated, even when two assemblies share a component
- **Stock levels** — computed from the movement ledger, not a separately-maintained running
  total; a shortages view (level < 0, on both the plain component list and per-assembly BOM view)
  drives order creation directly
- **Multi-user filtering** — every list can be scoped to one kit-holder's own components/
  assemblies/movements, with creator names as clickable filter links

## Optional add-on: Kitlocker

For a group whose members build kits and deliver them to a central shop (the original use is
[MERG](https://www.merg.org.uk)'s Kitlocker), `xref_schemes/kitlocker.php` adds the shop's ID,
price, stock and sales fields and an `ORDER` movement type. Copy it to your site's
`config/local/xref_schemes/` and apply it from liberty's Local Scheme page. The Kit Elves page, the
Kitlocker importers, filter and columns appear only on a site that has it.

The importers read that shop's own export formats, so another shop would need its own.

See `DEVELOPER.md` for the full current picture — schema, movement model, and known gotchas
(particularly around Firebird-specific query pitfalls this package has hit more than once).

## Requirements

- [Bitweaver](https://github.com/lsces/bitweaver) 5.x
- [`liberty`](https://github.com/lsces/liberty) package (≥ 5.0.4) — built entirely on Liberty's
  generic content/xref framework, same foundation [`food`](https://github.com/lsces/food) uses
  (Food's own design deliberately mirrors this package throughout); Stock is the heaviest current
  consumer of Liberty's generic content_id+item xref-helper family (see `DEVELOPER.md`)

See `DEVELOPER.md` in this repo for the current schema/BOM-storage detail if you're installing it
fresh.
