{strip}
<div class="listing stock">
	<header>
		<div class="floaticon">
		</div>
		<h1>{if $smarty.const.STOCK_HAS_KITLOCKER}{tr}Kitlocker{/tr}{else}{tr}Stock Groups{/tr}{/if}</h1>
	</header>

	<section class="body">
		<div class="row">
			{foreach $stgrpItems as $item}
			<div class="col-md-4 col-sm-6 col-xs-12">
				<div class="panel panel-default">
					<div class="panel-heading">
						<a href="{$smarty.const.STOCK_PKG_URL}list_kitlocker.php?stgrp={$item.item|escape:'url'}">{$item.cross_ref_title|escape}</a>
						{if $gBitUser->hasPermission('p_stock_admin')}
						<a class="pull-right" title="{tr}Edit{/tr}" href="{$smarty.const.STOCK_PKG_URL}edit_stgrp_item.php?item={$item.item|escape:'url'}">{biticon ipackage="icons" iname="edit" iexplain="Edit"}</a>
						{/if}
					</div>
					{if $item.parsed_data}
					<div class="panel-body">
						{$item.parsed_data}
					</div>
					{/if}
					<div class="panel-footer">
						{tr}Count{/tr}: {$item.item_count}
					</div>
				</div>
			</div>
			{foreachelse}
			<div class="col-xs-12"><p class="norecords">{tr}No stock groups defined.{/tr}</p></div>
			{/foreach}
		</div>
	</section>
</div>
{/strip}
