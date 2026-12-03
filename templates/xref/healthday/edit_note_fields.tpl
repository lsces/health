{* Fields for a day NOTE: a free-format Category (xkey_ext) and the note text (data, posted as 'edit'). $xid, when
   given, prefixes the element ids so several item forms can sit on one page (the add page). *}
{strip}
{assign var=xid value=$xid|default:''}
<div class="form-group">
	{formlabel label="Category" for="`$xid`xkey_ext"}
	{forminput}
		<input type="text" class="form-control" name="xkey_ext" id="{$xid}xkey_ext" maxlength="250" value="{$xrefInfo.xkey_ext|escape}" />
		{formhelp note="Free text, optional: for example Tablets, Illness, Appointment."}
	{/forminput}
</div>

<div class="form-group">
	{formlabel label="Note" for="`$xid`edit"}
	{forminput}
		<textarea class="form-control" name="edit" id="{$xid}edit" rows="4">{$xrefInfo.data|escape}</textarea>
		{formhelp note="One day only. What changed, for example: new tablets started today."}
	{/forminput}
</div>
{/strip}
