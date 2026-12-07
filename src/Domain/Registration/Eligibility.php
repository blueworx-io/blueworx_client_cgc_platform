<?php
/**
 * Entry eligibility rules.
 *
 * @package CGC\Championship
 */

declare(strict_types=1);

namespace CGC\Championship\Domain\Registration;

use CGC\Championship\Domain\Handicap\HandicapProfile;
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
	 * Problems with a player's WHS handicap. To enter, a player needs a WHS handicap index and at least the
	 * minimum number of rounds in the last 12 months (3): with fewer they are not eligible, and there is no lower tier
	 * to fall back on (CGC, Demo Build Brief section 10).
	 *
	 * @param float|null $index      The player's WHS handicap index, or null when they have not entered one.
	 * @param int        $rounds_12m Rounds recorded in the last 12 months.
	 * @return list<array{code: string, message: string}>
	 */
	public static function handicap_issues( ?float $index, int $rounds_12m ): array {
		if ( null === $index ) {
			return array(
				array(
					'code'    => 'no_whs_handicap',
					'message' => __( 'A player needs a WHS handicap index to enter. Add yours to your profile.', 'cgc' ),
				),
			);
		}
		$min = HandicapProfile::cgc()->min_rounds_12m;
		if ( $rounds_12m < $min ) {
			return array(
				array(
					'code'    => 'too_few_rounds',
					/* translators: %d: rounds needed, such as 3. */
					'message' => sprintf( __( 'A player needs at least %d rounds in the last 12 months to enter.', 'cgc' ), $min ),
				),
			);
		}
		return array();
	}

	/**
	 * The index CGC plays a player off: an index above the cap (28.0) is capped automatically. A plus (negative)
	 * index is never touched.
	 *
	 * @param float $index The player's WHS handicap index.
	 */
	public static function capped_index( float $index ): float {
		$cap = HandicapProfile::cgc()->index_cap;
		return null !== $cap ? min( $index, $cap ) : $index;
	}

	/**
	 * The note for a player whose index is above the cap, or an empty string when nothing is capped.
	 *
	 * @param float|null $index The player's WHS handicap index.
	 */
	public static function cap_note( ?float $index ): string {
		if ( null === $index || self::capped_index( $index ) >= $index ) {
			return '';
		}
		return sprintf(
			/* translators: 1: the player's index, such as 31.0; 2: the cap, such as 28.0. */
			__( 'Your index of %1$s is above the CGC limit, so it is capped at %2$s automatically. Nothing else is needed from you.', 'cgc' ),
			number_format( $index, 1, '.', '' ),
			number_format( self::capped_index( $index ), 1, '.', '' )
		);
	}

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
