{strip}
<div class="display health">
	<div class="header">
		<h1>{tr}Day{/tr}: {$gContent->getTitle()|escape}</h1>
	</div>
	<div class="body">
		<div class="bitnav bitnav-3col hidden-print">
			<ul class="pagination">
				{if $prevDayId}<li><a href="{$smarty.const.HEALTH_PKG_URL}view_day.php?content_id={$prevDayId}" title="{tr}Previous day{/tr}"><span class="bitnav-arrow">&laquo;</span> {tr}Previous{/tr}</a></li>{/if}
			</ul>
			<ul class="pagination">
				<li><a href="{$smarty.const.CALENDAR_PKG_URL}package_page.php?pkg=health&amp;reset=1&amp;todate={$dayDate|escape}">{tr}Calendar{/tr}</a></li>
			</ul>
			<ul class="pagination">
				{if $nextDayId}<li><a href="{$smarty.const.HEALTH_PKG_URL}view_day.php?content_id={$nextDayId}" title="{tr}Next day{/tr}">{tr}Next{/tr} <span class="bitnav-arrow">&raquo;</span></a></li>{/if}
			</ul>
		</div>
		{jstabs}
			{jstab title="Summary"}
				<table class="table table-condensed">
					<tbody>
						{if $wtSummary}
							<tr>
								<td>{tr}Weight{/tr}</td>
								<td>{$wtSummary.weight|string_format:"%.1f"}kg &mdash; {'bmi'|replace:'_':' '|capitalize}: {$wtSummary.bmi|escape}{foreach $wtSummary.body_comp as $bkey => $bval}, {$bkey|replace:'_':' '|capitalize}: {$bval|escape}{/foreach}</td>
							</tr>
						{/if}
						{if $bpLine}
							<tr>
								<td>{tr}Blood Pressure{/tr}</td>
								<td>
									{$bpLine|escape} &mdash; {$bpCount} {if $bpCount eq 1}{tr}reading{/tr}{else}{tr}readings{/tr}{/if}
									{if $bpSlots}
										<br/>{foreach $bpSlots as $slot name=bpSlot}{$slot.label|escape}: {$slot.line|escape}{if !$smarty.foreach.bpSlot.last} &middot; {/if}{/foreach}
									{/if}
								</td>
							</tr>
						{/if}
						{if $hrMin !== null || $hrAvg !== null}
							<tr>
								<td>{tr}Pulse{/tr}</td>
								<td>
									{if $hrAvg !== null}{tr}Average{/tr}: {$hrAvg} bpm{/if}
									{if $hrMin !== null}{if $hrAvg !== null} &mdash; {/if}{tr}Range{/tr}: {$hrMin}&ndash;{$hrMax} bpm{/if}
								</td>
							</tr>
						{/if}
						{if $oxygen.sessions}
							<tr>
								<td>{tr}Oxygen (watch){/tr}</td>
								<td>{foreach $oxygen.sessions as $line}{$line|escape}{if !$line@last}<br/>{/if}{/foreach}</td>
							</tr>
						{/if}
						{if $oxygen.spots}
							<tr>
								<td>{tr}Pulse Oximeter{/tr}</td>
								<td>{foreach $oxygen.spots as $line}{$line|escape}{if !$line@last} &middot; {/if}{/foreach}</td>
							</tr>
						{/if}
						{if $energyLine}
							<tr><td>{tr}Energy{/tr}</td><td>{$energyLine|escape}</td></tr>
						{/if}
						{if $sleepLine}
							<tr><td>{tr}Sleep{/tr}</td><td>{$sleepLine|escape}</td></tr>
						{/if}
						{if $hrvLine}
							<tr><td>{tr}HRV{/tr}</td><td>{$hrvLine|escape}</td></tr>
						{/if}
						{if $stepsLine}
							<tr><td>{tr}Exercise{/tr}</td><td>{$stepsLine|escape}</td></tr>
						{/if}
						{if !$wtSummary && !$bpCount && $hrMin === null && $hrAvg === null && !$energyLine && !$sleepLine && !$hrvLine && !$stepsLine && !$oxygen.sessions && !$oxygen.spots && !$dayNotes}
							<tr><td colspan="2">{tr}Nothing to summarise for this day yet.{/tr}</td></tr>
						{/if}
						{foreach $dayNotes as $note}
							<tr>
								<td>{tr}Note{/tr}{if $note.heading}: {$note.heading|escape}{/if}</td>
								<td>
									{$note.note|escape|nl2br}
									{if $canEditNotes}
										<span class="actionicon">
											{smartlink ititle="Edit" ipackage="liberty" ifile="edit_xref.php" biticon="edit" content_id=$gContent->mContentId xref_id=$note.xref_id}
										</span>
									{/if}
								</td>
							</tr>
						{/foreach}
					</tbody>
				</table>
				{if $canEditNotes}
					<p>{smartlink ititle="Add note" ipackage="liberty" ifile="add_xref.php" biticon="list-add" content_id=$gContent->mContentId group=10}</p>
				{/if}
			{/jstab}

			{if $extras || $trackExtras}
				{jstab title=$extrasTitle}
					{if $extras}
						<h3>{tr}ECG{/tr}</h3>
						<table class="table table-condensed">
							<thead>
								<tr><th>{tr}Time{/tr}</th><th>{tr}ECG{/tr}</th><th>{tr}Average bpm{/tr}</th><th>{tr}PDF{/tr}</th></tr>
							</thead>
							<tbody>
								{foreach $extras as $extra}
									<tr>
										<td>{$extra.time|bit_short_datetime}</td>
										<td>{$extra.result|escape}</td>
										<td>{$extra.bpm|escape}</td>
										<td>{if $extra.missing}<em>{tr}PDF unavailable{/tr}</em>{else}<a href="{$extra.url|escape}">{$extra.title|escape}</a>{/if}</td>
									</tr>
								{/foreach}
							</tbody>
						</table>
					{/if}
					{if $trackExtras}
						<h3>{tr}GPS tracks{/tr}</h3>
						<table class="table table-condensed">
							<thead>
								<tr><th>{tr}Start{/tr}</th><th>{tr}Summary{/tr}</th><th>{tr}Map{/tr}</th></tr>
							</thead>
							<tbody>
								{foreach $trackExtras as $track}
									<tr>
										<td>{$track.time|bit_short_datetime}</td>
										<td>{tr}Distance{/tr}: {($track.distance_m/1000)|string_format:"%.2f"} km{if $track.duration_min}, {tr}Duration{/tr}: {$track.duration_min|escape} {tr}mins{/tr}{/if}{if $track.points}, {tr}Points{/tr}: {$track.points|escape} {tr}of{/tr} {$track.of|escape}{/if}</td>
										<td>{if $gBitSystem->isPackageActive( 'mapper' )}<a href="{$smarty.const.MAPPER_PKG_URL}display_track.php?xref_id={$track.xref_id}">{tr}Map{/tr}</a>{/if}</td>
									</tr>
								{/foreach}
							</tbody>
						</table>
					{/if}
				{/jstab}
			{/if}
			{jstab title="Data"}
				{if $gXrefInfo && $gXrefInfo->mGroups}
					{jstabs}
						{foreach $gXrefInfo->mGroups as $group}
							{* Only the Notes group is editable: everything else is imported (multiple=-1, read-only). *}
							{if $group->mXGroup eq $notesGroupKey}
								{include file=$gContent->getXrefListTemplate($group->mTemplate) xrefGroup=$group allow_edit=true allow_add=true}
							{else}
								{include file=$gContent->getXrefListTemplate($group->mTemplate) xrefGroup=$group allow_edit=false allow_add=false}
							{/if}
						{/foreach}
					{/jstabs}
				{else}
					<p>{tr}Nothing logged for this day.{/tr}</p>
				{/if}
			{/jstab}
		{/jstabs}
	</div>
</div>
{/strip}
