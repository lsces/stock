<?php
/**
 * @package stock
 */

namespace Bitweaver\Stock;

use Bitweaver\KernelTools;
use Bitweaver\HttpStatusCodes;

require_once '../kernel/includes/setup_inc.php';

global $gBitSystem, $gBitSmarty, $gBitDb;

$gBitSystem->verifyPackage( 'stock' );
$gBitSystem->verifyPermission( 'p_stock_view' );

include_once STOCK_PKG_INCLUDE_PATH.'movement_lookup_inc.php';

if( !$gContent->isValid() ) {
	$gBitSystem->fatalError( KernelTools::tra( 'No movement exists with the given ID' ), null, null, HttpStatusCodes::HTTP_NOT_FOUND );
}

$gBitSystem->setCanonicalLink( $gContent->getDisplayUrl() );

$gContent->loadXrefInfo();
$gBitSmarty->assign( 'gXrefInfo', $gContent->mXrefInfo );
$refType = $gContent->mInfo['ref_type'] ?? '';
$gBitSmarty->assign( 'isReqn',  $refType === 'REQN' );
$gBitSmarty->assign( 'isPbld',  $refType === 'PBLD' );
$gBitSmarty->assign( 'isBuild', in_array( $refType, \Bitweaver\Stock\StockMovement::OUT_TYPES ) );
$gBitSmarty->assign( 'refType', $refType );

// One tab per real assembly on this movement: the same breakdown as edit_movement.php, read-only here
$assemblyTabs = $gContent->getAssemblyTabs();
$gBitSmarty->assign( 'assemblyTabs', $assemblyTabs );

$gBitSystem->display( 'bitpackage:stock/view_movement.tpl', $gContent->getTitle() );
