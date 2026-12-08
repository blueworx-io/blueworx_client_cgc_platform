<?php
/**
 * Notifications to the people on a team.
 *
 * @package CGC\Championship
 */

declare(strict_types=1);

namespace CGC\Championship\Infrastructure;

use CGC\Championship\Clock;
use CGC\Championship\DemoMode;
use CGC\Championship\Http\Portal;

// Table names come from Schema::table(), never from input.
// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared

/**
 * Each event writes one cgc_notifications row per person, and an email to the captain and second player
 * (BUILD_BRIEF section 5, Notifications). Emails wait until the database change that caused them has been saved.
 */
final class NotificationService {

	/**
	 * Emails waiting for the commit.
	 *
	 * @var list<array{to: string, data: array<string, mixed>, demo: bool}>
	 */
	private static array $pending = array();

	/**
	 * Notifies a team.
	 *
	 * @param int                  $team_id   Team.
	 * @param string               $type      Notification type, such as "match.proposal".
	 * @param string               $subject   Email subject and notification title.
	 * @param string               $message   Plain text message.
	 * @param int                  $match_id  Match the message is about (0 for none).
	 * @param array<string, mixed> $extra     Extra values kept with the notification.
	 * @param int                  $tenant_id Tenant.
	 * @param bool                 $captains_only Tell only the captain (announcements to captains).
	 */
	public static function team( int $team_id, string $type, string $subject, string $message, int $match_id = 0, array $extra = array(), int $tenant_id = 1, bool $captains_only = false ): void {
		global $wpdb;

		$now = Clock::mysql();
		foreach ( self::recipients( $team_id, $tenant_id ) as $person ) {
			if ( $captains_only && ! $person['captain'] ) {
				continue;
			}
			$wpdb->insert(
				Schema::table( 'notifications' ),
				array(
					'tenant_id'    => $tenant_id,
					'created_at'   => $now,
					'updated_at'   => $now,
					'is_demo'      => DemoMode::enabled() ? 1 : 0,
					'user_id'      => $person['user_id'],
					'type'         => $type,
					'payload_json' => (string) wp_json_encode(
						array_merge(
							$extra,
							array(
								'match_id' => $match_id,
								'subject'  => $subject,
								'message'  => $message,
							)
						)
					),
				)
			);
			if ( $person['core'] && '' !== $person['email'] ) {
				self::$pending[] = array(
					'to'   => $person['email'],
					'data' => array(
						'subject' => $subject,
						'message' => $message,
						'link'    => $match_id > 0 ? Portal::url( array( 'cgc_match' => (string) $match_id ) ) : Portal::url(),
					),
					// Demo or not when it was queued: it stays in the outbox even if demo mode is switched off first.
					// A switch that could not be read counts as demo too: such an email is never delivered for real.
					'demo' => false !== DemoMode::state(),
				);
			}
		}
	}

	/**
	 * Sends the emails queued since the last flush. Called after the database change was saved.
	 */
	public static function flush(): void {
		$pending       = self::$pending;
		self::$pending = array();
		foreach ( $pending as $email ) {
			Notifier::send( $email['to'], 'match-notice', $email['data'], $email['demo'] );
		}
	}

	/**
	 * Drops the queued emails (the change was undone).
	 */
	public static function discard(): void {
		self::$pending = array();
	}

	/**
	 * Notifications of one user, newest first.
	 *
	 * @param int $user_id User.
	 * @param int $limit   Rows.
	 * @return list<array<string, mixed>>
	 */
	public static function for_user( int $user_id, int $limit = 20 ): array {
		global $wpdb;

		$table = Schema::table( 'notifications' );
		$rows  = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} WHERE user_id = %d ORDER BY id DESC LIMIT %d", $user_id, $limit ), ARRAY_A );
		return is_array( $rows ) ? array_values( $rows ) : array();
	}

	/**
	 * People on a team who have joined: user id, email, and whether they are the captain or second player.
	 *
	 * @param int $team_id   Team.
	 * @param int $tenant_id Tenant.
	 * @return list<array{user_id: int, email: string, core: bool, captain: bool}>
	 */
	public static function recipients( int $team_id, int $tenant_id = 1 ): array {
		global $wpdb;

		$members = Schema::table( 'team_members' );
		$players = Schema::table( 'players' );
		$users   = $wpdb->users;
		$rows    = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT m.role, p.user_id, u.user_email FROM {$members} m
				JOIN {$players} p ON p.id = m.player_id
				LEFT JOIN {$users} u ON u.ID = p.user_id
				WHERE m.team_id = %d AND m.tenant_id = %d AND m.left_at IS NULL AND m.invite_status = %s",
				$team_id,
				$tenant_id,
				TeamRepository::ACCEPTED
			),
			ARRAY_A
		);
		$out     = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			if ( (int) $row['user_id'] > 0 ) {
				$out[] = array(
					'user_id' => (int) $row['user_id'],
					'email'   => (string) ( $row['user_email'] ?? '' ),
					'core'    => in_array( (string) $row['role'], array( 'captain', 'player2' ), true ),
					'captain' => 'captain' === (string) $row['role'],
				);
			}
		}
		return $out;
	}
}
