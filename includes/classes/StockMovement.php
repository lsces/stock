<?php
/**
 * A stock movement — an inbound order/transfer or outbound requisition.
 *
 * Stored as a pure liberty_content record (content_type_guid='stockmovement').
 * Direction is inferred from the reference xref item: REQN = outbound,
 * TRANS/ORDER = inbound. Status (open vs received) is stored in lc.event_time:
 * 0 = open, positive Unix timestamp = received.
 *
 * Component lines live in liberty_xref (x_group='quantity', items SGL/PRT/SHT/VOL).
 * The reference xref (x_group='reference') carries the from/ref/date/contact data.
 *
 * @package stock
 */
namespace Bitweaver\Stock;

use Bitweaver\BitBase;
use Bitweaver\KernelTools;
use Bitweaver\Liberty\LibertyContent;
use Bitweaver\Liberty\LibertyXref;

defined( 'STOCKMOVEMENT_CONTENT_TYPE_GUID' ) || define( 'STOCKMOVEMENT_CONTENT_TYPE_GUID', 'stockmovement' );

#[\AllowDynamicProperties]
class StockMovement extends LibertyContent {
	use ComponentLines;

	protected $mXrefTypeKey = 'stockmovement_types';

	/**
	 * @param int|null $pMovementId  Legacy param — use $pContentId instead.
	 * @param int|null $pContentId   liberty_content.content_id to load.
	 */
	/**
	 * Reference item codes by direction, and their labels. A site offers whichever of these its
	 * liberty_xref_item rows define; anything counting stock must use these lists.
	 */
	public const IN_TYPES  = [ 'BPURCH', 'PPURCH', 'ORDER', 'TRANS' ];
	public const OUT_TYPES = [ 'REQN', 'PBLD' ];
	public const REF_TYPES = [ ...self::IN_TYPES, ...self::OUT_TYPES ];
	/** inbound types that are a purchase from a supplier */
	public const PURCHASE_TYPES = [ 'BPURCH', 'PPURCH', 'ORDER' ];
	public const TYPE_LABELS = [
		'REQN'   => 'Requisition',
		'PBLD'   => 'Prebuild',
		'TRANS'  => 'Transfer',
		'ORDER'  => 'Order',
		'BPURCH' => 'Business purchase',
		'PPURCH' => 'Personal purchase',
	];

	/** the codes as a quoted list for SQL IN (...); constants only, never request data */
	public static function sqlTypes( array $pTypes ): string {
		return "'".implode( "','", $pTypes )."'";
	}

	/** those of $pTypes that this site defines, as code => label, in $pTypes order */
	public static function getDefinedTypes( array $pTypes = self::REF_TYPES ): array {
		global $gBitDb;
		$defined = $gBitDb->getCol(
			"SELECT `item` FROM `".BIT_DB_PREFIX."liberty_xref_item`
			 WHERE `content_type_guid` = ? AND `x_group` = 'reference'",
			[ STOCKMOVEMENT_CONTENT_TYPE_GUID ]
		);
		return array_intersect_key( self::TYPE_LABELS, array_flip( array_intersect( $pTypes, $defined ) ) );
	}

	public function __construct( $pMovementId = null, $pContentId = null ) {
		parent::__construct();
		$this->mContentTypeGuid = STOCKMOVEMENT_CONTENT_TYPE_GUID;
		$pContentId = $pContentId ?? $pMovementId;
		if( $this->verifyId( $pContentId ) ) {
			$this->mContentId = (int)$pContentId;
		}
		$this->registerContentType(
			STOCKMOVEMENT_CONTENT_TYPE_GUID, [
				'content_type_guid'   => STOCKMOVEMENT_CONTENT_TYPE_GUID,
				'content_name'        => 'Movement',
				'content_name_plural' => 'Movements',
				'handler_class'       => 'StockMovement',
				'handler_package'     => 'stock',
				'handler_file'        => 'StockMovement.php',
				'maintainer_url'      => 'https://www.bitweaver.org',
		] );
		$this->mViewContentPerm   = 'p_stock_view';
		$this->mCreateContentPerm = 'p_stock_create';
		$this->mUpdateContentPerm = 'p_stock_update';
		$this->mAdminContentPerm  = 'p_stock_admin';
	}

	/**
	 * @return bool TRUE when mContentId refers to a real liberty_content row of this
	 *              content type — not just an id that looks syntactically valid.
	 */
	public function isValid(): bool {
		if( !$this->verifyId( $this->mContentId ) ) {
			return false;
		}
		return (bool)$this->mDb->getOne(
			"SELECT 1 FROM `".BIT_DB_PREFIX."liberty_content` WHERE `content_id` = ? AND `content_type_guid` = ?",
			[ $this->mContentId, STOCKMOVEMENT_CONTENT_TYPE_GUID ]
		);
	}

	/**
	 * @param  array $pLookupHash      Must contain 'content_id'.
	 * @param  bool  $pLoadFromCache   Whether to use LibertyContent's object cache.
	 * @return static|null             Loaded object, or null if not found.
	 */
	public static function lookup( $pLookupHash, $pLoadFromCache = true ) {
		$lookupContentId = null;
		if( !empty( $pLookupHash['content_id'] ) && is_numeric( $pLookupHash['content_id'] ) ) {
			$lookupContentId = (int)$pLookupHash['content_id'];
		}
		if( static::verifyId( $lookupContentId ) ) {
			return parent::getLibertyObject( $lookupContentId, STOCKMOVEMENT_CONTENT_TYPE_GUID, $pLoadFromCache );
		}
		return null;
	}

	/**
	 * Load movement record into $this->mInfo, including reference xref scalars
	 * (ref_type, ref_key, ref_start_date, ref_contact_id, ref_contact_name, ref_from_data).
	 *
	 * @param  int|null   $pContentId    Override mContentId for this load.
	 * @param  array|null $pPluginParams Passed through to getServicesSql().
	 * @return bool        TRUE on success, FALSE if not found or mContentId invalid.
	 */
	public function load( $pContentId = null, $pPluginParams = null ) {
		if( $pContentId ) $this->mContentId = (int)$pContentId;
		if( !$this->verifyId( $this->mContentId ) ) return false;

		$whereSql = " WHERE lc.`content_id` = ? AND lc.`content_type_guid` = '".STOCKMOVEMENT_CONTENT_TYPE_GUID."'";
		$bindVars = [ $this->mContentId ];
		$selectSql = $joinSql = '';
		$this->getServicesSql( 'content_load_sql_function', $selectSql, $joinSql, $whereSql, $bindVars, $this );

		$X = BIT_DB_PREFIX;
		$refTypes = self::sqlTypes( self::REF_TYPES );
		$sql = "SELECT lc.* $selectSql
					, uue.`login` AS `modifier_user`, uue.`real_name` AS `modifier_real_name`
					, uuc.`login` AS `creator_user`,  uuc.`real_name` AS `creator_real_name`
					, (SELECT FIRST 1 x.`start_date` FROM `{$X}liberty_xref` x
					   WHERE x.`content_id` = lc.`content_id` AND x.`item` IN ($refTypes)
					   ORDER BY x.`xorder`) AS ref_start_date
					, (SELECT FIRST 1 xi.`cross_ref_title` FROM `{$X}liberty_xref` x
					   JOIN `{$X}liberty_xref_item` xi ON xi.`item` = x.`item` AND xi.`content_type_guid` = 'stockmovement'
					   WHERE x.`content_id` = lc.`content_id` AND x.`item` IN ($refTypes)
					   ORDER BY x.`xorder`) AS ref_type_title
					, (SELECT FIRST 1 x.`xref` FROM `{$X}liberty_xref` x
					   WHERE x.`content_id` = lc.`content_id` AND x.`item` IN ($refTypes)
					   ORDER BY x.`xorder`) AS ref_contact_id
					, (SELECT FIRST 1 lc2.`title` FROM `{$X}liberty_xref` x
					   JOIN `{$X}liberty_content` lc2 ON lc2.`content_id` = x.`xref`
					   WHERE x.`content_id` = lc.`content_id` AND x.`item` IN ($refTypes)
					   ORDER BY x.`xorder`) AS ref_contact_name
					, (SELECT FIRST 1 x.`item` FROM `{$X}liberty_xref` x
					   WHERE x.`content_id` = lc.`content_id` AND x.`item` IN ($refTypes)
					   ORDER BY x.`xorder`) AS ref_type
					, (SELECT FIRST 1 x.`xkey` FROM `{$X}liberty_xref` x
					   WHERE x.`content_id` = lc.`content_id` AND x.`item` IN ($refTypes)
					   ORDER BY x.`xorder`) AS ref_key
					, (SELECT FIRST 1 x.`data` FROM `{$X}liberty_xref` x
					   WHERE x.`content_id` = lc.`content_id` AND x.`item` IN ($refTypes)
					   ORDER BY x.`xorder`) AS ref_from_data
				FROM `".BIT_DB_PREFIX."liberty_content` lc
					LEFT JOIN `".BIT_DB_PREFIX."users_users` uue ON uue.`user_id` = lc.`modifier_user_id`
					LEFT JOIN `".BIT_DB_PREFIX."users_users` uuc ON uuc.`user_id` = lc.`user_id`
					$joinSql
				$whereSql";

		if( $rs = $this->mDb->getRow( $sql, $bindVars ) ) {
			$this->mInfo = $rs;
			$this->mContentId       = $rs['content_id'];
			$this->mContentTypeGuid = $rs['content_type_guid'];
			$this->mInfo['creator'] = $rs['creator_real_name'] ?? $rs['creator_user'];
			$this->mInfo['editor']  = $rs['modifier_real_name'] ?? $rs['modifier_user'];
			LibertyContent::load();
		}
		return !empty( $this->mInfo );
	}

	/**
	 * Persist movement data inside a transaction via LibertyContent::store().
	 * Requires a non-empty title (the movement reference).
	 *
	 * @param  array $pParamHash  Data to persist; modified in place.
	 * @return bool
	 */
	public function store( array &$pParamHash ): bool {
		$pParamHash['content_type_guid'] = STOCKMOVEMENT_CONTENT_TYPE_GUID;
		if( empty( $pParamHash['title'] ) ) {
			$this->mErrors['title'] = 'A movement reference is required.';
		}
		if( count( $this->mErrors ) == 0 ) {
			$this->StartTrans();
			if( LibertyContent::store( $pParamHash ) ) {
				$this->mContentId          = $pParamHash['content_id'];
				$this->mInfo['content_id'] = $this->mContentId;
				$this->CompleteTrans();
			} else {
				$this->mDb->RollbackTrans();
			}
		}
		return count( $this->mErrors ) == 0;
	}

	/**
	 * Enrich the quantity group with part_size/part_size_ext from the PRT xref.
	 * linked_title and linked_data come from the lc_linked JOIN in loadContent().
	 */
	public function loadXrefInfo(): void {
		parent::loadXrefInfo();
		if( empty( $this->mXrefInfo ) ) return;
		$bomGroup = $this->mXrefInfo->mGroups['quantity'] ?? null;
		if( !$bomGroup || empty( $bomGroup->mXrefs ) ) return;
		$componentIds = array_values( array_unique( array_filter(
			array_map( fn($r) => $r['xref'], $bomGroup->mXrefs )
		) ) );
		if( !$componentIds ) return;
		$components = $this->mDb->getAssoc(
			"SELECT lc.`content_id`, pck.`xkey` AS `part_size`, pck.`xkey_ext` AS `part_size_ext`
			      , klid.`xkey` AS `klid`
			 FROM `".BIT_DB_PREFIX."liberty_content` lc
			 LEFT JOIN `".BIT_DB_PREFIX."liberty_xref` pck  ON pck.`content_id`  = lc.`content_id` AND pck.`item`  = 'PRT'
			 LEFT JOIN `".BIT_DB_PREFIX."liberty_xref` klid ON klid.`content_id` = lc.`content_id` AND klid.`item` = 'KLID'
			 WHERE lc.`content_id` IN (".implode( ',', array_fill( 0, count( $componentIds ), '?' ) ).")",
			$componentIds
		);
		foreach( $bomGroup->mXrefs as &$row ) {
			if( !empty( $row['xref'] ) && isset( $components[$row['xref']] ) ) {
				$row['part_size']     = $components[$row['xref']]['part_size'];
				$row['part_size_ext'] = $components[$row['xref']]['part_size_ext'];
				if( !empty( $components[$row['xref']]['klid'] ) ) {
					$row['linked_title'] .= ' ('.$components[$row['xref']]['klid'].')';
				}
			}
		}
		unset( $row );

		$asmGroup = $this->mXrefInfo->mGroups['assembly'] ?? null;
		if( !$asmGroup || empty( $asmGroup->mXrefs ) ) return;
		$asmXrefIds = array_values( array_unique( array_filter(
			array_map( fn($r) => $r['xref'], $asmGroup->mXrefs )
		) ) );
		if( !$asmXrefIds ) return;
		$klidMap = $this->mDb->getAssoc(
			"SELECT lc.`content_id`, klid.`xkey`
			 FROM `".BIT_DB_PREFIX."liberty_content` lc
			 INNER JOIN `".BIT_DB_PREFIX."liberty_xref` klid ON klid.`content_id` = lc.`content_id` AND klid.`item` = 'KLID'
			 WHERE lc.`content_id` IN (".implode( ',', array_fill( 0, count( $asmXrefIds ), '?' ) ).")",
			$asmXrefIds
		);
		foreach( $asmGroup->mXrefs as &$row ) {
			if( !empty( $row['xref'] ) && !empty( $klidMap[$row['xref']] ) ) {
				$row['linked_title'] .= ' ('.$klidMap[$row['xref']].')';
			}
		}
		unset( $row );
	}

	/**
	 * Infer movement direction from the reference xref item code.
	 *
	 * @return string  'O' (outbound, OUT_TYPES), 'I' (inbound, IN_TYPES) or ''.
	 */
	public function getDirection(): string {
		$refType = $this->mInfo['ref_type'] ?? null;
		if( in_array( $refType, self::OUT_TYPES ) ) return 'O';
		if( in_array( $refType, self::IN_TYPES ) )  return 'I';
		return '';
	}

	/** @return bool  TRUE when lc.event_time is non-zero (movement has been received). */
	public function isReceived(): bool {
		return !empty( $this->mInfo['event_time'] );
	}

	/**
	 * Set lc.event_time to the current Unix timestamp, marking this movement as received.
	 *
	 * @return bool FALSE if the movement is not valid; TRUE otherwise.
	 */
	public function markReceived(): bool {
		if( !$this->isValid() ) return false;
		$now = time();
		$this->mDb->query(
			"UPDATE `".BIT_DB_PREFIX."liberty_content` SET `event_time` = ? WHERE `content_id` = ?",
			[ $now, $this->mContentId ]
		);
		$this->mInfo['event_time'] = $now;
		return true;
	}

	/**
	 * Append quantity xrefs from an assembly BOM into this movement, scaled by kit count.
	 *
	 * Reads SGL/PRT/SHT/VOL xrefs from the assembly and inserts them as new movement
	 * quantity lines, starting xorder after any existing items. Safe to call multiple
	 * times (e.g. for multi-assembly requisitions) — lines are only appended.
	 *
	 * @param  int         $pAssemblyContentId  Source assembly content_id.
	 * @param  float       $pKitCount           Multiplier applied to each BOM quantity.
	 * @param  string|null $pEntryDate          If given, stamped on every inserted line's
	 *                                          `entry_date` — pass the source ASSEMBLY xref's
	 *                                          own `entry_date` so the whole batch shares one
	 *                                          value, letting rescaleFromAssembly() later tell
	 *                                          this assembly's lines apart from another
	 *                                          assembly's on the same movement. Omit to let
	 *                                          each row get its own insert-time timestamp.
	 * @return bool  FALSE if movement or assembly id is invalid.
	 */
	public function explodeFromAssembly( int $pAssemblyContentId, float $pKitCount = 1, ?string $pEntryDate = null ): bool {
		if( !$this->isValid() || !$this->verifyId( $pAssemblyContentId ) ) {
			return false;
		}

		$nextXorder = (int)$this->mDb->getOne(
			"SELECT COALESCE( MAX(x.`xorder`) + 1, 1 ) FROM `".BIT_DB_PREFIX."liberty_xref` x
			 WHERE x.`content_id` = ? AND x.`item` IN ('SGL','PRT','SHT','VOL')",
			[ $this->mContentId ]
		) ?: 1;

		$rows = $this->mDb->query(
			"SELECT x.`xref` AS item_content_id, x.`item` AS quantity_item,
			        CAST(x.`xkey` AS DOUBLE PRECISION) AS quantity_value
			 FROM `".BIT_DB_PREFIX."liberty_xref` x
			 WHERE x.`content_id` = ? AND x.`item` IN ('SGL','PRT','SHT','VOL')
			   AND x.`xkey` SIMILAR TO '[0-9]+([.][0-9]+)?'
			 ORDER BY x.`xorder`",
			[ $pAssemblyContentId ]
		);

		$this->StartTrans();
		foreach( $rows as $row ) {
			$bomHash = [
				'content_id' => $this->mContentId,
				'item'       => $row['quantity_item'],
				'xref'       => (int)$row['item_content_id'],
				'xkey'       => $row['quantity_value'] * $pKitCount,
				'xorder'     => $nextXorder,
			];
			if( $pEntryDate !== null ) {
				$bomHash['entry_date'] = $pEntryDate;
			}
			$this->storeXref( $bomHash );
			$nextXorder++;
		}
		$this->CompleteTrans();
		return true;
	}

	/**
	 * Rescale this movement's quantity lines to a new total kit count for one assembly.
	 *
	 * Unlike explodeFromAssembly() (which only ever appends new lines, for the initial add),
	 * this recomputes each BOM component's quantity as (assembly's current per-kit xkey) *
	 * $pNewKitCount and updates the movement's existing quantity xref for that component in
	 * place — or inserts one if the assembly's BOM has grown since the last explosion. Works
	 * correctly for both increases and decreases since it sets an absolute value, not a delta.
	 *
	 * Matches "existing" lines by component id scoped to $pEntryDate (the source ASSEMBLY
	 * xref's own entry_date, as stamped by explodeFromAssembly()) so that two assemblies on
	 * the same movement sharing a component don't clobber each other's lines — each
	 * assembly-add's batch carries its own shared entry_date. Pre-migration rows (inserted
	 * before entry_date existed) have it NULL on both the ASSEMBLY xref and its exploded
	 * lines; passing $pEntryDate = null preserves the old component-id-only matching for them.
	 *
	 * @param  int         $pAssemblyContentId  Source assembly content_id.
	 * @param  float       $pNewKitCount        New total kit count (absolute, not a delta).
	 * @param  string|null $pEntryDate          The ASSEMBLY xref's own entry_date; null for
	 *                                          pre-migration rows that never got one stamped.
	 * @return bool  FALSE if movement or assembly id is invalid.
	 */
	public function rescaleFromAssembly( int $pAssemblyContentId, float $pNewKitCount, ?string $pEntryDate = null ): bool {
		if( !$this->isValid() || !$this->verifyId( $pAssemblyContentId ) ) {
			return false;
		}

		$bomRows = $this->mDb->query(
			"SELECT x.`xref` AS item_content_id, x.`item` AS quantity_item,
			        CAST(x.`xkey` AS DOUBLE PRECISION) AS per_kit_qty
			 FROM `".BIT_DB_PREFIX."liberty_xref` x
			 WHERE x.`content_id` = ? AND x.`item` IN ('SGL','PRT','SHT','VOL')
			   AND x.`xkey` SIMILAR TO '[0-9]+([.][0-9]+)?'
			 ORDER BY x.`xorder`",
			[ $pAssemblyContentId ]
		);

		$nextXorder = (int)$this->mDb->getOne(
			"SELECT COALESCE( MAX(x.`xorder`) + 1, 1 ) FROM `".BIT_DB_PREFIX."liberty_xref` x
			 WHERE x.`content_id` = ? AND x.`item` IN ('SGL','PRT','SHT','VOL')",
			[ $this->mContentId ]
		) ?: 1;

		$this->StartTrans();
		foreach( $bomRows as $row ) {
			$matchSql = "SELECT `xref_id`, `xorder` FROM `".BIT_DB_PREFIX."liberty_xref`
			             WHERE `content_id` = ? AND `item` = ? AND `xref` = ? AND `entry_date` ";
			$matchBind = [ $this->mContentId, $row['quantity_item'], (int)$row['item_content_id'] ];
			if( $pEntryDate !== null ) {
				$matchSql   .= '= ?';
				$matchBind[] = $pEntryDate;
			} else {
				$matchSql .= 'IS NULL';
			}
			$existing = $this->mDb->getRow( $matchSql, $matchBind );

			$qtyHash = [
				'content_id' => $this->mContentId,
				'item'       => $row['quantity_item'],
				'xref'       => (int)$row['item_content_id'],
				'xkey'       => $row['per_kit_qty'] * $pNewKitCount,
			];
			if( $existing ) {
				// Update in place — xorder must be passed explicitly or verify() zeroes it.
				$qtyHash['xref_id'] = $existing['xref_id'];
				$qtyHash['xorder']  = (int)$existing['xorder'];
			} else {
				$qtyHash['xorder']   = $nextXorder++;
				$qtyHash['fAddXref'] = 1;
			}
			if( $pEntryDate !== null ) {
				$qtyHash['entry_date'] = $pEntryDate;
			}
			$this->storeXref( $qtyHash );
		}
		$this->CompleteTrans();
		return true;
	}

	/**
	 * Set a standalone component's own quantity line to an absolute value.
	 *
	 * Companion to rescaleFromAssembly() for the other ASSEMBLY-item case: a directly-added
	 * component (content_type_guid='stockcomponent') has no BOM to explode — it's represented
	 * by a single SGL quantity line (see edit_movement.php's fAddAssembly component branch).
	 * This keeps that line's xkey matching the ASSEMBLY-item's own kit-count field, which is
	 * what stock level calculations actually read (list_stock.php sums the SGL/PRT/SHT/VOL
	 * xrefs directly, not the ASSEMBLY-item's xkey) — letting the two drift apart was the
	 * original "Adjust" no-op bug for component entries.
	 *
	 * KNOWN LIMITATION: only handles item='SGL'. Fine today since every kitlocker component is
	 * sold singly; components using other quantity item types (PRT/SHT/
	 * VOL) aren't supported by this path — the same limitation fAddAssembly's component branch
	 * already has.
	 *
	 * @param  int         $pComponentContentId  The component content_id.
	 * @param  float       $pNewQty              New absolute quantity.
	 * @param  string|null $pEntryDate           The ASSEMBLY xref's own entry_date, for
	 *                                           scoping; null for pre-migration rows that
	 *                                           never got one stamped.
	 * @return bool  FALSE if movement or component id is invalid.
	 */
	public function syncComponentQuantity( int $pComponentContentId, float $pNewQty, ?string $pEntryDate = null ): bool {
		if( !$this->isValid() || !$this->verifyId( $pComponentContentId ) ) {
			return false;
		}

		$matchSql = "SELECT `xref_id`, `xorder` FROM `".BIT_DB_PREFIX."liberty_xref`
		             WHERE `content_id` = ? AND `item` = 'SGL' AND `xref` = ? AND `entry_date` ";
		$matchBind = [ $this->mContentId, $pComponentContentId ];
		if( $pEntryDate !== null ) {
			$matchSql   .= '= ?';
			$matchBind[] = $pEntryDate;
		} else {
			$matchSql .= 'IS NULL';
		}
		$existing = $this->mDb->getRow( $matchSql, $matchBind );

		$qtyHash = [
			'content_id' => $this->mContentId,
			'item'       => 'SGL',
			'xref'       => $pComponentContentId,
			'xkey'       => (string)$pNewQty,
		];
		if( $existing ) {
			$qtyHash['xref_id'] = $existing['xref_id'];
			$qtyHash['xorder']  = (int)$existing['xorder'];
		} else {
			$nextXorder = (int)$this->mDb->getOne(
				"SELECT COALESCE( MAX(x.`xorder`) + 1, 1 ) FROM `".BIT_DB_PREFIX."liberty_xref` x
				 WHERE x.`content_id` = ? AND x.`item` IN ('SGL','PRT','SHT','VOL')",
				[ $this->mContentId ]
			) ?: 1;
			$qtyHash['xorder']   = $nextXorder;
			$qtyHash['fAddXref'] = 1;
		}
		if( $pEntryDate !== null ) {
			$qtyHash['entry_date'] = $pEntryDate;
		}
		return $this->storeXref( $qtyHash );
	}

	/**
	 * A movement's quantity lines count towards stock, so archiving one only hides it; a wrong line is deleted instead, and the
	 * history of a component's stock is archived by component, not by movement.
	 */
	public function xrefAllowsArchive( array|\ArrayAccess $pXrefInfo ): bool {
		return !in_array( $pXrefInfo['item'] ?? '', [ 'SGL', 'PRT', 'SHT', 'VOL' ], true );
	}

	/**
	 * The live Assembly row (a kit, or a single component, on this movement) with the given id.
	 *
	 * @return array|null  xref_id, xref, xkey (kit count), xkey_ext (title), data (content type), xorder, entry_date (null when empty); null when not a live row of this movement
	 */
	public function getAssemblyRow( int $pXrefId ): ?array {
		$row = $this->mDb->getRow(
			"SELECT `xref_id`, `xref`, `xkey`, `xkey_ext`, `data`, `xorder`, `entry_date` FROM `".BIT_DB_PREFIX."liberty_xref`
			 WHERE `xref_id` = ? AND `content_id` = ? AND `item` = 'ASSEMBLY' AND `end_date` IS NULL",
			[ $pXrefId, $this->mContentId ]
		);
		if( !$row ) {
			return null;
		}
		$row['entry_date'] = ( $row['entry_date'] ?? '' ) !== '' ? (int)$row['entry_date'] : null;
		return $row;
	}

	/**
	 * Put a kit (an assembly) or a single component on this movement, with the lines it needs: an assembly's bill of material is
	 * exploded into lines, a component gets one SGL line. Every line carries the Assembly row's own entry_date, which is how
	 * rescaleFromAssembly() and syncComponentQuantity() tell one kit's lines from another's later.
	 *
	 * @param  int   $pTargetId  content_id of a stockassembly or stockcomponent
	 * @param  float $pKits      kit count, or quantity for a component; anything not above 0 counts as 1
	 * @return bool  false when the target is neither, or the row was not stored
	 */
	public function addAssembly( int $pTargetId, float $pKits ): bool {
		$kits   = $pKits > 0 ? $pKits : 1;
		$target = $this->mDb->getRow(
			"SELECT `content_type_guid`, `title` FROM `".BIT_DB_PREFIX."liberty_content`
			 WHERE `content_id` = ? AND `content_type_guid` IN ('stockassembly','stockcomponent')",
			[ $pTargetId ]
		);
		if( !$target ) {
			return false;
		}
		$hash = [
			'content_id' => $this->mContentId,
			'item'       => 'ASSEMBLY',
			'xref'       => $pTargetId,
			'xkey'       => (string)$kits,
			'xkey_ext'   => $target['title'],
			'edit'       => $target['content_type_guid'],
			'fAddXref'   => 1,
		];
		if( !$this->storeXref( $hash ) ) {
			return false;
		}
		$entryDate = $this->mDb->getOne( "SELECT `entry_date` FROM `".BIT_DB_PREFIX."liberty_xref` WHERE `xref_id` = ?", [ (int)$hash['xref_id'] ] );
		$entryDate = ( $entryDate ?? '' ) !== '' ? (int)$entryDate : null;
		if( $target['content_type_guid'] === 'stockassembly' ) {
			$this->explodeFromAssembly( $pTargetId, $kits, $entryDate );
			return true;
		}
		return $this->addComponentLine( $pTargetId, 'SGL', (string)$kits, null, null, $entryDate );
	}

	/**
	 * Change a kit's count: the component lines are rescaled and the Assembly row is stored as a new version (the old count stays
	 * archived). The new row keeps its predecessor's entry_date, empty or not: a store would stamp today on it otherwise, and the
	 * next change would find no lines to rescale and add them again.
	 *
	 * @param  int   $pXrefId  the live Assembly row
	 * @param  float $pKits    the new count, 1 or more
	 * @return bool  false, with mErrors set, when the count is below 1, the row is gone or the version was not stored; true also when the count is unchanged
	 */
	public function adjustKitCount( int $pXrefId, float $pKits ): bool {
		if( $pKits < 1 ) {
			$this->mErrors['assembly'] = KernelTools::tra( 'Enter a kit count of 1 or more.' );
			return false;
		}
		$row = $this->getAssemblyRow( $pXrefId );
		if( !$row ) {
			$this->mErrors['assembly'] = KernelTools::tra( 'That kit is no longer on this movement.' );
			return false;
		}
		if( abs( $pKits - (float)$row['xkey'] ) <= 0.0001 ) {
			return true;
		}
		if( ( $row['data'] ?? '' ) === 'stockcomponent' ) {
			$this->syncComponentQuantity( (int)$row['xref'], $pKits, $row['entry_date'] );
		} else {
			$this->rescaleFromAssembly( (int)$row['xref'], $pKits, $row['entry_date'] );
		}
		// every field is passed so verify() can identify the item on the update path; xorder too, or it is zeroed
		$hash = [
			'xref_id'    => $pXrefId,
			'content_id' => $this->mContentId,
			'item'       => 'ASSEMBLY',
			'xref'       => (int)$row['xref'],
			'xkey'       => (string)$pKits,
			'xkey_ext'   => (string)$row['xkey_ext'],
			'edit'       => (string)$row['data'],
			'xorder'     => (int)$row['xorder'],
			'entry_date' => $row['entry_date'],
		];
		return $this->storeXref( $hash );
	}

	/**
	 * A delivered prebuild becomes a requisition: the reference row changes from PBLD to REQN, the RQ number replacing the
	 * prebuild's name (also the title). The person who built it is left as it is; the stock-total effect of a change of owner is not worked out.
	 *
	 * @return bool  false when this is not a prebuild or there is no RQ number
	 */
	public function convertToRequisition( string $pRqNumber ): bool {
		$rq = trim( $pRqNumber );
		if( $rq === '' || ( $this->mInfo['ref_type'] ?? '' ) !== 'PBLD' ) {
			return false;
		}
		$ref = $this->mDb->getRow(
			"SELECT `xref_id`, `xorder` FROM `".BIT_DB_PREFIX."liberty_xref` WHERE `content_id` = ? AND `item` = 'PBLD'",
			[ $this->mContentId ]
		);
		if( !$ref ) {
			return false;
		}
		$hash = [ 'xref_id' => $ref['xref_id'], 'content_id' => $this->mContentId, 'item' => 'REQN', 'xkey' => $rq, 'xorder' => (int)$ref['xorder'] ];
		$this->storeXref( $hash );
		$this->mDb->query( "UPDATE `".BIT_DB_PREFIX."liberty_content` SET `title` = ? WHERE `content_id` = ?", [ $rq, $this->mContentId ] );
		return true;
	}

	/**
	 * One entry per real assembly on this movement (not a standalone component), each with only the lines made for it, matched by the
	 * Assembly row's entry_date. Needs loadXrefInfo() done first.
	 *
	 * @return array  list of [ xref_id, content_id, title, kit_count, lines ]
	 */
	public function getAssemblyTabs(): array {
		$tabs = [];
		foreach( $this->mXrefInfo->mGroups['assembly']->mXrefs ?? [] as $asm ) {
			if( ( $asm['data'] ?? '' ) !== 'stockassembly' ) {
				continue;
			}
			$entryDate = $asm['entry_date'] ?? null;
			$bindVars  = [ $this->mContentId ];
			$entrySql  = 'AND x.`entry_date` ';
			if( $entryDate !== null ) {
				$entrySql  .= '= ?';
				$bindVars[] = $entryDate;
			} else {
				$entrySql .= 'IS NULL';
			}
			// The group of a line is the group its component has in the assembly's parts list; movement lines carry their own order numbers.
			$groups = [];
			foreach( $this->mDb->getAssoc(
				"SELECT b.`xref`, MIN( b.`xorder` ) FROM `".BIT_DB_PREFIX."liberty_xref` b
				 WHERE b.`content_id` = ? AND b.`item` IN ('SGL','PRT','SHT','VOL') AND ".LibertyXref::currentSql( 'b' )." GROUP BY b.`xref`",
				[ (int)$asm['xref'] ]
			) as $component => $order ) {
				$groups[(int)$component] = (int)floor( (int)$order / 1000 );
			}
			$lines = $this->mDb->getAll(
				"SELECT x.`xref_id`, x.`item`, x.`xref`, x.`xkey`, lc.`title` AS component_title
				 FROM `".BIT_DB_PREFIX."liberty_xref` x
				 LEFT JOIN `".BIT_DB_PREFIX."liberty_content` lc ON lc.`content_id` = x.`xref`
				 WHERE x.`content_id` = ? AND x.`item` IN ('SGL','PRT','SHT','VOL') $entrySql
				 ORDER BY x.`xorder`",
				$bindVars
			);
			foreach( $lines as &$line ) {
				$line['group'] = $groups[(int)$line['xref']] ?? null;
			}
			unset( $line );
			$tabs[] = [
				'xref_id'    => (int)$asm['xref_id'],
				'content_id' => (int)$asm['xref'],
				'title'      => $asm['xkey_ext'],
				'kit_count'  => $asm['xkey'],
				'headings'   => StockAssembly::headingsFor( (int)$asm['xref'] ),
				'lines'      => $lines,
			];
		}
		return $tabs;
	}

	/**
	 * Take a kit off this movement: its Assembly row, with every earlier version of the kit count, and the component lines that were
	 * made for it, so the components go back into stock. Lines are the quantity rows with the same entry_date as the Assembly row
	 * (an empty one on older movements, found then by the kit's own components). Refused when another kit on the movement has the
	 * same entry_date, since its lines could not be told apart.
	 *
	 * @param  int $pXrefId  the live Assembly row to remove
	 * @return bool  false, with mErrors set, when nothing was removed
	 */
	public function removeAssembly( int $pXrefId ): bool {
		$X   = BIT_DB_PREFIX;
		$row = $this->getAssemblyRow( $pXrefId );
		if( !$row ) {
			$this->mErrors['assembly'] = KernelTools::tra( 'That kit is no longer on this movement.' );
			return false;
		}
		$types = "'SGL','PRT','SHT','VOL'";
		$dated = $row['entry_date'] !== null && $row['entry_date'] !== '';
		$sameEntry = $dated ? '`entry_date` = ?' : '`entry_date` IS NULL';
		$bind      = $dated ? [ (int)$row['entry_date'] ] : [];
		$others = (int)$this->mDb->getOne(
			"SELECT COUNT(*) FROM `{$X}liberty_xref` WHERE `content_id` = ? AND `item` = 'ASSEMBLY' AND `end_date` IS NULL AND `xref_id` <> ? AND $sameEntry",
			array_merge( [ $this->mContentId, $pXrefId ], $bind )
		);
		if( $others ) {
			$this->mErrors['assembly'] = KernelTools::tra( 'Another kit on this movement has the same date, so its lines cannot be told apart. Remove the lines by hand.' );
			return false;
		}
		$lineSql  = "`content_id` = ? AND `item` IN ($types) AND $sameEntry";
		$lineBind = array_merge( [ $this->mContentId ], $bind );
		if( !$dated ) {
			// Older lines carry no date: only the kit's own components can be its lines.
			if( ( $row['data'] ?? '' ) === 'stockcomponent' ) {
				$lineSql  .= ' AND `xref` = ?';
				$lineBind[] = (int)$row['xref'];
			} else {
				$lineSql  .= " AND `xref` IN ( SELECT b.`xref` FROM `{$X}liberty_xref` b WHERE b.`content_id` = ? AND b.`item` IN ($types) AND b.`end_date` IS NULL )";
				$lineBind[] = (int)$row['xref'];
			}
		}
		$this->StartTrans();
		$this->mDb->query( "DELETE FROM `{$X}liberty_xref` WHERE $lineSql", $lineBind );
		$this->mDb->query(
			"DELETE FROM `{$X}liberty_xref` WHERE `content_id` = ? AND `item` = 'ASSEMBLY' AND `xref` = ? AND $sameEntry",
			array_merge( [ $this->mContentId, (int)$row['xref'] ], $bind )
		);
		$this->CompleteTrans();
		return true;
	}

	/**
	 * Return a paged, keyed list of movements.
	 *
	 * Recognised filter keys: ref_type (REQN/TRANS/ORDER), assembly_content_id,
	 * component_content_id, user_id, find, sort_mode.
	 * When component_content_id is set, cmp_qty_type and cmp_qty are included per row.
	 * Sets $pListHash['cant'] on return.
	 *
	 * @param  array $pListHash  Filter and pagination params; modified in place.
	 * @return array             content_id-keyed result rows.
	 */
	public function getList( array &$pListHash ): array {
		global $gBitUser;
		LibertyContent::prepGetList( $pListHash );
		$ret = $bindVars = [];
		$selectSql = $whereSql = $joinSql = '';

		$whereSql = " AND lc.`content_type_guid` = '".STOCKMOVEMENT_CONTENT_TYPE_GUID."'";

		if( !empty( $pListHash['ref_type'] ) && in_array( $pListHash['ref_type'], self::REF_TYPES ) ) {
			$joinSql  .= " INNER JOIN `".BIT_DB_PREFIX."liberty_xref` xrf ON xrf.`content_id` = lc.`content_id` AND xrf.`item` = ?";
			$bindVars[] = $pListHash['ref_type'];
		}

		$partId    = 0;
		$partIsAsm = false;
		if( $this->verifyId( $pListHash['assembly_content_id'] ?? 0 ) ) {
			$partId    = (int)$pListHash['assembly_content_id'];
			$partIsAsm = true;
			$joinSql  .= " INNER JOIN `".BIT_DB_PREFIX."liberty_xref` xasm ON xasm.`content_id` = lc.`content_id` AND xasm.`item` = 'ASSEMBLY' AND xasm.`xref` = ? AND ".\Bitweaver\Liberty\LibertyXref::currentSql( 'xasm' );
			$bindVars[] = $partId;
		} elseif( $this->verifyId( $pListHash['component_content_id'] ?? 0 ) ) {
			$partId    = (int)$pListHash['component_content_id'];
			$whereSql .= " AND EXISTS (SELECT 1 FROM `".BIT_DB_PREFIX."liberty_xref` xcf
				WHERE xcf.`content_id` = lc.`content_id` AND xcf.`item` IN ('SGL','PRT','SHT','VOL') AND xcf.`xref` = $partId)";
		}
		if( $this->verifyId( $pListHash['user_id'] ?? 0 ) ) {
			$whereSql .= " AND lc.`user_id` = ?";
			$bindVars[] = (int)$pListHash['user_id'];
		}
		if( !empty( $pListHash['find'] ) ) {
			$whereSql .= " AND UPPER(lc.`title`) LIKE ?";
			$bindVars[] = '%'.strtoupper( $pListHash['find'] ).'%';
		}

		$this->getServicesSql( 'content_list_sql_function', $selectSql, $joinSql, $whereSql, $bindVars );

		$sortMode = $pListHash['sort_mode'] ?? '';
		$orderby = match( $sortMode ) {
			'event_time_asc'       => ' ORDER BY lc.event_time ASC',
			'event_time_desc'      => ' ORDER BY lc.event_time DESC',
			'ref_start_date_asc'   => ' ORDER BY (SELECT FIRST 1 x.start_date FROM '.BIT_DB_PREFIX.'liberty_xref x WHERE x.content_id=lc.content_id AND x.item IN (\'REQN\',\'TRANS\',\'ORDER\',\'PBLD\') ORDER BY x.xorder) ASC',
			'ref_start_date_desc'  => ' ORDER BY (SELECT FIRST 1 x.start_date FROM '.BIT_DB_PREFIX.'liberty_xref x WHERE x.content_id=lc.content_id AND x.item IN (\'REQN\',\'TRANS\',\'ORDER\',\'PBLD\') ORDER BY x.xorder) DESC',
			default => !empty( $sortMode )
				? ' ORDER BY '.$this->mDb->convertSortmode( $sortMode )
				: ' ORDER BY lc.last_modified DESC',
		};

		if( !empty( $whereSql ) ) {
			$whereSql = substr_replace( $whereSql, ' WHERE ', 0, 4 );
		}

		$pListHash['cant'] = (int)$this->mDb->getOne(
			"SELECT COUNT(DISTINCT lc.`content_id`)
			 FROM `".BIT_DB_PREFIX."liberty_content` lc
				INNER JOIN `".BIT_DB_PREFIX."users_users` uu ON uu.`user_id` = lc.`user_id`
				$joinSql
			 $whereSql",
			$bindVars
		);

		$X = BIT_DB_PREFIX;
		if( $partIsAsm ) {
			$partQtySelect = ", CAST(NULL AS VARCHAR(4)) AS part_qty_type
			     , CAST(xasm.`xkey` AS DOUBLE PRECISION) AS part_qty";
		} elseif( $partId ) {
			$partQtySelect = ", (SELECT FIRST 1 x.`item` FROM `{$X}liberty_xref` x
			      WHERE x.`content_id` = lc.`content_id` AND x.`item` IN ('SGL','PRT','SHT','VOL') AND x.`xref` = $partId
			      ORDER BY x.`xorder`) AS part_qty_type
			     , (SELECT SUM(CAST(x.`xkey` AS DOUBLE PRECISION)) FROM `{$X}liberty_xref` x
			      WHERE x.`content_id` = lc.`content_id` AND x.`item` IN ('SGL','PRT','SHT','VOL') AND x.`xref` = $partId) AS part_qty";
		} else {
			$partQtySelect = ", CAST(NULL AS VARCHAR(4)) AS part_qty_type, CAST(NULL AS DOUBLE PRECISION) AS part_qty";
		}

		$refTypes = self::sqlTypes( self::REF_TYPES );
		$query = "SELECT lc.`content_id`, lc.`title`, lc.`created`, lc.`last_modified`, lc.`event_time`,
						lc.`user_id`, uu.`login`, uu.`real_name`,
						(SELECT FIRST 1 x.`item` FROM `{$X}liberty_xref` x
						 WHERE x.`content_id` = lc.`content_id` AND x.`item` IN ($refTypes)
						 ORDER BY x.`xorder`) AS ref_type,
						(SELECT FIRST 1 x.`xkey` FROM `{$X}liberty_xref` x
						 WHERE x.`content_id` = lc.`content_id` AND x.`item` IN ($refTypes)
						 ORDER BY x.`xorder`) AS ref_key,
						(SELECT FIRST 1 x.`start_date` FROM `{$X}liberty_xref` x
						 WHERE x.`content_id` = lc.`content_id` AND x.`item` IN ($refTypes)
						 ORDER BY x.`xorder`) AS ref_start_date
						$partQtySelect
						$selectSql
				FROM `{$X}liberty_content` lc
					INNER JOIN `{$X}users_users` uu ON uu.`user_id` = lc.`user_id`
					$joinSql
				$whereSql $orderby";

		if( $rows = $this->mDb->query( $query, $bindVars, $pListHash['max_records'], $pListHash['offset'] ) ) {
			foreach( $rows as $row ) {
				$row['display_url']      = static::getDisplayUrlFromHash( $row );
				$ret[$row['content_id']] = $row;
			}
		}
		LibertyContent::postGetList( $pListHash );
		return $ret;
	}

	/**
	 * @param  array $pParamHash  Must contain 'content_id'.
	 * @return string             URL to view_movement.php, or '' if id invalid.
	 */
	public static function getDisplayUrlFromHash( &$pParamHash ) {
		if( BitBase::verifyId( $pParamHash['content_id'] ?? 0 ) ) {
			return STOCK_PKG_URL.'view_movement.php?content_id='.$pParamHash['content_id'];
		}
		return '';
	}

	/** @return string  Display URL for this movement. */
	public function getDisplayUrl(): string {
		return static::getDisplayUrlFromHash( $this->mInfo );
	}

	/** @return string  URL to edit_movement.php for this movement. */
	public function getEditUrl( $pContentId = null, $pMixed = null ): string {
		if( $this->verifyId( $this->mContentId ) ) {
			return STOCK_PKG_URL.'edit_movement.php?content_id='.$this->mContentId;
		}
		return STOCK_PKG_URL.'edit_movement.php';
	}

	/** @return string Always 'stock'. */
	public static function getServiceKey(): string {
		return 'stock';
	}

	/**
	 * Process an uploaded CSV file into this movement's reference and quantity xrefs.
	 *
	 * Row 1: from (SCREF), ref, order_date (dd/mm/yy), received_date (dd/mm/yy optional).
	 * Rows 2+: component_title, quantity, [qty_type override (SGL/PCK/SHT/VOL)].
	 *
	 * The reference row updates or creates the REQN/TRANS/ORDER xref. Order date sets
	 * xref.start_date; received date sets lc.event_time. Unknown components are skipped.
	 *
	 * @param  string[] $pQtyTypes  Allowed qty type codes (e.g. ['SGL','PRT','SHT','VOL']).
	 * @return array{loaded:int, skipped:int, errors:string[]}
	 */
	public function importCsv( array $pQtyTypes ): array {
		$result = [ 'loaded' => 0, 'skipped' => 0, 'errors' => [], 'packed' => 0 ];
		$isPurchase = null;
		$file   = $_FILES['csv_file'] ?? null;
		if( !$file || $file['error'] !== UPLOAD_ERR_OK ) {
			return $result;
		}
		$handle = fopen( $file['tmp_name'], 'r' );
		if( $handle === false ) {
			return $result;
		}

		$nextXorder = (int)$this->mDb->getOne(
			"SELECT COALESCE( MAX(x.`xorder`) + 1, 1 ) FROM `".BIT_DB_PREFIX."liberty_xref` x
			 WHERE x.`content_id` = ? AND x.`item` IN ('SGL','PRT','SHT','VOL')",
			[ $this->mContentId ]
		) ?: 1;

		$contactId = 0;
		$rowNum = 0;
		while( ( $data = fgetcsv( $handle, 1000, ',', '"', '' ) ) !== false ) {
			$rowNum++;
			if( $rowNum === 1 ) {
				$from         = trim( $data[0] ?? '' );
				$ref          = trim( $data[1] ?? '' );
				$orderDateStr = trim( $data[2] ?? '' );
				$recvDateStr  = trim( $data[3] ?? '' );
				// Look up contact by SCREF short name — needed for supplier part# fallback on item rows
				$contactId = $from !== '' ? (int)$this->mDb->getOne(
					"SELECT `content_id` FROM `".BIT_DB_PREFIX."liberty_xref`
					 WHERE `item`='SCREF' AND `xkey`=?",
					[ $from ]
				) : 0;
				// Fall back to the movement's own already-stored "From" contact if the CSV's own
				// from-column is blank or didn't resolve to a known SCREF - lets a plain item CSV
				// (e.g. adding to an existing movement that already has its supplier set) still
				// match by supplier part number without having to repeat the supplier in the CSV.
				if( !$contactId && !empty( $this->mInfo['ref_contact_id'] ) ) {
					$contactId = (int)$this->mInfo['ref_contact_id'];
				}
				if( $ref !== '' ) {
					$existingRow = $this->mDb->getRow(
						"SELECT `xref_id`, `item` FROM `".BIT_DB_PREFIX."liberty_xref`
						 WHERE `content_id` = ? AND `item` IN (".self::sqlTypes( self::REF_TYPES ).") ORDER BY `xorder`",
						[ $this->mContentId ]
					);
					// Preserve existing type if already set; default to TRANS for new rows
					$refItem = $existingRow['item'] ?? 'TRANS';
					$refHash = [ 'content_id' => $this->mContentId, 'item' => $refItem, 'xkey' => $ref, 'edit' => $from ];
					if( $contactId ) $refHash['xref'] = $contactId;
					$existingRow ? $refHash['xref_id'] = $existingRow['xref_id'] : $refHash['fAddXref'] = 1;
					$this->storeXref( $refHash );
				}
				// Order date (col 3) → xref.start_date
				if( $orderDateStr !== '' ) {
					$parts = explode( '/', $orderDateStr );
					if( count( $parts ) === 3 ) {
						$year = (int)$parts[2] < 100 ? 2000 + (int)$parts[2] : (int)$parts[2];
						$ts   = mktime( 0, 0, 0, (int)$parts[1], (int)$parts[0], $year );
						if( $ts ) {
							LibertyContent::upsertXrefByContentId( $this->mContentId, self::REF_TYPES, [
								'start_date' => date( 'Y-m-d H:i:s', $ts ),
							] );
						}
					}
				}
				// Received date (col 4) → lc.event_time
				if( $recvDateStr !== '' ) {
					$parts = explode( '/', $recvDateStr );
					if( count( $parts ) === 3 ) {
						$year = (int)$parts[2] < 100 ? 2000 + (int)$parts[2] : (int)$parts[2];
						$ts   = mktime( 0, 0, 0, (int)$parts[1], (int)$parts[0], $year );
						if( $ts ) {
							$this->mDb->query(
								"UPDATE `".BIT_DB_PREFIX."liberty_content` SET `event_time` = ? WHERE `content_id` = ?",
								[ $ts, $this->mContentId ]
							);
						}
					}
				}
				continue;
			}

			$componentName = trim( $data[0] ?? '' );
			$qty           = (float)trim( $data[1] ?? '' );
			$qtyOverride   = strtoupper( trim( $data[2] ?? '' ) );

			if( $componentName === '' ) { $result['skipped']++; continue; }
			if( $qty <= 0 ) {
				$result['errors'][] = "Row $rowNum: '$componentName' — invalid quantity, skipped.";
				$result['skipped']++;
				continue;
			}

			$contentId = $this->mDb->getOne(
				"SELECT lc.`content_id` FROM `".BIT_DB_PREFIX."liberty_content` lc
				 WHERE lc.`content_type_guid` = 'stockcomponent' AND lc.`title` = ?",
				[ $componentName ]
			);
			if( !$contentId && $contactId ) {
				// Fall back to supplier's own part number via #SUP xref
				$contentId = $this->mDb->getOne(
					"SELECT lx.`content_id` FROM `".BIT_DB_PREFIX."liberty_xref` lx
					 JOIN `".BIT_DB_PREFIX."liberty_content` lc ON lc.`content_id` = lx.`content_id`
					 WHERE lx.`item` = '#SUP' AND lx.`xref` = ? AND lx.`xkey` = ?
					   AND lc.`content_type_guid` = 'stockcomponent'",
					[ $contactId, $componentName ]
				);
			}
			if( !$contentId ) {
				$result['errors'][] = "Row $rowNum: '$componentName' not found, skipped.";
				$result['skipped']++;
				continue;
			}

			$qtySrc = in_array( $qtyOverride, $pQtyTypes ) ? $qtyOverride : null;
			if( !$qtySrc ) {
				$placeholders = implode( ',', array_fill( 0, count( $pQtyTypes ), '?' ) );
				$qtySrc = $this->mDb->getOne(
					"SELECT x.`item` FROM `".BIT_DB_PREFIX."liberty_xref` x
					 WHERE x.`content_id` = ? AND x.`item` IN ($placeholders) ORDER BY x.`xorder`",
					array_merge( [ (int)$contentId ], $pQtyTypes )
				) ?: 'SGL';
			}

			// A purchase is typed in what the supplier counts (packs, pieces), as in the order CSV from the shortages list: the lines go in as
			// stock units. Other movements (a transfer, say) are already in units.
			if( $isPurchase === null ) {
				$refItem    = $this->mDb->getOne(
					"SELECT `item` FROM `".BIT_DB_PREFIX."liberty_xref` WHERE `content_id` = ? AND `item` IN (".self::sqlTypes( self::REF_TYPES ).") ORDER BY `xorder`",
					[ $this->mContentId ]
				);
				$isPurchase = in_array( $refItem, self::PURCHASE_TYPES, true );
			}
			if( $isPurchase ) {
				$sizes = [];
				foreach( $this->mDb->getAll(
					"SELECT x.`item`, x.`xkey` FROM `".BIT_DB_PREFIX."liberty_xref` x
					 WHERE x.`content_id` = ? AND x.`item` IN ('PCK','MULTI','PRT') AND ".\Bitweaver\Liberty\LibertyXref::currentSql( 'x' ),
					[ (int)$contentId ]
				) as $sizeRow ) {
					$sizes[$sizeRow['item']] = is_numeric( $sizeRow['xkey'] ) ? (float)$sizeRow['xkey'] : null;
				}
				$units = StockComponent::unitsFromOrder( $qty, $qtySrc, $sizes['PCK'] ?? null, $sizes['PRT'] ?? null, $sizes['MULTI'] ?? null );
				if( abs( $units - $qty ) > 1e-9 ) {
					$result['packed']++;
					$qty = $units;
				}
			}
			$itemHash = [ 'content_id' => $this->mContentId, 'item' => $qtySrc, 'xref' => (int)$contentId, 'xkey' => $qty, 'xorder' => $nextXorder ];
			$this->storeXref( $itemHash );
			$nextXorder++;
			$result['loaded']++;
		}
		fclose( $handle );
		$this->load();
		return $result;
	}
}
