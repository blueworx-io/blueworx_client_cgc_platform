<?php
/**
 * WP-CLI: Golden Tickets.
 *
 * @package CGC\Championship
 */

declare(strict_types=1);

namespace CGC\Championship\Cli;

use CGC\Championship\Demo\Simulator;
use WP_CLI;

/**
 * The Golden Ticket draw.
 */
final class GoldenTicketsCommand {

	/**
	 * Runs the Golden Ticket draw (the clock must be past the payment cut-off).
	 *
	 * ## OPTIONS
	 *
	 * [--seed=<text>]
	 * : Seed of the draw. The same seed and teams give the same winners.
	 *
	 * @param array<int, string>    $args       Positional arguments.
	 * @param array<string, string> $assoc_args Options.
	 */
	public function draw( array $args, array $assoc_args ): void {
		unset( $args );
		$done = Simulator::draw_golden_tickets( (string) ( $assoc_args['seed'] ?? '' ) );
		if ( is_wp_error( $done ) ) {
			WP_CLI::error( $done->get_error_message() );
		}
		WP_CLI::success( 'The Golden Ticket draw is done.' );
	}
}
