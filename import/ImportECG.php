<?php
/**
 * Import ECG xref rows from Samsung Health's ECG export.
 *
 * Expects `com.samsung.health.ecg.<date>.csv` in HEALTH_IMPORT_PATH (storage/health/). One row
 * per recording (a 30 second ECG from the Samsung Health Monitor app), including the failed ones.
 *
 * **Two CSV rows can describe one recording.** Samsung writes one row carrying the PDF reference
 * (`data_mime` application/pdf, no classification) and another carrying the classification, each
 * with its own `datauuid` and the same `start_time`. They are merged by `start_time`: the
 * classified row supplies the result and heart rates, the PDF row the `pdf` file reference.
 *
 * `xkey` = the result as text (see HEALTH_ECG_RESULTS), `xkey_ext` = average heart rate in bpm
 * (empty when the recording failed and Samsung gave 0), `data` = json `{classification, min_hr,
 * max_hr, symptoms, sample_count, sample_frequency, ecg_version, utc_offset, pdf}`; keys with no
 * value are left out.
 *
 * **Classification codes.** 0 Poor recording, 1 Sinus rhythm, 2 Atrial fibrillation and 3
 * Inconclusive were confirmed against the text of the PDFs the app exports. 4 is a later app
 * version's (ecg_version 1.3) own kind of Inconclusive: a recording with a real pulse, which a
 * Poor one never has, listed by the app as Inconclusive. The raw code is always kept in `data`;
 * a code not in HEALTH_ECG_RESULTS is stored as "Code n". Symptom codes are stored raw.
 *
 * **The day is the local calendar date.** `start_time` is UTC, as in every other Samsung CSV here,
 * and `time_offset` ("UTC+0100") gives the local clock the PDF shows, so a recording just after
 * midnight in summer files under the new local day. `start_date` holds the UTC timestamp.
 *
 * An existing row (same day, same start_date) is left alone, so the import is safe to re-run.
 *
 * @package health
 */

require_once __DIR__.'/ImportPulse.php'; // healthParseSamsungCsv(), healthFindLatestSamsungCsv()

use Bitweaver\Health\HealthDay;
use Bitweaver\Liberty\LibertyContent;

/** Confirmed classification codes; any other code is shown as "Code n". */
const HEALTH_ECG_RESULTS = [ '0' => 'Poor recording', '1' => 'Sinus rhythm', '2' => 'Atrial fibrillation', '3' => 'Inconclusive', '4' => 'Inconclusive' ];

/**
 * Seconds east of UTC from Samsung's "UTC+0100" / "UTC-0330" time_offset.
 *
 * @param  string $pOffset
 * @return int  0 when the value is missing or not in that form.
 */
function healthEcgOffsetSeconds( string $pOffset ): int {
	if( preg_match( '/^UTC([+-])(\d{2}):?(\d{2})$/', trim( $pOffset ), $m ) ) {
		return ( $m[1] === '-' ? -1 : 1 ) * ( (int)$m[2] * 3600 + (int)$m[3] * 60 );
	}
	return 0;
}

/**
 * Run the ECG import.
 *
 * @param  string $pCsvFile
 * @return array{created:int,skipped:int,failed:int,errors:string[]}  failed = recordings Samsung classed as poor (still stored).
 */
function healthImportECG( string $pCsvFile ): array {
	$result = [ 'created' => 0, 'skipped' => 0, 'failed' => 0, 'errors' => [] ];
	if( !is_readable( $pCsvFile ) ) {
		$result['errors'][] = "Can't read $pCsvFile";
		return $result;
	}

	// Merge the one or two rows of each recording, keyed by start_time.
	$recordings = [];
	foreach( healthParseSamsungCsv( $pCsvFile ) as $rowNum => $raw ) {
		$row = [];
		foreach( $raw as $name => $value ) {
			$row[ substr( strrchr( '.'.$name, '.' ), 1 ) ] = $value; // drop the "com.samsung.health.ecg." prefix when present
		}
		$start = trim( $row['start_time'] ?? '' );
		if( $start === '' ) {
			$result['errors'][] = "Row $rowNum: no start_time";
			continue;
		}
		$rec =& $recordings[$start];
		$rec ??= [ 'class' => '', 'row' => null, 'pdf' => '' ];
		if( ( $row['classification'] ?? '' ) !== '' ) {
			$rec['class'] = $row['classification'];
			$rec['row']   = $row;
		} elseif( $rec['row'] === null ) {
			$rec['row'] = $row;
		}
		if( ( $row['data_mime'] ?? '' ) === 'application/pdf' && !empty( $row['data'] ) ) {
			$rec['pdf'] = $row['data'];
		}
		unset( $rec );
	}

	ksort( $recordings );
	foreach( $recordings as $startStr => $rec ) {
		$row = $rec['row'];
		try {
			$start = new \DateTime( $startStr, new \DateTimeZone( 'UTC' ) );
		} catch( \Exception $e ) {
			$result['errors'][] = "Unparseable start_time '$startStr'";
			continue;
		}
		$offset = healthEcgOffsetSeconds( $row['time_offset'] ?? '' );
		$date   = gmdate( 'Y-m-d', $start->getTimestamp() + $offset );

		$code   = $rec['class'];
		$result_label = $code === '' ? 'Unclassified' : ( HEALTH_ECG_RESULTS[$code] ?? 'Code '.$code );
		$avg    = (float)( $row['mean_heart_rate'] ?? 0 );

		$symptoms = json_decode( (string)( $row['symptoms'] ?? '' ), true );
		$detail = array_filter( [
			'classification'   => $code === '' ? null : (int)$code,
			'min_hr'           => (float)( $row['min_heart_rate'] ?? 0 ) > 0 ? round( (float)$row['min_heart_rate'] ) : null,
			'max_hr'           => (float)( $row['max_heart_rate'] ?? 0 ) > 0 ? round( (float)$row['max_heart_rate'] ) : null,
			'symptoms'         => is_array( $symptoms ) && $symptoms ? $symptoms : null,
			'sample_count'     => ( $row['sample_count'] ?? '' ) !== '' ? (int)$row['sample_count'] : null,
			'sample_frequency' => ( $row['sample_frequency'] ?? '' ) !== '' ? (int)$row['sample_frequency'] : null,
			'ecg_version'      => ( $row['ecg_version'] ?? '' ) !== '' ? $row['ecg_version'] : null,
			'utc_offset'       => $offset,
			'pdf'              => $rec['pdf'] !== '' ? $rec['pdf'] : null,
		], fn( $v ) => $v !== null );

		$day = HealthDay::findOrCreate( $date );
		$stored = LibertyContent::insertXrefReadingIfNew( $day->mContentId, 'ECG', $start->getTimestamp(), [
			'xkey'     => $result_label,
			'xkey_ext' => $avg > 0 ? (string)round( $avg ) : '',
			'edit'     => json_encode( $detail ),
		] );
		if( $stored ) {
			$result['created']++;
			$result['failed'] += $code === '0' ? 1 : 0;
		} else {
			$result['skipped']++;
		}
	}
	return $result;
}
