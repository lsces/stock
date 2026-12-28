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
				{assign var=lastGroup value=-1}
				{foreach $asmTab.lines as $line}
				{if $line.group !== null && $line.group !== $lastGroup}
					{assign var=lastGroup value=$line.group}
					{if isset($asmTab.headings[$line.group])}
				<tr class="active"><th colspan="2">{$asmTab.headings[$line.group]|escape}</th></tr>
					{/if}
				{/if}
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
