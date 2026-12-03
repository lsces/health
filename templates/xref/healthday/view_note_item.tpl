{* One NOTE row in the Data tab's Notes group: category, note text, dates and the edit icons. *}
{strip}
<td>{$xrefInfo.xref_title|escape}</td>
<td>{$xrefInfo.xkey_ext|escape}</td>
<td>{$xrefInfo.data|escape|nl2br}</td>
{include file="bitpackage:liberty/xref/dates_cell.tpl"}
{include file="bitpackage:liberty/xref/action_icons.tpl"}
{/strip}
