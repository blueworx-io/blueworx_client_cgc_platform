<?php
/**
 * Reads and small writes on matches, their events and who may act on them.
 *
 * @package CGC\Championship
 */

declare(strict_types=1);

namespace CGC\Championship\Infrastructure;

use CGC\Championship\Clock;
use CGC\Championship\DemoMode;
use DateTimeImmutable;
use DateTimeZone;

// Table names come from Schema::table(), never from input.
// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared

/**
 * Match statuses used while teams arrange a match (BUILD_BRIEF section 6, state machine):
 * pending_opponent, open, proposing, agreed, suspended, awaiting_admin, then completed.
 * Then result_submitted (a scorecard waits for the other team) and disputed (an organiser rules), before completed.
 */
final class MatchRepository {

	public const OPEN           = 'open';
	public const PROPOSING      = 'proposing';
	public const AGREED         = 'agreed';
	public const SUSPENDED      = 'suspended';
	public const AWAITING_ADMIN = 'awaiting_admin';
	public const COMPLETED      = 'completed';
	public const SUBMITTED      = 'result_submitted';
	public const DISPUTED       = 'disputed';

	/**
	 * Statuses in which the teams are still arranging the match and the deadline policy applies.
	 *
	 * @var list<string>
	 */
	public const ARRANGING = array( self::OPEN, self::PROPOSING, self::AGREED, self::SUSPENDED );

	/**
	 * One match.
	 *
	 * @param int $id        Match id.
	 * @param int $tenant_id Tenant.
	 * @return array<string, mixed>|null
	 */
	public static function get( int $id, int $tenant_id = 1 ): ?array {
		global $wpdb;

		$table = Schema::table( 'matches' );
		$row   = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d AND tenant_id = %d", $id, $tenant_id ), ARRAY_A );
		return is_array( $row ) ? $row : null;
	}

	/**
	 * One match by its code (such as CGC27-NW-G2-M-R3-05).
	 *
	 * @param string $code      Match code.
	 * @param int    $tenant_id Tenant.
	 * @return array<string, mixed>|null
	 */
	public static function by_code( string $code, int $tenant_id = 1 ): ?array {
		global $wpdb;

		$table = Schema::table( 'matches' );
		$row   = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE code = %s AND tenant_id = %d ORDER BY id ASC LIMIT 1", $code, $tenant_id ), ARRAY_A );
		return is_array( $row ) ? $row : null;
	}

	/**
	 * Opening and closing time of the round a match belongs to.
	 *
	 * @param array<string, mixed> $fixture     Match row.
	 * @param int                  $tenant_id Tenant.
	 * @return array{opens_at: ?string, closes_at: ?string}
	 */
	public static function window( array $fixture, int $tenant_id = 1 ): array {
		global $wpdb;

		$table = Schema::table( 'rounds' );
		$row   = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT opens_at, closes_at FROM {$table} WHERE group_id = %d AND bracket = %s AND round_no = %d AND tenant_id = %d ORDER BY id ASC LIMIT 1",
				(int) $fixture['group_id'],
				(string) $fixture['bracket'],
				(int) $fixture['round_no'],
				$tenant_id
			),
			ARRAY_A
		);
		return array(
			'opens_at'  => is_array( $row ) && ! empty( $row['opens_at'] ) ? (string) $row['opens_at'] : null,
			'closes_at' => is_array( $row ) && ! empty( $row['closes_at'] ) ? (string) $row['closes_at'] : null,
		);
	}

	/**
	 * When the round of a match opens, or null when it has no opening time.
	 *
	 * @param array<string, mixed> $fixture   Match row.
	 * @param int                  $tenant_id Tenant.
	 */
	public static function opens_at( array $fixture, int $tenant_id = 1 ): ?DateTimeImmutable {
		return self::time( self::window( $fixture, $tenant_id )['opens_at'] );
	}

	/**
	 * Matches of a team that are drawn against a known opponent, soonest deadline first.
	 *
	 * @param int $team_id   Team.
	 * @param int $tenant_id Tenant.
	 * @return list<array<string, mixed>> Match rows with team_a_name, team_b_name and course_name.
	 */
	public static function for_team( int $team_id, int $tenant_id = 1 ): array {
		global $wpdb;

		$table = Schema::table( 'matches' );
		$rows  = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT m.* FROM {$table} m
				WHERE ( m.team_a_id = %d OR m.team_b_id = %d ) AND m.tenant_id = %d AND m.team_a_id IS NOT NULL AND m.team_b_id IS NOT NULL
				AND m.status NOT IN ( 'draft', 'bye', 'pending_opponent' )
				ORDER BY m.deadline_at ASC, m.id ASC",
				$team_id,
				$team_id,
				$tenant_id
			),
			ARRAY_A
		);
		return array_map( array( self::class, 'with_names' ), is_array( $rows ) ? array_values( $rows ) : array() );
	}

	/**
	 * A match row with the team and course names added.
	 *
	 * @param array<string, mixed> $fixture Match row.
	 * @return array<string, mixed>
	 */
	public static function with_names( array $fixture ): array {
		$fixture['team_a_name'] = self::team_name( (int) $fixture['team_a_id'] );
		$fixture['team_b_name'] = self::team_name( (int) $fixture['team_b_id'] );
		$course                 = empty( $fixture['course_id'] ) ? null : CourseRepository::get_course( (int) $fixture['course_id'] );
		$fixture['course_name'] = null === $course ? '' : (string) $course['name'];
		return $fixture;
	}

	/**
	 * A team's name.
	 *
	 * @param int $team_id Team.
	 */
	public static function team_name( int $team_id ): string {
		$team = $team_id > 0 ? TeamRepository::get( $team_id ) : null;
		return null === $team ? __( 'To be decided', 'cgc' ) : (string) $team['name'];
	}

	/**
	 * Events of a match, oldest first.
	 *
	 * @param int    $match_id  Match.
	 * @param string $kind      Only this kind, or empty for all.
	 * @param int    $tenant_id Tenant.
	 * @return list<array<string, mixed>> Each row has the payload decoded into "payload".
	 */
	public static function events( int $match_id, string $kind = '', int $tenant_id = 1 ): array {
		global $wpdb;

		$table = Schema::table( 'match_events' );
		$sql   = "SELECT * FROM {$table} WHERE match_id = %d AND tenant_id = %d" . ( '' === $kind ? '' : ' AND kind = %s' ) . ' ORDER BY id ASC';
		$args  = '' === $kind ? array( $match_id, $tenant_id ) : array( $match_id, $tenant_id, $kind );
		$rows  = $wpdb->get_results( $wpdb->prepare( $sql, $args ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Built from fixed text above.
		$out   = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$payload        = json_decode( (string) ( $row['payload_json'] ?? '' ), true );
			$row['payload'] = is_array( $payload ) ? $payload : array();
			$out[]          = $row;
		}
		return $out;
	}

	/**
	 * Records an event on a match.
	 *
	 * @param int                  $match_id  Match.
	 * @param string               $kind      Event kind.
	 * @param int                  $team_id   Team it is about (0 for none).
	 * @param int                  $user_id   User who caused it (0 for the system).
	 * @param array<string, mixed> $payload   Details.
	 * @param int                  $tenant_id Tenant.
	 * @return int|false Event id.
	 */
	public static function add_event( int $match_id, string $kind, int $team_id, int $user_id, array $payload = array(), int $tenant_id = 1 ): int|false {
		global $wpdb;

		$ok = $wpdb->insert(
			Schema::table( 'match_events' ),
			self::base_row( $tenant_id ) + array(
				'match_id'     => $match_id,
				'team_id'      => $team_id > 0 ? $team_id : null,
				'user_id'      => $user_id > 0 ? $user_id : null,
				'kind'         => $kind,
				'payload_json' => (string) wp_json_encode( $payload ),
			)
		);
		return false === $ok ? false : (int) $wpdb->insert_id;
	}

	/**
	 * Columns every row shares.
	 *
	 * @param int $tenant_id Tenant.
	 * @return array<string, mixed>
	 */
	public static function base_row( int $tenant_id = 1 ): array {
		$now = Clock::mysql();
		return array(
			'tenant_id'  => $tenant_id,
			'created_at' => $now,
			'updated_at' => $now,
			'is_demo'    => DemoMode::enabled() ? 1 : 0,
		);
	}

	/**
	 * Which team of the match a user belongs to. 0 when the user is on neither team.
	 *
	 * @param array<string, mixed> $fixture     Match row.
	 * @param int                  $user_id   WordPress user.
	 * @param bool                 $core_only Only the captain and the second player count.
	 * @param int                  $tenant_id Tenant.
	 */
	public static function team_of_user( array $fixture, int $user_id, bool $core_only, int $tenant_id = 1 ): int {
		global $wpdb;

		$player = $user_id > 0 ? PlayerRepository::get_by_user( $user_id, $tenant_id ) : null;
		if ( null === $player ) {
			return 0;
		}
		$members = Schema::table( 'team_members' );
		$sql     = "SELECT team_id FROM {$members} WHERE player_id = %d AND team_id IN ( %d, %d ) AND tenant_id = %d AND left_at IS NULL AND invite_status = %s"
			. ( $core_only ? " AND role IN ( 'captain', 'player2' )" : '' ) . ' LIMIT 1';
		$team    = $wpdb->get_var( $wpdb->prepare( $sql, (int) $player['id'], (int) $fixture['team_a_id'], (int) $fixture['team_b_id'], $tenant_id, TeamRepository::ACCEPTED ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Built from fixed text above.
		return null === $team ? 0 : (int) $team;
	}

	/**
	 * The team that is home in a match (team A when none was set).
	 *
	 * @param array<string, mixed> $fixture Match row.
	 */
	public static function home_team( array $fixture ): int {
		return (int) ( $fixture['home_team_id'] ?? 0 ) > 0 ? (int) $fixture['home_team_id'] : (int) $fixture['team_a_id'];
	}

	/**
	 * The other team in a match.
	 *
	 * @param array<string, mixed> $fixture   Match row.
	 * @param int                  $team_id One of the two teams.
	 */
	public static function opponent( array $fixture, int $team_id ): int {
		return (int) $fixture['team_a_id'] === $team_id ? (int) $fixture['team_b_id'] : (int) $fixture['team_a_id'];
	}

	/**
	 * A UTC database time as a date object.
	 *
	 * @param string|null $mysql Time as Y-m-d H:i:s in UTC.
	 */
	public static function time( ?string $mysql ): ?DateTimeImmutable {
		if ( null === $mysql || '' === $mysql ) {
			return null;
		}
		try {
			return new DateTimeImmutable( $mysql, new DateTimeZone( 'UTC' ) );
		} catch ( \Exception $e ) {
			unset( $e );
			return null;
		}
	}
}
