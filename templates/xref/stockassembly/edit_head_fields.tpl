{* Fields for a heading row on stockassembly (item HEAD, the text over a group of the parts list): what the generic edit page (liberty
   edit_xref_page.tpl, also the dialog) shows inside its form. The order number is not edited here: it is the group number times 1000.
   $xid, when given, prefixes the element ids. *}
{strip}
{assign var=xid value=$xid|default:''}
<div class="form-group">
	{formlabel label="Heading" for="`$xid`xkey"}
	{forminput}
		<input type="text" class="form-control" name="xkey" id="{$xid}xkey" value="{$xrefInfo.xkey|escape}" />
	{/forminput}
</div>
{/strip}
