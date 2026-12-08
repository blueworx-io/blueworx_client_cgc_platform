<?php
/**
 * Sign-up and team entry.
 *
 * @package CGC\Championship
 */

declare(strict_types=1);

namespace CGC\Championship\Infrastructure;

use CGC\Championship\Domain\Registration\Eligibility;
use CGC\Championship\Http\Portal;
use WP_Error;

/**
 * The rules for creating an account, a team and its invites. Form handlers and, later, REST routes
 * call this class and never write to the tables themselves. It checks that the caller is the captain
 * where that matters, but not WordPress capabilities: the caller does.
 */
final class Registration {

	/**
	 * Creates a WordPress user with the cgc_player role and a player row.
	 *
	 * @param array<string, mixed> $input Raw form values: name, email, dob, gender, password, passwordless.
	 * @return int|WP_Error The new user id.
	 */
	public static function sign_up( array $input ): int|WP_Error {
		if ( ! RateLimiter::allow( 'signup-ip:' . RateLimiter::client_ip(), 10, HOUR_IN_SECONDS ) ) {
			return new WP_Error( 'cgc_rate_limited', __( 'Too many attempts. Try again in an hour.', 'cgc' ) );
		}

		$name = trim( sanitize_text_field( (string) ( $input['name'] ?? '' ) ) );
		if ( mb_strlen( $name ) < 2 || mb_strlen( $name ) > 80 ) {
			return new WP_Error( 'cgc_bad_name', __( 'Enter your full name (2 to 80 characters).', 'cgc' ) );
		}
		$email = sanitize_email( (string) ( $input['email'] ?? '' ) );
		if ( ! is_email( $email ) || strlen( $email ) > 60 ) {
			return new WP_Error( 'cgc_bad_email', __( 'Enter a valid email address of up to 60 characters.', 'cgc' ) );
		}
		if ( email_exists( $email ) || username_exists( $email ) ) {
			return new WP_Error( 'cgc_email_taken', __( 'An account already uses that email. Sign in instead.', 'cgc' ) );
		}
		$gender = (string) ( $input['gender'] ?? '' );
		if ( ! in_array( $gender, array( 'male', 'female' ), true ) ) {
			return new WP_Error( 'cgc_bad_gender', __( 'Choose male or female. It decides which tees you play from.', 'cgc' ) );
		}
		$dob    = (string) ( $input['dob'] ?? '' );
		$start  = TournamentRepository::start_date( TournamentRepository::default_id() );
		$issues = Eligibility::player_issues( $dob, $start );
		if ( array() !== $issues ) {
			return new WP_Error( 'cgc_' . $issues[0]['code'], $issues[0]['message'] );
		}

		$passwordless = ! empty( $input['passwordless'] );
		$password     = (string) ( $input['password'] ?? '' );
		if ( $passwordless ) {
			$password = wp_generate_password( 32, true, true );
		} elseif ( strlen( $password ) < 10 ) {
			return new WP_Error( 'cgc_weak_password', __( 'Choose a password of at least 10 characters, or ask for a sign-in link instead.', 'cgc' ) );
		}

		$user_id = wp_insert_user(
			array(
				'user_login'   => $email,
				'user_email'   => $email,
				'user_pass'    => $password,
				'display_name' => $name,
				'nickname'     => $name,
				'role'         => Roles::PLAYER,
			)
		);
		if ( is_wp_error( $user_id ) ) {
			return new WP_Error( 'cgc_signup_failed', __( 'The account could not be created. Try a different email address.', 'cgc' ) );
		}

		$player_id = PlayerRepository::create(
			(int) $user_id,
			array(
				'display_name' => $name,
				'gender'       => $gender,
				'dob'          => $dob,
			)
		);
		if ( 0 === $player_id ) {
			require_once ABSPATH . 'wp-admin/includes/user.php';
			wp_delete_user( (int) $user_id );
			return new WP_Error( 'cgc_db_error', __( 'The database could not save that.', 'cgc' ) );
		}
		return (int) $user_id;
	}

	/**
	 * Creates a draft team with the signed-in player as captain.
	 *
	 * @param int    $user_id     WordPress user.
	 * @param string $name        Team name.
	 * @param int    $location_id Playing location.
	 * @return int|WP_Error New team id.
	 */
	public static function create_team( int $user_id, string $name, int $location_id ): int|WP_Error {
		$player = PlayerRepository::get_by_user( $user_id );
		if ( null === $player ) {
			return new WP_Error( 'cgc_no_player', __( 'Your player profile could not be found.', 'cgc' ) );
		}
		$name = trim( sanitize_text_field( $name ) );
		if ( mb_strlen( $name ) < 2 || mb_strlen( $name ) > 60 ) {
			return new WP_Error( 'cgc_bad_team_name', __( 'Enter a team name of 2 to 60 characters.', 'cgc' ) );
		}
		$tournament_id = TournamentRepository::default_id();
		if ( 0 === $tournament_id || ! TournamentRepository::location_belongs( $location_id, $tournament_id ) ) {
			return new WP_Error( 'cgc_bad_location', __( 'Choose a playing location from the list.', 'cgc' ) );
		}
		$closed = TournamentRepository::refuse_if_suspended( $tournament_id );
		if ( null !== $closed ) {
			return $closed;
		}
		$issues = Eligibility::player_issues( (string) ( $player['dob'] ?? '' ), TournamentRepository::start_date( $tournament_id ) );
		if ( array() !== $issues ) {
			return new WP_Error( 'cgc_' . $issues[0]['code'], $issues[0]['message'] );
		}
		return TeamRepository::create_team( $tournament_id, (int) $player['id'], $name, $location_id );
	}

	/**
	 * Invites someone to the captain's team and emails the link.
	 *
	 * @param int    $user_id     Signed-in user, who must be the captain.
	 * @param int    $team_id     Team.
	 * @param string $email       Invitee's email.
	 * @param string $role        player2 or reserve.
	 * @param int    $guardian_of Player this invitee is the parent or guardian of, or 0.
	 * @param int    $guardian_is Adult already on the team who is this invitee's parent or guardian (the invitee is under 18), or 0.
	 * @return array{link: string, email: string}|WP_Error The link, so the captain can also share it by hand.
	 */
	public static function invite( int $user_id, int $team_id, string $email, string $role, int $guardian_of = 0, int $guardian_is = 0 ): array|WP_Error {
		$captain = self::captain_of( $user_id, $team_id );
		if ( is_wp_error( $captain ) ) {
			return $captain;
		}
		$email = sanitize_email( $email );

		// Each invite sends an email, so limit them per captain and per address.
		if ( ! RateLimiter::allow( 'invite-user:' . $user_id, 20, DAY_IN_SECONDS ) || ! RateLimiter::allow( 'invite-ip:' . RateLimiter::client_ip(), 40, DAY_IN_SECONDS ) || ! RateLimiter::allow( 'invite-mail:' . $user_id . ':' . strtolower( $email ), 3, DAY_IN_SECONDS ) ) {
			return new WP_Error( 'cgc_rate_limited', __( 'You have sent a lot of invites. Try again tomorrow.', 'cgc' ) );
		}

		if ( $guardian_of > 0 ) {
			$minor = null;
			foreach ( TeamRepository::members( $team_id, true ) as $member ) {
				if ( (int) $member['player_id'] === $guardian_of ) {
					$minor = $member;
				}
			}
			$team = TeamRepository::get( $team_id );
			$age  = null === $minor || null === $team ? null : Eligibility::age_on( (string) $minor['dob'], TournamentRepository::start_date( (int) $team['tournament_id'] ) );
			if ( null === $age || $age >= Eligibility::ADULT_AGE ) {
				return new WP_Error( 'cgc_bad_guardian', __( 'Choose a player on your team who is under 18.', 'cgc' ) );
			}
		}

		if ( $guardian_is > 0 ) {
			$team  = TeamRepository::get( $team_id );
			$start = TournamentRepository::start_date( (int) ( $team['tournament_id'] ?? 0 ) );
			$adult = false;
			foreach ( TeamRepository::members( $team_id, true ) as $member ) {
				if ( (int) $member['player_id'] === $guardian_is && ( Eligibility::age_on( (string) $member['dob'], $start ) ?? 0 ) >= Eligibility::ADULT_AGE ) {
					$adult = true;
				}
			}
			if ( ! $adult ) {
				return new WP_Error( 'cgc_bad_guardian', __( 'Choose a player on your team who is 18 or over as the parent or guardian.', 'cgc' ) );
			}
		}

		// Demo or not as the invite is made: a demo invite stays in the outbox even if demo mode is switched off first.
		list( $was_demo, $made ) = Notifier::demo_while_making( fn() => TeamRepository::invite( $team_id, $email, $role, $guardian_of, $guardian_is ) );
		if ( is_wp_error( $made ) ) {
			return $made;
		}
		$team = TeamRepository::get( $team_id );
		$link = Portal::url( array( 'cgc_invite' => $made['token'] ) );
		Notifier::send(
			$email,
			'team-invite',
			array(
				'team'    => (string) ( $team['name'] ?? '' ),
				'captain' => (string) $captain['display_name'],
				'role'    => Eligibility::ROLE_PLAYER2 === $role ? __( 'second player', 'cgc' ) : __( 'reserve', 'cgc' ),
				'link'    => $link,
			),
			$was_demo
		);
		return array(
			'link'  => $link,
			'email' => $email,
		);
	}

	/**
	 * The captain says they are the parent or guardian of an under-18 player on the team.
	 *
	 * @param int $user_id      Signed-in user, who must be the captain and 18 or over.
	 * @param int $team_id      Team.
	 * @param int $minor_player Player who is under 18 and on the team.
	 * @return true|WP_Error
	 */
	public static function claim_guardian( int $user_id, int $team_id, int $minor_player ): bool|WP_Error {
		$captain = self::captain_of( $user_id, $team_id );
		if ( is_wp_error( $captain ) ) {
			return $captain;
		}
		$team  = TeamRepository::get( $team_id );
		$start = TournamentRepository::start_date( (int) ( $team['tournament_id'] ?? 0 ) );
		if ( (int) $captain['id'] === $minor_player || ( Eligibility::age_on( (string) ( $captain['dob'] ?? '' ), $start ) ?? 0 ) < Eligibility::ADULT_AGE ) {
			return new WP_Error( 'cgc_guardian_not_adult', __( 'A parent or guardian must be 18 or over and a different person.', 'cgc' ) );
		}
		$is_minor = false;
		foreach ( TeamRepository::members( $team_id, true ) as $member ) {
			$age = Eligibility::age_on( (string) $member['dob'], $start );
			if ( (int) $member['player_id'] === $minor_player && null !== $age && $age < Eligibility::ADULT_AGE ) {
				$is_minor = true;
			}
		}
		if ( ! $is_minor ) {
			return new WP_Error( 'cgc_bad_guardian', __( 'Choose a player on your team who is under 18.', 'cgc' ) );
		}
		PlayerRepository::update( $minor_player, array( 'guardian_player_id' => (int) $captain['id'] ) );
		TeamRepository::recheck_approval( $team_id );
		return true;
	}

	/**
	 * Accepts or declines an invite for the signed-in player.
	 *
	 * @param int    $user_id WordPress user.
	 * @param string $token   Token from the invite link.
	 * @param bool   $accept  True to accept, false to decline.
	 * @return true|WP_Error
	 */
	public static function respond( int $user_id, string $token, bool $accept ): bool|WP_Error {
		$invite = TeamRepository::find_invite( $token );
		$player = PlayerRepository::get_by_user( $user_id );
		if ( null === $invite || null === $player ) {
			return new WP_Error( 'cgc_invite_gone', __( 'That invite is no longer waiting.', 'cgc' ) );
		}
		if ( ! $accept ) {
			return TeamRepository::decline( (int) $invite['id'] ) ? true : new WP_Error( 'cgc_invite_gone', __( 'That invite is no longer waiting.', 'cgc' ) );
		}
		$closed = TournamentRepository::refuse_if_suspended_team( (int) $invite['team_id'] );
		if ( null !== $closed ) {
			return $closed;
		}
		return TeamRepository::accept( (int) $invite['id'], (int) $player['id'] );
	}

	/**
	 * Removes a member or cancels an invite on the captain's team.
	 *
	 * @param int $user_id   Signed-in user, who must be the captain.
	 * @param int $member_id Member row.
	 * @return true|WP_Error
	 */
	public static function remove_member( int $user_id, int $member_id ): bool|WP_Error {
		global $wpdb;

		$table = Schema::table( 'team_members' );
		$team  = (int) $wpdb->get_var( $wpdb->prepare( "SELECT team_id FROM {$table} WHERE id = %d AND tenant_id = 1", $member_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$check = self::captain_of( $user_id, $team );
		if ( is_wp_error( $check ) ) {
			return $check;
		}
		return TeamRepository::remove( $member_id );
	}

	/**
	 * The signed-in captain hands the captaincy to another member of the team.
	 *
	 * @param int $user_id   WordPress user.
	 * @param int $member_id Row of the team member who becomes captain.
	 * @return true|WP_Error
	 */
	public static function change_captain( int $user_id, int $member_id ): bool|WP_Error {
		global $wpdb;

		$table = Schema::table( 'team_members' );
		$team  = (int) $wpdb->get_var( $wpdb->prepare( "SELECT team_id FROM {$table} WHERE id = %d AND tenant_id = 1", $member_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$check = self::captain_of( $user_id, $team );
		if ( is_wp_error( $check ) ) {
			return $check;
		}
		return TeamRepository::change_captain( $team, $member_id, __( 'the captain', 'cgc' ) );
	}

	/**
	 * Pays for the signed-in captain's team.
	 *
	 * @param int $user_id WordPress user.
	 * @param int $team_id Team.
	 * @return array<string, mixed>|WP_Error The payment row.
	 */
	public static function pay( int $user_id, int $team_id ): array|WP_Error {
		$captain = self::captain_of( $user_id, $team_id );
		if ( is_wp_error( $captain ) ) {
			return $captain;
		}
		return PaymentService::checkout( $team_id, (int) $captain['id'] );
	}

	/**
	 * Approves a team that has paid, whose captain and second player are both handicap verified.
	 * The caller checks the cgc_manage_tournament capability.
	 *
	 * @param int $team_id Team.
	 * @return true|WP_Error
	 */
	public static function approve_team( int $team_id ): bool|WP_Error {
		$team = TeamRepository::get( $team_id );
		if ( null === $team || TeamRepository::PAID !== $team['status'] ) {
			return new WP_Error( 'cgc_not_approvable', __( 'Only a team that has paid can be approved.', 'cgc' ) );
		}
		if ( ! PaymentService::team_holds_money( $team_id ) ) {
			return new WP_Error( 'cgc_not_approvable', __( 'This team has no paid fee left: its payment was refunded by the payment provider. Check the Payments screen before approving it.', 'cgc' ) );
		}
		$verified = 0;
		foreach ( TeamRepository::members( $team_id, true ) as $member ) {
			if ( Eligibility::ROLE_RESERVE !== $member['role'] && PlayerRepository::VERIFIED === $member['verification_status'] ) {
				++$verified;
			}
		}
		if ( $verified < 2 || array() !== TeamRepository::roster_issues( $team_id ) ) {
			return new WP_Error( 'cgc_not_approvable', __( 'Both the captain and the second player need a verified handicap, and the team must follow the entry rules.', 'cgc' ) );
		}
		// Only a team that is still paid can be approved: a refund may have withdrawn it since it was read.
		if ( ! TeamRepository::set_status( $team_id, TeamRepository::APPROVED, 1, TeamRepository::PAID ) ) {
			return new WP_Error( 'cgc_db_error', __( 'The team could not be approved. It may have been withdrawn or changed. Reload and check its status.', 'cgc' ) );
		}
		AuditLogger::log( 'team.approve', 'team', $team_id, __( 'Approved: paid, handicaps verified and the roster follows the entry rules.', 'cgc' ), array( 'status' => TeamRepository::PAID ), array( 'status' => TeamRepository::APPROVED ) );
		return true;
	}

	/**
	 * The player row of a user who captains a team, or an error.
	 *
	 * @param int $user_id WordPress user.
	 * @param int $team_id Team.
	 * @return array<string, mixed>|WP_Error
	 */
	private static function captain_of( int $user_id, int $team_id ): array|WP_Error {
		$player = PlayerRepository::get_by_user( $user_id );
		$team   = TeamRepository::get( $team_id );
		if ( null === $player || null === $team || (int) $team['captain_player_id'] !== (int) $player['id'] ) {
			return new WP_Error( 'cgc_not_captain', __( 'Only the captain can do that.', 'cgc' ) );
		}
		// Every change a captain makes (invites, the roster, paying) waits while the tournament is suspended.
		return TournamentRepository::refuse_if_suspended( (int) $team['tournament_id'] ) ?? $player;
	}
}
