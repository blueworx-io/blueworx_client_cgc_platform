<?php
/**
 * WP-CLI: snapshots.
 *
 * @package CGC\Championship
 */

declare(strict_types=1);

namespace CGC\Championship\Cli;

use CGC\Championship\Demo\Presets;
use CGC\Championship\Demo\Snapshots;
use WP_CLI;

/**
 * Saves and restores the whole demo.
 */
final class SnapshotCommand {

	/**
	 * Saves a snapshot of every cgc_* table, the demo users and the clock.
	 *
	 * ## OPTIONS
	 *
	 * <name>
	 * : Name, such as before-r3.
	 *
	 * @param array<int, string>    $args       Positional arguments.
	 * @param array<string, string> $assoc_args Options.
	 */
	public function save( array $args, array $assoc_args ): void {
		unset( $assoc_args );
		$done = Snapshots::save( (string) ( $args[0] ?? '' ) );
		if ( is_wp_error( $done ) ) {
			WP_CLI::error( $done->get_error_message() );
		}
		WP_CLI::success( sprintf( 'Saved %s (%d rows, clock %s).', $done['name'], $done['rows'], $done['clock'] ) );
	}

	/**
	 * Puts a snapshot back.
	 *
	 * ## OPTIONS
	 *
	 * <name>
	 * : Name of the snapshot.
	 *
	 * @param array<int, string>    $args       Positional arguments.
	 * @param array<string, string> $assoc_args Options.
	 */
	public function restore( array $args, array $assoc_args ): void {
		unset( $assoc_args );
		$done = Snapshots::restore( (string) ( $args[0] ?? '' ) );
		if ( is_wp_error( $done ) ) {
			WP_CLI::error( $done->get_error_message() );
		}
		WP_CLI::success( sprintf( 'Restored %s (%d rows, clock %s).', $done['name'], $done['rows'], $done['clock'] ) );
	}

	/**
	 * Lists the snapshots.
	 *
	 * @param array<int, string>    $args       Positional arguments.
	 * @param array<string, string> $assoc_args Options.
	 */
	public function list( array $args, array $assoc_args ): void {
		unset( $args, $assoc_args );
		foreach ( Snapshots::all() as $snap ) {
			WP_CLI::log( $snap['clock'] . '  ' . $snap['name'] . '  ' . size_format( $snap['size'] ) );
		}
	}

	/**
	 * Plays the season from where the clock is, saving a snapshot at each preset date (slow: run once after seeding).
	 *
	 * @subcommand build-presets
	 *
	 * @param array<int, string>    $args       Positional arguments.
	 * @param array<string, string> $assoc_args Options.
	 */
	public function build_presets( array $args, array $assoc_args ): void {
		unset( $args, $assoc_args );
		$done = Presets::build_snapshots();
		if ( is_wp_error( $done ) ) {
			WP_CLI::error( $done->get_error_message() );
		}
		WP_CLI::success( 'Saved snapshots: ' . implode( ', ', $done ) );
	}
}
