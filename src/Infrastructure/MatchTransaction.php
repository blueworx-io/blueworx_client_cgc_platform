<?php
/**
 * One transaction for a change to a match.
 *
 * @package CGC\Championship
 */

declare(strict_types=1);

namespace CGC\Championship\Infrastructure;

use WP_Error;

/**
 * Runs a match change while holding the same lock the draw uses, inside one transaction, so a proposal, a
 * forfeit and a draw swap never mix. Emails queued by the work are sent only after the commit.
 */
final class MatchTransaction {

	/**
	 * Tables a match change writes to. All must support transactions.
	 *
	 * @var list<string>
	 */
	public const TABLES = array( 'matches', 'teams', 'match_proposals', 'match_events', 'match_results', 'disputes', 'notifications', 'audit_log', 'match_lineups' );

	/**
	 * How many changes are being saved right now (they nest when one change starts another).
	 *
	 * @var int
	 */
	private static int $depth = 0;

	/**
	 * Whether a match change is being saved. Emails queued meanwhile are sent after its commit, not before.
	 */
	public static function active(): bool {
		return self::$depth > 0;
	}

	/**
	 * Runs the work.
	 *
	 * @template T
	 * @param int                      $tenant_id Tenant.
	 * @param callable(): (T|WP_Error) $work      The writes. Return a WP_Error to undo them.
	 * @return T|WP_Error
	 */
	public static function run( int $tenant_id, callable $work ): mixed {
		$lock = 'cgc_structure_' . $tenant_id;
		if ( ! Db::lock( $lock ) ) {
			if ( '' !== Db::lock_failure() ) {
				return new WP_Error( 'cgc_lock_failed', __( 'The database would not give the lock this change needs, so nothing was saved. Try again. If it keeps happening, ask the host whether the database allows GET_LOCK.', 'cgc' ) );
			}
			return new WP_Error( 'cgc_busy', __( 'Another change to the matches or the draw is in progress. Try again in a moment.', 'cgc' ) );
		}
		++self::$depth;
		try {
			if ( ! Db::begin( self::TABLES ) ) {
				return self::db_error();
			}
			$result = $work();
			if ( is_wp_error( $result ) ) {
				Db::rollback();
				NotificationService::discard();
				return $result;
			}
			if ( ! Db::commit() ) {
				NotificationService::discard();
				return self::db_error();
			}
		} finally {
			--self::$depth;
			Db::unlock( $lock );
		}
		NotificationService::flush();
		return $result;
	}

	/**
	 * The error for a failed database step.
	 */
	public static function db_error(): WP_Error {
		return new WP_Error( 'cgc_db_error', __( 'The database could not save that, so nothing was changed. Try again.', 'cgc' ) );
	}
}
