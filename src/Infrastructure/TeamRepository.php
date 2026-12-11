<?php
/**
 * Teams and their members.
 *
 * @package CGC\Championship
 */

declare(strict_types=1);

namespace CGC\Championship\Infrastructure;

use CGC\Championship\Clock;
use CGC\Championship\DemoMode;
use CGC\Championship\Domain\Registration\Eligibility;
use WP_Error;

// Table names come from Schema::table(), never from input.
// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared

/**
 * Data layer for cgc_teams and cgc_team_members. It does not check who is asking; the caller does.
 *
 * One team per player is enforced twice: here, with a readable error, and by the unique key
 * (tournament_id, active_player_id) in the database, which also stops two overlapping requests.
 */
final class TeamRepository {

	public const DRAFT     = 'draft';
	public const PAID      = 'paid';
	public const APPROVED  = 'approved';
	public const WITHDRAWN = 'withdrawn';

	public const INVITED  = 'invited';
	public const ACCEPTED = 'accepted';
	public const DECLINED = 'declined';
	public const REMOVED  = 'removed';

	/**
	 * Creates a draft team with its captain.
	 *
	 * @param int    $tournament_id     Tournament.
	 * @param int    $captain_player_id Captain's player id.
	 * @param string $name              Team name.
	 * @param int    $location_id       Playing location.
	 * @param int    $tenant_id         Tenant.
	 * @return int|WP_Error New team id.
	 */
	public static function create_team( int $tournament_id, int $captain_player_id, string $name, int $location_id, int $tenant_id = 1 ): int|WP_Error {
		global $wpdb;

		if ( null !== self::for_player( $captain_player_id, $tournament_id, $tenant_id ) ) {
			return self::already_on_team();
		}

		$inserted = $wpdb->insert(
			Schema::table( 'teams' ),
			self::base_row( $tenant_id ) + array(
				'tournament_id'     => $tournament_id,
				'name'              => $name,
				'captain_player_id' => $captain_player_id,
				'location_id'       => $location_id,
				'status'            => self::DRAFT,
				'route'             => 'main',
			)
		);
		if ( false === $inserted ) {
			return self::db_error();
		}
		$team_id = (int) $wpdb->insert_id;

		$member = $wpdb->insert(
			Schema::table( 'team_members' ),
			self::base_row( $tenant_id ) + array(
				'tournament_id'    => $tournament_id,
				'team_id'          => $team_id,
				'player_id'        => $captain_player_id,
				'active_player_id' => $captain_player_id,
				'role'             => Eligibility::ROLE_CAPTAIN,
				'invite_status'    => self::ACCEPTED,
				'joined_at'        => Clock::mysql(),
			)
		);
		if ( false === $member ) {
			// The unique key refused a second active team: undo the team row.
			$wpdb->delete(
				Schema::table( 'teams' ),
				array(
					'id'        => $team_id,
					'tenant_id' => $tenant_id,
				)
			);
			return self::already_on_team();
		}
		return $team_id;
	}

	/**
	 * One team, or null.
	 *
	 * @param int $id        Team id.
	 * @param int $tenant_id Tenant.
	 * @return array<string, mixed>|null
	 */
	public static function get( int $id, int $tenant_id = 1 ): ?array {
		global $wpdb;

		$table = Schema::table( 'teams' );
		$row   = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d AND tenant_id = %d", $id, $tenant_id ), ARRAY_A );
		return is_array( $row ) ? $row : null;
	}

	/**
	 * The team a player is on now in a tournament, or null.
	 *
	 * @param int $player_id     Player id.
	 * @param int $tournament_id Tournament.
	 * @param int $tenant_id     Tenant.
	 * @return array<string, mixed>|null
	 */
	public static function for_player( int $player_id, int $tournament_id, int $tenant_id = 1 ): ?array {
		global $wpdb;

		$teams   = Schema::table( 'teams' );
		$members = Schema::table( 'team_members' );
		$row     = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT t.* FROM {$teams} t INNER JOIN {$members} m ON m.team_id = t.id
				WHERE m.active_player_id = %d AND m.tournament_id = %d AND m.tenant_id = %d AND t.status NOT IN ( 'withdrawn', 'dq' )
				LIMIT 1",
				$player_id,
				$tournament_id,
				$tenant_id
			),
			ARRAY_A
		);
		return is_array( $row ) ? $row : null;
	}

	/**
	 * Members and waiting invites of a team, captain first.
	 *
	 * @param int  $team_id     Team.
	 * @param bool $joined_only Only members who have joined, not waiting invites.
	 * @param int  $tenant_id   Tenant.
	 * @return list<array<string, mixed>> Each row has the member columns plus display_name, dob, is_pro,
	 *                                    guardian_player_id, verification_status, tier, rounds_12m and user_email.
	 */
	public static function members( int $team_id, bool $joined_only = false, int $tenant_id = 1 ): array {
		global $wpdb;

		$members = Schema::table( 'team_members' );
		$players = Schema::table( 'players' );
		$users   = $wpdb->users;
		$states  = $joined_only ? array( self::ACCEPTED ) : array( self::ACCEPTED, self::INVITED );
		$holders = implode( ', ', array_fill( 0, count( $states ), '%s' ) );
		$rows    = $wpdb->get_results(
			$wpdb->prepare( // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- One %s per status in $states.
				"SELECT m.*, p.display_name, p.dob, p.is_pro, p.guardian_player_id, p.verification_status, p.tier, p.rounds_12m, p.handicap_index, p.whs_id, p.home_club_name, u.user_email
				FROM {$members} m
				LEFT JOIN {$players} p ON p.id = m.player_id
				LEFT JOIN {$users} u ON u.ID = p.user_id
				WHERE m.team_id = %d AND m.tenant_id = %d AND m.left_at IS NULL AND m.invite_status IN ( {$holders} )
				ORDER BY m.id ASC",
				array_merge( array( $team_id, $tenant_id ), $states )
			),
			ARRAY_A
		);
		$rows    = is_array( $rows ) ? array_values( $rows ) : array();
		$order   = array(
			Eligibility::ROLE_CAPTAIN => 0,
			Eligibility::ROLE_PLAYER2 => 1,
			Eligibility::ROLE_RESERVE => 2,
		);
		usort(
			$rows,
			static fn( array $a, array $b ): int => array( $order[ $a['role'] ] ?? 9, (int) $a['id'] ) <=> array( $order[ $b['role'] ] ?? 9, (int) $b['id'] )
		);
		return $rows;
	}

	/**
	 * Rule problems with the roster as it stands (joined members only).
	 *
	 * @param int                            $team_id   Team.
	 * @param int                            $tenant_id Tenant.
	 * @param list<array<string,mixed>>|null $members Roster to check instead of the stored one.
	 * @return list<array{code: string, message: string, player_id: int}>
	 */
	public static function roster_issues( int $team_id, int $tenant_id = 1, ?array $members = null ): array {
		$team = self::get( $team_id, $tenant_id );
		if ( null === $team ) {
			return array();
		}
		$start = TournamentRepository::start_date( (int) $team['tournament_id'], $tenant_id );
		return Eligibility::roster_issues( $members ?? self::members( $team_id, true, $tenant_id ), $start );
	}

	/**
	 * Invites someone by email. Nothing is sent here; the caller sends the link.
	 *
	 * @param int    $team_id              Team.
	 * @param string $email                Invitee's email.
	 * @param string $role                 player2 or reserve.
	 * @param int    $guardian_of_player_id Player this invitee is the parent or guardian of, or 0.
	 * @param int    $intended_guardian_id Player already on the team who is the invitee's parent or guardian, or 0.
	 * @param int    $tenant_id            Tenant.
	 * @return array{member_id: int, token: string}|WP_Error The token is shown once and never stored.
	 */
	public static function invite( int $team_id, string $email, string $role, int $guardian_of_player_id = 0, int $intended_guardian_id = 0, int $tenant_id = 1 ): array|WP_Error {
		global $wpdb;

		$team = self::get( $team_id, $tenant_id );
		if ( null === $team || in_array( $team['status'], array( self::WITHDRAWN, 'dq' ), true ) ) {
			return new WP_Error( 'cgc_team_closed', __( 'That team is no longer taking players.', 'cgc' ) );
		}
		if ( ! is_email( $email ) ) {
			return new WP_Error( 'cgc_bad_email', __( 'Enter a valid email address.', 'cgc' ) );
		}
		if ( ! in_array( $role, array( Eligibility::ROLE_PLAYER2, Eligibility::ROLE_RESERVE ), true ) ) {
			return new WP_Error( 'cgc_bad_role', __( 'Choose second player or reserve.', 'cgc' ) );
		}

		$current = self::members( $team_id, false, $tenant_id );
		$taken   = 0;
		foreach ( $current as $member ) {
			if ( strtolower( (string) ( $member['invite_email'] ?? '' ) ) === strtolower( $email ) || strtolower( (string) ( $member['user_email'] ?? '' ) ) === strtolower( $email ) ) {
				return new WP_Error( 'cgc_already_invited', __( 'That person is already on this team or has an invite waiting.', 'cgc' ) );
			}
			if ( $member['role'] === $role ) {
				++$taken;
			}
		}
		$limit = Eligibility::ROLE_PLAYER2 === $role ? 1 : Eligibility::MAX_RESERVES;
		if ( $taken >= $limit ) {
			return new WP_Error( 'cgc_role_full', Eligibility::ROLE_PLAYER2 === $role ? __( 'The second player place is already taken or has an invite waiting.', 'cgc' ) : __( 'Both reserve places are already taken or have an invite waiting.', 'cgc' ) );
		}

		$user = get_user_by( 'email', $email );
		if ( false !== $user ) {
			$player = PlayerRepository::get_by_user( (int) $user->ID, $tenant_id );
			if ( null !== $player && null !== self::for_player( (int) $player['id'], (int) $team['tournament_id'], $tenant_id ) ) {
				return self::already_on_team( true );
			}
		}

		$token    = bin2hex( random_bytes( 32 ) );
		$inserted = $wpdb->insert(
			Schema::table( 'team_members' ),
			self::base_row( $tenant_id ) + array(
				'tournament_id'         => (int) $team['tournament_id'],
				'team_id'               => $team_id,
				'role'                  => $role,
				'guardian_of_player_id' => $guardian_of_player_id > 0 ? $guardian_of_player_id : null,
				'intended_guardian_id'  => $intended_guardian_id > 0 ? $intended_guardian_id : null,
				'invite_email'          => strtolower( $email ),
				'invite_token_hash'     => hash( 'sha256', $token ),
				'invite_status'         => self::INVITED,
			)
		);
		if ( false === $inserted ) {
			return self::db_error();
		}
		return array(
			'member_id' => (int) $wpdb->insert_id,
			'token'     => $token,
		);
	}

	/**
	 * Finds a waiting invite by the token from its link.
	 *
	 * @param string $token     Token from the link.
	 * @param int    $tenant_id Tenant.
	 * @return array<string, mixed>|null The member row, with the team's name as team_name.
	 */
	public static function find_invite( string $token, int $tenant_id = 1 ): ?array {
		global $wpdb;

		if ( 1 !== preg_match( '/^[a-f0-9]{64}$/', $token ) ) {
			return null;
		}
		$hash    = hash( 'sha256', $token );
		$members = Schema::table( 'team_members' );
		$teams   = Schema::table( 'teams' );
		$row     = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT m.*, t.name AS team_name, t.status AS team_status FROM {$members} m INNER JOIN {$teams} t ON t.id = m.team_id
				WHERE m.invite_token_hash = %s AND m.invite_status = %s AND m.tenant_id = %d",
				$hash,
				self::INVITED,
				$tenant_id
			),
			ARRAY_A
		);
		if ( ! is_array( $row ) || ! hash_equals( (string) $row['invite_token_hash'], $hash ) ) {
			return null;
		}
		return $row;
	}

	/**
	 * Accepts a waiting invite for a player.
	 *
	 * @param int $member_id Invite (team_members row).
	 * @param int $player_id Player accepting.
	 * @param int $tenant_id Tenant.
	 * @return true|WP_Error
	 */
	public static function accept( int $member_id, int $player_id, int $tenant_id = 1 ): bool|WP_Error {
		global $wpdb;

		$table  = Schema::table( 'team_members' );
		$member = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d AND tenant_id = %d", $member_id, $tenant_id ), ARRAY_A );
		$player = PlayerRepository::get( $player_id, $tenant_id );
		if ( ! is_array( $member ) || self::INVITED !== $member['invite_status'] || null === $player ) {
			return new WP_Error( 'cgc_invite_gone', __( 'That invite is no longer waiting.', 'cgc' ) );
		}
		$team = self::get( (int) $member['team_id'], $tenant_id );
		if ( null === $team || in_array( $team['status'], array( self::WITHDRAWN, 'dq' ), true ) ) {
			return new WP_Error( 'cgc_team_closed', __( 'That team is no longer taking players.', 'cgc' ) );
		}
		if ( null !== self::for_player( $player_id, (int) $member['tournament_id'], $tenant_id ) ) {
			return self::already_on_team();
		}

		$start  = TournamentRepository::start_date( (int) $member['tournament_id'], $tenant_id );
		$issues = Eligibility::player_issues( (string) ( $player['dob'] ?? '' ), $start );
		if ( array() !== $issues ) {
			return new WP_Error( 'cgc_' . $issues[0]['code'], $issues[0]['message'] );
		}

		$joined = array_filter(
			self::members( (int) $member['team_id'], true, $tenant_id ),
			static fn( array $m ): bool => $m['role'] === $member['role']
		);
		$limit  = Eligibility::ROLE_PLAYER2 === $member['role'] ? 1 : Eligibility::MAX_RESERVES;
		if ( count( $joined ) >= $limit ) {
			return new WP_Error( 'cgc_role_full', __( 'That place on the team has been filled.', 'cgc' ) );
		}

		// The roster with this player in it must not break a rule it was not already breaking.
		$guardian_of = (int) $member['guardian_of_player_id'];
		if ( $guardian_of > 0 && ( Eligibility::age_on( (string) ( $player['dob'] ?? '' ), $start ) ?? 0 ) < Eligibility::ADULT_AGE ) {
			return new WP_Error( 'cgc_guardian_not_adult', __( 'A parent or guardian must be 18 or over.', 'cgc' ) );
		}
		$before = self::members( (int) $member['team_id'], true, $tenant_id );
		$after  = array();
		foreach ( $before as $existing ) {
			if ( $guardian_of > 0 && (int) $existing['player_id'] === $guardian_of ) {
				$existing['guardian_player_id'] = $player_id;
			}
			$after[] = $existing;
		}
		// A guardian named on the invite only counts for a player under 18 (see named_guardian_applies).
		$joined_ids = array_map( 'intval', array_column( $before, 'player_id' ) );
		$own        = (int) ( $player['guardian_player_id'] ?? 0 );
		$age        = Eligibility::age_on( (string) ( $player['dob'] ?? '' ), $start );
		$chosen     = $own;
		if ( null !== $age && $age < Eligibility::ADULT_AGE && self::named_guardian_applies( $member, $own, $tenant_id ) ) {
			$chosen = (int) $member['intended_guardian_id'];
		}
		$after[] = array(
			'player_id'          => $player_id,
			'role'               => (string) $member['role'],
			'dob'                => (string) ( $player['dob'] ?? '' ),
			'is_pro'             => (int) $player['is_pro'],
			'guardian_player_id' => $chosen,
		);
		$broken  = self::new_issue( self::roster_issues( (int) $member['team_id'], $tenant_id, $before ), self::roster_issues( (int) $member['team_id'], $tenant_id, $after ), (string) $team['status'] );
		if ( null !== $broken ) {
			return new WP_Error( 'cgc_joining_breaks_rule', $broken['message'] );
		}

		$suppress = $wpdb->suppress_errors( true );
		$updated  = $wpdb->update(
			$table,
			array(
				'player_id'         => $player_id,
				'active_player_id'  => $player_id,
				'invite_status'     => self::ACCEPTED,
				'invite_token_hash' => '',
				'joined_at'         => Clock::mysql(),
				'updated_at'        => Clock::mysql(),
			),
			array(
				'id'            => $member_id,
				'tenant_id'     => $tenant_id,
				'invite_status' => self::INVITED,
			)
		);
		$wpdb->suppress_errors( $suppress );
		if ( 1 !== $updated ) {
			// The unique key refused it (another team won a race) or the invite changed meanwhile.
			return self::already_on_team();
		}

		// Only while the player this invitee was invited for is still on the team.
		if ( $guardian_of > 0 && in_array( $guardian_of, $joined_ids, true ) ) {
			PlayerRepository::update( (int) $member['guardian_of_player_id'], array( 'guardian_player_id' => $player_id ), $tenant_id );
		}
		if ( $chosen !== $own ) {
			PlayerRepository::update( $player_id, array( 'guardian_player_id' => $chosen ), $tenant_id );
		}
		self::recheck_approval( (int) $member['team_id'], $tenant_id );
		// A reserve joining an entered team needs an organiser's approval (Entrants and teams): tell the organisers.
		if ( Eligibility::ROLE_RESERVE === (string) $member['role'] && self::DRAFT !== (string) $team['status'] ) {
			NotificationService::reserve_requested( (int) $member['team_id'], $player_id, $tenant_id );
		}
		return true;
	}

	/**
	 * Whether the guardian named on an invite would be set if the invite were accepted now: the named
	 * player is still on the team, and the invitee has no guardian on the team already.
	 *
	 * @param array<string, mixed> $invite       Invite (team_members row).
	 * @param int                  $own_guardian Guardian already saved on the invitee's profile, or 0.
	 * @param int                  $tenant_id    Tenant.
	 */
	public static function named_guardian_applies( array $invite, int $own_guardian, int $tenant_id = 1 ): bool {
		$named = (int) ( $invite['intended_guardian_id'] ?? 0 );
		if ( $named <= 0 ) {
			return false;
		}
		$joined = array_map( 'intval', array_column( self::members( (int) $invite['team_id'], true, $tenant_id ), 'player_id' ) );
		return in_array( $named, $joined, true ) && ! in_array( $own_guardian, $joined, true );
	}

	/**
	 * Declines a waiting invite.
	 *
	 * @param int $member_id Invite (team_members row).
	 * @param int $tenant_id Tenant.
	 */
	public static function decline( int $member_id, int $tenant_id = 1 ): bool {
		return self::close_invite( $member_id, self::DECLINED, $tenant_id );
	}

	/**
	 * Takes a member off the team or cancels a waiting invite. The captain cannot be removed.
	 * A removal that would leave the team breaking a rule it was not already breaking is refused.
	 *
	 * @param int $member_id Member (team_members row).
	 * @param int $tenant_id Tenant.
	 * @return true|WP_Error
	 */
	public static function remove( int $member_id, int $tenant_id = 1 ): bool|WP_Error {
		global $wpdb;

		$table  = Schema::table( 'team_members' );
		$member = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d AND tenant_id = %d", $member_id, $tenant_id ), ARRAY_A );
		if ( ! is_array( $member ) || null !== $member['left_at'] || ! in_array( $member['invite_status'], array( self::ACCEPTED, self::INVITED ), true ) ) {
			return new WP_Error( 'cgc_member_gone', __( 'That person is not on the team.', 'cgc' ) );
		}
		if ( Eligibility::ROLE_CAPTAIN === $member['role'] ) {
			return new WP_Error( 'cgc_captain_stays', __( 'The captain cannot be removed.', 'cgc' ) );
		}

		if ( self::ACCEPTED === $member['invite_status'] ) {
			$team_id   = (int) $member['team_id'];
			$before    = self::members( $team_id, true, $tenant_id );
			$remaining = array_values( array_filter( $before, static fn( array $m ): bool => (int) $m['id'] !== $member_id ) );
			$team      = self::get( $team_id, $tenant_id );
			$broken    = self::new_issue( self::roster_issues( $team_id, $tenant_id, $before ), self::roster_issues( $team_id, $tenant_id, $remaining ), (string) ( $team['status'] ?? '' ) );
			if ( null !== $broken ) {
				return new WP_Error( 'cgc_removal_breaks_rule', $broken['message'] );
			}
		}

		$now  = Clock::mysql();
		$done = $wpdb->update(
			$table,
			array(
				'invite_status'     => self::REMOVED,
				'invite_token_hash' => '',
				'active_player_id'  => null,
				'left_at'           => $now,
				'updated_at'        => $now,
			),
			array(
				'id'        => $member_id,
				'tenant_id' => $tenant_id,
			)
		);
		if ( false === $done ) {
			return self::db_error();
		}
		self::recheck_approval( (int) $member['team_id'], $tenant_id );
		return true;
	}

	/**
	 * Makes another team member the captain. The old captain takes the role the new captain had (second player or
	 * reserve), so the team keeps one captain, one second player and its reserves. The change is audited.
	 *
	 * The caller checks who may do it: the captain of the team, or an organiser with cgc_manage_tournament.
	 *
	 * @param int    $team_id       Team.
	 * @param int    $new_member_id Row of the team member who becomes captain (a member who has joined).
	 * @param string $who           Who asked, in words for the audit log such as "the captain" or "an organiser".
	 * @param int    $tenant_id     Tenant.
	 * @return true|WP_Error
	 */
	public static function change_captain( int $team_id, int $new_member_id, string $who, int $tenant_id = 1 ): bool|WP_Error {
		global $wpdb;

		$team = self::get( $team_id, $tenant_id );
		if ( null === $team || in_array( $team['status'], array( self::WITHDRAWN, 'dq' ), true ) ) {
			return new WP_Error( 'cgc_team_closed', __( 'That team is no longer taking part.', 'cgc' ) );
		}
		$before = self::members( $team_id, true, $tenant_id );
		$old    = null;
		$new    = null;
		foreach ( $before as $member ) {
			if ( Eligibility::ROLE_CAPTAIN === $member['role'] ) {
				$old = $member;
			}
			if ( (int) $member['id'] === $new_member_id ) {
				$new = $member;
			}
		}
		if ( null === $old || null === $new || null === $new['player_id'] ) {
			return new WP_Error( 'cgc_not_a_member', __( 'Choose someone who has joined the team.', 'cgc' ) );
		}
		if ( (int) $old['id'] === (int) $new['id'] ) {
			return new WP_Error( 'cgc_already_captain', __( 'That person is already the captain.', 'cgc' ) );
		}
		// The swapped roster must follow the entry rules (a pro still needs an amateur as captain or second player).
		$after = array();
		foreach ( $before as $member ) {
			if ( (int) $member['id'] === (int) $old['id'] ) {
				$member['role'] = $new['role'];
			} elseif ( (int) $member['id'] === (int) $new['id'] ) {
				$member['role'] = Eligibility::ROLE_CAPTAIN;
			}
			$after[] = $member;
		}
		$broken = self::new_issue( self::roster_issues( $team_id, $tenant_id, $before ), self::roster_issues( $team_id, $tenant_id, $after ), (string) $team['status'] );
		if ( null !== $broken ) {
			return new WP_Error( 'cgc_captain_breaks_rule', $broken['message'] );
		}

		if ( ! Db::begin( array( 'team_members', 'teams', 'audit_log' ) ) ) {
			return self::db_error();
		}
		$now  = Clock::mysql();
		$swap = array(
			array( (int) $old['id'], (string) $new['role'] ),
			array( (int) $new['id'], Eligibility::ROLE_CAPTAIN ),
		);
		$ok   = true;
		foreach ( $swap as list( $member_id, $role ) ) {
			$ok = $ok && false !== $wpdb->update(
				Schema::table( 'team_members' ),
				array(
					'role'       => $role,
					'updated_at' => $now,
				),
				array(
					'id'        => $member_id,
					'tenant_id' => $tenant_id,
				)
			);
		}
		$ok = $ok && false !== $wpdb->update(
			Schema::table( 'teams' ),
			array(
				'captain_player_id' => (int) $new['player_id'],
				'updated_at'        => $now,
			),
			array(
				'id'        => $team_id,
				'tenant_id' => $tenant_id,
			)
		);
		$ok = $ok && false !== AuditLogger::log(
			'team.captain_change',
			'team',
			$team_id,
			sprintf(
				/* translators: 1: new captain, 2: old captain, 3: who asked. */
				__( '%1$s is now the captain, in place of %2$s (changed by %3$s).', 'cgc' ),
				(string) $new['display_name'],
				(string) $old['display_name'],
				$who
			),
			array( 'captain_player_id' => (int) $old['player_id'] ),
			array( 'captain_player_id' => (int) $new['player_id'] ),
			$tenant_id
		);
		if ( ! $ok ) {
			Db::rollback();
			return self::db_error();
		}
		if ( ! Db::commit() ) {
			return self::db_error();
		}
		return true;
	}

	/**
	 * The first rule problem in a roster that the earlier roster did not already have.
	 *
	 * @param list<array{code: string, message: string, player_id: int}> $before Issues before a change.
	 * @param list<array{code: string, message: string, player_id: int}> $after  Issues after it.
	 * @param string                                                     $status Team status. A draft team may still lack a guardian or an amateur partner: those are checked when it pays.
	 * @return array{code: string, message: string, player_id: int}|null
	 */
	public static function new_issue( array $before, array $after, string $status = '' ): ?array {
		$known = array();
		foreach ( $before as $issue ) {
			$known[ $issue['code'] . ':' . $issue['player_id'] ] = true;
		}
		foreach ( $after as $issue ) {
			if ( self::DRAFT === $status && in_array( $issue['code'], array( 'guardian_missing', 'pro_needs_amateur' ), true ) ) {
				continue;
			}
			if ( ! isset( $known[ $issue['code'] . ':' . $issue['player_id'] ] ) ) {
				return $issue;
			}
		}
		return null;
	}

	/**
	 * Locks the member and player rows the entry rules are read from, until the open transaction ends,
	 * so a player cannot lose a verified handicap between the check and the save.
	 *
	 * @param array<int, int> $team_ids Teams.
	 * @param int             $tenant_id Tenant.
	 * @return bool False when the database failed.
	 */
	public static function lock_roster( array $team_ids, int $tenant_id = 1 ): bool {
		global $wpdb;

		if ( array() === $team_ids ) {
			return true;
		}
		$members = Schema::table( 'team_members' );
		$players = Schema::table( 'players' );
		$list    = implode( ',', array_map( 'intval', $team_ids ) );
		$wpdb->get_results( $wpdb->prepare( "SELECT m.id, p.id AS player FROM {$members} m LEFT JOIN {$players} p ON p.id = m.player_id WHERE m.team_id IN ( {$list} ) AND m.tenant_id = %d FOR UPDATE", $tenant_id ) );
		return ! Db::last_query_failed();
	}

	/**
	 * Whether a team still qualifies to play: a verified captain and second player, and a roster that
	 * follows the entry rules. Approval, the approval recheck and publishing a draw all ask this.
	 *
	 * @param int $team_id   Team.
	 * @param int $tenant_id Tenant.
	 */
	public static function meets_entry_rules( int $team_id, int $tenant_id = 1 ): bool {
		$members  = self::members( $team_id, true, $tenant_id );
		$verified = 0;
		foreach ( $members as $member ) {
			if ( Eligibility::ROLE_RESERVE !== $member['role'] && PlayerRepository::VERIFIED === $member['verification_status'] ) {
				++$verified;
			}
		}
		return $verified >= 2 && array() === self::roster_issues( $team_id, $tenant_id, $members );
	}

	/**
	 * Puts an approved team back to paid when it no longer qualifies: it needs a verified captain and
	 * second player and a roster that follows the entry rules. The change is audited. Call it after
	 * anything that changes the roster or a member's verification or details.
	 *
	 * @param int $team_id   Team.
	 * @param int $tenant_id Tenant.
	 * @return bool Whether approval was withdrawn.
	 */
	public static function recheck_approval( int $team_id, int $tenant_id = 1 ): bool {
		global $wpdb;

		$team = self::get( $team_id, $tenant_id );
		if ( null === $team || self::APPROVED !== $team['status'] ) {
			return false;
		}
		if ( self::meets_entry_rules( $team_id, $tenant_id ) ) {
			return false;
		}
		$changed = $wpdb->update(
			Schema::table( 'teams' ),
			array(
				'status'     => self::PAID,
				'updated_at' => Clock::mysql(),
			),
			array(
				'id'        => $team_id,
				'tenant_id' => $tenant_id,
				'status'    => self::APPROVED,
			)
		);
		if ( 1 !== $changed ) {
			// A refund withdrew the team in the meantime: leave it withdrawn.
			return false;
		}
		AuditLogger::log(
			'team.approval_withdrawn',
			'team',
			$team_id,
			__( 'The team no longer has two verified players or follows the entry rules, so it needs approving again.', 'cgc' ),
			array( 'status' => self::APPROVED ),
			array( 'status' => self::PAID ),
			$tenant_id
		);
		return true;
	}

	/**
	 * Withdraws a team and frees its players to join another team. Waiting invites are cancelled.
	 *
	 * @param int $team_id   Team.
	 * @param int $tenant_id Tenant.
	 */
	public static function withdraw( int $team_id, int $tenant_id = 1 ): bool {
		global $wpdb;

		$now     = Clock::mysql();
		$members = Schema::table( 'team_members' );
		$freed   = $wpdb->query(
			$wpdb->prepare(
				"UPDATE {$members} SET invite_status = %s, invite_token_hash = '', active_player_id = NULL, left_at = %s, updated_at = %s
				WHERE team_id = %d AND tenant_id = %d AND left_at IS NULL AND invite_status IN ( %s, %s )",
				self::REMOVED,
				$now,
				$now,
				$team_id,
				$tenant_id,
				self::ACCEPTED,
				self::INVITED
			)
		);
		if ( false === $freed ) {
			return false;
		}
		return self::set_status( $team_id, self::WITHDRAWN, $tenant_id );
	}

	/**
	 * Sets a team's status.
	 *
	 * @param int    $team_id   Team.
	 * @param string $status    New status.
	 * @param int    $tenant_id Tenant.
	 * @param string $only_from When not empty, the team changes only if it has this status now, and true means a row changed.
	 */
	public static function set_status( int $team_id, string $status, int $tenant_id = 1, string $only_from = '' ): bool {
		global $wpdb;

		$where = array(
			'id'        => $team_id,
			'tenant_id' => $tenant_id,
		);
		$row   = array(
			'status'     => $status,
			'updated_at' => Clock::mysql(),
		);
		if ( self::PAID === $status ) {
			$row['paid_at'] = Clock::mysql();
		}
		if ( '' !== $only_from ) {
			$where['status'] = $only_from;
			return 1 === $wpdb->update( Schema::table( 'teams' ), $row, $where );
		}
		return false !== $wpdb->update( Schema::table( 'teams' ), $row, $where );
	}

	/**
	 * Teams of a tournament for the admin table, with captain, location, payment and handicap state.
	 *
	 * @param int $tournament_id Tournament.
	 * @param int $tenant_id     Tenant.
	 * @return list<array<string, mixed>> Rows with id, name, status, group_id, captain_name, location, payment_status, verified_core.
	 */
	public static function list_for_admin( int $tournament_id, int $tenant_id = 1 ): array {
		global $wpdb;

		$teams    = Schema::table( 'teams' );
		$players  = Schema::table( 'players' );
		$loc      = Schema::table( 'locations' );
		$payments = Schema::table( 'payments' );
		$members  = Schema::table( 'team_members' );
		$holds    = PaymentService::holds_money_sql( 'p' );
		$rows     = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT t.id, t.name, t.status, t.group_id, t.region_id, t.route, t.paid_at, cp.display_name AS captain_name, l.country, l.city,
					( SELECT CASE WHEN p.status = 'paid' AND NOT {$holds} THEN 'refunded' WHEN p.status = 'pending' AND {$holds} THEN 'paid' ELSE p.status END FROM {$payments} p WHERE p.team_id = t.id AND p.tenant_id = t.tenant_id ORDER BY {$holds} DESC, CASE WHEN {$holds} THEN p.id END ASC, p.id DESC LIMIT 1 ) AS payment_status,
					( SELECT COUNT(*) FROM {$members} m INNER JOIN {$players} pl ON pl.id = m.player_id
						WHERE m.team_id = t.id AND m.role IN ( 'captain', 'player2' ) AND m.invite_status = 'accepted' AND m.left_at IS NULL
						AND pl.verification_status = 'verified' ) AS verified_core
				FROM {$teams} t
				LEFT JOIN {$players} cp ON cp.id = t.captain_player_id
				LEFT JOIN {$loc} l ON l.id = t.location_id
				WHERE t.tournament_id = %d AND t.tenant_id = %d
				ORDER BY t.id ASC",
				$tournament_id,
				$tenant_id
			),
			ARRAY_A
		);
		return is_array( $rows ) ? array_values( $rows ) : array();
	}

	/**
	 * Reserves who have joined a team and are not approved yet, for the admin queue.
	 *
	 * @param int $tournament_id Tournament.
	 * @param int $tenant_id     Tenant.
	 * @return list<array<string, mixed>> Rows with member id, team id and name, player id and name, joined_at.
	 */
	public static function pending_reserves( int $tournament_id, int $tenant_id = 1 ): array {
		global $wpdb;

		$members = Schema::table( 'team_members' );
		$players = Schema::table( 'players' );
		$teams   = Schema::table( 'teams' );
		$rows    = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT m.id AS member_id, m.team_id, m.player_id, m.joined_at, t.name AS team_name, p.display_name FROM {$members} m
				JOIN {$teams} t ON t.id = m.team_id JOIN {$players} p ON p.id = m.player_id
				WHERE m.tournament_id = %d AND m.tenant_id = %d AND m.role = %s AND m.invite_status = %s AND m.left_at IS NULL AND m.reserve_approved_at IS NULL
				AND t.status NOT IN ( 'withdrawn', 'dq', 'draft' ) ORDER BY m.id ASC",
				$tournament_id,
				$tenant_id,
				Eligibility::ROLE_RESERVE,
				self::ACCEPTED
			),
			ARRAY_A
		);
		return is_array( $rows ) ? array_values( $rows ) : array();
	}

	/**
	 * An organiser approves a reserve. Checks first that the player is not on another team and that the roster, with this
	 * player on it, breaks no entry rule. The approval is audited.
	 *
	 * @param int $member_id Team member row of the reserve.
	 * @param int $user_id   Organiser.
	 * @param int $tenant_id Tenant.
	 * @return true|WP_Error
	 */
	public static function approve_reserve( int $member_id, int $user_id, int $tenant_id = 1 ): bool|WP_Error {
		global $wpdb;

		$table  = Schema::table( 'team_members' );
		$member = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d AND tenant_id = %d", $member_id, $tenant_id ), ARRAY_A );
		if ( ! is_array( $member ) || Eligibility::ROLE_RESERVE !== (string) $member['role'] || self::ACCEPTED !== (string) $member['invite_status'] || null !== $member['left_at'] ) {
			return new WP_Error( 'cgc_not_reserve', __( 'That is not a reserve waiting for approval.', 'cgc' ) );
		}
		if ( null !== $member['reserve_approved_at'] ) {
			return new WP_Error( 'cgc_reserve_done', __( 'That reserve is already approved.', 'cgc' ) );
		}
		$other = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$table} WHERE player_id = %d AND tenant_id = %d AND team_id <> %d AND invite_status = %s AND left_at IS NULL AND tournament_id = %d",
				(int) $member['player_id'],
				$tenant_id,
				(int) $member['team_id'],
				self::ACCEPTED,
				(int) $member['tournament_id']
			)
		);
		if ( $other > 0 ) {
			return new WP_Error( 'cgc_reserve_other_team', __( 'That player is already on another team.', 'cgc' ) );
		}
		foreach ( self::roster_issues( (int) $member['team_id'], $tenant_id ) as $issue ) {
			if ( (int) $issue['player_id'] === (int) $member['player_id'] ) {
				return new WP_Error( 'cgc_reserve_ineligible', $issue['message'] );
			}
		}
		$now  = Clock::mysql();
		$done = $wpdb->update(
			$table,
			array(
				'reserve_approved_at' => $now,
				'updated_at'          => $now,
			),
			array(
				'id'        => $member_id,
				'tenant_id' => $tenant_id,
			)
		);
		if ( false === $done ) {
			return new WP_Error( 'cgc_reserve_save', __( 'The approval could not be saved. Try again.', 'cgc' ) );
		}
		AuditLogger::log(
			'reserve.approved',
			'team_member',
			$member_id,
			__( 'Reserve approved by an organiser', 'cgc' ),
			null,
			array(
				'team_id'   => (int) $member['team_id'],
				'player_id' => (int) $member['player_id'],
				'by'        => $user_id,
			),
			$tenant_id
		);
		NotificationService::reserve_decided( (int) $member['team_id'], (int) $member['player_id'], true, '', $tenant_id );
		return true;
	}

	/**
	 * An organiser declines a reserve: the player leaves the team, the decision is audited and the captain is told why.
	 *
	 * @param int    $member_id Team member row of the reserve.
	 * @param int    $user_id   Organiser.
	 * @param string $reason    Why (required, shown to the captain).
	 * @param int    $tenant_id Tenant.
	 * @return true|WP_Error
	 */
	public static function decline_reserve( int $member_id, int $user_id, string $reason, int $tenant_id = 1 ): bool|WP_Error {
		global $wpdb;

		$reason = trim( $reason );
		if ( '' === $reason ) {
			return new WP_Error( 'cgc_reason_needed', __( 'Give a reason: the captain is told it.', 'cgc' ) );
		}
		$table  = Schema::table( 'team_members' );
		$member = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d AND tenant_id = %d", $member_id, $tenant_id ), ARRAY_A );
		if ( ! is_array( $member ) || Eligibility::ROLE_RESERVE !== (string) $member['role'] || self::ACCEPTED !== (string) $member['invite_status'] || null !== $member['left_at'] || null !== $member['reserve_approved_at'] ) {
			return new WP_Error( 'cgc_not_reserve', __( 'That is not a reserve waiting for approval.', 'cgc' ) );
		}
		$removed = self::remove( $member_id, $tenant_id );
		if ( is_wp_error( $removed ) ) {
			return $removed;
		}
		AuditLogger::log(
			'reserve.declined',
			'team_member',
			$member_id,
			$reason,
			null,
			array(
				'team_id'   => (int) $member['team_id'],
				'player_id' => (int) $member['player_id'],
				'by'        => $user_id,
			),
			$tenant_id
		);
		NotificationService::reserve_decided( (int) $member['team_id'], (int) $member['player_id'], false, $reason, $tenant_id );
		return true;
	}

	/**
	 * Marks an invite declined or removed and clears its token.
	 *
	 * @param int    $member_id Invite.
	 * @param string $status    New invite status.
	 * @param int    $tenant_id Tenant.
	 */
	private static function close_invite( int $member_id, string $status, int $tenant_id ): bool {
		global $wpdb;

		$now  = Clock::mysql();
		$done = $wpdb->update(
			Schema::table( 'team_members' ),
			array(
				'invite_status'     => $status,
				'invite_token_hash' => '',
				'updated_at'        => $now,
			),
			array(
				'id'            => $member_id,
				'tenant_id'     => $tenant_id,
				'invite_status' => self::INVITED,
			)
		);
		return 1 === $done;
	}

	/**
	 * The "one team per player" error.
	 *
	 * @param bool $invitee Whether the person being invited is the one already on a team.
	 */
	private static function already_on_team( bool $invitee = false ): WP_Error {
		return new WP_Error(
			'cgc_already_on_team',
			$invitee
				? __( 'That person is already on a team in this tournament. A player can only be on one team.', 'cgc' )
				: __( 'You are already on a team in this tournament. A player can only be on one team.', 'cgc' )
		);
	}

	/**
	 * A database error.
	 */
	private static function db_error(): WP_Error {
		return new WP_Error( 'cgc_db_error', __( 'The database could not save that.', 'cgc' ) );
	}

	/**
	 * Columns every row shares.
	 *
	 * @param int $tenant_id Tenant.
	 * @return array<string, mixed>
	 */
	private static function base_row( int $tenant_id ): array {
		$now = Clock::mysql();
		return array(
			'tenant_id'  => $tenant_id,
			'created_at' => $now,
			'updated_at' => $now,
			'is_demo'    => DemoMode::enabled() ? 1 : 0,
		);
	}
}
