<?php
/**
 * Announcements from the organisers to a cohort of players.
 *
 * @package CGC\Championship
 */

declare(strict_types=1);

namespace CGC\Championship\Infrastructure;

use CGC\Championship\Clock;
use CGC\Championship\Domain\Notification\Audience;
use CGC\Championship\Domain\Notification\NotificationTypes;
use WP_Error;

// Table names come from Schema::table(), never from input.
// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare

/**
 * Sends an announcement (BUILD_BRIEF section 4, "Send announcements by cohort"): an in-app notification for each
 * person reached, and optionally an email to each captain and second player. The email goes through Notifier, so
 * demo mode logs it in the outbox instead of sending it. Each person's copy is a cgc_notifications row tied to the
 * announcement, and its read_at is the read receipt.
 */
final class AnnouncementService {

	/**
	 * Team statuses that are still in the championship.
	 *
	 * @var list<string>
	 */
	private const ENTERED = array( 'paid', 'approved', 'active', 'eliminated', 'qualified' );

	/**
	 * Match statuses that count as "unplayed": nobody has a result yet.
	 *
	 * @var list<string>
	 */
	private const UNPLAYED = array( 'open', 'proposing', 'agreed', 'suspended' );

	/**
	 * The people an audience reaches.
	 *
	 * @param array{regions: list<int>, groups: list<int>, brackets: list<string>, rounds: list<int>, unplayed_hours: int, captains_only: bool} $audience  Normalised audience.
	 * @param int                                                                                                                               $tenant_id Tenant.
	 * @return list<array{user_id: int, email: string, core: bool, team_id: int}>
	 */
	public static function recipients( array $audience, int $tenant_id = 1 ): array {
		global $wpdb;

		$members = Schema::table( 'team_members' );
		$players = Schema::table( 'players' );
		$teams   = Schema::table( 'teams' );
		$groups  = Schema::table( 'groups' );
		$matches = Schema::table( 'matches' );
		$users   = $wpdb->users;

		$where  = array( 'm.tenant_id = %d', 'm.left_at IS NULL', 'm.invite_status = %s', 't.tenant_id = %d' );
		$params = array( $tenant_id, TeamRepository::ACCEPTED, $tenant_id );

		$where[] = 't.status IN (' . implode( ',', array_fill( 0, count( self::ENTERED ), '%s' ) ) . ')';
		$params  = array_merge( $params, self::ENTERED );

		if ( array() !== $audience['regions'] ) {
			$where[] = 'COALESCE(g.region_id, t.region_id) IN (' . implode( ',', array_fill( 0, count( $audience['regions'] ), '%d' ) ) . ')';
			$params  = array_merge( $params, $audience['regions'] );
		}
		if ( array() !== $audience['groups'] ) {
			$where[] = 't.group_id IN (' . implode( ',', array_fill( 0, count( $audience['groups'] ), '%d' ) ) . ')';
			$params  = array_merge( $params, $audience['groups'] );
		}
		if ( Audience::needs_matches( $audience ) ) {
			// One match has to satisfy bracket, round and "unplayed" together: "round 3, unplayed" means a round 3 match.
			$match  = array( 'x.tenant_id = %d', '( x.team_a_id = t.id OR x.team_b_id = t.id )' );
			$params = array_merge( $params, array( $tenant_id ) );
			if ( array() !== $audience['brackets'] ) {
				$match[] = 'x.bracket IN (' . implode( ',', array_fill( 0, count( $audience['brackets'] ), '%s' ) ) . ')';
				$params  = array_merge( $params, $audience['brackets'] );
			}
			if ( array() !== $audience['rounds'] ) {
				$match[] = 'x.round_no IN (' . implode( ',', array_fill( 0, count( $audience['rounds'] ), '%d' ) ) . ')';
				$params  = array_merge( $params, $audience['rounds'] );
			}
			if ( $audience['unplayed_hours'] > 0 ) {
				$limit    = Clock::now()->modify( '+' . $audience['unplayed_hours'] . ' hours' )->format( 'Y-m-d H:i:s' );
				$match[]  = 'x.status IN (' . implode( ',', array_fill( 0, count( self::UNPLAYED ), '%s' ) ) . ')';
				$params   = array_merge( $params, self::UNPLAYED );
				$match[]  = 'x.deadline_at IS NOT NULL AND x.deadline_at <= %s';
				$params[] = $limit;
			}
			$where[] = "EXISTS ( SELECT 1 FROM {$matches} x WHERE " . implode( ' AND ', $match ) . ' )';
		}
		if ( $audience['captains_only'] ) {
			$where[] = "m.role = 'captain'";
		}

		$sql  = "SELECT DISTINCT m.role, m.team_id, p.user_id, u.user_email FROM {$members} m
			JOIN {$teams} t ON t.id = m.team_id
			LEFT JOIN {$groups} g ON g.id = t.group_id
			JOIN {$players} p ON p.id = m.player_id
			LEFT JOIN {$users} u ON u.ID = p.user_id
			WHERE " . implode( ' AND ', $where ) . ' ORDER BY m.team_id ASC, m.id ASC';
		$rows = $wpdb->get_results( $wpdb->prepare( $sql, $params ), ARRAY_A );

		$out = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$user = (int) $row['user_id'];
			if ( $user <= 0 || isset( $out[ $user ] ) ) {
				continue; // A person is told once, whatever teams or roles they have.
			}
			$out[ $user ] = array(
				'user_id' => $user,
				'email'   => (string) ( $row['user_email'] ?? '' ),
				'core'    => in_array( (string) $row['role'], array( 'captain', 'player2' ), true ),
				'team_id' => (int) $row['team_id'],
			);
		}
		return array_values( $out );
	}

	/**
	 * Region id => name for a tournament.
	 *
	 * @param int $tournament Tournament.
	 * @param int $tenant_id  Tenant.
	 * @return array<int, string>
	 */
	public static function regions( int $tournament, int $tenant_id = 1 ): array {
		global $wpdb;

		$table = Schema::table( 'regions' );
		$rows  = $wpdb->get_results( $wpdb->prepare( "SELECT id, name FROM {$table} WHERE tournament_id = %d AND tenant_id = %d ORDER BY id ASC", $tournament, $tenant_id ), ARRAY_A );
		$out   = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$out[ (int) $row['id'] ] = (string) $row['name'];
		}
		return $out;
	}

	/**
	 * Sends an announcement.
	 *
	 * @param array{regions: list<int>, groups: list<int>, brackets: list<string>, rounds: list<int>, unplayed_hours: int, captains_only: bool} $audience  Normalised audience.
	 * @param string                                                                                                                            $subject   Subject.
	 * @param string                                                                                                                            $body      Message.
	 * @param bool                                                                                                                              $email     Also email the captain and second player of each team.
	 * @param int                                                                                                                               $sent_by   Sender.
	 * @param int                                                                                                                               $tenant_id Tenant.
	 * @return array{id: int, recipients: int}|WP_Error
	 */
	public static function send( array $audience, string $subject, string $body, bool $email, int $sent_by, int $tenant_id = 1 ): array|WP_Error {
		global $wpdb;

		$subject = mb_substr( trim( $subject ), 0, 190 );
		$body    = mb_substr( trim( $body ), 0, 5000 );
		if ( '' === $subject || '' === $body ) {
			return new WP_Error( 'cgc_announcement_empty', __( 'Write a subject and a message first.', 'cgc' ) );
		}
		$people = self::recipients( $audience, $tenant_id );
		if ( array() === $people ) {
			return new WP_Error( 'cgc_announcement_nobody', __( 'That audience reaches nobody, so nothing was sent. Change the audience and check it again.', 'cgc' ) );
		}

		$now      = Clock::mysql();
		$inserted = $wpdb->insert(
			Schema::table( 'announcements' ),
			array(
				'tenant_id'       => $tenant_id,
				'created_at'      => $now,
				'updated_at'      => $now,
				'is_demo'         => \CGC\Championship\DemoMode::enabled() ? 1 : 0,
				'audience_json'   => (string) wp_json_encode( $audience ),
				'subject'         => mb_substr( $subject, 0, 191 ),
				'body'            => $body,
				'channels'        => $email ? 'in_app,email' : 'in_app',
				'sent_by'         => $sent_by,
				'sent_at'         => $now,
				'recipient_count' => count( $people ),
			)
		);
		if ( false === $inserted ) {
			return new WP_Error( 'cgc_db_error', __( 'The database could not save that, so nothing was sent. Try again.', 'cgc' ) );
		}
		$id = (int) $wpdb->insert_id;
		NotificationService::to_people( $people, NotificationTypes::ANNOUNCEMENT, mb_substr( $subject, 0, 191 ), $body, 0, array( 'announcement_id' => $id ), $tenant_id, $id, $email );
		NotificationService::release();
		AuditLogger::log(
			'announcement.send',
			'announcement',
			$id,
			sprintf( 'Announcement "%s" sent to %d people.', mb_substr( $subject, 0, 80 ), count( $people ) ),
			null,
			array(
				'audience'   => $audience,
				'recipients' => count( $people ),
				'email'      => $email,
			),
			$tenant_id
		);
		return array(
			'id'         => $id,
			'recipients' => count( $people ),
		);
	}

	/**
	 * Announcements sent so far, newest first, with how many people read each.
	 *
	 * @param int $limit     Rows.
	 * @param int $tenant_id Tenant.
	 * @param int $offset    Rows to skip (paging).
	 * @return list<array<string, mixed>> Rows plus read_count.
	 */
	public static function recent( int $limit = 25, int $tenant_id = 1, int $offset = 0 ): array {
		global $wpdb;

		$table = Schema::table( 'announcements' );
		$notes = Schema::table( 'notifications' );
		$rows  = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT a.*, ( SELECT COUNT(*) FROM {$notes} n WHERE n.announcement_id = a.id AND n.read_at IS NOT NULL ) AS read_count
				FROM {$table} a WHERE a.tenant_id = %d ORDER BY a.id DESC LIMIT %d OFFSET %d",
				$tenant_id,
				$limit,
				max( 0, $offset )
			),
			ARRAY_A
		);
		return is_array( $rows ) ? array_values( $rows ) : array();
	}

	/**
	 * How many announcements were sent.
	 *
	 * @param int $tenant_id Tenant.
	 */
	public static function count_sent( int $tenant_id = 1 ): int {
		global $wpdb;

		$table = Schema::table( 'announcements' );
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE tenant_id = %d", $tenant_id ) );
	}

	/**
	 * One announcement, or null.
	 *
	 * @param int $id        Announcement.
	 * @param int $tenant_id Tenant.
	 * @return array<string, mixed>|null
	 */
	public static function get( int $id, int $tenant_id = 1 ): ?array {
		global $wpdb;

		$table = Schema::table( 'announcements' );
		$row   = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d AND tenant_id = %d", $id, $tenant_id ), ARRAY_A );
		return is_array( $row ) ? $row : null;
	}

	/**
	 * Read receipts of an announcement: who got it and when they read it.
	 *
	 * @param int $id        Announcement.
	 * @param int $tenant_id Tenant.
	 * @return list<array{user_id: int, name: string, read_at: string|null, emailed_at: string|null}>
	 */
	public static function receipts( int $id, int $tenant_id = 1 ): array {
		global $wpdb;

		$notes = Schema::table( 'notifications' );
		$users = $wpdb->users;
		$rows  = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT n.user_id, n.read_at, n.emailed_at, u.display_name FROM {$notes} n LEFT JOIN {$users} u ON u.ID = n.user_id
				WHERE n.announcement_id = %d AND n.tenant_id = %d ORDER BY n.id ASC",
				$id,
				$tenant_id
			),
			ARRAY_A
		);
		$out   = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$out[] = array(
				'user_id'    => (int) $row['user_id'],
				'name'       => (string) ( $row['display_name'] ?? '' ),
				'read_at'    => empty( $row['read_at'] ) ? null : (string) $row['read_at'],
				'emailed_at' => empty( $row['emailed_at'] ) ? null : (string) $row['emailed_at'],
			);
		}
		return $out;
	}
}
