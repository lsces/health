<?php
/**
 * Import GPS tracks as TRACK xref rows from the per-session location files Samsung exports for an
 * exercise (`<session>.com.samsung.health.exercise.location_data.json`, one point a second; the
 * `location_data_internal.json` beside it is not read), which healthImportSamsung()
 * copies into the tracking folder (samsungTrackingPath(), `<year>/<first character>/`).
 *
 * **One TRACK row per exercise session**, filed on the same day and with the same `start_date` as the
 * session's EXERCISE row, so the two are linked by that timestamp. `data` holds a GeoJSON Feature
 * (a LineString of `[lon, lat, altitude]`, 6 decimal places) with `properties`:
 * `session` (Samsung's id, which names the raw files), `step` and `raw_points` (the track is thinned
 * to every HEALTH_TRACK_STEP-th point, always keeping the first and last), `times` (seconds from the
 * first fix for each stored point), `distance_m` and `duration_s` (measured on the raw points, jumps
 * of a minute or more not counted), `accuracy_m` (median). A pause is a jump of a minute or more between
 * stored `times`; the `segment` numbers in the internal file are not pauses (they change every few minutes with no gap) and are not kept. `xkey` = Samsung's session id without its hyphens (exactly the 32 characters the column holds; the raw
 * files are `<session>.com.samsung.health.exercise.location_data.json` and `<session>.location_data_internal.json` under
 * the tracking folder), `xkey_ext` = a small json summary (`distance_m`, `duration_min`, `points`, `of`), so neither the Data tab nor the
 * Extras list ever has to open the geometry.
 *
 * The raw files are the source and stay where they are: a full-resolution view reads them by the
 * `session` property, and a row can be rebuilt with a different step.
 *
 * An existing row (same day, same start_date) is left alone, so every import is safe to re-run.
 *
 * @package health
 */

use Bitweaver\Health\HealthDay;
use Bitweaver\Liberty\LibertyContent;

/** Every n-th raw point is stored. */
const HEALTH_TRACK_STEP = 5;

/** Metres between two points (haversine). */
function healthTrackMetres( float $pLat1, float $pLon1, float $pLat2, float $pLon2 ): float {
	$p1 = deg2rad( $pLat1 );
	$p2 = deg2rad( $pLat2 );
	$a  = sin( ( $p2 - $p1 ) / 2 ) ** 2 + cos( $p1 ) * cos( $p2 ) * sin( deg2rad( $pLon2 - $pLon1 ) / 2 ) ** 2;
	return 12742000 * asin( sqrt( $a ) );
}

/**
 * Raw files of one session in the tracking folder.
 *
 * @param  string $pTrackDir  with trailing slash
 * @param  string $pSession   Samsung's session id
 * @return array{0:string,1:?string}|null  [location_data path, location_data_internal path or null], null when there is no location file
 */
function healthTrackFiles( string $pTrackDir, string $pSession ): ?array {
	if( !preg_match( '/^[0-9a-f-]{8,}$/i', $pSession ) ) {
		return null;
	}
	$loc = glob( $pTrackDir.'*/'.$pSession[0].'/'.$pSession.'.com.samsung.health.exercise.location_data.json' );
	if( !$loc ) {
		return null;
	}
	$internal = glob( $pTrackDir.'*/'.$pSession[0].'/'.$pSession.'.location_data_internal.json' );
	return [ $loc[0], $internal[0] ?? null ];
}

/**
 * Read the raw points of a location file: valid fixes only, in time order.
 *
 * @return array<int, array{lat:float,lon:float,alt:float,acc:float,t:int}>  t in milliseconds
 */
function healthTrackReadPoints( string $pFile ): array {
	$raw = json_decode( (string)file_get_contents( $pFile ), true );
	$points = [];
	foreach( is_array( $raw ) ? $raw : [] as $i => $p ) {
		if( !isset( $p['latitude'], $p['longitude'], $p['start_time'] ) || ( (float)$p['latitude'] === 0.0 && (float)$p['longitude'] === 0.0 ) ) {
			continue;
		}
		$points[] = [ 'lat' => (float)$p['latitude'], 'lon' => (float)$p['longitude'], 'alt' => (float)( $p['altitude'] ?? 0 ),
			'acc' => (float)( $p['accuracy'] ?? 0 ), 't' => (int)$p['start_time'] ];
	}
	usort( $points, fn( $a, $b ) => $a['t'] <=> $b['t'] );
	return $points;
}

/**
 * Build the GeoJSON Feature and the row's headline figures from raw points.
 *
 * @param  array<int, array>  $pPoints    healthTrackReadPoints()
 * @return array{feature:array,distance_m:int,duration_s:int,stored:int}|null  null with fewer than two points
 */
function healthTrackBuild( array $pPoints, string $pSession, int $pStep = HEALTH_TRACK_STEP ): ?array {
	$n = count( $pPoints );
	if( $n < 2 ) {
		return null;
	}
	$distance = 0.0;
	for( $k = 1; $k < $n; $k++ ) {
		if( $pPoints[$k]['t'] - $pPoints[$k - 1]['t'] < 60000 ) {
			$distance += healthTrackMetres( $pPoints[$k - 1]['lat'], $pPoints[$k - 1]['lon'], $pPoints[$k]['lat'], $pPoints[$k]['lon'] );
		}
	}
	$accuracies = array_filter( array_column( $pPoints, 'acc' ), fn( $a ) => $a > 0 );
	sort( $accuracies );

	$t0 = $pPoints[0]['t'];
	$coordinates = [];
	$times = [];
	foreach( $pPoints as $k => $p ) {
		if( $k % $pStep !== 0 && $k !== $n - 1 ) {
			continue;
		}
		$coordinates[] = [ round( $p['lon'], 6 ), round( $p['lat'], 6 ), round( $p['alt'], 1 ) ];
		$times[] = (int)round( ( $p['t'] - $t0 ) / 1000 );
	}
	$properties = [
		'session'    => $pSession,
		'step'       => $pStep,
		'raw_points' => $n,
		'distance_m' => (int)round( $distance ),
		'duration_s' => (int)round( ( $pPoints[$n - 1]['t'] - $t0 ) / 1000 ),
		'first_fix'  => (int)floor( $t0 / 1000 ),
		'times'      => $times,
	];
	if( $accuracies ) {
		$properties['accuracy_m'] = round( $accuracies[ intdiv( count( $accuracies ), 2 ) ], 1 );
	}
	return [
		'feature'    => [ 'type' => 'Feature', 'properties' => $properties, 'geometry' => [ 'type' => 'LineString', 'coordinates' => $coordinates ] ],
		'distance_m' => $properties['distance_m'],
		'duration_s' => $properties['duration_s'],
		'stored'     => count( $coordinates ),
	];
}

/**
 * The track of a TRACK row at full resolution, built from its raw location file (every point, not every
 * HEALTH_TRACK_STEP-th), for the map page's "full detail" view. Same Feature shape as the stored one.
 *
 * @param  string $pXkey  the row's `xkey`: the session id without hyphens
 * @return array|null     null when the raw file is not in the tracking folder or has fewer than two usable points
 */
function healthTrackRawFeature( string $pXkey ): ?array {
	require_once __DIR__.'/ImportSamsung.php'; // samsungTrackingPath()
	if( !preg_match( '/^[0-9a-f]{32}$/i', $pXkey ) ) {
		return null;
	}
	$session = preg_replace( '/^(.{8})(.{4})(.{4})(.{4})(.{12})$/', '$1-$2-$3-$4-$5', $pXkey );
	$files   = healthTrackFiles( samsungTrackingPath(), $session );
	$built   = $files ? healthTrackBuild( healthTrackReadPoints( $files[0] ), $session, 1 ) : null;
	return $built ? $built['feature'] : null;
}

/**
 * Store the TRACK row of one session, from its files in the tracking folder.
 *
 * @param  int    $pDayContentId  the EXERCISE row's day
 * @param  int    $pStartTs       the EXERCISE row's start_date
 * @param  string $pSession       Samsung's session id
 * @param  string $pTrackDir      samsungTrackingPath()
 * @param  ?array $pPoints        the raw points when the caller has read them already
 * @return string 'created', 'skipped' (a row exists), 'nofile' or 'empty' (no usable points)
 */
function healthStoreTrack( int $pDayContentId, int $pStartTs, string $pSession, string $pTrackDir, ?array $pPoints = null ): string {
	global $gBitDb;
	if( $gBitDb->getOne( "SELECT `xref_id` FROM `".BIT_DB_PREFIX."liberty_xref` WHERE `content_id` = ? AND `item` = 'TRACK' AND `start_date` = ?", [ $pDayContentId, $pStartTs ] ) ) {
		return 'skipped';
	}
	$files = healthTrackFiles( $pTrackDir, $pSession );
	if( !$files ) {
		return 'nofile';
	}
	$points = $pPoints ?? healthTrackReadPoints( $files[0] );
	$built = healthTrackBuild( $points, $pSession );
	if( !$built ) {
		return 'empty';
	}
	LibertyContent::insertXrefReadingIfNew( $pDayContentId, 'TRACK', $pStartTs, [
		'xkey'     => str_replace( '-', '', $pSession ),
		'xkey_ext' => json_encode( [ 'distance_m' => $built['distance_m'], 'duration_min' => round( $built['duration_s'] / 60, 1 ), 'points' => $built['stored'], 'of' => count( $points ) ] ),
		'edit'     => json_encode( $built['feature'], JSON_UNESCAPED_SLASHES ),
	] );
	return 'created';
}

/**
 * Make TRACK rows for every session in the tracking folder, linking each to the EXERCISE row it
 * falls inside (start within 5 minutes of the row's span). When several files fall inside one
 * row (a short stray file beside the real track) the one with most points is used and the others
 * are counted as fragments. History load: new sessions get their row from healthImportExercise().
 *
 * @param  string $pTrackDir  samsungTrackingPath()
 * @return array{created:int,skipped:int,no_exercise:int,empty:int,fragments:int,errors:string[]}
 */
function healthImportTracks( string $pTrackDir ): array {
	global $gBitDb;
	$result = [ 'created' => 0, 'skipped' => 0, 'no_exercise' => 0, 'empty' => 0, 'fragments' => 0, 'errors' => [] ];
	$files = glob( $pTrackDir.'*/*/*.com.samsung.health.exercise.location_data.json' ) ?: [];
	if( !$files ) {
		$result['errors'][] = 'No location files found under '.$pTrackDir;
		return $result;
	}
	sort( $files );

	// first pass: which exercise row each file belongs to, and how many points it has
	$best = [];
	foreach( $files as $file ) {
		$points = healthTrackReadPoints( $file );
		if( count( $points ) < 2 ) {
			$result['empty']++;
			continue;
		}
		$t0 = intdiv( $points[0]['t'], 1000 );
		$candidates = $gBitDb->getAll(
			"SELECT `content_id`, `start_date`, `xkey_ext` FROM `".BIT_DB_PREFIX."liberty_xref`
				WHERE `item` = 'EXERCISE' AND `start_date` BETWEEN ? AND ? ORDER BY `start_date` DESC",
			[ $t0 - 14400, $t0 + 300 ]
		) ?: [];
		$row = null;
		foreach( $candidates as $c ) {
			if( (int)$c['start_date'] + (int)round( (float)$c['xkey_ext'] * 60 ) + 300 >= $t0 ) {
				$row = $c;
				break;
			}
		}
		if( !$row ) {
			$result['no_exercise']++;
			continue;
		}
		$key = $row['content_id'].':'.$row['start_date'];
		if( isset( $best[$key] ) ) {
			$result['fragments']++;
			if( count( $points ) <= $best[$key]['n'] ) {
				continue;
			}
		}
		$best[$key] = [ 'n' => count( $points ), 'file' => $file, 'content_id' => (int)$row['content_id'], 'start' => (int)$row['start_date'] ];
	}

	// second pass: one TRACK row per exercise row, from its longest file
	foreach( $best as $b ) {
		$session = explode( '.', basename( $b['file'] ), 2 )[0];
		$outcome = healthStoreTrack( $b['content_id'], $b['start'], $session, $pTrackDir );
		if( $outcome === 'created' ) {
			$result['created']++;
		} elseif( $outcome === 'skipped' ) {
			$result['skipped']++;
		} else {
			$result['empty']++;
		}
	}
	return $result;
}
