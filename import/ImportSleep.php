<?php
/**
 * Import SLEEP xref rows from Samsung Health's sleep export.
 *
 * Expects `com.samsung.shealth.sleep.<date>.csv` in HEALTH_IMPORT_PATH
 * (storage/health/) — copy it from a `health_name_<date>` split.
 *
 * **One row per sleep *session*, not per day** — checked real data first: a
 * single night can have several sleep rows (a real example: 27→28/06/2026
 * had three — a short evening nap, the main overnight sleep, and another
 * the following evening), and none of them cleanly matched the legacy
 * spreadsheet's single "Sleep Score" figure for that date. Rather than
 * invent an unverified "which session counts as the day's sleep" rule,
 * every session gets imported as its own row — same "don't reduce at import
 * time" principle already used for WT/BP/PULSE/OXI. Picking/aggregating a
 * day's headline sleep figure is a query-time concern for whatever builds
 * the day-summary rollup, not this importer's job.
 *
 * A session is assigned to the **local (Europe/London) calendar date its own
 * start_time falls on** — e.g. a sleep starting 23:03 and ending 06:19 the
 * next morning belongs to the day it started, not the day it ended.
 *
 * **BST/GMT handling — fixed 2026-08-27**: `start_time` is parsed as UTC, not
 * Europe/London. Samsung's own `start_time` for this CSV is already the
 * UTC-equivalent value (confirmed cross-checking against HealthForYou's
 * independent log of the same reading for BP — see ImportBPSamsung.php's
 * docblock); parsing with Europe/London here double-subtracted the BST hour,
 * same bug, same fix. The row's own `time_offset` is still ignored, but not
 * because it's redundant with a local-time conversion — start_time needs no
 * conversion at all. `end_time` isn't actually read by this importer despite
 * the "both ends" framing above (only `sleep_duration` minutes is stored) —
 * that stale claim predates this fix, left as-is since fixing it isn't in
 * scope here.
 *
 * `xkey`=sleep_score, `xkey_ext`=sleep_duration (minutes), `data`=json
 * `{efficiency}`.
 *
 * **Unscored nights are kept** (added 2026-12-15). From 2026-12-10 Samsung Health
 * sometimes writes a session with bed and wake times and an efficiency but no
 * `sleep_score`, `sleep_duration` or `mental_recovery` ("couldn't get a consistent
 * heart rate reading"), although the watch did stage the night. When the matching
 * `com.samsung.health.sleep_stage.<date>.csv` is present, such a session is stored
 * with an empty `xkey`, `xkey_ext`=bed to wake in minutes, awake time included (the figure
 * Samsung gives as `sleep_duration` on every scored night checked: 495, 468, 514 and
 * 479 minutes; the stages can end short of the session, so they are the fallback) and `data` = `{efficiency, scored:false (unscored only), awake_min, light_min,
 * deep_min, rem_min}`. Without the stage file an unscored session is still
 * skipped with an error, as before. If a later export scores the same session, the
 * unscored row is updated in place; a scored row keeps its score and duration, and only gains the stage minutes
 * (added 2026-12-15 for every night with stage data) when it has none yet. Oxygen
 * (OXI/OXIDESAT) comes from a different Samsung file and never depended on this.
 *
 * @package health
 */

require_once __DIR__.'/ImportPulse.php'; // healthParseSamsungCsv(), healthFindLatestSamsungCsv()

use Bitweaver\Health\HealthDay;
use Bitweaver\Liberty\LibertyContent;
use Bitweaver\Liberty\LibertyXref;

/** Samsung's sleep_stage codes. */
const HEALTH_SLEEP_STAGES = [ '40001' => 'awake', '40002' => 'light', '40003' => 'deep', '40004' => 'rem' ];

/**
 * Add up each sleep session's stage minutes from the sleep_stage export.
 *
 * @param  ?string $pStageCsv  path of com.samsung.health.sleep_stage.<date>.csv (or the archived history copy), or null
 * @return array<string, array{awake:float,light:float,deep:float,rem:float,total:float}>
 *         keyed by the sleep session's datauuid (the stage rows' sleep_id)
 */
function healthLoadSleepStages( ?string $pStageCsv ): array {
	$sessions = [];
	if( !$pStageCsv || !is_readable( $pStageCsv ) ) {
		return $sessions;
	}
	$tz = new \DateTimeZone( 'UTC' );
	// An archived history file may or may not still carry Samsung's "<table>,<version>,<rows>" preamble
	// line, which healthParseSamsungCsv() always discards, so detect it here instead.
	$fh = fopen( $pStageCsv, 'r' );
	$header = fgetcsv( $fh, 0, ',', '"', '' );
	if( is_array( $header ) && isset( $header[0] ) ) {
		$header[0] = preg_replace( '/^\xEF\xBB\xBF/', '', (string)$header[0] ); // Samsung's own files start with a byte order mark
	}
	if( is_array( $header ) && count( $header ) === 3 && ctype_digit( (string)$header[1] ) && str_starts_with( (string)$header[0], 'com.samsung' ) ) {
		$header = fgetcsv( $fh, 0, ',', '"', '' );
	}
	$rows = [];
	while( is_array( $header ) && ( $line = fgetcsv( $fh, 0, ',', '"', '' ) ) !== false ) {
		if( count( $line ) >= count( $header ) ) {
			$rows[] = array_combine( $header, array_slice( $line, 0, count( $header ) ) );
		}
	}
	fclose( $fh );
	foreach( $rows as $row ) {
		$name = HEALTH_SLEEP_STAGES[ $row['stage'] ?? '' ] ?? null;
		if( $name === null || empty( $row['sleep_id'] ) || empty( $row['start_time'] ) || empty( $row['end_time'] ) ) {
			continue;
		}
		try {
			$minutes = ( ( new \DateTime( $row['end_time'], $tz ) )->getTimestamp() - ( new \DateTime( $row['start_time'], $tz ) )->getTimestamp() ) / 60;
		} catch( \Exception $e ) {
			continue;
		}
		$s =& $sessions[ $row['sleep_id'] ];
		$s ??= [ 'awake' => 0.0, 'light' => 0.0, 'deep' => 0.0, 'rem' => 0.0, 'total' => 0.0 ];
		$s[$name]   += $minutes;
		$s['total'] += $minutes;
		unset( $s );
	}
	return $sessions;
}

/**
 * Store a SLEEP xref row for one session. Inserts unless one already exists for
 * this exact content_id + start_date; an existing UNSCORED row (empty xkey) is
 * updated in place when this call brings a score, and nothing else is overwritten.
 * start_date carries the session's own start timestamp; entry_date is left to
 * LibertyXref's own default (when the row was created).
 *
 * @param  int   $pContentId  The day's HealthDay content_id.
 * @param  int   $pTimestamp  Unix timestamp of the session start (UTC).
 * @param  ?float $pScore     null for an unscored session
 * @param  float $pDurationMinutes
 * @param  array $pDetail          ['efficiency'=>..] plus the stage minutes when staged
 * @return string 'created', 'updated' (an unscored row got its score, or a scored one its stage minutes) or 'skipped' (already there).
 */
function healthStoreSleep( int $pContentId, int $pTimestamp, ?float $pScore, float $pDurationMinutes, array $pDetail ): string {
	global $gBitDb;
	$values = [
		'xkey'     => $pScore === null ? '' : (string)$pScore,
		'xkey_ext' => (string)$pDurationMinutes,
		'edit'     => json_encode( $pDetail ),
	];
	$existing = $gBitDb->getRow(
		"SELECT `xref_id`, `xkey`, `xkey_ext`, `data` FROM `".BIT_DB_PREFIX."liberty_xref` WHERE `content_id` = ? AND `item` = 'SLEEP' AND `start_date` = ?",
		[ $pContentId, $pTimestamp ]
	);
	if( !$existing ) {
		return LibertyContent::insertXrefReadingIfNew( $pContentId, 'SLEEP', $pTimestamp, $values ) ? 'created' : 'skipped';
	}
	if( $pScore !== null && trim( (string)$existing['xkey'] ) === '' ) {
		$hash = array_merge( $values, [ 'xref_id' => (int)$existing['xref_id'], 'content_id' => $pContentId, 'item' => 'SLEEP', 'start_date' => $pTimestamp ] );
		$xref = new LibertyXref();
		return $xref->store( $hash ) ? 'updated' : 'skipped';
	}
	// A scored night keeps its score and duration; it only gains stage minutes it did not have yet.
	if( isset( $pDetail['awake_min'] ) && !str_contains( (string)$existing['data'], 'awake_min' ) ) {
		$old  = json_decode( (string)$existing['data'], true ) ?: [];
		$hash = [ 'xref_id' => (int)$existing['xref_id'], 'content_id' => $pContentId, 'item' => 'SLEEP', 'start_date' => $pTimestamp,
			'xkey' => (string)$existing['xkey'], 'xkey_ext' => (string)$existing['xkey_ext'], 'edit' => json_encode( $old + $pDetail ) ];
		$xref = new LibertyXref();
		return $xref->store( $hash ) ? 'updated' : 'skipped';
	}
	return 'skipped';
}

/**
 * Run the full sleep import.
 *
 * @param  string $pCsvFile
 * @param  ?string $pStageCsv  com.samsung.health.sleep_stage.<date>.csv, to keep unscored nights
 * @return array{created:int,skipped:int,unscored:int,updated:int,errors:string[]}
 */
function healthImportSleep( string $pCsvFile, ?string $pStageCsv = null ): array {
	$result = [ 'created' => 0, 'skipped' => 0, 'unscored' => 0, 'updated' => 0, 'errors' => [] ];
	$stages = healthLoadSleepStages( $pStageCsv );

	if( !is_readable( $pCsvFile ) ) {
		$result['errors'][] = "Can't read $pCsvFile";
		return $result;
	}

	$tz = new \DateTimeZone( 'UTC' );

	foreach( healthParseSamsungCsv( $pCsvFile ) as $rowNum => $row ) {
		$startStr = $row['com.samsung.health.sleep.start_time'] ?? '';
		if( !$startStr ) {
			$result['errors'][] = "Row $rowNum: no start_time";
			continue;
		}
		try {
			$start = new \DateTime( $startStr, $tz );
		} catch( \Exception $e ) {
			$result['errors'][] = "Row $rowNum: unparseable start_time '$startStr'";
			continue;
		}

		$score    = (float)( $row['sleep_score'] ?? 0 );
		$duration = (float)( $row['sleep_duration'] ?? 0 );
		$detail   = [];
		if( !empty( $row['efficiency'] ) ) {
			$detail['efficiency'] = round( (float)$row['efficiency'], 1 );
		}

		if( $score <= 0 ) {
			$staged = $stages[ $row['com.samsung.health.sleep.datauuid'] ?? '' ] ?? null;
			if( !$staged || $staged['total'] <= 0 ) {
				$result['errors'][] = "Row $rowNum: no sleep_score";
				continue;
			}
			$score    = null;
			// Bed to wake, awake time included - the figure Samsung gives as sleep_duration on a scored night.
			// The stages can stop short of the session's end (a nap staged for 19 of its 62 minutes), so they only
			// stand in when there is no usable end_time.
			$duration = round( $staged['total'], 1 );
			try {
				$spanEnd = new \DateTime( $row['com.samsung.health.sleep.end_time'] ?? '', $tz );
				$span    = ( $spanEnd->getTimestamp() - $start->getTimestamp() ) / 60;
				if( $span > $duration ) {
					$duration = round( $span, 1 );
				}
			} catch( \Exception $e ) {
			}
			$detail += [ 'scored' => false ];
		} else {
			$staged = $stages[ $row['com.samsung.health.sleep.datauuid'] ?? '' ] ?? null;
		}
		if( $staged && $staged['total'] > 0 ) {
			$detail += array_map( fn( $m ) => round( $m, 1 ), [
				'awake_min' => $staged['awake'], 'light_min' => $staged['light'], 'deep_min' => $staged['deep'], 'rem_min' => $staged['rem'],
			] );
		}

		$date = $start->format( 'Y-m-d' );
		$day  = HealthDay::findOrCreate( $date );
		$outcome = healthStoreSleep( $day->mContentId, $start->getTimestamp(), $score, $duration, $detail );
		if( $outcome === 'skipped' ) {
			$result['skipped']++;
		} else {
			$result['created'] += $outcome === 'created' ? 1 : 0;
			$result['updated'] += $outcome === 'updated' ? 1 : 0;
			$result['unscored'] += $score === null ? 1 : 0;
		}
	}

	return $result;
}
