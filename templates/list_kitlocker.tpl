{strip}
<div class="listing stock">
	<header>
		<div class="floaticon">
		</div>
		<h1>{if $groupTitle}{$groupTitle|escape}{elseif $smarty.const.STOCK_HAS_KITLOCKER}{tr}Kitlocker{/tr}{else}{tr}Stock Groups{/tr}{/if}</h1>
		<small><a href="{$smarty.const.STOCK_PKG_URL}view_kitlocker.php">&lsaquo; {if $smarty.const.STOCK_HAS_KITLOCKER}{tr}Kitlocker{/tr}{else}{tr}Stock Groups{/tr}{/if}</a></small>
	</header>

	<section class="body">

		<table class="table table-striped table-hover">
			<thead>
				<tr>
					<th>{tr}Name{/tr}</th>
					<th>{tr}Type{/tr}</th>
					{if $smarty.const.STOCK_HAS_KITLOCKER}
					<th>{tr}KLID{/tr}</th>
					<th>{tr}Price{/tr}</th>
					{/if}
				</tr>
			</thead>
			<tbody>
				{foreach $kitlockerItems as $item}
				<tr>
					<td>
						{if $item.content_type_guid eq 'stockassembly'}
							<a href="{$smarty.const.STOCK_PKG_URL}view_assembly.php?content_id={$item.content_id}">{$item.title|escape}</a>
						{else}
							<a href="{$smarty.const.STOCK_PKG_URL}view_component.php?content_id={$item.content_id}">{$item.title|escape}</a>
						{/if}
						{if $item.parsed_data}<br/><small class="text-muted">{$item.parsed_data|strip_tags|truncate:120}</small>{/if}
					</td>
					<td>{if $item.content_type_guid eq 'stockassembly'}{tr}Assembly{/tr}{else}{tr}Component{/tr}{/if}</td>
					{if $smarty.const.STOCK_HAS_KITLOCKER}
					<td>{$item.klid|escape}</td>
					<td>{$item.klpr|escape}</td>
					{/if}
				</tr>
				{foreachelse}
				<tr><td colspan="4" class="norecords">{tr}No items found.{/tr}</td></tr>
				{/foreach}
			</tbody>
		</table>
		{pagination stgrp=$stgrp|default:''}
	</section>
</div>
{/strip}
