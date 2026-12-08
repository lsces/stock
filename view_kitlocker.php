<?php
/**
 * Kitlocker group gallery — shows all stgrp items as a browsable grid.
 * @package stock
 */

namespace Bitweaver\Stock;

use Bitweaver\KernelTools;
use Bitweaver\Liberty\LibertyContent;

require_once '../kernel/includes/setup_inc.php';

$gBitSystem->verifyPackage( 'stock' );

global $gBitSystem, $gBitSmarty, $gBitDb;

$stgrpItems = $gBitDb->getAll(
	"SELECT xi.`item`, xi.`cross_ref_title`, xi.`data`,
		(SELECT COUNT(*) FROM `".BIT_DB_PREFIX."liberty_xref` x
		 INNER JOIN `".BIT_DB_PREFIX."liberty_content` lc ON lc.`content_id` = x.`content_id`
		 WHERE x.`item` = xi.`item`
		   AND lc.`content_type_guid` IN ('stockassembly','stockcomponent')) AS item_count
	 FROM `".BIT_DB_PREFIX."liberty_xref_item` xi
	 WHERE xi.`x_group` = 'stgrp' AND xi.`content_type_guid` = 'stock'
	 ORDER BY xi.`item`"
);

foreach( $stgrpItems as &$row ) {
	if( !empty( $row['data'] ) ) {
		$parseHash = [ 'data' => $row['data'], 'format_guid' => 'bithtml' ];
		$row['parsed_data'] = LibertyContent::parseDataHash( $parseHash );
	}
}
unset( $row );

$gBitSmarty->assign( 'stgrpItems', $stgrpItems );

$gBitSystem->setBrowserTitle( KernelTools::tra( STOCK_HAS_KITLOCKER ? 'Kitlocker' : 'Stock Groups' ) );
$gBitSystem->display( 'bitpackage:stock/view_kitlocker.tpl', null, [ 'display_mode' => 'display' ] );
