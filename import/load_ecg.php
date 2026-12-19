<?php
/**
 * Import ECG (one row per recording, failed ones included) from Samsung Health's ECG export —
 * see ImportECG.php's own docblock for the merged rows, classification codes and day filing.
 *
 * Expects com.samsung.health.ecg.<date>.csv in HEALTH_IMPORT_PATH (storage/health/) — copy it
 * from a health_name_<date> split. Safe to re-run.
 *
 * @package health
 */

require_once '../../kernel/includes/setup_inc.php';

use Bitweaver\KernelTools;

global $gBitSystem, $gBitSmarty;

$gBitSystem->verifyPackage( 'health' );
$gBitSystem->verifyPermission( 'p_health_admin' );

require_once __DIR__.'/ImportECG.php';

$csvFile = healthFindLatestSamsungCsv( HEALTH_IMPORT_PATH, 'com.samsung.health.ecg' );

if( !$csvFile ) {
	$result = [ 'created' => 0, 'skipped' => 0,
		'errors' => [ 'No com.samsung.health.ecg.*.csv found in '.HEALTH_IMPORT_PATH ] ];
} else {
	$result = healthImportECG( $csvFile );
}

$gBitSmarty->assign( 'csvFile', $csvFile ?? '(none found)' );
$gBitSmarty->assign( 'created', $result['created'] );
$gBitSmarty->assign( 'skipped', $result['skipped'] );
$gBitSmarty->assign( 'summaryNote', sprintf( KernelTools::tra( '%d of the recordings were poor recordings, kept' ), $result['failed'] ?? 0 ) );
$gBitSmarty->assign( 'errors',  $result['errors'] );

$gBitSystem->display( 'bitpackage:health/import_results.tpl', 'Import ECG' );
