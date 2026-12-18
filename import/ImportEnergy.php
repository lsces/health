<?php
/**
 * Import ENERGY (Samsung's daily vitality/readiness score) xref rows from
 * Samsung Health's vitality_score export.
 *
 * Expects `com.samsung.shealth.vitality_score.<date>.csv` in
 * HEALTH_IMPORT_PATH (storage/health/) — copy it from a `health_name_<date>`
 * split. One row per calendar day (`day_time`, always midnight — no real
 * clock-time, no BST handling needed, same as STEPS).
 *
 * **Folds in the author's "interesting variation" — HRV doesn't need its own
 * import after all.** `vitality_score`'s own `shrv_value`/`shrv_score`
 * fields ("sleep HRV") ride along in the exact same row as `total_score`
 * (Energy) — confirmed against the source spreadsheet: `shrv_value` for
 * 2026-06-28 was 67.73, the spreadsheet's own "HRV" column for that date was
 * 67 — close enough (different reference-night boundary, not a mismatch) to
 * treat as the same figure. Health's own `health.hrv` CSV+jsons/ tier (the
 * shape-2 raw per-reading data, still flagged as the hard/deferred case in
 * health/MANUAL.md) is a *different*, much more granular thing — this only
 * covers the daily HRV summary number, not that.
 *
 * `xkey`=total_score (Energy), `xkey_ext`=shrv_value (HRV), `data`=json
 * `{shrv_score, activity_score, sleep_score}` plus the previous day's
 * activity block and a few sleep figures (see healthEnergyDetail()) —
 * `sleep_score` here is vitality_score's own composite figure, distinct from
 * the real per-session `sleep.sleep_score` the SLEEP item imports (see
 * ImportSleep.php) — kept as reference detail, not conflated with it.
 *
 * **Each row's activity figures describe the day before its `day_time`**
 * (the score is made in the morning from the previous day), which is why the
 * active time here equals the previous day's STEPS active minutes.
 *
 * **An existing row is only ever added to:** detail keys it does not yet
 * have are filled in from the export, nothing already stored is replaced.
 *
 * @package health
 */

require_once __DIR__.'/ImportPulse.php'; // healthParseSamsungCsv(), healthFindLatestSamsungCsv()

use Bitweaver\Health\HealthDay;
use Bitweaver\Liberty\LibertyContent;
use Bitweaver\Liberty\LibertyXref;

/**
 * Insert an ENERGY xref row for one day. When one already exists for this
 * exact content_id + start_date, detail keys it does not have yet are added
 * to it (headline figures and keys already stored are left alone). start_date
 * carries the day's own timestamp; entry_date is left to LibertyXref's own
 * default (when the row was created).
 *
 * @param  int   $pContentId  The day's HealthDay content_id.
 * @param  int   $pTimestamp  Unix timestamp (midday UTC of that date).
 * @param  float $pTotalScore
 * @param  float $pShrvValue
 * @param  array $pDetail     see healthEnergyDetail()
 * @return string 'created', 'updated' (missing detail keys added) or 'skipped'.
 */
function healthStoreEnergy( int $pContentId, int $pTimestamp, float $pTotalScore, float $pShrvValue, array $pDetail ): string {
	global $gBitDb;
	$values = [
		'xkey'     => (string)round( $pTotalScore, 1 ),
		'xkey_ext' => (string)round( $pShrvValue, 1 ),
		'edit'     => json_encode( $pDetail ),
	];

	if( LibertyContent::insertXrefReadingIfNew( $pContentId, 'ENERGY', $pTimestamp, $values ) ) {
		return 'created';
	}

	$existing = $gBitDb->getRow(
		"SELECT `xref_id`, `xkey`, `xkey_ext`, `data` FROM `".BIT_DB_PREFIX."liberty_xref` WHERE `content_id` = ? AND `item` = ? AND `start_date` = ?",
		[ $pContentId, 'ENERGY', $pTimestamp ]
	);
	if( !$existing ) {
		return 'skipped';
	}
	$have   = json_decode( (string)$existing['data'], true ) ?: [];
	$merged = $have + $pDetail;
	if( count( $merged ) === count( $have ) ) {
		return 'skipped';
	}

	$xref = new LibertyXref();
	$hash = [
		'xkey'       => $existing['xkey'],
		'xkey_ext'   => $existing['xkey_ext'],
		'edit'       => json_encode( $merged ),
		'xref_id'    => (int)$existing['xref_id'],
		'content_id' => $pContentId,
		'item'       => 'ENERGY',
		'start_date' => $pTimestamp,
	];
	return $xref->store( $hash ) ? 'updated' : 'skipped';
}

/**
 * The `data` json for one vitality_score row. The three scores are as they
 * always were; the rest is the previous day's activity (active time and
 * moderate-to-vigorous exercise, each with Samsung's own optimal range, the
 * heart rate during that exercise and the day's highest heart rate) and the
 * sleeping heart rate with its baseline and the sleep timing figures.
 * Durations come in milliseconds and are stored as minutes. A missing field
 * is left out; a zero is kept.
 */
function healthEnergyDetail( array $pRow ): array {
	$detail = [];
	foreach( [ 'shrv_score', 'activity_score', 'sleep_score' ] as $key ) {
		if( !empty( $pRow[$key] ) ) {
			$detail[$key] = round( (float)$pRow[$key], 1 );
		}
	}
	$fields = [
		'active_time_mins'    => [ 'active_time',                  true ],
		'active_time_opt_min' => [ 'active_time_optimal_range_min', true ],
		'active_time_opt_max' => [ 'active_time_optimal_range_max', true ],
		'mvpa_time_mins'      => [ 'mvpa_time',                    true ],
		'mvpa_time_opt_min'   => [ 'mvpa_time_optimal_range_min',  true ],
		'mvpa_time_opt_max'   => [ 'mvpa_time_optimal_range_max',  true ],
		'mvpa_hr'             => [ 'mvpa_impulse',                 false ],
		'mvpa_hr_opt_min'     => [ 'mvpa_impulse_optimal_range_min', false ],
		'mvpa_hr_opt_max'     => [ 'mvpa_impulse_optimal_range_max', false ],
		'max_hr'              => [ 'max_hr',                       false ],
		'sleep_hr'            => [ 'shr_value',                    false ],
		'sleep_hr_score'      => [ 'shr_score',                    false ],
		'sleep_hr_base_min'   => [ 'shr_baseline_min',             false ],
		'sleep_hr_base_max'   => [ 'shr_baseline_max',             false ],
		'sleep_timing'        => [ 'sleep_timing',                 false ],
		'sleep_regularity'    => [ 'sleep_regularity',             false ],
	];
	foreach( $fields as $name => [ $column, $isMillis ] ) {
		$raw = $pRow[$column] ?? '';
		if( $raw === '' || !is_numeric( $raw ) ) {
			continue;
		}
		$detail[$name] = $isMillis ? round( (float)$raw / 60000, 1 ) : round( (float)$raw, 1 );
	}
	return $detail;
}

/**
 * Run the full vitality_score import.
 *
 * @param  string $pCsvFile
 * @return array{created:int,updated:int,skipped:int,errors:string[]}
 */
function healthImportEnergy( string $pCsvFile ): array {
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

		$totalScore = (float)( $row['total_score'] ?? 0 );
		if( $totalScore <= 0 ) {
			$result['errors'][] = "Row $rowNum ($date): no total_score";
			continue;
		}

		$day = HealthDay::findOrCreate( $date );
		$result[ healthStoreEnergy( $day->mContentId, $timestamp, $totalScore, (float)( $row['shrv_value'] ?? 0 ), healthEnergyDetail( $row ) ) ]++;
	}

	return $result;
}
