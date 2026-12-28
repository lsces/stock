<?php
/**
 * A single stock component — a physical part, material, or consumable.
 *
 * Stored as a pure liberty_content record (content_type_guid='stockcomponent').
 * Assembly membership (which BOMs a component belongs to) lives in liberty_xref
 * (x_group='quantity', items SGL/PRT/PCK/SHT/VOL) on the owning stockassembly.
 *
 * @package stock
 */
namespace Bitweaver\Stock;

use Bitweaver\Liberty\LibertyContent;
use Bitweaver\BitBase;

class StockComponent extends StockBase {
	protected $mXrefTypeKey = 'stockcomponent_types';

	/**
	 * @param int|null $pComponentId  Legacy param — use $pContentId instead.
	 * @param int|null $pContentId    liberty_content.content_id to load.
	 */
	public function __construct($pComponentId = null, $pContentId = null) {
		parent::__construct();
		$this->mContentTypeGuid = STOCKCOMPONENT_CONTENT_TYPE_GUID;
		$this->mContentId = (int)($pContentId ?? $pComponentId);

		$this->registerContentType(
			STOCKCOMPONENT_CONTENT_TYPE_GUID, [
				'content_type_guid' => STOCKCOMPONENT_CONTENT_TYPE_GUID,
				'content_name' => 'Component',
				'content_name_plural' => 'Components',
				'handler_class' => 'StockComponent',
				'handler_package' => 'stock',
				'handler_file' => 'StockComponent.php',
				'maintainer_url' => 'https://www.bitweaver.org',
		], );

		// Permission setup
		$this->mViewContentPerm   = 'p_stock_view';
		$this->mCreateContentPerm = 'p_stock_create';
		$this->mUpdateContentPerm = 'p_stock_update';
		$this->mAdminContentPerm  = 'p_stock_admin';
	}

	/**
	 * @param  array $pLookupHash  Must contain 'content_id'.
	 * @return static|null         Loaded object, or null if not found.
	 */
	public static function lookup( $pLookupHash ) {
		$ret = null;
		$lookupContentId = null;
		if( !empty($pLookupHash['content_id']) && is_numeric($pLookupHash['content_id']) ) {
			$lookupContentId = (int)$pLookupHash['content_id'];
		}
		if( static::verifyId( $lookupContentId ) ) {
			$ret = static::getLibertyObject( $lookupContentId, STOCKCOMPONENT_CONTENT_TYPE_GUID );
		}
		return $ret;
	}

	/**
	 * Load component data into $this->mInfo from liberty_content.
	 *
	 * @return int|null  Row count (> 0) on success, or null if mContentId is not set.
	 */
	public function load() {
		if( $this->verifyId( $this->mContentId ) ) {
			$selectSql = $joinSql = $whereSql = '';
			$bindVars = [];

			$whereSql = " WHERE lc.`content_id` = ? AND lc.`content_type_guid` = '".STOCKCOMPONENT_CONTENT_TYPE_GUID."'";
			$bindVars[] = $this->mContentId;

			$this->getServicesSql( 'content_load_sql_function', $selectSql, $joinSql, $whereSql, $bindVars, $this );

			$X = BIT_DB_PREFIX;
			$sql = "SELECT lc.* $selectSql
						, uue.`login` AS `modifier_user`, uue.`real_name` AS `modifier_real_name`
						, uuc.`login` AS `creator_user`, uuc.`real_name` AS `creator_real_name`
						, (SELECT FIRST 1 x.`xkey` FROM `{$X}liberty_xref` x WHERE x.`content_id` = lc.`content_id` AND x.`item` = 'KLID') AS `klid`
					FROM `".BIT_DB_PREFIX."liberty_content` lc
						LEFT JOIN `".BIT_DB_PREFIX."users_users` uue ON (uue.`user_id` = lc.`modifier_user_id`)
						LEFT JOIN `".BIT_DB_PREFIX."users_users` uuc ON (uuc.`user_id` = lc.`user_id`) $joinSql
					$whereSql";
			if( $this->mInfo = $this->mDb->getRow( $sql, $bindVars ) ) {
				$this->mContentId       = $this->mInfo['content_id'];
				$this->mContentTypeGuid = $this->mInfo['content_type_guid'];
				$this->mInfo['creator'] = $this->mInfo['creator_real_name'] ?? $this->mInfo['creator_user'];
				$this->mInfo['editor']  = $this->mInfo['modifier_real_name'] ?? $this->mInfo['modifier_user'];
				LibertyContent::load();
			}
			return count( $this->mInfo );
		}
		return null;
	}

	/**
	 * Validate $pParamHash before storing — requires a non-empty title.
	 *
	 * @param  array $pParamHash  Data to validate; modified in place.
	 * @return bool
	 */
	protected function verifyComponentData( array &$pParamHash ): bool {
		$pParamHash['content_type_guid'] = STOCKCOMPONENT_CONTENT_TYPE_GUID;
		if( $this->isValid() ) {
			$pParamHash['content_id'] = $this->mContentId;
		}
		if( empty( $pParamHash['title'] ) ) {
			$this->mErrors['title'] = 'A title is required.';
		}
		return count( $this->mErrors ) == 0;
	}

	/**
	 * Persist component data inside a transaction via LibertyContent::store().
	 *
	 * @param  array $pParamHash  Data to persist; modified in place.
	 * @return bool
	 */
	public function store( array &$pParamHash ): bool {
		if( $this->verifyComponentData( $pParamHash ) ) {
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
	 * What to order to cover a shortage: the quantity in orderable units (packs, or pieces of a part held by length) and what
	 * arrives in stock units. A part counted by length (PRT) is ordered in whole pieces of its part size; anything with a pack size above
	 * 1 (the PCK item: the supplier's pack) in whole packs; a single unit sold only in multiples (the MULTI item, plugs by 5) in singles
	 * rounded up to a multiple, which is what is typed in the order as well as what arrives; any other single in whole units; sheets and
	 * volumes as they are. MULTI wins over PCK when a part has both.
	 *
	 * @param  float      $pShort     how much is short, in stock units (parts, singles, sheets, volume)
	 * @param  string     $pType      quantity type of the line: SGL, PRT, SHT or VOL
	 * @param  float|null $pPackSize  the component's PCK, singles per pack
	 * @param  float|null $pPartSize  the component's PRT size, parts per piece
	 * @param  float|null $pMultiple  the component's MULTI: sold singly but only in multiples of this many
	 * @return array  [ 'order' => number to order, 'units' => stock units that arrive ]
	 */
	public static function orderQuantity( float $pShort, string $pType, ?float $pPackSize = null, ?float $pPartSize = null, ?float $pMultiple = null ): array {
		if( $pShort <= 0 ) {
			return [ 'order' => 0.0, 'units' => 0.0 ];
		}
		$eps = 1e-9;
		if( $pType === 'PRT' && $pPartSize > 0 ) {
			$order = ceil( $pShort / $pPartSize - $eps );
			return [ 'order' => $order, 'units' => $order * $pPartSize ];
		}
		if( $pType === 'SGL' ) {
			if( $pMultiple > 1 ) {
				// counted in singles, rounded up to a multiple: what is typed in the order is what arrives
				$units = ceil( $pShort / $pMultiple - $eps ) * $pMultiple;
				return [ 'order' => $units, 'units' => $units ];
			}
			if( $pPackSize > 1 ) {
				$order = ceil( $pShort / $pPackSize - $eps );
				return [ 'order' => $order, 'units' => $order * $pPackSize ];
			}
			$order = ceil( $pShort - $eps );
			return [ 'order' => $order, 'units' => $order ];
		}
		return [ 'order' => $pShort, 'units' => $pShort ];
	}

	/**
	 * The reverse of orderQuantity(): the stock units that arrive for a quantity as it was ordered. A part held by length ordered in pieces
	 * arrives as parts (pieces x part size); a single ordered in packs as singles (packs x pack size); a single with Multiples of, and
	 * anything else, as the number given.
	 *
	 * @param  float      $pOrdered   the quantity as ordered
	 * @param  string     $pType      SGL, PRT, SHT or VOL
	 * @return float  stock units
	 */
	public static function unitsFromOrder( float $pOrdered, string $pType, ?float $pPackSize = null, ?float $pPartSize = null, ?float $pMultiple = null ): float {
		if( $pType === 'PRT' && $pPartSize > 0 ) {
			return $pOrdered * $pPartSize;
		}
		if( $pType === 'SGL' && !( $pMultiple > 1 ) && $pPackSize > 1 ) {
			return $pOrdered * $pPackSize;
		}
		return $pOrdered;
	}

	/**
	 * @return bool TRUE when mContentId refers to a real liberty_content row of this
	 *              content type — not just an id that looks syntactically valid.
	 */
	public function isValid() {
		if( !@$this->verifyId( $this->mContentId ) ) {
			return false;
		}
		return (bool)$this->mDb->getOne(
			"SELECT 1 FROM `".BIT_DB_PREFIX."liberty_content` WHERE `content_id` = ? AND `content_type_guid` = ?",
			[ $this->mContentId, STOCKCOMPONENT_CONTENT_TYPE_GUID ]
		);
	}

	/**
	 * Return a paged, keyed list of components.
	 *
	 * Recognised filter keys: user_id, assembly_content_id, search, sort_mode.
	 * Sets $pListHash['cant'] on return.
	 *
	 * @param  array $pListHash  Filter and pagination params; modified in place.
	 * @return array             content_id-keyed result rows.
	 */
	public function getList( &$pListHash ) {
		global $gBitUser, $gBitSystem;

		LibertyContent::prepGetList( $pListHash );
		$ret = $bindVars = [];
		$selectSql = $whereSql = $joinSql = '';

		$whereSql .= " AND lc.`content_type_guid` = '".STOCKCOMPONENT_CONTENT_TYPE_GUID."'";

		if( @$this->verifyId( $pListHash['user_id'] ?? 0 ) ) {
			$whereSql .= " AND lc.`user_id` = ? ";
			$bindVars[] = (int)$pListHash['user_id'];
		}

		if( @$this->verifyId( $pListHash['assembly_content_id'] ?? 0 ) ) {
			// Assembly membership lives in liberty_xref (x_group='quantity' on the assembly),
			// not a separate map table — xref holds the component's content_id.
			$whereSql .= " AND EXISTS (SELECT 1 FROM `".BIT_DB_PREFIX."liberty_xref` bomx
				WHERE bomx.`content_id` = ? AND bomx.`item` IN ('SGL','PRT','SHT','VOL') AND bomx.`xref` = lc.`content_id`) ";
			$bindVars[] = (int)$pListHash['assembly_content_id'];
		}

		if( !empty( $pListHash['search'] ) ) {
			$term = '%'.strtoupper( $pListHash['search'] ).'%';
			$whereSql .= " AND (UPPER(lc.`title`) LIKE ? OR UPPER(lc.`data`) LIKE ?) ";
			$bindVars[] = $term;
			$bindVars[] = $term;
		}

		if( !empty( $pListHash['kitlocker_only'] ) ) {
			$whereSql .= " AND EXISTS (SELECT 1 FROM `".BIT_DB_PREFIX."liberty_xref` kx WHERE kx.`content_id` = lc.`content_id` AND kx.`item` = 'KLID')";
		}

		if( !empty( $pListHash['hide_kitlocker'] ) ) {
			// Exclude components that have KLID but no #SUP linking to the kitlocker contact (SCREF='kitlocker').
			// Components where kitlocker is the supplier are kept — those are parts kitlocker supplies to elves.
			$whereSql .= " AND NOT (
				EXISTS (
					SELECT 1 FROM `".BIT_DB_PREFIX."liberty_xref` kx
					WHERE kx.`content_id` = lc.`content_id` AND kx.`item` = 'KLID'
				)
				AND NOT EXISTS (
					SELECT 1 FROM `".BIT_DB_PREFIX."liberty_xref` sx
					INNER JOIN `".BIT_DB_PREFIX."liberty_xref` scref
						ON scref.`content_id` = sx.`xref`
						AND scref.`item` = 'SCREF'
						AND UPPER(scref.`xkey`) = 'KITLOCKER'
					WHERE sx.`content_id` = lc.`content_id` AND sx.`item` = '#SUP'
				)
			)";
		}

		$this->getServicesSql( 'content_list_sql_function', $selectSql, $joinSql, $whereSql, $bindVars );

		$X = BIT_DB_PREFIX;
		$selectSql .= ", (SELECT FIRST 1 x.`xkey` FROM `{$X}liberty_xref` x WHERE x.`content_id` = lc.`content_id` AND x.`item` = 'KLID') AS `klid`";

		$orderby = !empty( $pListHash['sort_mode'] )
			? " ORDER BY ".$this->mDb->convertSortmode( $pListHash['sort_mode'] )
			: '';

		if( !empty( $whereSql ) ) {
			$whereSql = substr_replace( $whereSql, ' WHERE ', 0, 4 );
		}

		$pListHash['cant'] = (int)$this->mDb->getOne(
			"SELECT COUNT(DISTINCT lc.`content_id`)
			 FROM `".BIT_DB_PREFIX."liberty_content` lc
				INNER JOIN `".BIT_DB_PREFIX."users_users` uu ON (uu.`user_id` = lc.`user_id`) $joinSql
			$whereSql",
			$bindVars
		);

		$query = "SELECT lc.`content_id` AS `hash_key`, lc.*, uu.`login`, uu.`real_name` $selectSql
				FROM `".BIT_DB_PREFIX."liberty_content` lc
					INNER JOIN `".BIT_DB_PREFIX."users_users` uu ON (uu.`user_id` = lc.`user_id`) $joinSql
				$whereSql $orderby";
		if( $rows = $this->mDb->query( $query, $bindVars, $pListHash['max_records'], $pListHash['offset'] ) ) {
			foreach( $rows as $row ) {
				$row['display_url']    = static::getDisplayUrlFromHash( $row );
				$row['title']          = static::getTitleFromHash( $row );
				$ret[$row['hash_key']] = $row;
			}
		}
		LibertyContent::postGetList( $pListHash );
		return $ret;
	}

	/** @return string  Smarty bitpackage: path to the component view template. */
	public function getRenderTemplate() {
		return 'bitpackage:stock/view_component.tpl';
	}

	/**
	 * @param  array $pParamHash  Must contain 'content_id'.
	 * @return string             URL to view_component.php (or pretty URL).
	 */
	public static function getDisplayUrlFromHash( &$pParamHash ) {
		global $gBitSystem;
		$ret = '';
		if( BitBase::verifyId( $pParamHash['content_id'] ?? 0 ) ) {
			$ret = STOCK_PKG_URL;
			$ret .= $gBitSystem->isFeatureActive( 'pretty_urls' )
				? 'component/'.$pParamHash['content_id']
				: 'view_component.php?content_id='.$pParamHash['content_id'];
		}
		return $ret;
	}

	/** @return string  Display URL for this component. */
	public function getDisplayUrl() {
		return static::getDisplayUrlFromHash( $this->mInfo );
	}

	/** @return string  URL to edit_component.php for this component. */
	public function getEditUrl( $pContentId = null, $pMixed = null ): string {
		if( $this->verifyId( $this->mContentId ) ) {
			return STOCK_PKG_URL.'edit_component.php?content_id='.$this->mContentId;
		}
		return STOCK_PKG_URL.'edit_component.php';
	}

	/**
	 * @param  array  $pParamHash  Must contain 'content_id'; used to build the URL.
	 * @param  string $pTitle      Link text; falls back to getTitleFromHash() if empty.
	 * @param  null   $pAnchor    Unused.
	 * @return string             HTML anchor, or plain-text title if stock is inactive.
	 */
	public static function getDisplayLinkFromHash( &$pParamHash, $pTitle='', $pAnchor=null ) {
		global $gBitSystem;
		$pTitle = trim( $pTitle );
		if( empty( $pTitle ) ) {
			$pTitle = static::getTitleFromHash( $pParamHash );
		}
		if( $gBitSystem->isPackageActive( 'stock' ) ) {
			return '<a title="'.htmlspecialchars($pTitle).'" href="'.static::getDisplayUrlFromHash( $pParamHash ).'">'.htmlspecialchars($pTitle).'</a>';
		}
		return htmlspecialchars( $pTitle );
	}

	/**
	 * @param  array $pHash     mInfo-style hash; must contain 'content_type_guid'.
	 * @param  bool  $pDefault  When TRUE, falls back to content type name + content_id.
	 * @return string
	 */
	public static function getTitleFromHash( &$pHash, $pDefault=true ) {
		if( !empty( $pHash ) ) {
			$ret = trim( parent::getTitleFromHash( $pHash, $pDefault ) );
			if( empty( $ret ) && $pDefault ) {
				global $gLibertySystem;
				$ret = $gLibertySystem->getContentTypeName( $pHash['content_type_guid'] ?? 'empty' );
				if( !empty( $pHash['content_id'] ) ) {
					$ret .= ' '.$pHash['content_id'];
				}
			}
			if( !empty( $pHash['klid'] ) ) {
				$ret .= ' ('.$pHash['klid'].')';
			}
			return $ret;
		}
		return 'empty_component';
	}

	/** @return string|null  Component title, or null if not yet loaded. */
	public function getTitle() {
		return $this->isValid() ? static::getTitleFromHash( $this->mInfo ) : null;
	}

	/** @return bool  TRUE if the assembly this component is being viewed under allows comments. */
	public function isCommentable() {
		global $gGallery;
		if( is_object( $gGallery ) ) {
			return $gGallery->isCommentable();
		}
		return false;
	}

	/** @return string Always 'stock'. */
	public static function getServiceKey() {
		return 'stock';
	}
}
