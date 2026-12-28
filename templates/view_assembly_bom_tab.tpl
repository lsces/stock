{strip}
{jstab title="{$asmTab.title|escape} (&times;{$asmTab.kit_count|escape})"}
<div class="table-responsive">
	<table class="table table-condensed">
		<thead>
			<tr>
				<th>{tr}Item{/tr}</th>
				<th>{tr}Qty{/tr}</th>
			</tr>
		</thead>
		<tbody>
			{if $asmTab.lines}
				{foreach $asmTab.lines as $line}
				<tr class="{cycle values='even,odd'}">
					<td>
						{if $line.xref}
							<a href="{$smarty.const.STOCK_PKG_URL}view_component.php?content_id={$line.xref|escape}">{$line.component_title|default:$line.xref|escape}</a>
						{else}
							&nbsp;
						{/if}
					</td>
					<td>{$line.xkey|escape}</td>
				</tr>
				{/foreach}
			{else}
				<tr class="norecords">
					<td colspan="2">{tr}No items{/tr}</td>
				</tr>
			{/if}
		</tbody>
	</table>
</div>
{/jstab}
{/strip}
