<?php
/**
 * Demo reset.
 *
 * @package CGC\Championship
 */

declare(strict_types=1);

namespace CGC\Championship\Demo;

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- Demo-only bulk work on the plugin's own tables: seeding, snapshots and reset must read and write them directly, and nothing here is worth caching.

use CGC\Championship\Clock;
use CGC\Championship\DemoMode;
use CGC\Championship\Infrastructure\Schema;
use CGC\Championship\Infrastructure\TournamentRepository;
use CGC\Championship\Jobs\MatchJobs;
use WP_Error;

/**
 * `wp cgc reset --yes`: removes every demo row. Every cgc_* table loses its rows where is_demo = 1, the demo
 * users go, the cgc job group is unscheduled and the clock is reset. The tournament, stages, regions and venues
 * of the championship template are made again afterwards and are not marked as demo data, so the site is left
 * as a fresh install would be. Demo only.
 */
final class Reset {

	/**
	 * Tables that hold the template, which is made again (not marked demo) after the rows are removed.
	 *
	 * @var list<string>
	 */
	private const BASELINE = array( 'tournaments', 'stages', 'regions', 'locations', 'venues', 'courses', 'tees', 'tee_holes' );

	/**
	 * Removes the demo data.
	 *
	 * @return array<string, int>|WP_Error Rows and users removed.
	 */
	public static function run(): array|WP_Error {
		global $wpdb;

		if ( ! DemoMode::enabled() ) {
			return new WP_Error( 'cgc_not_demo', __( 'Reset only works in demo mode.', 'cgc' ) );
		}
		self::cancel_jobs();
		$removed = 0;
		foreach ( Schema::table_names() as $short ) {
			if ( 'tenants' === $short ) {
				continue;
			}
			$done     = $wpdb->query( 'DELETE FROM `' . Schema::table( $short ) . '` WHERE is_demo = 1' ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
			$removed += is_int( $done ) ? $done : 0;
		}
		$users = self::delete_demo_users();
		delete_option( Clock::DEMO_NOW_OPTION );
		delete_option( Seeder::OPTION );
		wp_cache_flush();

		// The template again, and not as demo data.
		TournamentRepository::ensure_default();
		foreach ( self::BASELINE as $short ) {
			$wpdb->query( 'UPDATE `' . Schema::table( $short ) . '` SET is_demo = 0 WHERE is_demo = 1' ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		}
		MatchJobs::ensure_sweeper();
		return array(
			'rows'  => $removed,
			'users' => $users,
		);
	}

	/**
	 * Deletes the demo accounts (the seeded players, organisers and the demo role switcher's users).
	 *
	 * @return int Users removed.
	 */
	public static function delete_demo_users(): int {
		global $wpdb;

		$ids = Snapshots::demo_user_ids();
		foreach ( array_chunk( $ids, 200 ) as $chunk ) {
			$list = implode( ',', array_map( 'intval', $chunk ) );
			$wpdb->query( "DELETE FROM {$wpdb->usermeta} WHERE user_id IN ({$list})" ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$wpdb->query( "DELETE FROM {$wpdb->users} WHERE ID IN ({$list})" ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		}
		return count( $ids );
	}

	/**
	 * Unschedules every pending Action Scheduler action of the cgc group, and puts the recurring sweeper back.
	 */
	public static function cancel_jobs(): void {
		if ( class_exists( 'ActionScheduler' ) && \ActionScheduler::is_initialized() ) {
			\ActionScheduler::store()->cancel_actions_by_group( 'cgc' );
		}
	}
}
