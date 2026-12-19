{* One TRACK row in the Data tab: distance and a summary only. The row's `data` is the whole GeoJSON track and is never put on the page. *}
{strip}
<td>{$xrefInfo.xref_title|escape}</td>
<td>
	{if $xrefInfo.xkey_ext|substr:0:1 eq '{'}
		{assign var="trackInfo" value=$xrefInfo.xkey_ext|json_decode:true}
		{tr}Distance{/tr}: {($trackInfo.distance_m/1000)|string_format:"%.2f"} km
		{if $trackInfo.duration_min}, {tr}Duration{/tr}: {$trackInfo.duration_min|escape} {tr}mins{/tr}{/if}
		{if $trackInfo.points}, {tr}Points{/tr}: {$trackInfo.points|escape} {tr}of{/tr} {$trackInfo.of|escape}{/if}
	{/if}
</td>
<td>&nbsp;</td>
{include file="bitpackage:liberty/xref/dates_cell.tpl"}
{include file="bitpackage:liberty/xref/action_icons.tpl"}
{/strip}
