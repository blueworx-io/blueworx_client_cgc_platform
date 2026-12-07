<?php
/**
 * Notifications to players and organisers.
 *
 * @package CGC\Championship
 */

declare(strict_types=1);

namespace CGC\Championship\Infrastructure;

use CGC\Championship\Clock;
use CGC\Championship\DemoMode;
use CGC\Championship\Domain\Notification\NotificationTypes;
use CGC\Championship\Http\Portal;

// Table names come from Schema::table(), never from input.
// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared

/**
 * Each event writes one cgc_notifications row per person, and an email to the captain and second player
 * (BUILD_BRIEF section 5, Notifications). Emails wait until the database change that caused them has been saved.
 * The email template of each type is listed in NotificationTypes. All mail goes through Notifier, which logs
 * it instead of sending it while demo mode is on.
 */
final class NotificationService {

	/**
	 * Emails waiting for the commit.
	 *
	 * @var list<array{to: string, template: string, data: array<string, mixed>, demo: bool, notification_id: int}>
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
	 */
	public static function team( int $team_id, string $type, string $subject, string $message, int $match_id = 0, array $extra = array(), int $tenant_id = 1 ): void {
		self::to_people( self::recipients( $team_id, $tenant_id ), $type, $subject, $message, $match_id, $extra, $tenant_id );
	}

	/**
	 * Notifies a list of people.
	 *
	 * @param list<array{user_id: int, email: string, core: bool}> $people          Who gets it. "core" people also get an email.
	 * @param string                                               $type            Notification type.
	 * @param string                                               $subject         Email subject and notification title.
	 * @param string                                               $message         Plain text message.
	 * @param int                                                  $match_id        Match the message is about (0 for none).
	 * @param array<string, mixed>                                 $extra           Extra values kept with the notification. A "link" value replaces the portal link in the email.
	 * @param int                                                  $tenant_id       Tenant.
	 * @param int                                                  $announcement_id Announcement this is the copy of (0 for none).
	 * @param bool                                                 $email           False to leave the email out for this call.
	 */
	public static function to_people( array $people, string $type, string $subject, string $message, int $match_id = 0, array $extra = array(), int $tenant_id = 1, int $announcement_id = 0, bool $email = true ): void {
		global $wpdb;

		$now      = Clock::mysql();
		$template = NotificationTypes::template( $type );
		$emailed  = $email && NotificationTypes::sends_email( $type );
		$demo     = DemoMode::enabled() ? 1 : 0;
		$link     = isset( $extra['link'] ) && is_string( $extra['link'] ) && '' !== $extra['link'] ? $extra['link'] : '';
		foreach ( $people as $person ) {
			$row = array(
				'tenant_id'    => $tenant_id,
				'created_at'   => $now,
				'updated_at'   => $now,
				'is_demo'      => $demo,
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
			);
			if ( $announcement_id > 0 ) {
				$row['announcement_id'] = $announcement_id;
			}
			$inserted = $wpdb->insert( Schema::table( 'notifications' ), $row );
			$id       = false === $inserted ? 0 : (int) $wpdb->insert_id;
			if ( $emailed && $person['core'] && '' !== $person['email'] ) {
				self::$pending[] = array(
					'to'              => $person['email'],
					'template'        => $template,
					'data'            => array(
						'subject' => $subject,
						'message' => $message,
						'link'    => '' !== $link ? $link : ( $match_id > 0 ? Portal::url( array( 'cgc_match' => (string) $match_id ) ) : Portal::url() ),
					),
					// Demo or not when it was queued: it stays in the outbox even if demo mode is switched off first.
					// A switch that could not be read counts as demo too: such an email is never delivered for real.
					'demo'            => false !== DemoMode::state(),
					'notification_id' => $id,
				);
			}
		}
	}

	/**
	 * Sends the emails queued since the last flush. Called after the database change was saved.
	 */
	public static function flush(): void {
		global $wpdb;

		$pending       = self::$pending;
		self::$pending = array();
		foreach ( $pending as $email ) {
			$sent = Notifier::send( $email['to'], $email['template'], $email['data'], $email['demo'] );
			if ( $sent && $email['notification_id'] > 0 ) {
				$wpdb->update( Schema::table( 'notifications' ), array( 'emailed_at' => Clock::mysql() ), array( 'id' => $email['notification_id'] ) );
			}
		}
	}

	/**
	 * Sends the queued emails now, unless a match change is still being saved (it sends them itself after the commit).
	 */
	public static function release(): void {
		if ( ! MatchTransaction::active() ) {
			self::flush();
		}
	}

	/**
	 * Drops the queued emails (the change was undone).
	 */
	public static function discard(): void {
		self::$pending = array();
	}

	/**
	 * A team has advanced to its next match.
	 *
	 * @param int    $team_id   Team.
	 * @param string $code      Match code it was in.
	 * @param int    $match_id  The next match.
	 * @param int    $tenant_id Tenant.
	 */
	public static function advanced( int $team_id, string $code, int $match_id, int $tenant_id = 1 ): void {
		self::team(
			$team_id,
			'match.advanced',
			__( 'Your team has advanced', 'cgc' ),
			sprintf(
				/* translators: %s: match code. */
				__( 'Your team won match %s and moves on to the next round. You will be told when your opponent is known.', 'cgc' ),
				$code
			),
			$match_id,
			array(),
			$tenant_id
		);
	}

	/**
	 * A team lost its first played match and drops to the 2nd Chance Bracket.
	 *
	 * @param int    $team_id   Team.
	 * @param string $code      Match code it lost.
	 * @param int    $match_id  The 2nd Chance match.
	 * @param int    $tenant_id Tenant.
	 */
	public static function dropped_to_second_chance( int $team_id, string $code, int $match_id, int $tenant_id = 1 ): void {
		self::team(
			$team_id,
			'match.dropped_second_chance',
			__( 'Your team is in the 2nd Chance Bracket', 'cgc' ),
			sprintf(
				/* translators: %s: match code. */
				__( 'Your team lost match %s, so it drops to the 2nd Chance Bracket. You are still in the championship: a 2nd Chance winner can still qualify.', 'cgc' ),
				$code
			),
			$match_id,
			array(),
			$tenant_id
		);
	}

	/**
	 * A team has qualified for the next stage.
	 *
	 * @param int    $team_id   Team.
	 * @param string $stage     Where it goes, such as "the Regional Final at The Grove on 20 Oct".
	 * @param int    $tenant_id Tenant.
	 */
	public static function qualified( int $team_id, string $stage, int $tenant_id = 1 ): void {
		self::team(
			$team_id,
			'team.qualified',
			__( 'Your team has qualified', 'cgc' ),
			sprintf(
				/* translators: %s: the stage and place the team goes to. */
				__( 'Your team has qualified for %s. Well played.', 'cgc' ),
				$stage
			),
			0,
			array(),
			$tenant_id
		);
		self::release();
	}

	/**
	 * A team wins a Golden Ticket. It is a backup: a team that also qualifies by playing keeps both. The team has
	 * 7 days to reply before the ticket is reassigned.
	 *
	 * @param int    $team_id       Team.
	 * @param string $stage         Regional Final the ticket is for.
	 * @param string $reply_by      Date the reply is due, ready to print.
	 * @param bool   $reassigned    True when the ticket passed to this team from one that did not reply.
	 * @param int    $tenant_id     Tenant.
	 */
	public static function golden_ticket( int $team_id, string $stage, string $reply_by, bool $reassigned = false, int $tenant_id = 1 ): void {
		self::team(
			$team_id,
			$reassigned ? 'golden_ticket.reassigned' : 'golden_ticket.won',
			$reassigned ? __( 'A Golden Ticket is yours', 'cgc' ) : __( 'Your team has won a Golden Ticket', 'cgc' ),
			sprintf(
				/* translators: 1: Regional Final, 2: reply-by date. */
				__( 'Your team has a Golden Ticket to %1$s. Reply by %2$s (7 days) to take it: a ticket nobody answers is given to another team. The ticket is a backup: if your team also qualifies by playing, you keep both. It is not transferable and travel is not included.', 'cgc' ),
				$stage,
				$reply_by
			),
			0,
			array(),
			$tenant_id
		);
		self::release();
	}

	/**
	 * A captain asks for a reserve player. The organisers are told, because a reserve needs approval.
	 *
	 * @param int $team_id   Team.
	 * @param int $player_id Player asked for.
	 * @param int $tenant_id Tenant.
	 */
	public static function reserve_requested( int $team_id, int $player_id, int $tenant_id = 1 ): void {
		$player = PlayerRepository::get( $player_id, $tenant_id );
		self::to_people(
			self::admins(),
			'reserve.requested',
			__( 'A reserve player needs approval', 'cgc' ),
			sprintf(
				/* translators: 1: team name, 2: player name. */
				__( '%1$s asks for %2$s as a reserve player. Approve or decline the request.', 'cgc' ),
				MatchRepository::team_name( $team_id ),
				null === $player ? __( 'a player', 'cgc' ) : (string) $player['display_name']
			),
			0,
			array(
				'link'      => admin_url( 'admin.php?page=' . \CGC\Championship\Http\Admin::SLUG ),
				'team_id'   => $team_id,
				'player_id' => $player_id,
			),
			$tenant_id
		);
		self::release();
	}

	/**
	 * An organiser decided on a reserve player. The captain is told.
	 *
	 * @param int    $team_id   Team.
	 * @param int    $player_id Player asked for.
	 * @param bool   $approved  The decision.
	 * @param string $reason    Reason, for a decline.
	 * @param int    $tenant_id Tenant.
	 */
	public static function reserve_decided( int $team_id, int $player_id, bool $approved, string $reason = '', int $tenant_id = 1 ): void {
		$player  = PlayerRepository::get( $player_id, $tenant_id );
		$name    = null === $player ? __( 'your reserve player', 'cgc' ) : (string) $player['display_name'];
		$message = $approved
			? sprintf(
				/* translators: %s: player name. */
				__( '%s is approved as a reserve player for your team.', 'cgc' ),
				$name
			)
			: sprintf(
				/* translators: 1: player name, 2: reason. */
				__( '%1$s was not approved as a reserve player. %2$s', 'cgc' ),
				$name,
				$reason
			);
		$people = array_values( array_filter( self::recipients( $team_id, $tenant_id ), static fn( array $person ): bool => $person['captain'] ) );
		self::to_people(
			$people,
			'reserve.decided',
			$approved ? __( 'Your reserve player is approved', 'cgc' ) : __( 'Your reserve player was not approved', 'cgc' ),
			trim( $message ),
			0,
			array(
				'team_id'   => $team_id,
				'player_id' => $player_id,
				'approved'  => $approved,
			),
			$tenant_id
		);
		self::release();
	}

	/**
	 * Organisers: every user who may manage the tournament.
	 *
	 * @return list<array{user_id: int, email: string, core: bool}>
	 */
	public static function admins(): array {
		$out = array();
		foreach ( get_users( array( 'capability' => 'cgc_manage_tournament' ) ) as $user ) {
			$out[] = array(
				'user_id' => (int) $user->ID,
				'email'   => (string) $user->user_email,
				'core'    => true,
			);
		}
		return $out;
	}

	/**
	 * Notifications of one user, newest first.
	 *
	 * @param int  $user_id     User.
	 * @param int  $limit       Rows.
	 * @param bool $unread_only Only the ones not read yet.
	 * @return list<array<string, mixed>>
	 */
	public static function for_user( int $user_id, int $limit = 20, bool $unread_only = false ): array {
		global $wpdb;

		$table = Schema::table( 'notifications' );
		$where = $unread_only ? ' AND read_at IS NULL' : '';
		$rows  = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} WHERE user_id = %d{$where} ORDER BY id DESC LIMIT %d", $user_id, $limit ), ARRAY_A );
		return is_array( $rows ) ? array_values( $rows ) : array();
	}

	/**
	 * How many notifications a user has not read.
	 *
	 * @param int $user_id User.
	 */
	public static function unread_count( int $user_id ): int {
		global $wpdb;

		$table = Schema::table( 'notifications' );
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE user_id = %d AND read_at IS NULL", $user_id ) );
	}

	/**
	 * Marks one notification read. Only the person it was sent to can do that.
	 *
	 * @param int $user_id         Signed-in user.
	 * @param int $notification_id Notification.
	 * @return bool Whether it is now read.
	 */
	public static function mark_read( int $user_id, int $notification_id ): bool {
		global $wpdb;

		$table = Schema::table( 'notifications' );
		$now   = Clock::mysql();
		$done  = $wpdb->query( $wpdb->prepare( "UPDATE {$table} SET read_at = %s, updated_at = %s WHERE id = %d AND user_id = %d AND read_at IS NULL", $now, $now, $notification_id, $user_id ) );
		return false !== $done;
	}

	/**
	 * Marks every notification of a user read.
	 *
	 * @param int $user_id Signed-in user.
	 * @return bool Whether it worked.
	 */
	public static function mark_all_read( int $user_id ): bool {
		global $wpdb;

		$table = Schema::table( 'notifications' );
		$now   = Clock::mysql();
		return false !== $wpdb->query( $wpdb->prepare( "UPDATE {$table} SET read_at = %s, updated_at = %s WHERE user_id = %d AND read_at IS NULL", $now, $now, $user_id ) );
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
