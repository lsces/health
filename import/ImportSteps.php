<?php
/**
 * Import STEPS (steps/active minutes/active kcal) xref rows from Samsung
 * Health's activity.day_summary export.
 *
 * Expects `com.samsung.shealth.activity.day_summary.<date>.csv` in
 * HEALTH_IMPORT_PATH (storage/health/) — copy it from a `health_name_<date>`
 * split (see ~/Personal/Health/Samsung Health/split_health.sh). Picks the
 * most recent date suffix present, same idea as ImportPulse.php's own
 * "find latest" helper, generalised there for this file to reuse.
 *
 * One row per calendar day already (confirmed: 738 rows for 738 distinct
 * `day_time` values in the 2026-08-14 export) — no session/BST handling
 * needed, `day_time` is always midnight with no real clock-time meaning.
 * `active_time` is in **milliseconds** (confirmed against the source
 * spreadsheet: 6,480,095ms / 60000 = 108.0016 minutes, matching the known
 * 28/06/2026 "Active Mins" value of 108 exactly) — `calorie`/`step_count`
 * matched that same reference row directly (992.9→992, 10897 exact).
 *
 * `xkey`=step_count, `xkey_ext`=active_mins (derived, rounded), `data`=json
 * `{active_kcal}`. No source found for the spreadsheet's "Exercise Raised HR"
 * column (`exercise_time` is a wildly different scale — ~85min vs the
 * spreadsheet's single-digit values for the same date — not the same thing)
 * — left out, same as it was flagged unresolved when originally scoped.
 *
 * @package health
 */

require_once __DIR__.'/ImportPulse.php'; // healthParseSamsungCsv(), healthFindLatestSamsungCsv()

use Bitweaver\Health\HealthDay;
use Bitweaver\Liberty\LibertyContent;
use Bitweaver\Liberty\LibertyXref;

/**
 * Store a STEPS xref row for one day: insert it if the day has none, or raise the
 * existing row if this export has a higher step count. An export taken part-way
 * through a day carries only the steps so far, and steps only grow within a day, so
 * the larger count is the later reading. A lower count is left alone: Samsung
 * rewrites finished days after the fact (blank, zero or revised totals) and the
 * figure already held is kept.
 *
 * @param  int   $pContentId  The day's HealthDay content_id.
 * @param  int   $pTimestamp  Unix timestamp (midday UTC of that date — no
 *                            real clock-time in the source, see docblock).
 * @param  int   $pSteps
 * @param  float $pActiveMins
 * @param  float $pActiveKcal
 * @return string  'created', 'updated' (existing row raised) or 'skipped' (existing row kept).
 */
function healthStoreSteps( int $pContentId, int $pTimestamp, int $pSteps, float $pActiveMins, float $pActiveKcal ): string {
	global $gBitDb;
	$values = [
		'xkey'     => (string)$pSteps,
		'xkey_ext' => (string)round( $pActiveMins, 1 ),
		'edit'     => json_encode( [ 'active_kcal' => round( $pActiveKcal, 1 ) ] ),
	];

	if( LibertyContent::insertXrefReadingIfNew( $pContentId, 'STEPS', $pTimestamp, $values ) ) {
		return 'created';
	}

	$existing = $gBitDb->getRow(
		"SELECT `xref_id`, `xkey` FROM `".BIT_DB_PREFIX."liberty_xref` WHERE `content_id` = ? AND `item` = ? AND `start_date` = ?",
		[ $pContentId, 'STEPS', $pTimestamp ]
	);
	if( !$existing || $pSteps <= (int)$existing['xkey'] ) {
		return 'skipped';
	}

	$xref = new LibertyXref();
	$hash = array_merge( $values, [
		'xref_id'    => (int)$existing['xref_id'],
		'content_id' => $pContentId,
		'item'       => 'STEPS',
		'start_date' => $pTimestamp,
	] );
	return $xref->store( $hash ) ? 'updated' : 'skipped';
}

/**
 * Run the full activity.day_summary import.
 *
 * @param  string $pCsvFile
 * @return array{created:int,updated:int,skipped:int,errors:string[]}
 */
function healthImportSteps( string $pCsvFile ): array {
	$result = [ 'created' => 0, 'updated' => 0, 'skipped' => 0, 'errors' => [] ];

	if( !is_readable( $pCsvFile ) ) {
		$result['errors'][] = "Can't read $pCsvFile";
		return $result;
	}

	foreach( healthParseSamsungCsv( $pCsvFile ) as $rowNum => $row ) {
		$date = substr( (string)( $row['day_time'] ?? '' ), 0, 10 );
		if( !preg_match( '/^\d{4}-\d{2}-\d{2}$/', $date ) ) {
			$result['errors'][] = "Row $rowNum: unparseable day_time '{$row['day_time']}'";
			continue;
		}
		[ $y, $m, $d ] = array_map( 'intval', explode( '-', $date ) );
		$timestamp = gmmktime( 12, 0, 0, $m, $d, $y );

		$steps = (int)( $row['step_count'] ?? 0 );
		if( $steps <= 0 ) {
			// Samsung rewrites old days with a zero count; the figure already held is kept.
			$result['skipped']++;
			continue;
		}

		$activeMins = (float)( $row['active_time'] ?? 0 ) / 60000;
		$activeKcal = (float)( $row['calorie'] ?? 0 );

		$day = HealthDay::findOrCreate( $date );
		$result[ healthStoreSteps( $day->mContentId, $timestamp, $steps, $activeMins, $activeKcal ) ]++;
	}

	return $result;
}
