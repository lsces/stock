{* Fields for a stock SUP row on stockcomponent: what the generic edit page (liberty edit_xref_page.tpl, also the dialog) shows inside its form.
   $xid, when given, prefixes the element ids. *}
{strip}
{assign var=xid value=$xid|default:''}
{if $xrefInfo.xref_title}
<div class="form-group">
	{formlabel label="Supplier"}
	{forminput}
		<p class="form-control-static">
			<a href="{$smarty.const.CONTACT_PKG_URL}view.php?content_id={$xrefInfo.xref|escape}">{$xrefInfo.xref_title|escape}</a>
		</p>
	{/forminput}
</div>
{/if}

<div class="form-group">
	{formlabel label="Part Number" for="`$xid`xkey"}
	{forminput}
		<input type="text" class="form-control input-small" name="xkey" id="{$xid}xkey" value="{$xrefInfo.xkey|escape}" />
	{/forminput}
</div>

<div class="form-group">
	{formlabel label="Price" for="`$xid`xkey_ext"}
	{forminput}
		<input type="text" class="form-control input-small" name="xkey_ext" id="{$xid}xkey_ext" value="{$xrefInfo.xkey_ext|escape}" />
	{/forminput}
</div>

<div class="form-group">
	{formlabel label="Note" for="`$xid`edit"}
	{forminput}
		<input type="text" class="form-control" name="edit" id="{$xid}edit" value="{$xrefInfo.data|escape}" />
	{/forminput}
</div>
{/strip}
