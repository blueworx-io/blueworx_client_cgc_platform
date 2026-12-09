<?php
/**
 * Runs the demo commands against a WordPress install, for the M10 acceptance checks (WP-CLI is not needed).
 *
 * Usage: php tests/integration/demo-run.php <path-to-wordpress> <step> [<step> ...]
 * Steps: seed[:seed[:scale]]  sim:<date>  reset  report  demo-rows  snapshot:<name>  restore:<name>  jump:<date>  draw
 * Each step prints one line of JSON. Demo mode is switched on for the run.
 *
 * @package CGC\Championship
 */

declare(strict_types=1);

if ( PHP_SAPI !== 'cli' ) {
	exit( 1 );
}
$cgc_wp_path = rtrim( (string) ( $argv[1] ?? '' ), '/' );
if ( '' === $cgc_wp_path || ! is_file( $cgc_wp_path . '/wp-load.php' ) ) {
	fwrite( STDERR, "Give the path of a WordPress install.\n" );
	exit( 2 );
}
define( 'CGC_DEMO_MODE', true );
define( 'WP_USE_THEMES', false );
$_SERVER['HTTP_HOST']   = '127.0.0.1';
$_SERVER['REQUEST_URI'] = '/';
require $cgc_wp_path . '/wp-load.php';
@set_time_limit( 0 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, Squiz.PHP.DiscouragedFunctions.Discouraged
@ini_set( 'memory_limit', '2048M' ); // phpcs:ignore WordPress.PHP.IniSet.memory_limit_Disallowed, WordPress.PHP.NoSilencedErrors.Discouraged

use CGC\Championship\Demo\Presets;
use CGC\Championship\Demo\Report;
use CGC\Championship\Demo\Reset;
use CGC\Championship\Demo\Seeder;
use CGC\Championship\Demo\Simulator;
use CGC\Championship\Demo\Snapshots;

$out = static function ( string $step, $value ): void {
	fwrite( STDOUT, $step . ' ' . wp_json_encode( is_wp_error( $value ) ? array( 'error' => $value->get_error_code() . ': ' . $value->get_error_message() ) : $value ) . "\n" );
};
foreach ( array_slice( $argv, 2 ) as $step ) {
	$parts = explode( ':', $step, 3 );
	$start = microtime( true );
	switch ( $parts[0] ) {
		case 'seed':
			$result = Seeder::run( 2027, (int) ( $parts[1] ?? 42 ), (string) ( $parts[2] ?? 'demo' ) );
			break;
		case 'sim':
			$result = Simulator::to( (string) ( $parts[1] ?? '' ) . ( isset( $parts[2] ) ? ':' . $parts[2] : '' ) );
			break;
		case 'reset':
			$result = Reset::run();
			break;
		case 'report':
			$result = Report::summary();
			break;
		case 'hero':
			$result = Report::hero();
			break;
		case 'demo-rows':
			$result = array_filter( Report::demo_rows() );
			break;
		case 'snapshot':
			$result = Snapshots::save( (string) ( $parts[1] ?? '' ) );
			break;
		case 'restore':
			$result = Snapshots::restore( (string) ( $parts[1] ?? '' ) );
			break;
		case 'jump':
			$result = Presets::jump( (string) ( $parts[1] ?? '' ) . ( isset( $parts[2] ) ? ':' . $parts[2] : '' ) );
			break;
		case 'draw':
			$result = Simulator::draw_golden_tickets();
			break;
		default:
			$result = new WP_Error( 'x', 'Unknown step ' . $step );
	}
	$out( $step . ' (' . round( microtime( true ) - $start, 1 ) . 's)', $result );
}
