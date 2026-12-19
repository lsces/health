<?php
/**
 * ECG progress page: for every month, how many recordings there are, how many already have their PDF filed
 * (ImportECGPdf.php) and how many are still to fetch from the Samsung Health Monitor app, which has no bulk
 * export. `?month=YYYY-MM` also lists that month's missing recordings (time, result, pulse) so each can be
 * found in the app. A recording counts as having its PDF only while its item still exists. Months are the
 * viewer's own timezone, the clock the PDFs show. Read-only.
 *
 * @package health
 */

use Bitweaver\KernelTools;

require_once '../../kernel/includes/setup_inc.php';

global $gBitSystem, $gBitSmarty, $gBitDb, $gBitUser;

$gBitSystem->verifyPackage( 'health' );
$gBitSystem->verifyPermission( 'p_health_admin' );

$tz = $gBitUser->getUserTimezone();

$rows = $gBitDb->getAll(
	"SELECT `start_date`, `xkey`, `xkey_ext`, `data` FROM `".BIT_DB_PREFIX."liberty_xref` WHERE `item` = 'ECG' ORDER BY `start_date`"
) ?: [];

// which of the linked PDF items still exist
$linked = [];
foreach( $rows as $i => $row ) {
	$data = json_decode( (string)$row['data'], true );
	if( !empty( $data['content_id'] ) ) {
		$linked[$i] = (int)$data['content_id'];
	}
}
$existing = [];
foreach( array_chunk( array_unique( $linked ), 200 ) as $chunk ) {
	$found = $gBitDb->getCol(
		"SELECT `content_id` FROM `".BIT_DB_PREFIX."liberty_content` WHERE `content_id` IN (".implode( ',', array_fill( 0, count( $chunk ), '?' ) ).")",
		$chunk
	) ?: [];
	$existing += array_fill_keys( array_map( 'intval', $found ), true );
}

$months = [];
$missing = [];
$total = [ 'all' => 0, 'af' => 0, 'sr' => 0, 'inc' => 0, 'filed' => 0, 'missing' => 0, 'poor' => 0, 'poor_missing' => 0, 'lost' => 0 ];
$month = trim( (string)( $_REQUEST['month'] ?? '' ) );
$month = preg_match( '/^\d{4}-\d{2}$/', $month ) ? $month : '';
foreach( $rows as $i => $row ) {
	$local = ( new \DateTime( '@'.(int)$row['start_date'] ) )->setTimezone( $tz );
	$key   = $local->format( 'Y-m' );
	$months[$key] ??= [ 'month' => $key, 'all' => 0, 'filed' => 0, 'missing' => 0, 'poor' => 0, 'af' => 0, 'sr' => 0, 'inc' => 0, 'lost' => 0 ];
	$isPoor = str_starts_with( (string)$row['xkey'], 'Poor' );
	$hasPdf = isset( $linked[$i] ) && isset( $existing[ $linked[$i] ] );

	$months[$key]['all']++;
	$total['all']++;
	if( str_starts_with( (string)$row['xkey'], 'Atrial' ) ) {
		$months[$key]['af']++;
		$total['af']++;
	}
	if( str_starts_with( (string)$row['xkey'], 'Sinus' ) ) {
		$months[$key]['sr']++;
		$total['sr']++;
	}
	if( str_starts_with( (string)$row['xkey'], 'Inconclusive' ) ) {
		$months[$key]['inc']++;
		$total['inc']++;
	}
	if( $isPoor ) {
		$months[$key]['poor']++;
		$total['poor']++;
	}
	if( $hasPdf ) {
		$months[$key]['filed']++;
		$total['filed']++;
		continue;
	}
	$months[$key]['missing']++;
	$total['missing']++;
	if( $isPoor ) {
		$total['poor_missing']++;
	}
	if( isset( $linked[$i] ) ) {
		$months[$key]['lost']++; // had a PDF item that has since been deleted
		$total['lost']++;
	}
	if( $key === $month ) {
		$missing[] = [
			'when'   => $local->format( 'D j M Y H:i' ),
			'result' => (string)$row['xkey'],
			'bpm'    => trim( (string)$row['xkey_ext'] ),
			'lost'   => isset( $linked[$i] ),
		];
	}
}

// every month from the first to the last recording, so a month with nothing loaded shows as a gap
$list = [];
if( $months ) {
	$keys = array_keys( $months );
	sort( $keys );
	$cursor = new \DateTime( $keys[0].'-01' );
	$end    = new \DateTime( end( $keys ).'-01' );
	while( $cursor <= $end ) {
		$k = $cursor->format( 'Y-m' );
		$list[] = $months[$k] ?? [ 'month' => $k, 'all' => 0, 'filed' => 0, 'missing' => 0, 'poor' => 0, 'af' => 0, 'sr' => 0, 'inc' => 0, 'lost' => 0 ];
		$cursor->modify( '+1 month' );
	}
}

$gBitSmarty->assign( 'ecgMonths',   array_reverse( $list ) );
$gBitSmarty->assign( 'ecgTotal',    $total );
$gBitSmarty->assign( 'ecgMonth',    $month );
$gBitSmarty->assign( 'ecgMissing',  $missing );
$gBitSmarty->assign( 'ecgInFolder', count( glob( HEALTH_IMPORT_PATH.'ecg_in/*.pdf' ) ?: [] ) );

$gBitSystem->display( 'bitpackage:health/admin_ecg_status.tpl', KernelTools::tra( 'ECG Recordings' ), [ 'display_mode' => 'admin' ] );
