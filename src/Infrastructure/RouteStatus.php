<?php
/**
 * Where a team is in the championship, in a short phrase ("In Main R3", "2nd Chance R2", "Qualified: ...").
 *
 * @package CGC\Championship
 */

declare(strict_types=1);

namespace CGC\Championship\Infrastructure;

// Table names come from Schema::table(), never from input.
// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery

/**
 * Route status for the player dashboard and the entrants table. Read-only.
 */
final class RouteStatus {

	/**
	 * Teams read per batch, so an IN list stays a sensible size.
	 */
	private const BATCH = 500;

	/**
	 * Route status of one team.
	 *
	 * @param int $team_id   Team.
	 * @param int $tenant_id Tenant.
	 * @return array{label: string, tone: string} Tone: main, second, qualified, out, waiting.
	 */
	public static function for_team( int $team_id, int $tenant_id = 1 ): array {
		global $wpdb;

		$team = TeamRepository::get( $team_id, $tenant_id );
		if ( null === $team ) {
			return self::make( __( 'Not entered', 'cgc' ), 'out' );
		}
		if ( in_array( (string) $team['status'], array( 'withdrawn', 'dq' ), true ) ) {
			return self::decide( $team, null, null, array() );
		}

		$entries = Schema::table( 'final_entries' );
		$events  = Schema::table( 'final_events' );
		$venues  = Schema::table( 'venues' );
		$courses = Schema::table( 'courses' );
		$entry   = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT e.status AS entry_status, ev.name AS event_name, ev.event_date, ev.kind, c.name AS venue_name FROM {$entries} e
				JOIN {$events} ev ON ev.id = e.event_id LEFT JOIN {$venues} v ON v.id = ev.venue_id LEFT JOIN {$courses} c ON c.id = v.course_id
				WHERE e.team_id = %d AND e.tenant_id = %d AND e.status IN ( 'entered', 'qualified', 'eliminated', 'finished' ) ORDER BY ev.kind = 'grand_final' DESC, e.id DESC LIMIT 1",
				$team_id,
				$tenant_id
			),
			ARRAY_A
		);
		if ( is_array( $entry ) ) {
			return self::decide( $team, $entry, null, array() );
		}

		$group_id = (int) ( $team['group_id'] ?? 0 );
		$group    = $group_id > 0 ? GroupService::get( $group_id, $tenant_id ) : null;
		if ( null === $group || empty( $group['draw_published_at'] ) ) {
			return self::decide( $team, null, $group, array() );
		}

		$matches = Schema::table( 'matches' );
		$rows    = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT bracket, round_no, status, winner_team_id, loser_next_match_id, next_match_id FROM {$matches}
				WHERE group_id = %d AND tenant_id = %d AND ( team_a_id = %d OR team_b_id = %d ) AND status <> 'draft' ORDER BY id DESC",
				$group_id,
				$tenant_id,
				$team_id,
				$team_id
			),
			ARRAY_A
		);
		return self::decide( $team, null, $group, is_array( $rows ) ? $rows : array() );
	}

	/**
	 * Route status of many teams in three queries per 500 teams (final entries, groups, matches), for the CSV export
	 * and the entrants table. Gives the same answers as for_team().
	 *
	 * @param list<array<string, mixed>> $teams     Team rows with at least id, status and group_id.
	 * @param int                        $tenant_id Tenant.
	 * @return array<int, array{label: string, tone: string}> Team id => route status.
	 */
	public static function for_teams( array $teams, int $tenant_id = 1 ): array {
		$out = array();
		foreach ( array_chunk( $teams, self::BATCH ) as $batch ) {
			$out += self::batch( $batch, $tenant_id );
		}
		return $out;
	}

	/**
	 * One batch of for_teams().
	 *
	 * @param list<array<string, mixed>> $teams     Team rows.
	 * @param int                        $tenant_id Tenant.
	 * @return array<int, array{label: string, tone: string}>
	 */
	private static function batch( array $teams, int $tenant_id ): array {
		global $wpdb;

		$ids    = array_map( static fn( array $t ): int => (int) $t['id'], $teams );
		$groups = array_values( array_unique( array_filter( array_map( static fn( array $t ): int => (int) ( $t['group_id'] ?? 0 ), $teams ) ) ) );
		$in_ids = implode( ',', $ids );

		// The first row per team wins: the Grand Final first, then the newest entry, as in for_team().
		$entries = Schema::table( 'final_entries' );
		$events  = Schema::table( 'final_events' );
		$venues  = Schema::table( 'venues' );
		$courses = Schema::table( 'courses' );
		$found   = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT e.team_id, e.status AS entry_status, ev.name AS event_name, ev.event_date, ev.kind, c.name AS venue_name FROM {$entries} e
				JOIN {$events} ev ON ev.id = e.event_id LEFT JOIN {$venues} v ON v.id = ev.venue_id LEFT JOIN {$courses} c ON c.id = v.course_id
				WHERE e.team_id IN ( {$in_ids} ) AND e.tenant_id = %d AND e.status IN ( 'entered', 'qualified', 'eliminated', 'finished' ) ORDER BY ev.kind = 'grand_final' DESC, e.id DESC",
				$tenant_id
			),
			ARRAY_A
		);
		$entry   = array();
		foreach ( is_array( $found ) ? $found : array() as $row ) {
			$entry[ (int) $row['team_id'] ] ??= $row;
		}

		$group_rows = array();
		$matches_of = array();
		if ( array() !== $groups ) {
			$in_groups = implode( ',', $groups );
			$table     = Schema::table( 'groups' );
			$found     = $wpdb->get_results( $wpdb->prepare( "SELECT id, draw_published_at FROM {$table} WHERE id IN ( {$in_groups} ) AND tenant_id = %d", $tenant_id ), ARRAY_A );
			foreach ( is_array( $found ) ? $found : array() as $row ) {
				$group_rows[ (int) $row['id'] ] = $row;
			}
			$table = Schema::table( 'matches' );
			$found = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT group_id, team_a_id, team_b_id, bracket, round_no, status, winner_team_id, loser_next_match_id, next_match_id FROM {$table}
					WHERE group_id IN ( {$in_groups} ) AND tenant_id = %d AND status <> 'draft' ORDER BY id DESC",
					$tenant_id
				),
				ARRAY_A
			);
			foreach ( is_array( $found ) ? $found : array() as $row ) {
				foreach ( array( (int) $row['team_a_id'], (int) $row['team_b_id'] ) as $side ) {
					if ( $side > 0 ) {
						$matches_of[ (int) $row['group_id'] ][ $side ][] = $row;
					}
				}
			}
		}

		$out = array();
		foreach ( $teams as $team ) {
			$id    = (int) $team['id'];
			$group = (int) ( $team['group_id'] ?? 0 );
			// The integer-keyed rows stay in the "newest first" order the query used.
			$out[ $id ] = self::decide( $team, $entry[ $id ] ?? null, $group_rows[ $group ] ?? null, $matches_of[ $group ][ $id ] ?? array() );
		}
		return $out;
	}

	/**
	 * The route of a team from what was read about it.
	 *
	 * @param array<string, mixed>       $team  Team row: id, status, group_id.
	 * @param array<string, mixed>|null  $entry Its final entry (Grand Final first, then newest), or null.
	 * @param array<string, mixed>|null  $group Its group (draw_published_at), or null.
	 * @param list<array<string, mixed>> $rows  Its non-draft matches in its group, newest first.
	 * @return array{label: string, tone: string}
	 */
	private static function decide( array $team, ?array $entry, ?array $group, array $rows ): array {
		$team_id = (int) $team['id'];
		$status  = (string) $team['status'];
		if ( 'withdrawn' === $status ) {
			return self::make( __( 'Withdrawn', 'cgc' ), 'out' );
		}
		if ( 'dq' === $status ) {
			return self::make( __( 'Disqualified', 'cgc' ), 'out' );
		}

		if ( null !== $entry ) {
			$where = trim( (string) $entry['event_name'] . ( '' === (string) $entry['venue_name'] ? '' : ', ' . $entry['venue_name'] ) . ( empty( $entry['event_date'] ) ? '' : ', ' . wp_date( 'j M', (int) strtotime( (string) $entry['event_date'] . ' 12:00:00 UTC' ) ) ), ' ,' );
			if ( 'eliminated' === $entry['entry_status'] ) {
				/* translators: %s: event name. */
				return self::make( sprintf( __( 'Finished at %s', 'cgc' ), (string) $entry['event_name'] ), 'out' );
			}
			/* translators: %s: event, venue and date. */
			return self::make( sprintf( __( 'Qualified: %s', 'cgc' ), $where ), 'qualified' );
		}

		if ( null === $group || empty( $group['draw_published_at'] ) ) {
			return self::make( 'draft' === $status ? __( 'Entry not finished', 'cgc' ) : __( 'Waiting for the draw', 'cgc' ), 'waiting' );
		}

		foreach ( $rows as $row ) {
			if ( ! in_array( (string) $row['status'], array( 'completed', 'bye' ), true ) ) {
				return self::in_round( (string) $row['bracket'], (int) $row['round_no'] );
			}
		}
		foreach ( $rows as $row ) {
			if ( 'completed' !== (string) $row['status'] ) {
				continue;
			}
			if ( (int) $row['winner_team_id'] === $team_id ) {
				return empty( $row['next_match_id'] )
					? self::make( 'second_chance' === $row['bracket'] ? __( 'Won the 2nd Chance bracket', 'cgc' ) : __( 'Won the Main bracket', 'cgc' ), 'qualified' )
					: self::make( __( 'Through, waiting for an opponent', 'cgc' ), 'main' );
			}
			return 'main' === $row['bracket'] && ! empty( $row['loser_next_match_id'] )
				? self::make( __( 'Dropped to the 2nd Chance bracket', 'cgc' ), 'second' )
				: self::make( __( 'Knocked out', 'cgc' ), 'out' );
		}
		return self::make( __( 'Waiting for the first match', 'cgc' ), 'waiting' );
	}

	/**
	 * "In Main R3" and its tone.
	 *
	 * @param string $bracket  main, second_chance or final.
	 * @param int    $round_no Round number.
	 * @return array{label: string, tone: string}
	 */
	private static function in_round( string $bracket, int $round_no ): array {
		if ( 'second_chance' === $bracket ) {
			/* translators: %d: round number. */
			return self::make( sprintf( __( '2nd Chance R%d', 'cgc' ), $round_no ), 'second' );
		}
		if ( 'final' === $bracket ) {
			return self::make( __( 'In the Group Final', 'cgc' ), 'main' );
		}
		/* translators: %d: round number. */
		return self::make( sprintf( __( 'In Main R%d', 'cgc' ), $round_no ), 'main' );
	}

	/**
	 * The answer.
	 *
	 * @param string $label Words.
	 * @param string $tone  Colour hint.
	 * @return array{label: string, tone: string}
	 */
	private static function make( string $label, string $tone ): array {
		return array(
			'label' => $label,
			'tone'  => $tone,
		);
	}
}
