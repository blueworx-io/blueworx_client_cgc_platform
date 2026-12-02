<?php
/**
 * One locked transaction for changes to groups, draws and fixtures.
 *
 * @package CGC\Championship
 */

declare(strict_types=1);

namespace CGC\Championship\Infrastructure;

use WP_Error;

/**
 * Group builds, team moves and draws all rewrite the same tables, so they run one at a time.
 * The lock is taken first and the transaction is rolled back when the work returns a WP_Error.
 */
final class StructureTransaction {

	/**
	 * Tables a structure change writes to. All must support transactions.
	 *
	 * @var list<string>
	 */
	public const TABLES = array( 'groups', 'teams', 'matches', 'rounds', 'audit_log' );

	/**
	 * Runs the work while holding the lock, inside one transaction.
	 *
	 * @template T
	 * @param int                      $tenant_id Tenant.
	 * @param callable(): (T|WP_Error) $work      The writes. Return a WP_Error to undo them.
	 * @return T|WP_Error
	 */
	public static function run( int $tenant_id, callable $work ): mixed {
		$lock = 'cgc_structure_' . $tenant_id;
		if ( ! Db::lock( $lock ) ) {
			$failure = Db::lock_failure();
			if ( '' !== $failure ) {
				return new WP_Error( 'cgc_lock_failed', __( 'The database would not give the lock this change needs, so nothing was saved. Try again. If it keeps happening, ask the host whether the database allows GET_LOCK.', 'cgc' ) );
			}
			return new WP_Error( 'cgc_busy', __( 'Another change to the groups or the draw is in progress. Try again in a moment.', 'cgc' ) );
		}
		try {
			if ( ! Db::begin( self::TABLES ) ) {
				return self::db_error();
			}
			$result = $work();
			if ( is_wp_error( $result ) ) {
				Db::rollback();
				return $result;
			}
			return Db::commit() ? $result : self::db_error();
		} finally {
			Db::unlock( $lock );
		}
	}

	/**
	 * The error for a failed database step.
	 */
	public static function db_error(): WP_Error {
		return new WP_Error( 'cgc_db_error', __( 'The database could not save that, so nothing was changed. Try again.', 'cgc' ) );
	}
}
