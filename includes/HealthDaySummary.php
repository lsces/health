<?php
/**
 * Day-summary "headline" values, computed at query time rather than
 * stored - see health/MANUAL.md's Content model section for why (every
 * item is multiple=1, read-only, raw-per-reading rows; picking/reducing to
 * a single day figure is deliberately a display concern, not an import-time
 * ETL step). Each function takes a HealthDay content_id and returns
 * whatever single representative figure(s) make sense for that item, or
 * null if there's no data that day.
 *
 * @package health
 */

namespace Bitweaver\Health;

use Bitweaver\Liberty\LibertyContent;

// Same guard as HealthDay.php's own - this file is require_once'd directly by
// report_bp_detail.php/report_range.php without HealthDay.php ever loading
// first (neither references the class), so the constant can't be relied on
// to already exist.
defined( 'HEALTHDAY_CONTENT_TYPE_GUID' ) || define( 'HEALTHDAY_CONTENT_TYPE_GUID', 'healthday' );

// Fewest 1-minute pulse readings a day needs before healthDayExerciseEstimate() will estimate from it.
defined( 'HEALTH_EXERCISE_ESTIMATE_MIN_MINUTES' ) || define( 'HEALTH_EXERCISE_ESTIMATE_MIN_MINUTES', 1000 );


/**
 * WT day-summary: the lowest AM (before noon, Europe/London local) weight
 * reading, preferring one with a successful body-composition scan over one
 * without - per MANUAL.md's documented rule. AM/PM is checked in PHP
 * against the local zone, not a raw UTC hour cutoff, since start_date is
 * stored as a UTC instant and a GMT/BST shift can move a reading either
 * side of noon in one but not the other.
 *
 * @return array{weight:float,bmi:float,body_comp:array,start_date:string}|null
 */
function healthDaySummaryWT( int $pContentId ): ?array {
	global $gBitDb;
	$rows = $gBitDb->getAll(
		"SELECT `xkey`, `xkey_ext`, `data`, `start_date` FROM `".BIT_DB_PREFIX."liberty_xref`
			WHERE `content_id` = ? AND `item` = 'WT' ORDER BY `xkey` ASC",
		[ $pContentId ]
	);
	if( !$rows ) {
		return null;
	}

	global $gBitUser;
	$tz = $gBitUser->getUserTimezone();
	$amRows = [];
	foreach( $rows as $row ) {
		$local = ( new \DateTime( '@'.$row['start_date'] ) )->setTimezone( $tz );
		if( (int)$local->format( 'H' ) < 12 ) {
			$amRows[] = $row;
		}
	}
	if( !$amRows ) {
		return null; // no AM reading this day
	}

	// already sorted lowest-weight-first; prefer the first with real body-comp data
	foreach( $amRows as $row ) {
		$bodyComp = json_decode( (string)$row['data'], true ) ?: [];
		if( array_filter( $bodyComp ) ) {
			return [
				'weight'     => (float)$row['xkey'],
				'bmi'        => (float)$row['xkey_ext'],
				'body_comp'  => $bodyComp,
				'start_date' => $row['start_date'],
			];
		}
	}

	$row = $amRows[0];
	return [
		'weight'     => (float)$row['xkey'],
		'bmi'        => (float)$row['xkey_ext'],
		'body_comp'  => json_decode( (string)$row['data'], true ) ?: [],
		'start_date' => $row['start_date'],
	];
}

/**
 * BP day-summary: min/max/avg systolic, diastolic and pulse across every
 * reading that day - no AM/PM or source filtering, every BP reading
 * (HealthForYou + both Samsung sources) is already imported into the same
 * pool, see ImportBPSamsung.php's own docblock. Pulse lives in the `data`
 * json (not a plain column), so fetched raw and reduced in PHP rather than
 * via SQL aggregates - row counts per day are small (a handful), matching
 * the same all-rows-in-PHP approach healthDaySummaryWT() already uses.
 *
 * Also splits the day into three fixed local-time slots - pre-9AM
 * ('morning'), 9AM-4PM ('midday', normally sparse - the author's post-physio
 * readings are the main real case), post-4PM ('evening') - each reduced to
 * its own average, not a range (a slot's whole point is "one representative
 * figure for that part of the day", unlike the day-wide min/max which is
 * meant to show the real spread). A slot with no readings that day is null,
 * not zeroed - the caller decides whether to render it at all.
 *
 * @return array{systolic:array{avg:float,min:float,max:float},
 *               diastolic:array{avg:float,min:float,max:float},
 *               pulse:?array{avg:float,min:float,max:float},
 *               count:int,
 *               slots:array<string,?array{systolic:float,diastolic:float,pulse:?float,count:int}>}|null
 */
function healthDaySummaryBP( int $pContentId ): ?array {
	global $gBitDb;
	$rows = $gBitDb->getAll(
		"SELECT `xkey`, `xkey_ext`, `data`, `start_date` FROM `".BIT_DB_PREFIX."liberty_xref`
			WHERE `content_id` = ? AND `item` = 'BP'",
		[ $pContentId ]
	);
	if( !$rows ) {
		return null;
	}

	global $gBitUser;
	$tz = $gBitUser->getUserTimezone();
	$slotRows = [ 'morning' => [], 'midday' => [], 'evening' => [] ];
	$sys = [];
	$dia = [];
	$pulse = [];

	foreach( $rows as $row ) {
		$s = (float)$row['xkey'];
		$d = (float)$row['xkey_ext'];
		$detail = json_decode( (string)$row['data'], true ) ?: [];
		$p = isset( $detail['pulse'] ) && $detail['pulse'] !== '' ? (float)$detail['pulse'] : null;

		$sys[] = $s;
		$dia[] = $d;
		if( $p !== null ) {
			$pulse[] = $p;
		}

		$local = ( new \DateTime( '@'.$row['start_date'] ) )->setTimezone( $tz );
		$hour  = (int)$local->format( 'H' );
		$slot  = $hour < 9 ? 'morning' : ( $hour < 16 ? 'midday' : 'evening' );
		$slotRows[$slot][] = [ 'sys' => $s, 'dia' => $d, 'pulse' => $p, 'time' => $local->format( 'H:i' ) ];
	}

	$avg = fn( array $v ) => $v ? array_sum( $v ) / count( $v ) : null;

	$slots = [];
	foreach( $slotRows as $slot => $readings ) {
		if( !$readings ) {
			$slots[$slot] = null;
			continue;
		}
		$slotPulse = array_values( array_filter( array_column( $readings, 'pulse' ), fn( $v ) => $v !== null ) );
		$slots[$slot] = [
			'systolic'  => round( $avg( array_column( $readings, 'sys' ) ), 1 ),
			'diastolic' => round( $avg( array_column( $readings, 'dia' ) ), 1 ),
			'pulse'     => $slotPulse ? round( $avg( $slotPulse ), 1 ) : null,
			'count'     => count( $readings ),
			// Raw per-reading list (time/sys/dia/pulse) alongside the slot average above -
			// report_range.php only ever reads the averaged fields, report_bp_detail.php
			// uses this instead to show every reading rather than collapsing the slot.
			'readings'  => $readings,
		];
	}

	return [
		'systolic'  => [ 'avg' => round( $avg( $sys ), 1 ), 'min' => min( $sys ), 'max' => max( $sys ) ],
		'diastolic' => [ 'avg' => round( $avg( $dia ), 1 ), 'min' => min( $dia ), 'max' => max( $dia ) ],
		'pulse'     => $pulse ? [ 'avg' => round( $avg( $pulse ), 1 ), 'min' => min( $pulse ), 'max' => max( $pulse ) ] : null,
		'count'     => count( $rows ),
		'slots'     => $slots,
	];
}

/**
 * BP average across every reading between two dates (inclusive), not
 * per-day - what a doctor actually asks for is "average BP for the
 * week", not a daily breakdown. Deliberately a straight mean over
 * however many raw readings actually exist in the range, not divided by
 * an assumed reading count (2/day, 14/week) - most historical weeks
 * won't have a full set, and a plain average already handles a partial
 * week correctly without special-casing it. `count` is returned
 * specifically so the caller can show how many readings the average is
 * actually based on, e.g. "8 readings" rather than implying a full week.
 *
 * @param  string $pFrom  ISO date, inclusive.
 * @param  string $pTo    ISO date, inclusive.
 * @return array{systolic:float,diastolic:float,pulse:?float,count:int}|null
 */
function healthRangeSummaryBP( string $pFrom, string $pTo ): ?array {
	global $gBitDb;
	$rows = $gBitDb->getAll(
		"SELECT x.`xkey`, x.`xkey_ext`, x.`data` FROM `".BIT_DB_PREFIX."liberty_xref` x
			JOIN `".BIT_DB_PREFIX."liberty_content` lc ON ( lc.`content_id` = x.`content_id` )
			WHERE lc.`content_type_guid` = 'healthday' AND x.`item` = 'BP'
			  AND lc.`title` BETWEEN ? AND ?",
		[ $pFrom, $pTo ]
	);
	if( !$rows ) {
		return null;
	}

	$sys = $dia = $pulse = [];
	foreach( $rows as $row ) {
		$sys[] = (float)$row['xkey'];
		$dia[] = (float)$row['xkey_ext'];
		$detail = json_decode( (string)$row['data'], true ) ?: [];
		if( isset( $detail['pulse'] ) && $detail['pulse'] !== '' ) {
			$pulse[] = (float)$detail['pulse'];
		}
	}
	$avg = fn( array $v ) => array_sum( $v ) / count( $v );

	return [
		'systolic'  => round( $avg( $sys ), 1 ),
		'diastolic' => round( $avg( $dia ), 1 ),
		'pulse'     => $pulse ? round( $avg( $pulse ), 1 ) : null,
		'count'     => count( $rows ),
	];
}

/**
 * "12" not "12.0"/"12.3400" - one decimal place, trailing zeros (and a
 * trailing bare dot) trimmed off. Shared by every formatter below that
 * needs a single figure displayed, not just healthFormatRange()'s ranges.
 */
function healthFormatNumber( float $pVal ): string {
	return rtrim( rtrim( number_format( $pVal, 1 ), '0' ), '.' );
}

/**
 * "12" if $pMin/$pMax are equal (a single reading, or a slot average - no
 * real range to show), else "12–18" - shared formatting for BP's day-wide
 * range and used wherever else a min/max pair needs the same collapse-if-
 * equal treatment.
 */
function healthFormatRange( float $pMin, float $pMax ): string {
	$fmtMin = healthFormatNumber( $pMin );
	$fmtMax = healthFormatNumber( $pMax );
	return $fmtMin === $fmtMax ? $fmtMin : "$fmtMin\u{2013}$fmtMax";
}

/**
 * "6h 32m" (or "32m" under an hour) - not meant to be precise, just
 * readable; see healthFormatSleepLine()'s own docblock for why an
 * imprecise summed duration is good enough here.
 */
function healthFormatDuration( float $pMinutes ): string {
	$mins = (int)round( $pMinutes );
	$h = intdiv( $mins, 60 );
	$m = $mins % 60;
	return $h > 0 ? sprintf( '%dh %dm', $h, $m ) : sprintf( '%dm', $m );
}

/**
 * "132/84 (68)" or "125–140/78–92 (60–75)" - one BP line covering systolic/
 * diastolic (+ pulse if present), built from either healthDaySummaryBP()'s
 * top-level min/max (a real range across the day) or one of its per-slot
 * averages (single figures, passed as $pMin===$pMax so healthFormatRange()
 * collapses to one number) - same renderer, two calling shapes.
 */
function healthFormatBPLine( float $pSysMin, float $pSysMax, float $pDiaMin, float $pDiaMax, ?float $pPulseMin = null, ?float $pPulseMax = null ): string {
	$line = healthFormatRange( $pSysMin, $pSysMax ).'/'.healthFormatRange( $pDiaMin, $pDiaMax );
	if( $pPulseMin !== null && $pPulseMax !== null ) {
		$line .= ' ('.healthFormatRange( $pPulseMin, $pPulseMax ).')';
	}
	return $line;
}

/**
 * PULSE day-summary: true day min/max from RAISEDHR's own cached figure
 * (see HealthDay::getDayCellHtml()'s docblock — computed once at rebuild
 * time from the real underlying HR trace, cheaper and more accurate than
 * re-deriving from PULSE's own half-hour slot xkey_ext ranges, which would
 * only ever show a slot's smoothed range, not the day's true spikes/dips).
 * Average is a plain mean of PULSE's own half-hour slot averages (`xkey`)
 * for the day — a coarser figure than a true reading-level mean would be,
 * but consistent with every other summary function's "cheap query-time
 * reduction over the day's own rows" approach, and RAISEDHR doesn't carry
 * an average of its own to reuse. Returns null only if there's neither a
 * RAISEDHR range nor any PULSE slots that day.
 *
 * @return array{avg:?float,min:?float,max:?float}|null
 */
function healthDaySummaryPulse( int $pContentId ): ?array {
	global $gBitDb;

	$raisedHrData = LibertyContent::lookupXrefByItem( $pContentId, 'RAISEDHR', HEALTHDAY_CONTENT_TYPE_GUID )['data'] ?? null;
	$raisedHr = $raisedHrData ? json_decode( (string)$raisedHrData, true ) : null;
	$min = isset( $raisedHr['hr_min'] ) ? (float)$raisedHr['hr_min'] : null;
	$max = isset( $raisedHr['hr_max'] ) ? (float)$raisedHr['hr_max'] : null;

	$avg = $gBitDb->getOne(
		"SELECT AVG(CAST(`xkey` AS DOUBLE PRECISION)) FROM `".BIT_DB_PREFIX."liberty_xref`
			WHERE `content_id` = ? AND `item` = 'PULSE'",
		[ $pContentId ]
	);
	$avg = $avg !== null ? round( (float)$avg, 1 ) : null;

	if( $min === null && $max === null && $avg === null ) {
		return null;
	}
	return [ 'avg' => $avg, 'min' => $min, 'max' => $max ];
}

/**
 * HRV day-summary: average sdnn/rmssd across every half-hour slot that
 * day. Only meaningful once PULSE-style HRV slots exist for the day - see
 * ImportHRV.php.
 *
 * @return array{sdnn_avg:float,rmssd_avg:float,slot_count:int}|null
 */
function healthDaySummaryHRV( int $pContentId ): ?array {
	global $gBitDb;
	$row = $gBitDb->getRow(
		"SELECT
			AVG(CAST(`xkey` AS DOUBLE PRECISION))     AS sdnn_avg,
			AVG(CAST(`xkey_ext` AS DOUBLE PRECISION)) AS rmssd_avg,
			COUNT(*) AS n
		 FROM `".BIT_DB_PREFIX."liberty_xref` WHERE `content_id` = ? AND `item` = 'HRV'",
		[ $pContentId ]
	);
	if( !$row || !$row['n'] ) {
		return null;
	}

	return [
		'sdnn_avg'   => round( (float)$row['sdnn_avg'], 1 ),
		'rmssd_avg'  => round( (float)$row['rmssd_avg'], 1 ),
		'slot_count' => (int)$row['n'],
	];
}

/**
 * "Score: 78, Duration: 6h 32m (2 sessions)" - the Summary tab's Sleep
 * line. Score comes from ENERGY's own `sleep_score` (vitality_score's
 * composite figure), NOT a pick/blend of SLEEP's own per-session scores -
 * the author's own call: the SLEEP item's sessions record different, sometimes
 * overlapping periods through the night and their scores "aren't totally
 * reliable" as a single day figure. Duration IS still built from the real
 * SLEEP sessions though - summed across however many exist that day, even
 * though summing overlapping/adjacent sessions isn't strictly accurate
 * either - the author's own explicit acceptance ("even if it isn't accurate")
 * of a rough duration over no duration at all. Returns null if there's
 * neither an ENERGY sleep_score nor any SLEEP session that day.
 */
function healthFormatSleepLine( ?float $pSleepScore, array $pSleepSessions ): ?string {
	$parts = [];
	if( $pSleepScore !== null ) {
		$parts[] = 'Score: '.healthFormatNumber( $pSleepScore );
	}
	if( $pSleepSessions ) {
		$totalMinutes = array_sum( array_column( $pSleepSessions, 'duration_minutes' ) );
		$n = count( $pSleepSessions );
		$parts[] = 'Duration: '.healthFormatDuration( $totalMinutes ).' ('.$n.' '.( $n === 1 ? 'session' : 'sessions' ).')';
	}
	return $parts ? implode( ', ', $parts ) : null;
}

/**
 * The HealthDay next to this one: `$pModifier` is a DateTime modifier such as
 * '-1 day' or '+1 day'. Returns this day's own date title ('' when it is not
 * a date) and the neighbour's content_id, null when that day has no item.
 *
 * @return array{title:string,content_id:?int}
 */
function healthAdjacentDay( int $pContentId, string $pModifier ): array {
	global $gBitDb;
	$title = (string)$gBitDb->getOne( "SELECT `title` FROM `".BIT_DB_PREFIX."liberty_content` WHERE `content_id` = ?", [ $pContentId ] );
	if( !preg_match( '/^\d{4}-\d{2}-\d{2}$/', $title ) ) {
		return [ 'title' => '', 'content_id' => null ];
	}
	$id = $gBitDb->getOne(
		"SELECT `content_id` FROM `".BIT_DB_PREFIX."liberty_content` WHERE `content_type_guid` = ? AND `title` = ?",
		[ HEALTHDAY_CONTENT_TYPE_GUID, ( new \DateTime( $title ) )->modify( $pModifier )->format( 'Y-m-d' ) ]
	);
	return [ 'title' => $title, 'content_id' => $id ? (int)$id : null ];
}

/**
 * Sessions of an overnight item (SLEEP, OXIDESAT) filed by the day they
 * END, which is the day the person woke up: the rows are stored on the day
 * a session starts, so a night that starts in the evening is read from the
 * previous day's item and a session that starts after midnight stays where
 * it is. $pMinutes returns a row's length in minutes from its own figures;
 * a row without one counts as ending when it starts. Archived rows are left
 * out. Day boundaries are in the viewing user's timezone.
 *
 * @param  callable $pMinutes  fn( array $row, array $detail ): float
 * @return array<int, array{start_date:int,xkey:string,xkey_ext:string,detail:array}>  by start time
 */
function healthDayWakeRows( int $pContentId, string $pItem, callable $pMinutes ): array {
	global $gBitDb, $gBitUser;
	$prev    = healthAdjacentDay( $pContentId, '-1 day' );
	$title   = $prev['title'];
	$prevId  = $prev['content_id'];
	if( $title === '' ) {
		return [];
	}
	$ids  = $prevId ? [ $pContentId, (int)$prevId ] : [ $pContentId ];
	$rows = $gBitDb->getAll(
		"SELECT `start_date`, `xkey`, `xkey_ext`, `data` FROM `".BIT_DB_PREFIX."liberty_xref`
			WHERE `content_id` IN (".implode( ',', array_fill( 0, count( $ids ), '?' ) ).") AND `item` = ? AND `end_date` IS NULL
			ORDER BY `start_date`",
		[ ...$ids, $pItem ]
	);
	$tz  = $gBitUser->getUserTimezone();
	$out = [];
	foreach( $rows as $row ) {
		$detail = json_decode( (string)$row['data'], true ) ?: [];
		$end    = (int)$row['start_date'] + (int)round( 60 * $pMinutes( $row, $detail ) );
		if( ( new \DateTime( '@'.$end ) )->setTimezone( $tz )->format( 'Y-m-d' ) === $title ) {
			$out[] = [ 'start_date' => (int)$row['start_date'], 'xkey' => $row['xkey'], 'xkey_ext' => $row['xkey_ext'], 'detail' => $detail ];
		}
	}
	return $out;
}

/**
 * SLEEP day-summary: every session that day, since a night can genuinely
 * have several (see ImportSleep.php's own docblock) - picking/aggregating
 * a single headline figure from multiple real sessions is a display
 * decision, not made here (see healthFormatSleepLine() for the Summary
 * tab's own reduction, which uses ENERGY's score instead of these anyway).
 * Returns every session's own score/duration/efficiency, longest-duration
 * first.
 *
 * @return array<int, array{score:float,duration_minutes:float,efficiency:?float}>
 */
function healthDaySummarySleep( int $pContentId ): array {
	$rows = healthDayWakeRows( $pContentId, 'SLEEP', fn( $row ) => (float)$row['xkey_ext'] );
	$sessions = [];
	foreach( $rows as $row ) {
		$sessions[] = [
			'score'            => (float)$row['xkey'],
			'duration_minutes' => (float)$row['xkey_ext'],
			'efficiency'       => isset( $row['detail']['efficiency'] ) ? (float)$row['detail']['efficiency'] : null,
		];
	}
	usort( $sessions, fn( $a, $b ) => $b['duration_minutes'] <=> $a['duration_minutes'] );
	return $sessions;
}

/**
 * "Moderate-to-vigorous: 3.6 min at 97.5 bpm" - Samsung's moderate-to-
 * vigorous exercise time and the heart rate during it, from an ENERGY row's
 * own detail. That row describes the day BEFORE its date (see
 * ImportEnergy.php), so the caller passes the NEXT day's row for the day it
 * is showing. Its `max_hr` is a fixed zone limit (149, 150 for part of the
 * year), not the day's highest pulse, so it is not shown. Null when the row
 * carries no exercise figures.
 */
function healthFormatExerciseLine( array $pDetail, bool $pEstimate = false ): ?string {
	if( !isset( $pDetail['mvpa_time_mins'] ) ) {
		return null;
	}
	return 'Moderate-to-vigorous'.( $pEstimate ? ' (est.)' : '' ).': '.healthFormatNumber( (float)$pDetail['mvpa_time_mins'] ).' min'
		.( isset( $pDetail['mvpa_hr'] ) && (float)$pDetail['mvpa_time_mins'] > 0 ? ' at '.healthFormatNumber( (float)$pDetail['mvpa_hr'] ).' bpm' : '' );
}

/**
 * Moderate-to-vigorous time worked out from the day's own 1-minute pulse
 * (the `background` bins stored in the PULSE slots; the per-second samples of
 * a recorded exercise session are not minutes and are left out): the minutes at or above 64% of the
 * max heart rate, and their average pulse. Samsung does not say how it
 * counts; against the 104 days where both exist this agreed to within about
 * 2.6 minutes on average and about 1 bpm on the heart rate, so it is an
 * estimate, used only where Samsung's own figure is missing. Null when the
 * day has fewer than HEALTH_EXERCISE_ESTIMATE_MIN_MINUTES minutes of pulse
 * (the validation used days with at least that many).
 *
 * @return array{mvpa_time_mins:float,mvpa_hr:float}|null
 */
function healthDayExerciseEstimate( int $pContentId, int $pMaxHr ): ?array {
	global $gBitDb;
	$rows = $gBitDb->getCol(
		"SELECT `data` FROM `".BIT_DB_PREFIX."liberty_xref` WHERE `content_id` = ? AND `item` = 'PULSE' AND `end_date` IS NULL",
		[ $pContentId ]
	);
	$threshold = 0.64 * $pMaxHr;
	$minutes   = [];
	$recorded  = [];
	foreach( $rows as $json ) {
		foreach( json_decode( (string)$json, true ) ?: [] as $bin ) {
			if( ( $bin['source'] ?? 'background' ) !== 'background' || !isset( $bin['start_time'], $bin['heart_rate'] ) ) {
				continue;
			}
			$recorded[ $bin['start_time'] ] = true;
			if( (float)$bin['heart_rate'] >= $threshold ) {
				$minutes[ $bin['start_time'] ] = (float)$bin['heart_rate'];
			}
		}
	}
	if( count( $recorded ) < HEALTH_EXERCISE_ESTIMATE_MIN_MINUTES ) {
		return null;
	}
	return [
		'mvpa_time_mins' => (float)count( $minutes ),
		'mvpa_hr'        => $minutes ? round( array_sum( $minutes ) / count( $minutes ), 1 ) : 0.0,
	];
}

/**
 * The exercise figures for a day: Samsung's own from the next day's ENERGY
 * row, or, when that day exists but has no energy score (a morning the
 * watch's sleep analysis did not run), an estimate from the day's own pulse
 * (see healthDayExerciseEstimate()). Null for the latest day, whose next day
 * does not exist yet, and for a day with too little pulse to estimate.
 *
 * @return array{mvpa_time_mins:float,mvpa_hr:?float,estimate:bool}|null
 */
function healthDaySummaryExerciseFigures( int $pContentId ): ?array {
	global $gBitDb;
	$next = healthAdjacentDay( $pContentId, '+1 day' )['content_id'];
	if( !$next ) {
		return null;
	}
	$row = LibertyContent::lookupXrefByItem( $next, 'ENERGY', HEALTHDAY_CONTENT_TYPE_GUID );
	$detail = $row ? ( json_decode( (string)$row['data'], true ) ?: [] ) : [];
	if( isset( $detail['mvpa_time_mins'] ) ) {
		return [ 'mvpa_time_mins' => (float)$detail['mvpa_time_mins'], 'mvpa_hr' => isset( $detail['mvpa_hr'] ) ? (float)$detail['mvpa_hr'] : null, 'estimate' => false ];
	}
	$latest = $gBitDb->getOne(
		"SELECT `data` FROM `".BIT_DB_PREFIX."liberty_xref` WHERE `item` = 'ENERGY' AND `end_date` IS NULL AND `data` LIKE '%\"max_hr\"%' ORDER BY `start_date` DESC"
	);
	$maxHr = (int)round( (float)( ( json_decode( (string)$latest, true ) ?: [] )['max_hr'] ?? 0 ) );
	$estimate = $maxHr > 0 ? healthDayExerciseEstimate( $pContentId, $maxHr ) : null;
	return $estimate ? $estimate + [ 'estimate' => true ] : null;
}

/**
 * The Summary tab's exercise part for a day, "Moderate-to-vigorous: 3.6 min
 * at 97.5 bpm" ("(est.)" after the label for an estimate), or null.
 */
function healthDaySummaryExercise( int $pContentId ): ?string {
	$figures = healthDaySummaryExerciseFigures( $pContentId );
	return $figures ? healthFormatExerciseLine( $figures, $figures['estimate'] ) : null;
}

/**
 * ENERGY day-summary: already one row per day at import time (see
 * ImportEnergy.php), so this is just a plain fetch, no reduction needed.
 * Its four figures cover the Summary tab's best answer for four different
 * rows, not just its own "Energy" line (the author's own framing, 2026-08-24):
 * `total_score` is Energy, `shrv_value` is HRV, and `detail`'s
 * `sleep_score`/`activity_score` feed the Sleep/Steps lines respectively
 * (see healthFormatSleepLine()/healthFormatStepsLine()) - ENERGY turns out
 * to be the richest single source for day-level headline figures, even for
 * items that also have their own dedicated xref item.
 *
 * @return array{total_score:float,shrv_value:float,detail:array}|null
 */
function healthDaySummaryEnergy( int $pContentId ): ?array {
	$row = LibertyContent::lookupXrefByItem( $pContentId, 'ENERGY', HEALTHDAY_CONTENT_TYPE_GUID );
	if( !$row ) {
		return null;
	}

	return [
		'total_score' => (float)$row['xkey'],
		'shrv_value'  => (float)$row['xkey_ext'],
		'detail'      => json_decode( (string)$row['data'], true ) ?: [],
	];
}

/**
 * STEPS day-summary: already one row per day at import time (see
 * ImportSteps.php), so this is just a plain fetch, no reduction needed.
 *
 * @return array{count:int,active_mins:float,active_kcal:float}|null
 */
function healthDaySummarySteps( int $pContentId ): ?array {
	$row = LibertyContent::lookupXrefByItem( $pContentId, 'STEPS', HEALTHDAY_CONTENT_TYPE_GUID );
	if( !$row ) {
		return null;
	}
	$detail = json_decode( (string)$row['data'], true ) ?: [];

	return [
		'count'       => (int)$row['xkey'],
		'active_mins' => (float)$row['xkey_ext'],
		'active_kcal' => (float)( $detail['active_kcal'] ?? 0 ),
	];
}

/**
 * "Exrs: 8,321, 45m, 320K, 3.6m" - Calendar day-cell's compact exercise line:
 * count/active-mins/active-kcal, then the moderate-to-vigorous minutes (with
 * a "~" in front when they are an estimate, see
 * healthDaySummaryExerciseFigures()). No field labels beyond "Exrs:" -
 * "m"/"K" suffixed straight onto the number instead of "Mins:"/"Kcal:"
 * prefixes, specifically so the whole line fits on the cell's one remaining
 * row. Returns null (no line at all) if there's no STEPS row that day.
 */
function healthFormatStepsLineCompact( ?array $pSteps, ?array $pExercise = null ): ?string {
	if( !$pSteps ) {
		return null;
	}
	$line = 'Exrs: '.number_format( $pSteps['count'] ).', '.healthFormatNumber( $pSteps['active_mins'] ).'m, '.healthFormatNumber( $pSteps['active_kcal'] ).'K';
	if( $pExercise ) {
		$line .= ', '.( $pExercise['estimate'] ? '~' : '' ).healthFormatNumber( $pExercise['mvpa_time_mins'] ).'m';
	}
	return $line;
}

/**
 * "Count: 8321, Mins: 45, Kcal: 320, Moderate-to-vigorous: 3.6 min at 97.5 bpm,
 * Highest: 149 bpm" - Summary tab's fuller Exercise line: the day's own
 * step count, active minutes and active kcal, then the exercise part
 * (healthDaySummaryExercise(), from the next day's ENERGY row). Either half
 * can be missing - whichever parts exist are shown, nothing shown as zero.
 * Returns null if there's nothing at all to show. The Calendar day-cell uses
 * the more compact healthFormatStepsLineCompact() instead, not this one -
 * the two deliberately don't match once the tile got trimmed down.
 */
function healthFormatStepsLine( ?array $pSteps, ?string $pExercise = null ): ?string {
	$parts = [];
	if( $pSteps ) {
		$parts[] = 'Count: '.number_format( $pSteps['count'] );
		$parts[] = 'Mins: '.healthFormatNumber( $pSteps['active_mins'] );
		$parts[] = 'Kcal: '.healthFormatNumber( $pSteps['active_kcal'] );
	}
	if( $pExercise !== null ) {
		$parts[] = $pExercise;
	}
	return $parts ? implode( ', ', $parts ) : null;
}

/**
 * Length in minutes of one OXIDESAT detail slice, worked out from the row's
 * own `coverage_mins` and `sample_count`: about 1 for sessions up to
 * February 2026, about 10 (599 s) from March on. Null when the row carries
 * neither figure.
 */
function healthOxidesatSliceMinutes( array $pDetail ): ?float {
	if( empty( $pDetail['sample_count'] ) || !isset( $pDetail['coverage_mins'] ) ) {
		return null;
	}
	return (float)$pDetail['coverage_mins'] / (int)$pDetail['sample_count'];
}

/**
 * One OXIDESAT "below threshold" figure as the data really supports it:
 * a count of ten-minute windows out of those recorded ("5 of 50 windows"),
 * or whole minutes out of those recorded for the one-minute slices
 * ("58 of 310 min"). The stored value is the sum of the lengths of every
 * slice whose own minimum was under the threshold, so it is a whole number
 * of slices and never a true minute count for the ten-minute slices.
 * Rows without the slice figures fall back to the stored number.
 */
function healthFormatOxidesatBelow( $pStored, array $pDetail ): string {
	$slice = healthOxidesatSliceMinutes( $pDetail );
	if( $slice === null ) {
		return healthFormatNumber( (float)$pStored );
	}
	if( $slice >= 3 ) {
		return (int)round( (float)$pStored / $slice ).' of '.(int)$pDetail['sample_count'].' windows';
	}
	return (int)round( (float)$pStored ).' of '.(int)round( (float)$pDetail['coverage_mins'] ).' min';
}

/**
 * Oxygen lines for the Summary tab: one per watch session that ended on this
 * day (OXIDESAT, filed by wake-up day, see healthDayWakeRows(); the session average, lowest value and when, how much was under 90% and 85%,
 * how much of the session was recorded) and one per hand-taken reading
 * (OXI rows that are not the watch's own). Archived rows are left out.
 * Session times are in the viewing user's timezone; `low_time` is already
 * stored in local time.
 *
 * @return array{sessions:string[],spots:string[]}
 */
function healthDaySummaryOxygen( int $pContentId ): array {
	global $gBitDb, $gBitUser;
	$tz  = $gBitUser->getUserTimezone();
	$out = [ 'sessions' => [], 'spots' => [] ];

	$rows = healthDayWakeRows( $pContentId, 'OXIDESAT', fn( $row, $d ) => (float)( $d['session_mins'] ?? 0 ) );
	foreach( $rows as $row ) {
		$d     = $row['detail'];
		$start = ( new \DateTime( '@'.$row['start_date'] ) )->setTimezone( $tz );
		$end   = !empty( $d['session_mins'] ) ? ( clone $start )->modify( '+'.(int)round( (float)$d['session_mins'] ).' minutes' ) : null;
		$line  = $start->format( 'H:i' );
		if( $end ) {
			$line .= '-'.$end->format( 'H:i' );
		}
		$line .= ': ';
		$parts = [];
		if( isset( $d['spo2_avg'] ) ) {
			$parts[] = 'average '.healthFormatNumber( (float)$d['spo2_avg'] ).'%';
		}
		if( isset( $d['low_value'] ) ) {
			$parts[] = 'lowest '.healthFormatNumber( (float)$d['low_value'] ).'%'
				.( !empty( $d['low_time'] ) ? ' at '.substr( $d['low_time'], 11, 5 ) : '' );
		}
		$parts[] = ( (float)$row['xkey'] > 0 ? healthFormatOxidesatBelow( $row['xkey'], $d ) : 'none' ).' under 90%';
		if( (float)$row['xkey_ext'] > 0 ) {
			$parts[] = healthFormatOxidesatBelow( $row['xkey_ext'], $d ).' under 85%';
		}
		if( !empty( $d['session_mins'] ) && isset( $d['coverage_mins'] ) ) {
			$parts[] = (int)round( 100 * (float)$d['coverage_mins'] / (float)$d['session_mins'] ).'% recorded';
		}
		$out['sessions'][] = $line.implode( ', ', $parts );
	}

	$rows = $gBitDb->getAll(
		"SELECT `start_date`, `xkey`, `xkey_ext`, `data` FROM `".BIT_DB_PREFIX."liberty_xref`
			WHERE `content_id` = ? AND `item` = 'OXI' AND `end_date` IS NULL ORDER BY `start_date`",
		[ $pContentId ]
	);
	foreach( $rows as $row ) {
		$d = json_decode( (string)$row['data'], true ) ?: [];
		if( ( $d['source'] ?? '' ) === 'watch' ) {
			continue;
		}
		$time = ( new \DateTime( '@'.$row['start_date'] ) )->setTimezone( $tz )->format( 'H:i' );
		$out['spots'][] = $time.' '.healthFormatNumber( (float)$row['xkey'] ).'%'
			.( (float)$row['xkey_ext'] > 0 ? ', pulse '.healthFormatNumber( (float)$row['xkey_ext'] ) : '' );
	}
	return $out;
}
