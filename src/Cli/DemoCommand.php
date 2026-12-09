<?php
/**
 * WP-CLI commands for the demo.
 *
 * @package CGC\Championship
 */

declare(strict_types=1);

namespace CGC\Championship\Cli;

use CGC\Championship\Demo\Layout;
use CGC\Championship\Demo\Presets;
use CGC\Championship\Demo\Reset;
use CGC\Championship\Demo\Seeder;
use CGC\Championship\Demo\Simulator;
use WP_CLI;

/**
 * Demo season commands (BUILD_BRIEF section 7). They only work in demo mode. Loaded only when WP-CLI runs.
 */
final class DemoCommand {

	/**
	 * Registers the commands.
	 */
	public static function register(): void {
		WP_CLI::add_command( 'cgc', self::class );
		WP_CLI::add_command( 'cgc time', TimeCommand::class );
		WP_CLI::add_command( 'cgc golden-tickets', GoldenTicketsCommand::class );
		WP_CLI::add_command( 'cgc snapshot', SnapshotCommand::class );
	}

	/**
	 * Makes the 2027 season: groups, teams, players, payments, courses and the hero team.
	 *
	 * ## OPTIONS
	 *
	 * [--season=<year>]
	 * : Season year. Default 2027.
	 *
	 * [--seed=<number>]
	 * : Seed. The same seed gives the same season. Default 42.
	 *
	 * [--scale=<scale>]
	 * : demo (about 600 teams) or full (about 2,500 teams, for performance tests). Default demo.
	 *
	 * ## EXAMPLES
	 *
	 *     wp cgc seed --season=2027 --seed=42
	 *
	 * @param array<int, string>    $args       Positional arguments.
	 * @param array<string, string> $assoc_args Options.
	 */
	public function seed( array $args, array $assoc_args ): void {
		unset( $args );
		$done = Seeder::run( (int) ( $assoc_args['season'] ?? 2027 ), (int) ( $assoc_args['seed'] ?? 42 ), (string) ( $assoc_args['scale'] ?? Layout::SCALE_DEMO ) );
		if ( is_wp_error( $done ) ) {
			WP_CLI::error( $done->get_error_message() );
		}
		WP_CLI::success(
			sprintf( 'Seeded %d groups, %d teams and %d players in %s seconds. The clock is at %s.', $done['groups'], $done['teams'], $done['players'], $done['seconds'], \CGC\Championship\Clock::mysql() )
		);
	}

	/**
	 * Plays the season forward to a date: draws, proposals, matches, results, disputes, finals.
	 *
	 * ## OPTIONS
	 *
	 * --to=<date>
	 * : Date (2027-07-01) or date and time (2027-07-01 12:00), UTC. A date alone means noon.
	 *
	 * [--dispute-rate=<rate>]
	 * : Share of results that are disputed. Default 0.04.
	 *
	 * [--forfeit-rate=<rate>]
	 * : Share of matches where one team never answers. Default 0.03.
	 *
	 * [--late-submit-rate=<rate>]
	 * : Share of results the opponent leaves to auto-confirm. Default 0.05.
	 *
	 * [--wedge-share=<rate>]
	 * : Share of results sent through the signed Wedge webhook. Default 0.7.
	 *
	 * ## EXAMPLES
	 *
	 *     wp cgc simulate --to=2027-07-01
	 *
	 * @param array<int, string>    $args       Positional arguments.
	 * @param array<string, string> $assoc_args Options.
	 */
	public function simulate( array $args, array $assoc_args ): void {
		unset( $args );
		if ( empty( $assoc_args['to'] ) ) {
			WP_CLI::error( 'Say where to stop with --to=2027-07-01.' );
		}
		$rates = array();
		foreach ( array(
			'dispute-rate'     => 'dispute',
			'forfeit-rate'     => 'forfeit',
			'late-submit-rate' => 'late_submit',
			'wedge-share'      => 'wedge',
		) as $option => $key ) {
			if ( isset( $assoc_args[ $option ] ) ) {
				$rates[ $key ] = max( 0.0, min( 1.0, (float) $assoc_args[ $option ] ) );
			}
		}
		$done = Simulator::to( (string) $assoc_args['to'], $rates );
		if ( is_wp_error( $done ) ) {
			WP_CLI::error( $done->get_error_message() );
		}
		$stats = $done['stats'];
		WP_CLI::log( sprintf( 'Proposals %d, accepted %d, Wedge results %d, typed results %d, confirmed %d, disputed %d, rulings %d, coin tosses %d.', $stats['proposals'], $stats['accepts'], $stats['wedge'], $stats['manual'], $stats['confirms'], $stats['disputes'], $stats['rulings'], $stats['tosses'] ) );
		foreach ( $stats['errors'] as $error ) {
			WP_CLI::warning( $error );
		}
		WP_CLI::success( sprintf( 'The clock moved from %s to %s.', $done['from'], $done['to'] ) );
	}

	/**
	 * Removes every demo row, the demo users and the scheduled jobs, and resets the clock.
	 *
	 * ## OPTIONS
	 *
	 * --yes
	 * : Confirms. Nothing is removed without it.
	 *
	 * @param array<int, string>    $args       Positional arguments.
	 * @param array<string, string> $assoc_args Options.
	 */
	public function reset( array $args, array $assoc_args ): void {
		unset( $args );
		if ( empty( $assoc_args['yes'] ) ) {
			WP_CLI::error( 'This removes all demo data. Add --yes to go ahead.' );
		}
		$done = Reset::run();
		if ( is_wp_error( $done ) ) {
			WP_CLI::error( $done->get_error_message() );
		}
		WP_CLI::success( sprintf( 'Removed %d rows and %d demo users.', $done['rows'], $done['users'] ) );
	}

	/**
	 * Presets a person can jump to in the demo console.
	 *
	 * @subcommand presets
	 *
	 * @param array<int, string>    $args       Positional arguments.
	 * @param array<string, string> $assoc_args Options.
	 */
	public function presets( array $args, array $assoc_args ): void {
		unset( $args, $assoc_args );
		foreach ( Presets::all() as $preset ) {
			WP_CLI::log( $preset['at'] . '  ' . $preset['key'] . '  ' . $preset['label'] );
		}
	}
}
