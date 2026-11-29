<?php
/**
 * Entry eligibility rules.
 *
 * @package CGC\Championship
 */

declare(strict_types=1);

namespace CGC\Championship\Domain\Registration;

use DateTimeImmutable;
use DateTimeZone;

/**
 * Pure rules for who may enter and what a team must look like (Tournament Rules 1.1 to 1.4, 3.1 to 3.3).
 *
 * Rule 1.3: the minimum age is 16 on the first day of the tournament.
 * Rule 1.4: under-18s need a parent or guardian on the same team.
 * Rule 1.1/1.2: a pro must be paired with an amateur.
 * Rule 3.1: a team has a captain, a second player and up to two reserves.
 * One team per player is enforced by TeamRepository and by a unique key in the database.
 *
 * Members are arrays with player_id, role, dob (Y-m-d or empty), is_pro and guardian_player_id.
 * A member is one who has joined; an invite that is still waiting is not a member yet.
 */
final class Eligibility {

	public const MIN_AGE   = 16;
	public const ADULT_AGE = 18;

	public const ROLE_CAPTAIN = 'captain';
	public const ROLE_PLAYER2 = 'player2';
	public const ROLE_RESERVE = 'reserve';

	public const MAX_RESERVES = 2;

	/**
	 * Age in whole years on a date, or null when the date of birth is missing or wrong.
	 *
	 * @param string            $dob Date of birth as Y-m-d.
	 * @param DateTimeImmutable $on  The day to measure on.
	 */
	public static function age_on( string $dob, DateTimeImmutable $on ): ?int {
		$born = DateTimeImmutable::createFromFormat( '!Y-m-d', $dob, new DateTimeZone( 'UTC' ) );
		if ( false === $born || $born->format( 'Y-m-d' ) !== $dob || $born > $on ) {
			return null;
		}
		return (int) $born->diff( $on )->y;
	}

	/**
	 * Problems with one player on their own: no date of birth, or under the minimum age.
	 *
	 * @param string            $dob   Date of birth as Y-m-d.
	 * @param DateTimeImmutable $start Tournament start.
	 * @return list<array{code: string, message: string}>
	 */
	public static function player_issues( string $dob, DateTimeImmutable $start ): array {
		$age = self::age_on( $dob, $start );
		if ( null === $age ) {
			return array(
				array(
					'code'    => 'dob_missing',
					'message' => __( 'Enter a valid date of birth.', 'cgc' ),
				),
			);
		}
		if ( $age < self::MIN_AGE ) {
			return array(
				array(
					'code'    => 'under_min_age',
					'message' => __( 'Players must be at least 16 when the tournament starts.', 'cgc' ),
				),
			);
		}
		return array();
	}

	/**
	 * Problems with a team's roster. An empty list means the team may enter.
	 *
	 * @param list<array<string, mixed>> $members Joined members.
	 * @param DateTimeImmutable          $start   Tournament start.
	 * @return list<array{code: string, message: string, player_id: int}>
	 */
	public static function roster_issues( array $members, DateTimeImmutable $start ): array {
		$issues = array();
		$ids    = array();
		$core   = 0;
		$pro    = false;
		$am     = 0;
		$count  = array(
			self::ROLE_CAPTAIN => 0,
			self::ROLE_PLAYER2 => 0,
			self::ROLE_RESERVE => 0,
		);

		foreach ( $members as $member ) {
			$ids[ (int) $member['player_id'] ] = $member;
		}

		foreach ( $members as $member ) {
			$player_id = (int) $member['player_id'];
			$role      = (string) $member['role'];
			if ( isset( $count[ $role ] ) ) {
				++$count[ $role ];
			}
			$is_core = self::ROLE_RESERVE !== $role;
			if ( $is_core ) {
				++$core;
				if ( empty( $member['is_pro'] ) ) {
					++$am;
				}
			}
			if ( ! empty( $member['is_pro'] ) ) {
				$pro = true;
			}

			foreach ( self::player_issues( (string) ( $member['dob'] ?? '' ), $start ) as $issue ) {
				$issues[] = $issue + array( 'player_id' => $player_id );
			}

			$age = self::age_on( (string) ( $member['dob'] ?? '' ), $start );
			if ( null !== $age && $age >= self::MIN_AGE && $age < self::ADULT_AGE ) {
				$guardian_id = (int) ( $member['guardian_player_id'] ?? 0 );
				$guardian    = $ids[ $guardian_id ] ?? null;
				$guardian_ok = null !== $guardian
					&& $guardian_id !== $player_id
					&& ( self::age_on( (string) ( $guardian['dob'] ?? '' ), $start ) ?? 0 ) >= self::ADULT_AGE;
				if ( ! $guardian_ok ) {
					$issues[] = array(
						'code'      => 'guardian_missing',
						'message'   => __( 'Players under 18 need a parent or guardian (18 or over) on the same team.', 'cgc' ),
						'player_id' => $player_id,
					);
				}
			}
		}

		if ( $pro && 0 === $am ) {
			$issues[] = array(
				'code'      => 'pro_needs_amateur',
				'message'   => __( 'A pro must be paired with an amateur as captain or second player.', 'cgc' ),
				'player_id' => 0,
			);
		}
		if ( $count[ self::ROLE_CAPTAIN ] > 1 || $count[ self::ROLE_PLAYER2 ] > 1 || $count[ self::ROLE_RESERVE ] > self::MAX_RESERVES ) {
			$issues[] = array(
				'code'      => 'too_many_players',
				'message'   => __( 'A team has one captain, one second player and up to two reserves.', 'cgc' ),
				'player_id' => 0,
			);
		}
		if ( 0 === $core ) {
			$issues[] = array(
				'code'      => 'no_captain',
				'message'   => __( 'A team needs a captain.', 'cgc' ),
				'player_id' => 0,
			);
		}

		return $issues;
	}
}
