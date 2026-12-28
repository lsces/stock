{* A heading over a group of the parts list (item HEAD on stockassembly: xorder = group x 1000, xkey = the text). It sorts in with
   the lines by xorder, so it stands above the group's first line. *}
{strip}
<tr class="active">
	<th colspan="4">{$xrefInfo.xkey|escape}</th>
	{include file="bitpackage:liberty/xref/dates_cell.tpl"}
	{include file="bitpackage:liberty/xref/action_icons.tpl"}
</tr>
{/strip}
