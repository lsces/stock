{* The parts list tab of an assembly and the Items tab of an inbound movement (the same table; only the page that adds a line differs). *}
{assign var=xrefAllowEdit value=$allow_edit|default:false}
{assign var=isHistory value=($xrefGroup->mXGroup eq 'history')}
{jstab title="`$xrefGroup->mTitle` ({$xrefGroup->mXrefs|@count})"}
{legend legend=$xrefGroup->mTitle}
<div class="form-group table-responsive">
	<table class="table table-condensed">
		<thead>
			<tr>
				<th>{tr}Component{/tr}</th>
				<th>{tr}Description{/tr}</th>
				<th>{tr}Qty{/tr}</th>
				<th>{tr}Ref{/tr}</th>
				{if $xrefAllowEdit}<th>{tr}Added{/tr}</th><th>{tr}Updated{/tr}</th><th>{tr}Edit{/tr}</th>{/if}
			</tr>
		</thead>
		<tbody>
			{if $xrefGroup->mXrefs}
				{foreach $xrefGroup->mXrefs as $xrefInfo}
					{include file=$gContent->getXrefRecordTemplate($xrefInfo.template)}
				{/foreach}
			{else}
				<tr class="norecords">
					<td colspan="{if $xrefAllowEdit}7{else}4{/if}">{tr}No parts list found{/tr}</td>
				</tr>
			{/if}
		</tbody>
	</table>
</div>
{if $allow_add && $gContent->isValid() && $gContent->hasUpdatePermission() && !$isHistory}
	<div>
		{if $gContent->mContentTypeGuid eq 'stockmovement'}{assign var=addFile value='add_movement_component.php'}{else}{assign var=addFile value='add_component.php'}{/if}
		{smartlink ititle="Add component" ipackage="stock" ifile=$addFile biticon="list-add" content_id=$gContent->mInfo.content_id}
	</div>
{/if}
{/legend}
{/jstab}
