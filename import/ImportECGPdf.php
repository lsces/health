<?php
/**
 * File Samsung Health Monitor ECG PDFs against the day's ECG rows.
 *
 * Expects the PDFs in `ecg_in/` under HEALTH_IMPORT_PATH (storage/health/ecg_in/); they are
 * only read, never moved or deleted. The app names its exports `HealthMonitor_ECG_MMDD_HHMM_nnnnn.pdf`
 * with the time the file was *exported*, so the name says nothing about the recording: the
 * recording time, result and average heart rate are read from page 1 ("Recorded on 09:04 am,
 * Jan 05, 2026", the result line, "Average heart rate: 60 bpm", on the user's own clock).
 *
 * **Each PDF becomes an ordinary fisheye item** (FisheyeImage, stored through fisheye's own
 * fisheye_store_upload()) titled by the real recording, in one gallery "ECG Recordings" that is
 * role-protected like the health rows (role 3, Registered), so liberty's normal access rules
 * apply: no storage path or download page of Health's own. The day's `ECG` row (ImportECG.php)
 * points at the item with `content_id` and `sha1` in its `data`, which is what the day view's
 * Extras tab lists.
 *
 * **Matching:** the row on that day whose start falls in the PDF's recording minute (two in one
 * minute: the one whose result agrees). No row, as for every recording after the last CSV
 * export, makes a new one with start_date = the minute. A row that already has its item is
 * left alone, so a second export of the same recording (their bytes differ) is a duplicate, and
 * so is a re-run. A row whose result differs from the PDF is still filed, with a warning (this
 * is how codes 2 and 4 get their real name if their PDFs turn up).
 *
 * Needs the fisheye package and `pdftotext` (poppler).
 *
 * @package health
 */

require_once __DIR__.'/ImportECG.php'; // HEALTH_ECG_RESULTS, healthParseSamsungCsv()

use Bitweaver\Health\HealthDay;
use Bitweaver\Liberty\LibertyContent;
use Bitweaver\Liberty\LibertyXref;

/** Title of the gallery holding the PDFs. */
const HEALTH_ECG_GALLERY_TITLE = 'ECG Recordings';
/** Role the gallery (and so every PDF in it) is restricted to: the one the health rows carry. */
const HEALTH_ECG_ROLE_ID = 3;

/**
 * Read the recording time, result and average heart rate from page 1 of a Samsung Health Monitor PDF.
 *
 * @param  string $pPdfFile
 * @param  \DateTimeZone $pTz  the clock the PDF shows
 * @return array{ts:int,result:string,bpm:?int}|null  null when it is not an ECG report.
 */
function healthEcgReadPdf( string $pPdfFile, \DateTimeZone $pTz ): ?array {
	$proc = proc_open( [ 'pdftotext', '-l', '1', $pPdfFile, '-' ], [ 1 => [ 'pipe', 'w' ], 2 => [ 'pipe', 'w' ] ], $pipes );
	if( !is_resource( $proc ) ) {
		return null;
	}
	$text = stream_get_contents( $pipes[1] );
	fclose( $pipes[1] );
	fclose( $pipes[2] );
	proc_close( $proc );

	if( !preg_match( '/Recorded on\s+(\d{1,2})\D{1,3}(\d{2})\s*(am|pm),\s*([A-Za-z]+)\.?\s+(\d{1,2}),\s*(\d{4})/iu', $text, $m ) ) {
		return null;
	}
	$hour = (int)$m[1] % 12 + ( strtolower( $m[3] ) === 'pm' ? 12 : 0 );
	$dt = \DateTime::createFromFormat( 'Y-n-j H:i', $m[6].'-'.( (int)date( 'n', strtotime( '1 '.substr( $m[4], 0, 3 ).' 2000' ) ) ).'-'.(int)$m[5].' '.sprintf( '%02d:%02d', $hour, (int)$m[2] ), $pTz );
	if( !$dt ) {
		return null;
	}

	// the result is the line after the date of birth
	$result = '';
	$lines  = array_values( array_filter( array_map( 'trim', explode( "\n", $text ) ), fn( $l ) => $l !== '' ) );
	foreach( $lines as $i => $line ) {
		if( str_starts_with( $line, 'Date of birth' ) && isset( $lines[$i + 1] ) ) {
			$result = $lines[$i + 1];
			break;
		}
	}
	// pdftotext loses the "fi" ligature ("Atrial brillation")
	$result = preg_replace( '/^Atrial\s+\w*rillation$/i', 'Atrial fibrillation', $result );
	$bpm = preg_match( '/Average heart rate:\s*(\d+)\s*bpm/i', $text, $b ) ? (int)$b[1] : null;

	return [ 'ts' => $dt->getTimestamp() - (int)$dt->format( 's' ), 'result' => $result, 'bpm' => $bpm ];
}

/**
 * The "ECG Recordings" gallery's gallery_id, made (role-protected) when it does not exist yet.
 *
 * @return int|null
 */
function healthEcgGalleryId(): ?int {
	global $gBitDb;
	$id = $gBitDb->getOne(
		"SELECT g.`gallery_id` FROM `".BIT_DB_PREFIX."fisheye_gallery` g
			INNER JOIN `".BIT_DB_PREFIX."liberty_content` lc ON lc.`content_id` = g.`content_id`
			WHERE lc.`title` = ?",
		[ HEALTH_ECG_GALLERY_TITLE ]
	);
	if( $id ) {
		return (int)$id;
	}
	$gallery = new \Bitweaver\Fisheye\FisheyeGallery();
	$hash = [ 'title' => HEALTH_ECG_GALLERY_TITLE, 'protector' => [ 'role_id' => HEALTH_ECG_ROLE_ID ] ];
	return $gallery->store( $hash ) ? (int)$gallery->mGalleryId : null;
}

/**
 * File one PDF. Returns what happened: 'filed' (attached to an existing row), 'created' (new row),
 * 'duplicate' (that recording already has its item) or 'error', plus a message.
 *
 * @param  string $pPdfFile
 * @param  int    $pGalleryId
 * @param  \DateTimeZone $pTz
 * @return array{outcome:string,message:string}
 */
function healthEcgFilePdf( string $pPdfFile, int $pGalleryId, \DateTimeZone $pTz ): array {
	global $gBitDb;
	$name = basename( $pPdfFile );
	$info = healthEcgReadPdf( $pPdfFile, $pTz );
	if( !$info || $info['result'] === '' ) {
		return [ 'outcome' => 'error', 'message' => "$name: not a Samsung Health Monitor ECG report" ];
	}
	$local  = ( new \DateTime( '@'.$info['ts'] ) )->setTimezone( $pTz );
	$stamp  = $local->format( 'Y-m-d H:i' );
	$day    = HealthDay::findOrCreate( $local->format( 'Y-m-d' ) );
	$sha1   = sha1_file( $pPdfFile );

	// the row for this recording: starts within the PDF's minute; two in one minute, the one with the same result
	$rows = $gBitDb->getAll(
		"SELECT `xref_id`, `xkey`, `xkey_ext`, `start_date`, `data` FROM `".BIT_DB_PREFIX."liberty_xref`
			WHERE `content_id` = ? AND `item` = 'ECG' AND `start_date` >= ? AND `start_date` < ? ORDER BY `start_date`",
		[ $day->mContentId, $info['ts'], $info['ts'] + 60 ]
	) ?: [];
	// a row is filed only while its item still exists: a deleted item leaves its row free to take the PDF again
	$gone = fn( $r ) => !preg_match( '/"content_id":(\d+)/', (string)$r['data'], $cm )
		|| !$gBitDb->getOne( "SELECT `content_id` FROM `".BIT_DB_PREFIX."liberty_content` WHERE `content_id` = ?", [ (int)$cm[1] ] );
	$free  = array_values( array_filter( $rows, $gone ) );
	$filed = array_values( array_filter( $rows, fn( $r ) => !$gone( $r ) ) );
	$row  = null;
	foreach( $free as $r ) {
		if( $r['xkey'] === $info['result'] ) {
			$row = $r;
			break;
		}
	}
	// no unfilled row of that result: if a filed one has it, this is the same recording again (a re-run, or a second
	// export of it, whose bytes differ); another result in the same minute is a recording of its own
	if( !$row ) {
		foreach( $filed as $r ) {
			if( $r['xkey'] === $info['result'] || str_contains( (string)$r['data'], '"sha1":"'.$sha1.'"' ) ) {
				return [ 'outcome' => 'duplicate', 'message' => "$name: $stamp {$info['result']} is already filed" ];
			}
		}
		$row = $free[0] ?? null;
	}

	$title = 'ECG '.$stamp.' '.$info['result'];
	$tmp   = tempnam( sys_get_temp_dir(), 'ecg' );
	copy( $pPdfFile, $tmp ); // fisheye_store_upload() deletes the file it is given
	$fileHash = [ 'name' => $title.'.pdf', 'type' => 'application/pdf', 'size' => filesize( $tmp ), 'tmp_name' => $tmp ];
	$errors = fisheye_store_upload( $fileHash, [ 'title' => $title, 'gallery_additions' => [ $pGalleryId ] ], false );
	if( $errors || empty( $fileHash['content_id'] ) ) {
		return [ 'outcome' => 'error', 'message' => "$name: ".( $errors ? implode( '; ', $errors ) : 'not stored' ) ];
	}

	$note = '';
	if( $row ) {
		$data = json_decode( (string)$row['data'], true ) ?: [];
		$data['content_id'] = (int)$fileHash['content_id'];
		$data['sha1']       = $sha1;
		$hash = [ 'xref_id' => (int)$row['xref_id'], 'content_id' => $day->mContentId, 'item' => 'ECG', 'start_date' => (int)$row['start_date'],
			'xkey' => (string)$row['xkey'], 'xkey_ext' => (string)$row['xkey_ext'], 'edit' => json_encode( $data ) ];
		( new LibertyXref() )->store( $hash );
		if( $row['xkey'] !== $info['result'] ) {
			$note = " (the row said {$row['xkey']}, the PDF says {$info['result']})";
		}
		return [ 'outcome' => 'filed', 'message' => "$name: $title$note" ];
	}
	// the PDF only gives the minute: a second recording in it takes the next free second, or it would collide with the first row
	$taken = array_map( fn( $r ) => (int)$r['start_date'], $rows );
	$start = $info['ts'];
	while( in_array( $start, $taken, true ) ) {
		$start++;
	}
	$made = LibertyContent::insertXrefReadingIfNew( $day->mContentId, 'ECG', $start, [
		'xkey'     => $info['result'],
		'xkey_ext' => $info['bpm'] ? (string)$info['bpm'] : '',
		'edit'     => json_encode( [ 'content_id' => (int)$fileHash['content_id'], 'sha1' => $sha1 ] ),
	] );
	if( !$made ) {
		return [ 'outcome' => 'error', 'message' => "$name: the item $title was stored (content_id {$fileHash['content_id']}) but no ECG row could be made for it" ];
	}
	return [ 'outcome' => 'created', 'message' => "$name: $title (no earlier row, one made)" ];
}

/**
 * File every PDF in the ecg_in folder, oldest recording first is not needed: each stands alone.
 *
 * @param  \DateTimeZone $pTz
 * @return array{filed:int,created:int,duplicate:int,errors:string[],messages:string[]}
 */
function healthImportECGPdf( \DateTimeZone $pTz ): array {
	global $gBitSystem;
	$result = [ 'filed' => 0, 'created' => 0, 'duplicate' => 0, 'errors' => [], 'messages' => [] ];
	if( !$gBitSystem->isPackageActive( 'fisheye' ) ) {
		$result['errors'][] = 'The fisheye package is needed to file the PDFs and is not active here';
		return $result;
	}
	require_once FISHEYE_PKG_INCLUDE_PATH.'upload_inc.php';

	$files = glob( HEALTH_IMPORT_PATH.'ecg_in/*.pdf' ) ?: [];
	sort( $files );
	if( !$files ) {
		$result['errors'][] = 'No PDFs found in '.HEALTH_IMPORT_PATH.'ecg_in/';
		return $result;
	}
	$galleryId = healthEcgGalleryId();
	if( !$galleryId ) {
		$result['errors'][] = 'The "'.HEALTH_ECG_GALLERY_TITLE.'" gallery could not be made';
		return $result;
	}
	foreach( $files as $file ) {
		$r = healthEcgFilePdf( $file, $galleryId, $pTz );
		if( $r['outcome'] === 'error' ) {
			$result['errors'][] = $r['message'];
		} else {
			$result[ $r['outcome'] ]++;
			$result['messages'][] = $r['message'];
		}
	}
	return $result;
}
