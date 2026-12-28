{* Fields for a stock BOMPRT row on stockassembly: what the generic edit page (liberty edit_xref_page.tpl, also the dialog) shows inside its form.
   $xid, when given, prefixes the element ids. *}
{strip}
{assign var=xid value=$xid|default:''}
<div class="form-group">
	{formlabel label="Component"}
	{forminput}
		<p class="form-control-static">
			<a href="{$smarty.const.STOCK_PKG_URL}view_component.php?content_id={$xrefInfo.xref|escape}">{$xrefInfo.xref_title|default:$xrefInfo.xref|escape}</a>
		</p>
	{/forminput}
</div>

{if $xrefInfo.xref_data}
<div class="form-group">
	{formlabel label="Description"}
	{forminput}
		<p class="form-control-static">{$xrefInfo.xref_data|escape}</p>
	{/forminput}
</div>
{/if}

<div class="form-group">
	{formlabel label="Pieces required" for="`$xid`xkey"}
	{forminput}
		<div class="form-inline">
			<input type="text" class="form-control input-small" name="xkey" id="{$xid}xkey" value="{$xrefInfo.xkey|escape}" />
			{if $xrefInfo.part_size} of {$xrefInfo.part_size|escape}{if $xrefInfo.part_size_ext} {$xrefInfo.part_size_ext|escape}{/if}{/if}
		</div>
	{/forminput}
</div>

<div class="form-group">
	{formlabel label="Ref designators" for="`$xid`xkey_ext"}
	{forminput}
		<input type="text" class="form-control" name="xkey_ext" id="{$xid}xkey_ext" value="{$xrefInfo.xkey_ext|escape}" />
	{/forminput}
</div>
{/strip}
