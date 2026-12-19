<?php
/**
 * Make TRACK rows (GeoJSON, thinned) from the GPS location files in the tracking folder — see
 * ImportTrack.php's own docblock. A history load: new exercise sessions get their TRACK row when
 * the Samsung export is imported. Needs the EXERCISE rows to exist first. Safe to re-run.
 *
 * @package health
 */

require_once '../../kernel/includes/setup_inc.php';

use Bitweaver\KernelTools;

global $gBitSystem, $gBitSmarty;

$gBitSystem->verifyPackage( 'health' );
$gBitSystem->verifyPermission( 'p_health_admin' );

require_once __DIR__.'/ImportSamsung.php'; // samsungTrackingPath()
require_once __DIR__.'/ImportTrack.php';

$trackDir = samsungTrackingPath();
$result   = healthImportTracks( $trackDir );

$gBitSmarty->assign( 'csvFile', $trackDir );
$gBitSmarty->assign( 'created', $result['created'] );
$gBitSmarty->assign( 'skipped', $result['skipped'] );
$gBitSmarty->assign( 'summaryNote', sprintf( KernelTools::tra( '%d had no exercise session to belong to, %d had no usable points, %d were short fragments beside a longer track' ), $result['no_exercise'], $result['empty'], $result['fragments'] ) );
$gBitSmarty->assign( 'errors',  $result['errors'] );

$gBitSystem->display( 'bitpackage:health/import_results.tpl', 'Import TRACK' );
