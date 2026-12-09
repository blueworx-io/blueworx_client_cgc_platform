<?php
/**
 * WP-CLI: the demo clock.
 *
 * @package CGC\Championship
 */

declare(strict_types=1);

namespace CGC\Championship\Cli;

use CGC\Championship\Clock;
use CGC\Championship\Demo\Presets;
use CGC\Championship\DemoMode;
use WP_CLI;

/**
 * Reads and sets the demo clock.
 */
final class TimeCommand {

	/**
	 * Shows the demo clock.
	 *
	 * @param array<int, string>    $args       Positional arguments.
	 * @param array<string, string> $assoc_args Options.
	 */
	public function now( array $args, array $assoc_args ): void {
		unset( $args, $assoc_args );
		WP_CLI::line( Clock::now()->format( 'Y-m-d\TH:i:s' ) . ( DemoMode::enabled() ? '' : ' (real time: demo mode is off)' ) );
	}

	/**
	 * Sets the demo clock without running any jobs.
	 *
	 * ## OPTIONS
	 *
	 * <when>
	 * : Date and time, such as 2027-06-10T12:00.
	 *
	 * @param array<int, string>    $args       Positional arguments.
	 * @param array<string, string> $assoc_args Options.
	 */
	public function set( array $args, array $assoc_args ): void {
		unset( $assoc_args );
		if ( ! DemoMode::enabled() ) {
			WP_CLI::error( 'Demo mode is off, so the clock cannot be set.' );
		}
		$when = Presets::parse( (string) ( $args[0] ?? '' ) );
		if ( null === $when ) {
			WP_CLI::error( 'Use a date and time such as 2027-06-10T12:00.' );
		}
		update_option( Clock::DEMO_NOW_OPTION, str_replace( ' ', 'T', $when ) . ':00', false );
		WP_CLI::success( 'The clock is now ' . Clock::now()->format( 'Y-m-d\TH:i:s' ) . '.' );
	}
}
