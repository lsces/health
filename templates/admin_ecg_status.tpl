{strip}
<div class="admin health">
	<div class="header">
		<h1>{tr}ECG Recordings{/tr}</h1>
	</div>
	<div class="body">
		<p>
			<strong>{$ecgTotal.all}</strong> {tr}recordings{/tr}:
			<strong>{$ecgTotal.filed}</strong> {tr}with their PDF filed{/tr},
			<strong>{$ecgTotal.missing}</strong> {tr}still to fetch from the app{/tr}
			({$ecgTotal.poor_missing} {tr}of them poor recordings{/tr}); {tr}by result{/tr}: <strong>{$ecgTotal.sr}</strong> {tr}sinus rhythm{/tr}, <strong>{$ecgTotal.af}</strong> {tr}atrial fibrillation{/tr}, <strong>{$ecgTotal.inc}</strong> {tr}inconclusive{/tr}, <strong>{$ecgTotal.poor}</strong> {tr}poor{/tr}{if $ecgTotal.lost},
			<strong>{$ecgTotal.lost}</strong> {tr}whose PDF item has been deleted{/tr}{/if}.
		</p>
		<p>
			<a href="{$smarty.const.HEALTH_PKG_URL}import/load_ecg_pdf.php">{tr}Import ECG PDFs{/tr}</a>
			({$ecgInFolder} {tr}files in the ecg_in folder{/tr}) &middot;
			<a href="{$smarty.const.HEALTH_PKG_URL}import/load_ecg.php">{tr}Import ECG CSV{/tr}</a>
		</p>

		<table class="table table-condensed">
			<thead>
				<tr>
					<th>{tr}Month{/tr}</th>
					<th class="text-right">{tr}Recordings{/tr}</th>
					<th class="text-right">{tr}PDF filed{/tr}</th>
					<th class="text-right">{tr}To fetch{/tr}</th>
					<th class="text-right">{tr}SR{/tr}</th>
					<th class="text-right">{tr}AF{/tr}</th>
					<th class="text-right">{tr}Inconclusive{/tr}</th>
					<th class="text-right">{tr}Poor{/tr}</th>
				</tr>
			</thead>
			<tbody>
				{foreach $ecgMonths as $m}
					<tr{if $m.month eq $ecgMonth} class="active"{/if}>
						<td>
							{if $m.missing}<a href="{$smarty.const.HEALTH_PKG_URL}admin/ecg_status.php?month={$m.month|escape}#month">{$m.month|escape}</a>{else}{$m.month|escape}{/if}
						</td>
						<td class="text-right">{if $m.all}{$m.all}{else}<em>{tr}none loaded{/tr}</em>{/if}</td>
						<td class="text-right">{if $m.all}{$m.filed}{/if}</td>
						<td class="text-right">{if $m.missing}<strong>{$m.missing}</strong>{elseif $m.all}&#10003;{/if}</td>
						<td class="text-right">{if $m.sr}<strong>{$m.sr}</strong>{/if}</td>
						<td class="text-right">{if $m.af}<strong>{$m.af}</strong>{/if}</td>
						<td class="text-right">{if $m.inc}{$m.inc}{/if}</td>
						<td class="text-right">{if $m.poor}{$m.poor}{/if}</td>
					</tr>
				{/foreach}
			</tbody>
		</table>

		{if $ecgMonth}
			<h2 id="month">{$ecgMonth|escape}: {tr}recordings still to fetch{/tr}</h2>
			{if $ecgMissing}
				<table class="table table-condensed">
					<thead>
						<tr><th>{tr}Recorded{/tr}</th><th>{tr}Result{/tr}</th><th class="text-right">{tr}Average bpm{/tr}</th><th></th></tr>
					</thead>
					<tbody>
						{foreach $ecgMissing as $r}
							<tr>
								<td>{$r.when|escape}</td>
								<td>{$r.result|escape}</td>
								<td class="text-right">{$r.bpm|escape}</td>
								<td>{if $r.lost}<em>{tr}PDF item deleted{/tr}</em>{/if}</td>
							</tr>
						{/foreach}
					</tbody>
				</table>
			{else}
				<p>{tr}Nothing missing for this month.{/tr}</p>
			{/if}
		{/if}
	</div>
</div>
{/strip}
