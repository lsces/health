<?php
/**
 * Import STEPTRACK (one row per day, full intraday step-count track) from
 * Samsung Health's step_daily_trend export.
 *
 * A genuinely richer companion to STEPS (ImportSteps.php), which only reads
 * the coarse daily total from activity.day_summary. Each step_daily_trend
 * row's own binning_data.json is a **fixed 144-entry array** (10-minute
 * intervals across the day, 144*10=1440min=24h) of `count`/`calorie`/
 * `distance`/`speed` — unlike PULSE/RESP/STEMP/HRV's bins, these carry no
 * embedded timestamp of their own; bin index * 10 minutes from local
 * (Europe/London) midnight is the only way to place them in time.
 *
 * Expects, in HEALTH_IMPORT_PATH (storage/health/):
 *   com.samsung.shealth.step_daily_trend.<date>.csv
 *   jsons/com.samsung.shealth.step_daily_trend/<first-char>/<uuid>.binning_data.json
 * (copy both from a health_name_<date> split). Reuses ImportPulse.php's
 * shared Samsung CSV/binning helpers.
 *
 * `day_time` is always local midnight with no real clock-time meaning, same
 * as STEPS/ENERGY's own `day_time` field — only its date portion is used.
 *
 * One STEPTRACK xref row per day (not per slot - the whole day's 144 bins
 * are one track, meant to be charted as a single day view rather than
 * fragmented into 144 separate rows): xkey = daily step total (sum of all
 * bins' `count`), xkey_ext = peak 10-minute count, data = the full 144-bin
 * array as json. Safe to re-run: dedupes on (content_id, item, start_date),
 * start_date being that day's own local midnight.
 *
 * @package health
 */

require_once __DIR__.'/ImportPulse.php'; // shared Samsung CSV/binning helpers

use Bitweaver\Health\HealthDay;
use Bitweaver\Liberty\LibertyContent;
use Bitweaver\Liberty\LibertyXref;

/**
 * Store a STEPTRACK xref row for one day: insert it if the day has none, or replace
 * the existing track when this one has a higher total. A track taken part-way
 * through a day holds only the steps so far, and steps only grow within a day, so the
 * larger total is the later reading. A lower total is left alone (see healthStoreSteps()).
 *
 * @param  int   $pContentId   The day's HealthDay content_id.
 * @param  int   $pDayStart    Unix timestamp of local midnight (UTC instant).
 * @param  int   $pTotalSteps
 * @param  int   $pPeakCount   Highest single 10-minute bin count.
 * @param  array $pBins        The day's full 144-bin array, as-is from source.
 * @return string  'created', 'updated' (existing track replaced) or 'skipped' (existing track kept).
 */
function healthStoreStepTrack( int $pContentId, int $pDayStart, int $pTotalSteps, int $pPeakCount, array $pBins ): string {
	global $gBitDb;
	$values = [
		'xkey'     => (string)$pTotalSteps,
		'xkey_ext' => (string)$pPeakCount,
		'edit'     => json_encode( $pBins ),
	];

	if( LibertyContent::insertXrefReadingIfNew( $pContentId, 'STEPTRACK', $pDayStart, $values ) ) {
		return 'created';
	}

	$existing = $gBitDb->getRow(
		"SELECT `xref_id`, `xkey` FROM `".BIT_DB_PREFIX."liberty_xref` WHERE `content_id` = ? AND `item` = ? AND `start_date` = ?",
		[ $pContentId, 'STEPTRACK', $pDayStart ]
	);
	if( !$existing || $pTotalSteps <= (int)$existing['xkey'] ) {
		return 'skipped';
	}

	$xref = new LibertyXref();
	$hash = array_merge( $values, [
		'xref_id'    => (int)$existing['xref_id'],
		'content_id' => $pContentId,
		'item'       => 'STEPTRACK',
		'start_date' => $pDayStart,
	] );
	return $xref->store( $hash ) ? 'updated' : 'skipped';
}

/**
 * Run the full step_daily_trend import: one STEPTRACK row per CSV row (one
 * row per day) that carries a binning_data file.
 *
 * @param  string $pCsvFile
 * @param  string $pJsonBaseDir  Directory containing the per-first-char subfolders.
 * @return array{created:int,updated:int,skipped:int,rowsNoBinning:int,errors:string[]}
 */
function healthImportStepTrack( string $pCsvFile, string $pJsonBaseDir ): array {
	$result = [ 'created' => 0, 'updated' => 0, 'skipped' => 0, 'rowsNoBinning' => 0, 'errors' => [] ];

	if( !is_readable( $pCsvFile ) ) {
		$result['errors'][] = "Can't read $pCsvFile";
		return $result;
	}

	global $gBitUser;
	$tz = $gBitUser->getUserTimezone();

	// Samsung sends several rows for one day (the merged total plus one per device, and each
	// re-sent as the day fills). Keep the fullest row per day, so which one is read never
	// depends on the order of the file.
	$fullest = [];
	foreach( healthParseSamsungCsv( $pCsvFile ) as $row ) {
		$filename = trim( $row['binning_data'] ?? '' );
		$dayTime  = trim( $row['day_time'] ?? '' );
		if( $filename === '' || $dayTime === '' ) {
			$result['rowsNoBinning']++;
			continue;
		}
		$date = substr( $dayTime, 0, 10 );
		if( !isset( $fullest[$date] ) || (float)( $row['count'] ?? 0 ) > (float)( $fullest[$date]['count'] ?? 0 ) ) {
			$fullest[$date] = $row;
		}
	}

	foreach( $fullest as $row ) {
		$filename = trim( $row['binning_data'] );
		$dayTime  = trim( $row['day_time'] );

		$bins = healthLoadBinningData( $pJsonBaseDir, $filename );
		if( !$bins ) {
			$result['errors'][] = "Unreadable/empty binning_data: $filename";
			continue;
		}

		$date = substr( $dayTime, 0, 10 ); // 'Y-m-d' out of 'Y-m-d H:i:s.uuu'
		try {
			$dayStart = new \DateTime( $date.' 00:00:00', $tz );
		} catch( \Exception $e ) {
			$result['errors'][] = "Unparseable day_time '$dayTime'";
			continue;
		}

		$counts = array_column( $bins, 'count' );
		$total  = (int)array_sum( $counts );
		$peak   = $counts ? (int)max( $counts ) : 0;

		$day = HealthDay::findOrCreate( $date );
		$result[ healthStoreStepTrack( $day->mContentId, $dayStart->getTimestamp(), $total, $peak, $bins ) ]++;
	}

	return $result;
}
