{strip}
<div class="display health">
	<div class="header">
		<h1>{$page_title|default:"Import Results"|escape}</h1>
	</div>
	<div class="body">
		<p>{tr}File{/tr}: <code>{$csvFile|escape}</code></p>

		<p>
			<strong>{$created}</strong> {tr}created{/tr}.
			<strong>{$skipped}</strong> {tr}skipped{/tr}.
			{if $unscored|default:0}<strong>{$unscored}</strong> {tr}were nights Samsung did not score, kept from their sleep stages{/tr}.{/if}
			{if $updated|default:0}<strong>{$updated}</strong> {tr}existing rows updated (a sleep score or stage minutes, or a fuller day's steps, added){/tr}.{/if}
			{if $summaryNote|default:''}{$summaryNote|escape}.{/if}
			{if $rowsNoBinning}<strong>{$rowsNoBinning}</strong> {tr}source rows had no minute detail, not counted above{/tr}.{/if}
		</p>

		{if $notes|default:''}
			<h3>{tr}Details{/tr}</h3>
			<ul>
				{foreach $notes as $msg}
					<li>{$msg|escape}</li>
				{/foreach}
			</ul>
		{/if}

		{if $errors}
			<h3>{tr}Errors{/tr}</h3>
			<ul>
				{foreach $errors as $msg}
					<li>{$msg|escape}</li>
				{/foreach}
			</ul>
		{/if}
	</div>
</div>
{/strip}
