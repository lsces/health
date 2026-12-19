<?php
/**
 * File Samsung Health Monitor ECG PDFs as fisheye items against the day's ECG rows — see
 * ImportECGPdf.php's own docblock for the matching and why file names are ignored.
 *
 * Expects the PDFs in storage/health/ecg_in/ (they are read, never removed). Run the CSV import
 * (load_ecg.php) first for the history. Safe to re-run.
 *
 * @package health
 */

require_once '../../kernel/includes/setup_inc.php';

use Bitweaver\KernelTools;

global $gBitSystem, $gBitSmarty, $gBitUser;

$gBitSystem->verifyPackage( 'health' );
$gBitSystem->verifyPermission( 'p_health_admin' );

require_once __DIR__.'/ImportECGPdf.php';

$result = healthImportECGPdf( $gBitUser->getUserTimezone() );

$gBitSmarty->assign( 'csvFile', HEALTH_IMPORT_PATH.'ecg_in/*.pdf' );
$gBitSmarty->assign( 'created', $result['filed'] + $result['created'] );
$gBitSmarty->assign( 'skipped', $result['duplicate'] );
$gBitSmarty->assign( 'summaryNote', sprintf( KernelTools::tra( '%d attached to an existing recording, %d made new (no earlier row)' ), $result['filed'], $result['created'] ) );
$gBitSmarty->assign( 'notes',   $result['messages'] );
$gBitSmarty->assign( 'errors',  $result['errors'] );

$gBitSystem->display( 'bitpackage:health/import_results.tpl', 'Import ECG PDFs' );
