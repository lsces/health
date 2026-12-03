<?php
/**
 * Redirect, not a page: "add a note on this date" from the calendar (calendar/package_page.php?pkg=health).
 *
 * A note hangs off a HealthDay, and a day only exists once something was imported for it, so a date with
 * no health data yet (an appointment next year, today before the next import) has no day to add to.
 * This finds the day for ?date=YYYY-MM-DD, creating it when missing (HealthDay::findOrCreate(), the same
 * call the importers use), then sends the user to liberty's add-xref form for the Notes group. Cancel on
 * that form returns to view_day.php for the day. An empty day left behind by a cancelled add is harmless:
 * it carries no data and its calendar tile stays blank until it has a note or readings.
 *
 * @package health
 */

namespace Bitweaver\Health;

use Bitweaver\KernelTools;

require_once '../kernel/includes/setup_inc.php';

global $gBitSystem;

$gBitSystem->verifyPackage( 'health' );
$gBitSystem->verifyPermission( 'p_health_update' );

$date = (string)( $_REQUEST['date'] ?? '' );
if( !preg_match( '/^(\d{4})-(\d{2})-(\d{2})$/', $date, $m ) || !checkdate( (int)$m[2], (int)$m[3], (int)$m[1] ) || (int)$m[1] < 2000 || (int)$m[1] > 2100 ) {
	$gBitSystem->fatalError( KernelTools::tra( 'A valid date (YYYY-MM-DD) is required.' ) );
}

$day = HealthDay::findOrCreate( $date );
if( !$day->isValid() ) {
	$gBitSystem->fatalError( KernelTools::tra( 'Could not create that day.' ) );
}

// 10 = the Notes group's sort_order (admin/schema_inc.php), the same value view_day.tpl's Add note link uses.
header( 'Location: '.LIBERTY_PKG_URL.'add_xref.php?content_id='.(int)$day->mContentId.'&group=10' );
die;
