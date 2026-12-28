{* The inline add under a movement's Items list or an assembly's bill of material: pick a component, a quantity type and a quantity, add the line.
   Posts to the record's own edit page (fAddComponent). $lineErrors, $validItems and $lookupUrl come from that page. A movement's line has a note. *}
{if $gContent->mContentTypeGuid eq 'stockmovement'}{assign var=lineFile value='edit_movement.php'}{else}{assign var=lineFile value='edit_assembly.php'}{/if}
{strip}
<div id="add-component">
	{formfeedback error=$lineErrors}
	{form id="addLineForm" ipackage="stock" ifile=$lineFile}
		<input type="hidden" name="content_id" value="{$gContent->mContentId}" />
		<input type="hidden" name="component_id" id="line_component_id" value="" />
		<div class="form-inline">
			<div class="form-group" style="position:relative">
				<input type="text" class="form-control" name="component_title" id="line_component_title" autocomplete="off"
					value="{$smarty.request.component_title|default:''|escape}" placeholder="{tr}Component…{/tr}" />
				<ul id="line_comp_dropdown" class="dropdown-menu"
					style="display:none;position:absolute;width:390px;z-index:1000;max-height:220px;overflow-y:auto"></ul>
			</div>
			<div class="form-group">
				<input type="text" class="form-control" name="xkey" id="line_xkey" placeholder="{tr}Qty{/tr}" style="width:6em"
					value="{$smarty.request.xkey|default:''|escape}" />
			</div>
			<div class="form-group">
				<select name="item" id="line_item" class="form-control" style="width:10em">
					{foreach from=$validItems key=code item=label}
						<option value="{$code}"{if $smarty.request.item|default:'SGL' eq $code} selected="selected"{/if}>{$label|escape}</option>
					{/foreach}
				</select>
			</div>
			<div class="form-group">
				<input type="text" class="form-control" name="xkey_ext" id="line_xkey_ext" placeholder="{tr}Ref designators{/tr}" style="width:10em"
					value="{$smarty.request.xkey_ext|default:''|escape}" />
			</div>
			{if $gContent->mContentTypeGuid eq 'stockmovement'}
			<div class="form-group">
				<input type="text" class="form-control" name="edit" id="line_edit" placeholder="{tr}Note{/tr}" style="width:12em"
					value="{$smarty.request.edit|default:''|escape}" />
			</div>
			{/if}
			<button type="submit" class="btn btn-primary" name="fAddComponent" value="1">{tr}Add{/tr}</button>
		</div>
		{formhelp note="Type to search existing components, or enter a new title to create one."}
	{/form}
</div>
<script>
(function($) {
	BitComponentTypeahead({
		input:     '#line_component_title',
		dropdown:  '#line_comp_dropdown',
		idField:   '#line_component_id',
		lookupUrl: '{$lookupUrl}'
	});
}(jQuery));
</script>
{/strip}
