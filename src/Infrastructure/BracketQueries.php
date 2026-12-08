<?php
/**
 * Read-only queries for bracket pages (player portal and public site).
 *
 * @package CGC\Championship
 */

declare(strict_types=1);

namespace CGC\Championship\Infrastructure;

// Table names come from Schema::table(), never from input.
// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery

/**
 * Brackets and groups as the front end shows them. Nothing here writes.
 */
final class BracketQueries {

	/**
	 * Groups whose draw has been published, with their region.
	 *
	 * @param int $tournament_id Tournament.
	 * @param int $tenant_id     Tenant.
	 * @return list<array<string, mixed>>
	 */
	public static function published_groups( int $tournament_id, int $tenant_id = 1 ): array {
		return array_values( array_filter( GroupService::all( $tournament_id, $tenant_id ), static fn( array $g ): bool => ! empty( $g['published'] ) ) );
	}

	/**
	 * One published group, or null (a group whose draw is not published is never shown).
	 *
	 * @param int $group_id  Group.
	 * @param int $tenant_id Tenant.
	 * @return array<string, mixed>|null
	 */
	public static function published_group( int $group_id, int $tenant_id = 1 ): ?array {
		$group = GroupService::get( $group_id, $tenant_id );
		return null !== $group && ! empty( $group['draw_published_at'] ) ? $group : null;
	}

	/**
	 * The matches of one bracket of a group, in round order, with both team names.
	 *
	 * @param int    $group_id  Group.
	 * @param string $bracket   main, second_chance or final.
	 * @param int    $tenant_id Tenant.
	 * @return array<int, list<array<string, mixed>>> Round number to its matches, in slot order.
	 */
	public static function rounds( int $group_id, string $bracket, int $tenant_id = 1 ): array {
		global $wpdb;

		$matches = Schema::table( 'matches' );
		$teams   = Schema::table( 'teams' );
		$rows    = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT m.id, m.round_no, m.slot, m.status, m.team_a_id, m.team_b_id, m.winner_team_id, m.margin_text, m.scheduled_at, m.deadline_at, ta.name AS a_name, tb.name AS b_name
				FROM {$matches} m LEFT JOIN {$teams} ta ON ta.id = m.team_a_id LEFT JOIN {$teams} tb ON tb.id = m.team_b_id
				WHERE m.group_id = %d AND m.bracket = %s AND m.tenant_id = %d ORDER BY m.round_no ASC, m.slot ASC, m.id ASC",
				$group_id,
				$bracket,
				$tenant_id
			),
			ARRAY_A
		);
		$out     = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$out[ (int) $row['round_no'] ][] = $row;
		}
		return $out;
	}

	/**
	 * Which brackets a group has matches in.
	 *
	 * @param int $group_id  Group.
	 * @param int $tenant_id Tenant.
	 * @return list<string> Subset of main, second_chance, final.
	 */
	public static function brackets( int $group_id, int $tenant_id = 1 ): array {
		global $wpdb;

		$matches = Schema::table( 'matches' );
		$found   = $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT bracket FROM {$matches} WHERE group_id = %d AND tenant_id = %d", $group_id, $tenant_id ) );
		$found   = is_array( $found ) ? array_map( 'strval', $found ) : array();
		return array_values( array_intersect( array( 'main', 'second_chance', 'final' ), $found ) );
	}

	/**
	 * Events with a leaderboard: every Regional Final that has an entry, then the Grand Final.
	 *
	 * @param int $tournament_id Tournament.
	 * @param int $tenant_id     Tenant.
	 * @return list<array<string, mixed>> Event rows (see FinalsService::events()) with entry_count.
	 */
	public static function events_with_entries( int $tournament_id, int $tenant_id = 1 ): array {
		global $wpdb;

		$entries = Schema::table( 'final_entries' );
		$out     = array();
		foreach ( FinalsService::events( $tournament_id, $tenant_id ) as $event ) {
			$count = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$entries} WHERE event_id = %d AND tenant_id = %d AND status NOT IN ( 'withdrawn', 'superseded' )", (int) $event['id'], $tenant_id ) );
			if ( $count > 0 ) {
				$event['entry_count'] = $count;
				$out[]                = $event;
			}
		}
		return $out;
	}
}
