<?php
/**
 * Optional add-on scheme for the Kitlocker style of working: kits built by individual holders and
 * delivered to a central shop whose own stock and sales figures are tracked beside yours.
 *
 * Not loaded by the installer. To use it, copy this file to <site root>/config/local/xref_schemes/,
 * add your own stock groups below if wanted, and apply it from liberty's Local Scheme page. Defining
 * the `kitlocker` group is what turns the Kitlocker pages, menu entries, filter and columns on.
 *
 * It adds the ORDER movement type. If the site has no use for the package's Business and Personal
 * purchase types, delete BPURCH and PPURCH on liberty's Xref Sources page while nothing uses them.
 *
 * @package stock
 */

$item = static fn( string $pItem, string $pGuid, string $pGroup, string $pTitle, int $pMultiple = 0, string $pTemplate = 'text' ): array => [
	'item' => $pItem, 'content_type_guid' => $pGuid, 'x_group' => $pGroup, 'cross_ref_title' => $pTitle,
	'multiple' => $pMultiple, 'role_id' => 3, 'cross_ref_href' => '', 'template' => $pTemplate, 'data' => null,
];

// the shop's own stock groups, e.g. [ 'KLG01' => 'General Kits', 'KLG02' => 'Tools' ]
$shopGroups = [];

$items = [
	$item( 'KLID',  'stock', 'kitlocker', 'Kitlocker ID Code' ),
	$item( 'KLPR',  'stock', 'kitlocker', 'Kitlocker Price' ),
	$item( 'KL3M',  'stock', 'kitlocker', 'Kitlocker 3 Month Sales' ),
	$item( 'KLURL', 'stock', 'kitlocker', 'Details URL' ),
	$item( 'KLSGL', 'stock', 'kitlocker', 'Kitlocker Stock' ),
	$item( 'ORDER', 'stockmovement', 'reference', 'Order', 1 ),
];
foreach( $shopGroups as $code => $title ) {
	$items[] = $item( $code, 'stock', 'stgrp', $title, 0, '' );
}

return [
	'groups' => [
		[ 'x_group' => 'kitlocker', 'content_type_guid' => 'stock', 'title' => 'KitLocker Details', 'sort_order' => 2, 'role_id' => 3, 'type_href' => '', 'template' => '' ],
	],
	'items' => $items,
];
