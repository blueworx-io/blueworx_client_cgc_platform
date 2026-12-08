<?php
/**
 * Lists of matches and rounds that the background jobs and the admin screens read.
 *
 * @package CGC\Championship
 */

declare(strict_types=1);

namespace CGC\Championship\Infrastructure;

// Table names come from Schema::table(), never from input.
// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared

/**
 * Read-only queries kept in the data layer so the job and screen classes hold no SQL.
 */
final class MatchQueries {

	/**
	 * Rounds that have opened and still hold an open fixture that was never activated.
	 *
	 * @param string $now       Now, as a UTC database time.
	 * @param int    $tenant_id Tenant.
	 * @return array<int, int>
	 */
	public static function rounds_to_open( string $now, int $tenant_id ): array {
		global $wpdb;

		$matches = Schema::table( 'matches' );
		$rounds  = Schema::table( 'rounds' );
		$events  = Schema::table( 'match_events' );
		$ids     = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT DISTINCT r.id FROM {$rounds} r JOIN {$matches} m ON m.group_id = r.group_id AND m.bracket = r.bracket AND m.round_no = r.round_no
				WHERE r.tenant_id = %d AND r.opens_at <= %s AND m.status = 'open' AND m.team_a_id IS NOT NULL AND m.team_b_id IS NOT NULL
				AND NOT EXISTS ( SELECT 1 FROM {$events} e WHERE e.match_id = m.id AND e.kind = 'activated' )",
				$tenant_id,
				$now
			)
		);
		return array_map( 'intval', is_array( $ids ) ? $ids : array() );
	}

	/**
	 * Matches that were activated and are still waiting for dates (open or proposing).
	 *
	 * @param int $tenant_id Tenant.
	 * @param int $after_id  Only ids above this one (the next batch).
	 * @return array<int, int>
	 */
	public static function waiting_ids( int $tenant_id, int $after_id = 0 ): array {
		global $wpdb;

		$matches = Schema::table( 'matches' );
		$events  = Schema::table( 'match_events' );
		$ids     = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT DISTINCT m.id FROM {$matches} m JOIN {$events} e ON e.match_id = m.id AND e.kind = 'activated'
				WHERE m.tenant_id = %d AND m.id > %d AND m.status IN ( 'open', 'proposing' ) ORDER BY m.id ASC LIMIT 500",
				$tenant_id,
				$after_id
			)
		);
		return array_map( 'intval', is_array( $ids ) ? $ids : array() );
	}

	/**
	 * Matches still being arranged whose deadline is after $from and not after $to.
	 *
	 * @param string $from      UTC database time.
	 * @param string $to        UTC database time.
	 * @param int    $tenant_id Tenant.
	 * @param int    $after_id  Only ids above this one (the next batch).
	 * @return array<int, int>
	 */
	public static function due_between( string $from, string $to, int $tenant_id, int $after_id = 0 ): array {
		global $wpdb;

		$matches = Schema::table( 'matches' );
		$ids     = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT id FROM {$matches} WHERE tenant_id = %d AND id > %d AND status IN ( 'open', 'proposing', 'agreed', 'suspended' ) AND deadline_at > %s AND deadline_at <= %s ORDER BY id ASC LIMIT 500",
				$tenant_id,
				$after_id,
				$from,
				$to
			)
		);
		return array_map( 'intval', is_array( $ids ) ? $ids : array() );
	}

	/**
	 * Matches still being arranged whose deadline has passed.
	 *
	 * @param string $now       UTC database time.
	 * @param int    $tenant_id Tenant.
	 * @param int    $after_id  Only ids above this one (the next batch).
	 * @return array<int, int>
	 */
	public static function overdue_ids( string $now, int $tenant_id, int $after_id = 0 ): array {
		global $wpdb;

		$matches = Schema::table( 'matches' );
		$ids     = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT id FROM {$matches} WHERE tenant_id = %d AND id > %d AND status IN ( 'open', 'proposing', 'agreed', 'suspended' ) AND deadline_at <= %s ORDER BY id ASC LIMIT 500",
				$tenant_id,
				$after_id,
				$now
			)
		);
		return array_map( 'intval', is_array( $ids ) ? $ids : array() );
	}

	/**
	 * Rounds of a group: id and opening time.
	 *
	 * @param int $group_id  Group.
	 * @param int $tenant_id Tenant.
	 * @return list<array<string, mixed>>
	 */
	public static function group_rounds( int $group_id, int $tenant_id ): array {
		global $wpdb;

		$rounds = Schema::table( 'rounds' );
		$rows   = $wpdb->get_results( $wpdb->prepare( "SELECT id, opens_at FROM {$rounds} WHERE group_id = %d AND tenant_id = %d", $group_id, $tenant_id ), ARRAY_A );
		return is_array( $rows ) ? array_values( $rows ) : array();
	}

	/**
	 * Every drawn match with both teams known, soonest deadline first, for the admin list.
	 *
	 * @param int $limit     Rows.
	 * @param int $tenant_id Tenant.
	 * @param int $offset    Rows to skip (paging).
	 * @return list<array<string, mixed>>
	 */
	public static function for_admin( int $limit, int $tenant_id = 1, int $offset = 0 ): array {
		global $wpdb;

		$matches = Schema::table( 'matches' );
		$rows    = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM {$matches} WHERE tenant_id = %d AND team_a_id IS NOT NULL AND team_b_id IS NOT NULL AND status NOT IN ( 'draft', 'bye' ) ORDER BY deadline_at ASC, id ASC LIMIT %d OFFSET %d",
				$tenant_id,
				$limit,
				max( 0, $offset )
			),
			ARRAY_A
		);
		return is_array( $rows ) ? array_values( $rows ) : array();
	}

	/**
	 * How many matches for_admin() can list.
	 *
	 * @param int $tenant_id Tenant.
	 */
	public static function count_for_admin( int $tenant_id = 1 ): int {
		global $wpdb;

		$matches = Schema::table( 'matches' );
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$matches} WHERE tenant_id = %d AND team_a_id IS NOT NULL AND team_b_id IS NOT NULL AND status NOT IN ( 'draft', 'bye' )", $tenant_id ) );
	}

	/**
	 * Drawn matches that can still take a result: both teams known, being arranged, with a course. For the Wedge simulator.
	 *
	 * @param int $limit     Rows.
	 * @param int $tenant_id Tenant.
	 * @return list<array<string, mixed>>
	 */
	public static function ready_for_result( int $limit, int $tenant_id = 1 ): array {
		global $wpdb;

		$matches = Schema::table( 'matches' );
		$rows    = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM {$matches} WHERE tenant_id = %d AND team_a_id IS NOT NULL AND team_b_id IS NOT NULL AND course_id IS NOT NULL AND status IN ( 'open', 'proposing', 'agreed', 'suspended' ) ORDER BY deadline_at ASC, id ASC LIMIT %d",
				$tenant_id,
				$limit
			),
			ARRAY_A
		);
		return is_array( $rows ) ? array_values( $rows ) : array();
	}
}
