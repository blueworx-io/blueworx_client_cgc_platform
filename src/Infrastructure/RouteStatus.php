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
		$status = (string) $team['status'];
		if ( 'withdrawn' === $status ) {
			return self::make( __( 'Withdrawn', 'cgc' ), 'out' );
		}
		if ( 'dq' === $status ) {
			return self::make( __( 'Disqualified', 'cgc' ), 'out' );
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
			$where = trim( (string) $entry['event_name'] . ( '' === (string) $entry['venue_name'] ? '' : ', ' . $entry['venue_name'] ) . ( empty( $entry['event_date'] ) ? '' : ', ' . wp_date( 'j M', strtotime( (string) $entry['event_date'] . ' 12:00:00 UTC' ) ) ), ' ,' );
			if ( 'eliminated' === $entry['entry_status'] ) {
				/* translators: %s: event name. */
				return self::make( sprintf( __( 'Finished at %s', 'cgc' ), (string) $entry['event_name'] ), 'out' );
			}
			/* translators: %s: event, venue and date. */
			return self::make( sprintf( __( 'Qualified: %s', 'cgc' ), $where ), 'qualified' );
		}

		$group_id = (int) ( $team['group_id'] ?? 0 );
		$group    = $group_id > 0 ? GroupService::get( $group_id, $tenant_id ) : null;
		if ( null === $group || empty( $group['draw_published_at'] ) ) {
			return self::make( in_array( $status, array( 'draft' ), true ) ? __( 'Entry not finished', 'cgc' ) : __( 'Waiting for the draw', 'cgc' ), 'waiting' );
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
		$rows    = is_array( $rows ) ? $rows : array();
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
