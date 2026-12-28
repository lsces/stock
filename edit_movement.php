<?php
/**
 * @package stock
 * @subpackage functions
 */

namespace Bitweaver\Stock;

use Bitweaver\KernelTools;
use Bitweaver\HttpStatusCodes;
use Bitweaver\Liberty\LibertyContent;
use Bitweaver\Liberty\LibertyInlineSave;

require_once '../kernel/includes/setup_inc.php';

global $gBitSystem, $gBitSmarty, $gBitUser, $gBitDb, $gBitThemes;

include_once STOCK_PKG_INCLUDE_PATH.'movement_lookup_inc.php';

// A content_id was given but didn't resolve to a real record — that's "not found", not an
// invitation to silently fall into create-new mode. No content_id at all is the real
// create-new case.
if( !empty( $_REQUEST['content_id'] ) && !$gContent->isValid() ) {
	$gBitSystem->fatalError( KernelTools::tra( 'No movement exists with the given ID' ), null, null, HttpStatusCodes::HTTP_NOT_FOUND );
}

if( $gContent->isValid() ) {
	$gContent->verifyUpdatePermission();
} else {
	$gBitSystem->verifyPermission( 'p_stock_create' );
}

$lineErrors = [];

// TODO: derive from liberty_xref_item WHERE content_type_guid='stockcomponent' AND x_group='quantity'
$qtyTypes = [ 'SGL', 'PRT', 'SHT', 'VOL' ];

// Movement reference types from DB — drives the type selector on create
$refTypes = $gBitDb->getAssoc(
	"SELECT xi.`item`, xi.`cross_ref_title`
	 FROM `".BIT_DB_PREFIX."liberty_xref_item` xi
	 JOIN `".BIT_DB_PREFIX."liberty_xref_group` xg ON xg.`x_group` = xi.`x_group` AND xg.`content_type_guid` = xi.`content_type_guid`
	 WHERE xi.`content_type_guid` = '".STOCKMOVEMENT_CONTENT_TYPE_GUID."' AND xi.`x_group` = 'reference'
	   AND xi.`item` IN (".StockMovement::sqlTypes( StockMovement::IN_TYPES ).")
	 ORDER BY xi.`item`"
);

// Parses an <input type="date"> value (ISO Y-m-d) to a UTC-midnight epoch for that calendar
// date - a pure date, not an instant, so no display-timezone conversion belongs here (matches
// FoodDay::getContentList()'s own gmmktime(0,0,0,...) day-bucket convention).
function parseMovementDate( string $s ): int {
	$parts = array_map( 'intval', explode( '-', trim( $s ) ) );
	return count( $parts ) === 3 ? gmmktime( 0, 0, 0, $parts[1], $parts[2], $parts[0] ) : 0;
}

// Loads the uploaded CSV into the movement and tells the page how it went
function loadMovementCsv( StockMovement $pMovement, array $pQtyTypes ): void {
	global $gBitSmarty;
	$result = $pMovement->importCsv( $pQtyTypes );
	$gBitSmarty->assign( 'csvLoaded',  $result['loaded'] );
	$gBitSmarty->assign( 'csvSkipped', $result['skipped'] );
	$gBitSmarty->assign( 'csvErrors',  $result['errors'] );
}

if( !empty( $_REQUEST['fSave'] ) ) {
	$isNew = !$gContent->isValid();
	if( $gContent->store( $_REQUEST ) ) {
		// Reference xref — create or update type/key/from
		if( !empty( $_REQUEST['movement_type'] ) && isset( $refTypes[$_REQUEST['movement_type']] ) ) {
			$existingRef = $gBitDb->getRow(
				"SELECT `xref_id` FROM `".BIT_DB_PREFIX."liberty_xref`
				 WHERE `content_id`=? AND `item` IN (".StockMovement::sqlTypes( StockMovement::REF_TYPES ).") ORDER BY `xorder`",
				[ $gContent->mContentId ]
			);
			$refHash = [
				'content_id' => $gContent->mContentId,
				'item'       => $_REQUEST['movement_type'],
				'xkey'       => trim( $_REQUEST['ref_key'] ?? '' ),
				'edit'       => trim( $_REQUEST['ref_from'] ?? '' ),
			];
			if( !empty( $_REQUEST['ref_contact_id'] ) && is_numeric( $_REQUEST['ref_contact_id'] ) ) {
				$refHash['xref'] = (int)$_REQUEST['ref_contact_id'];
			}
			$existingRef ? $refHash['xref_id'] = $existingRef['xref_id'] : $refHash['fAddXref'] = 1;
			$gContent->storeXref( $refHash );
		}
		// Ordered date → xref.start_date. $ts is already true UTC (parseMovementDate() above) -
		// pass the int straight through; LibertyXref::verify() only re-runs its own
		// getUTCFromDisplayDate() conversion for a non-int value, so a formatted string here
		// would double-convert it.
		if( !empty( $_REQUEST['ordered_date'] ) && ($ts = parseMovementDate( $_REQUEST['ordered_date'] )) ) {
			LibertyContent::upsertXrefByContentId( $gContent->mContentId, StockMovement::REF_TYPES, [
				'start_date' => $ts,
			] );
		}
		// Received date → lc.event_time
		if( !empty( $_REQUEST['received_date'] ) && ($ts = parseMovementDate( $_REQUEST['received_date'] )) ) {
			$gBitDb->query(
				"UPDATE `".BIT_DB_PREFIX."liberty_content` SET `event_time`=? WHERE `content_id`=?",
				[ $ts, $gContent->mContentId ]
			);
			$gContent->mInfo['event_time'] = $ts;
		}
		if( $isNew && !empty( $_FILES['csv_file']['tmp_name'] ) && $_FILES['csv_file']['error'] === UPLOAD_ERR_OK ) {
			loadMovementCsv( $gContent, $qtyTypes );
		} else {
			// A new movement goes on to its edit page, where its lines are added; a saved change goes back to the view
			header( 'Location: '.( $isNew ? $gContent->getEditUrl() : $gContent->getDisplayUrl() ) );
			die;
		}
	}

} elseif( !empty( $_REQUEST['fReceived'] ) && $gContent->isValid() ) {
	$gContent->markReceived();
	header( 'Location: '.$gContent->getDisplayUrl() );
	die;

} elseif( !empty( $_REQUEST['upload_csv'] ) && $gContent->isValid() ) {
	$file = $_FILES['csv_file'] ?? null;
	if( !$file || $file['error'] !== UPLOAD_ERR_OK ) {
		$gContent->mErrors[] = KernelTools::tra( 'No file uploaded or upload error.' );
	} else {
		$origName = preg_replace( '/[^a-zA-Z0-9_-]/', '_', pathinfo( $file['name'], PATHINFO_FILENAME ) );
		copy( $file['tmp_name'], STOCK_IMPORT_PATH . $origName . '_move_' . $gContent->mContentId . '.csv' );
		loadMovementCsv( $gContent, $qtyTypes );
	}

} elseif( !empty( $_REQUEST['fAddComponent'] ) && $gContent->isValid() ) {
	// The inline add under the Items list (the older add_movement_component.php page does the same). A title that
	// matches no component goes to the new-component page, as that page always did.
	$title = trim( $_REQUEST['component_title'] ?? '' );
	if( $title === '' ) {
		$lineErrors[] = KernelTools::tra( 'Component title is required.' );
	} else {
		$compId = LibertyContent::resolveContentIdByTitle( (int)( $_REQUEST['component_id'] ?? 0 ), $title, 'stockcomponent' );
		if( !$compId ) {
			header( 'Location: '.STOCK_PKG_URL.'edit_component.php?title='.urlencode( $title ) );
			die;
		}
		if( $gContent->addComponentLine( $compId, (string)( $_REQUEST['item'] ?? 'SGL' ), (string)( $_REQUEST['xkey'] ?? '' ), $_REQUEST['xkey_ext'] ?? null, $_REQUEST['edit'] ?? null ) ) {
			header( 'Location: '.$gContent->getEditUrl() );
			die;
		}
		$lineErrors = array_values( $gContent->mErrors );
	}

} elseif( !empty( $_REQUEST['fAddAssembly'] ) && $gContent->isValid() ) {
	$gContent->addAssembly( (int)( $_REQUEST['assembly_content_id'] ?? 0 ), is_numeric( $_REQUEST['kit_count'] ?? null ) ? (float)$_REQUEST['kit_count'] : 1 );
	header( 'Location: '.$gContent->getEditUrl() );
	die;

} elseif( !empty( $_REQUEST['fRemoveAssembly'] ) && $gContent->isValid() ) {
	// Take a kit off: its Assembly row and its lines together (the row's Delete icon, answered in JSON when posted by script).
	if( $gContent->hasExpungePermission() ) {
		$done  = $gContent->removeAssembly( (int)( $_REQUEST['xref_id'] ?? 0 ) );
		$error = (string)( reset( $gContent->mErrors ) ?: '' );
	} else {
		$done  = false;
		$error = KernelTools::tra( 'You do not have permission to remove a kit.' );
	}
	if( LibertyInlineSave::wants() ) {
		LibertyInlineSave::reply( $done, null, $done, $done ? '' : $error );
	}
	header( 'Location: '.$gContent->getEditUrl() );
	die;

} elseif( !empty( $_REQUEST['fAdjustAssembly'] ) && $gContent->isValid() ) {
	$kits = is_numeric( $_REQUEST['new_kit_count'] ?? null ) ? (float)$_REQUEST['new_kit_count'] : 0;
	$done = $gContent->adjustKitCount( (int)( $_REQUEST['xref_id'] ?? 0 ), $kits );
	if( LibertyInlineSave::wants() ) {
		LibertyInlineSave::reply( $done, $done ? (string)$kits : null, false, $done ? '' : (string)( reset( $gContent->mErrors ) ?: '' ) );
	}
	header( 'Location: '.$gContent->getEditUrl() );
	die;

} elseif( !empty( $_REQUEST['fConvertToRequisition'] ) && $gContent->isValid() ) {
	$gContent->convertToRequisition( $_REQUEST['rq_number'] ?? '' );
	header( 'Location: '.$gContent->getEditUrl() );
	die;

} elseif( !empty( $_REQUEST['delete'] ) ) {
	// Confirmation happens client-side (view_movement.tpl's onclick="return
	// confirm(...)" — same lightweight pattern used elsewhere, see
	// edit_component.php's identical delete branch) rather than a
	// server-rendered confirmDialog() round-trip — no extra choices to offer.
	$gBitSystem->verifyPermission( 'p_stock_admin' );
	$gContent->expunge();
	header( 'Location: '.STOCK_PKG_URL.'list_movements.php' );
	die;
}

$assemblyTabs = [];
if( $gContent->isValid() ) {
	$gContent->loadXrefInfo();
	$gBitSmarty->assign( 'gXrefInfo', $gContent->mXrefInfo );
	// One tab per real assembly on this movement, showing only that assembly's own lines (the flat Items tab has them all)
	$assemblyTabs = $gContent->getAssemblyTabs();
}
$gBitSmarty->assign( 'assemblyTabs', $assemblyTabs );

// ref_start_date/event_time are UTC-midnight epochs for a calendar date (see
// parseMovementDate() above) - gmdate() straight back to Y-m-d, no BitDate involved.
$gBitSmarty->assign( 'orderedDateVal',  !empty( $gContent->mInfo['ref_start_date'] ) ? gmdate( 'Y-m-d', $gContent->mInfo['ref_start_date'] ) : '' );
$gBitSmarty->assign( 'receivedDateVal', !empty( $gContent->mInfo['event_time'] ) ? gmdate( 'Y-m-d', $gContent->mInfo['event_time'] ) : '' );
$gBitSmarty->assign( 'contactLookupUrl', CONTACT_PKG_URL.'includes/lookup_contact.php?list=stock' );

$refType = $gContent->mInfo['ref_type'] ?? '';
$isReqn  = $refType === 'REQN';
$isPbld  = $refType === 'PBLD';
$isBuild = in_array( $refType, StockMovement::OUT_TYPES );
if( $isBuild ) {
	$assembly      = new StockAssembly();
	$asmHash       = [ 'show_empty' => true, 'sort_mode' => 'title_asc', 'max_records' => 1000 ];
	$assemblyList  = $assembly->getList( $asmHash );
	$component     = new StockComponent();
	$compHash      = [ 'kitlocker_only' => STOCK_HAS_KITLOCKER, 'sort_mode' => 'title_asc', 'max_records' => 1000 ];
	$componentList = $component->getList( $compHash );
	$itemList = array_merge( array_values( $assemblyList ), array_values( $componentList ) );
	usort( $itemList, fn( $a, $b ) => strcasecmp( $a['title'], $b['title'] ) );
	$itemIds = array_column( $itemList, 'content_id' );
	$klidMap = [];
	if( $itemIds ) {
		$klidRows = $gBitDb->getAll(
			"SELECT x.`content_id`, x.`xkey` FROM `".BIT_DB_PREFIX."liberty_xref` x
			 WHERE x.`item` = 'KLID' AND x.`content_id` IN (".implode( ',', array_fill( 0, count( $itemIds ), '?' ) ).")",
			$itemIds
		);
		foreach( $klidRows as $r ) { $klidMap[$r['content_id']] = $r['xkey']; }
	}
	$gBitSmarty->assign( 'itemListJson', json_encode(
		array_map( fn( $i ) => [ 'id' => (int)$i['content_id'], 'text' => $i['title'], 'klid' => $klidMap[$i['content_id']] ?? '' ], $itemList )
	) );
}
$gBitSmarty->assign( 'isReqn',   $isReqn );
$gBitSmarty->assign( 'isPbld',   $isPbld );
$gBitSmarty->assign( 'isBuild',  $isBuild );
$gBitSmarty->assign( 'refType',  $refType );
$gBitSmarty->assign( 'refTypes', $refTypes );
$gBitSmarty->assign( 'errors',   $gContent->mErrors );
$gBitSmarty->assign( 'lineErrors', $lineErrors );
$gBitSmarty->assign( 'validItems', StockMovement::LINE_TYPES );
$gBitSmarty->assign( 'lookupUrl',  STOCK_PKG_URL.'includes/lookup_component.php' );
if( $gContent->isValid() ) {
	$gBitThemes->loadJavascript( KERNEL_PKG_PATH.'scripts/BitComponentTypeahead.js', true );
}

$gBitSystem->display( 'bitpackage:stock/edit_movement.tpl', KernelTools::tra( 'Edit Movement: ' ).$gContent->getTitle(), [ 'display_mode' => 'edit' ] );
