{strip}
<ul class="{$packageMenuClass}">
	<li><a class="nosubmenu" href="{$smarty.const.KERNEL_PKG_URL}admin/index.php?page=stock">{tr}{$smarty.const.STOCK_PKG_DIR|capitalize}{/tr}</a></li>
	{if $smarty.const.STOCK_HAS_KITLOCKER}
		<li><a class="item" href="{$smarty.const.STOCK_PKG_URL}import/load_kitlocker_stock_predict.php">{tr}Sync Kitlocker Stock Predict{/tr}</a></li>
	{/if}
</ul>
{/strip}