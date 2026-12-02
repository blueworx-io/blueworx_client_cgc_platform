<?php
/**
 * Ends a match and moves the teams on.
 *
 * @package CGC\Championship
 */

declare(strict_types=1);

namespace CGC\Championship\Infrastructure;

use CGC\Championship\Clock;
use WP_Error;

// Table names come from Schema::table(), never from input.
// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared

/**
 * Records the end of a match by walkover, double forfeit or coin toss, puts the winner in the next fixture, and
 * settles the fixtures that depend on it (BUILD_BRIEF section 6, auto-advance). A fixture whose other place can
 * never be filled gives its team a walkover, and two dead places make a double forfeit. Must run inside a
 * MatchTransaction. The result milestone reuses this for played matches.
 */
final class MatchAdvancer {

	/**
	 * Result methods where nobody played, so the loser does not drop to the 2nd Chance Bracket.
	 *
	 * @var list<string>
	 */
	private const NOT_PLAYED = array( 'walkover', 'double_forfeit', 'coin_toss', 'bye' );

	/**
	 * Result methods of a match that was played (the result milestone).
	 *
	 * @var list<string>
	 */
	private const PLAYED = array( 'regulation', 'sudden_death', 'putt_off', 'admin_override' );

	/**
	 * Ends a match.
	 *
	 * @param array<string, mixed> $fixture     Match row.
	 * @param int|null             $winner    Winning team, or null for a double forfeit.
	 * @param string               $method    walkover, double_forfeit or coin_toss.
	 * @param string               $reason    Why, for the audit log.
	 * @param int                  $tenant_id Tenant.
	 * @param array<string, mixed> $extra     More match columns to set at the same time (margin_text, holes_played, played_at, source).
	 * @return bool|WP_Error
	 */
	public static function finish( array $fixture, ?int $winner, string $method, string $reason, int $tenant_id = 1, array $extra = array() ): bool|WP_Error {
		global $wpdb;

		$match_id = (int) $fixture['id'];
		$a        = (int) $fixture['team_a_id'];
		$b        = (int) $fixture['team_b_id'];
		$loser    = null === $winner ? null : ( $winner === $a ? $b : $a );
		$now      = Clock::mysql();
		$set      = array_merge(
			array(
				'status'         => MatchRepository::COMPLETED,
				'winner_team_id' => $winner,
				'loser_team_id'  => $loser > 0 ? $loser : null,
				'result_method'  => $method,
				'completed_at'   => $now,
				'updated_at'     => $now,
			),
			$extra
		);
		if ( false === $wpdb->update(
			Schema::table( 'matches' ),
			$set,
			array(
				'id'        => $match_id,
				'tenant_id' => $tenant_id,
			)
		) ) {
			return MatchTransaction::db_error();
		}
		$proposals = Schema::table( 'match_proposals' );
		if ( false === $wpdb->query( $wpdb->prepare( "UPDATE {$proposals} SET status = 'expired', responded_at = %s, updated_at = %s WHERE match_id = %d AND tenant_id = %d AND status = 'open'", $now, $now, $match_id, $tenant_id ) ) ) {
			return MatchTransaction::db_error();
		}
		$logged = AuditLogger::log(
			'match.' . $method,
			'match',
			$match_id,
			$reason,
			array(
				'status'         => (string) $fixture['status'],
				'winner_team_id' => $fixture['winner_team_id'] ?? null,
			),
			array(
				'status'         => MatchRepository::COMPLETED,
				'winner_team_id' => $winner,
				'result_method'  => $method,
			),
			$tenant_id
		);
		if ( false === $logged ) {
			return MatchTransaction::db_error();
		}
		self::notify( $fixture, $winner, $method, $tenant_id, (string) ( $extra['margin_text'] ?? '' ) );

		$fixture = array_merge( $fixture, $set );
		$moves   = array(
			array( (int) ( $fixture['next_match_id'] ?? 0 ), (int) ( $fixture['next_slot'] ?? 0 ), $winner ),
			array( (int) ( $fixture['loser_next_match_id'] ?? 0 ), (int) ( $fixture['loser_next_slot'] ?? 0 ), in_array( $method, self::NOT_PLAYED, true ) ? null : $loser ),
		);
		foreach ( $moves as list( $target, $slot, $team ) ) {
			if ( $target <= 0 ) {
				continue;
			}
			// A team that has since left (a refund, a disqualification) is not placed; settle() then treats its place as empty.
			if ( null !== $team && $team > 0 && ! self::team_gone( $team, $tenant_id ) && ! self::place( $target, $slot, $team, $tenant_id ) ) {
				return MatchTransaction::db_error();
			}
			$settled = self::settle( $target, $tenant_id );
			if ( true !== $settled ) {
				return $settled;
			}
		}
		do_action( 'cgc_match_changed', $match_id, $tenant_id );
		return true;
	}

	/**
	 * Puts a team in a place of a later fixture.
	 *
	 * @param int $target    Fixture id.
	 * @param int $slot      1 for team A, 2 for team B.
	 * @param int $team      Team.
	 * @param int $tenant_id Tenant.
	 */
	private static function place( int $target, int $slot, int $team, int $tenant_id ): bool {
		global $wpdb;

		$done = $wpdb->update(
			Schema::table( 'matches' ),
			array(
				1 === $slot ? 'team_a_id' : 'team_b_id' => $team,
				'updated_at'                            => Clock::mysql(),
			),
			array(
				'id'        => $target,
				'tenant_id' => $tenant_id,
			)
		);
		return false !== $done;
	}

	/**
	 * Looks at a later fixture after one of its places changed: opens it when both teams are in, gives the
	 * team a walkover when the other place is dead, and records a double forfeit when both are dead.
	 *
	 * @param int $target    Fixture id.
	 * @param int $tenant_id Tenant.
	 * @return bool|WP_Error
	 */
	private static function settle( int $target, int $tenant_id ): bool|WP_Error {
		global $wpdb;

		$row = MatchRepository::get( $target, $tenant_id );
		if ( null === $row || ! in_array( (string) $row['status'], array( 'draft', 'pending_opponent', MatchRepository::OPEN ), true ) ) {
			return true;
		}
		$a    = (int) $row['team_a_id'];
		$b    = (int) $row['team_b_id'];
		$dead = array(
			1 => $a <= 0 && self::place_is_dead( $row, 1, $tenant_id ),
			2 => $b <= 0 && self::place_is_dead( $row, 2, $tenant_id ),
		);
		if ( $a > 0 && $b > 0 ) {
			if ( 'pending_opponent' !== (string) $row['status'] ) {
				return true;
			}
			$now  = Clock::mysql();
			$home = (int) ( $row['home_team_id'] ?? 0 );
			if ( $home <= 0 ) {
				$home = self::home_for( $row, $a, $b, $tenant_id );
			}
			$done = $wpdb->update(
				Schema::table( 'matches' ),
				array(
					'status'       => MatchRepository::OPEN,
					'home_team_id' => $home,
					'updated_at'   => $now,
				),
				array(
					'id'        => $target,
					'tenant_id' => $tenant_id,
				)
			);
			if ( false === $done || false === MatchRepository::add_event( $target, 'activated', 0, 0, array( 'at' => $now ), $tenant_id ) ) {
				return MatchTransaction::db_error();
			}
			foreach ( array( $a, $b ) as $team ) {
				NotificationService::team(
					$team,
					'match.opened',
					__( 'Your next match is open', 'cgc' ),
					sprintf(
						/* translators: 1: match code, 2: opponent. */
						__( 'Your opponent for match %1$s is %2$s. Propose at least 3 dates, 2 on separate weekends.', 'cgc' ),
						(string) $row['code'],
						MatchRepository::team_name( MatchRepository::opponent( $row, $team ) )
					),
					$target,
					array(),
					$tenant_id
				);
			}
			do_action( 'cgc_match_changed', $target, $tenant_id );
			return true;
		}
		if ( $a > 0 && $dead[2] ) {
			return self::finish( $row, $a, 'walkover', 'Walkover: the opponent place can never be filled (its earlier match ended without a team for it).', $tenant_id );
		}
		if ( $b > 0 && $dead[1] ) {
			return self::finish( $row, $b, 'walkover', 'Walkover: the opponent place can never be filled (its earlier match ended without a team for it).', $tenant_id );
		}
		if ( $dead[1] && $dead[2] ) {
			return self::finish( $row, null, 'double_forfeit', 'Double forfeit: neither place can ever be filled.', $tenant_id );
		}
		return true;
	}

	/**
	 * Whether an empty place can never be filled: every match that feeds it has ended without a team for it.
	 *
	 * @param array<string, mixed> $target    The later fixture.
	 * @param int                  $slot      1 or 2.
	 * @param int                  $tenant_id Tenant.
	 */
	private static function place_is_dead( array $target, int $slot, int $tenant_id ): bool {
		global $wpdb;

		$table   = Schema::table( 'matches' );
		$feeders = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM {$table} WHERE tenant_id = %d AND ( ( next_match_id = %d AND next_slot = %d ) OR ( loser_next_match_id = %d AND loser_next_slot = %d ) )",
				$tenant_id,
				(int) $target['id'],
				$slot,
				(int) $target['id'],
				$slot
			),
			ARRAY_A
		);
		if ( ! is_array( $feeders ) || array() === $feeders ) {
			return false;
		}
		foreach ( $feeders as $feeder ) {
			if ( ! in_array( (string) $feeder['status'], array( MatchRepository::COMPLETED, 'bye' ), true ) ) {
				return false;
			}
			$winner_feed = (int) $feeder['next_match_id'] === (int) $target['id'] && (int) $feeder['next_slot'] === $slot;
			// A winner that has since left the championship (and was taken out of its next place) will never arrive.
			if ( $winner_feed && (int) ( $feeder['winner_team_id'] ?? 0 ) > 0 && ! self::team_gone( (int) $feeder['winner_team_id'], $tenant_id ) ) {
				return false;
			}
			if ( ! $winner_feed && MatchRepository::COMPLETED === (string) $feeder['status'] && (int) ( $feeder['loser_team_id'] ?? 0 ) > 0 && ! in_array( (string) $feeder['result_method'], self::NOT_PLAYED, true ) && ! self::team_gone( (int) $feeder['loser_team_id'], $tenant_id ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Whether a team has left the championship (withdrawn or disqualified).
	 *
	 * @param int $team_id   Team.
	 * @param int $tenant_id Tenant.
	 */
	private static function team_gone( int $team_id, int $tenant_id ): bool {
		$team = TeamRepository::get( $team_id, $tenant_id );
		return null !== $team && in_array( (string) $team['status'], array( 'withdrawn', 'dq' ), true );
	}

	/**
	 * Home team of a fixture that has just got its second team: the team that finished its previous match
	 * first. An exact tie, or two teams with nothing before, is a random pick.
	 *
	 * @param array<string, mixed> $row       The fixture.
	 * @param int                  $a         Team A.
	 * @param int                  $b         Team B.
	 * @param int                  $tenant_id Tenant.
	 */
	private static function home_for( array $row, int $a, int $b, int $tenant_id ): int {
		global $wpdb;

		$table = Schema::table( 'matches' );
		$when  = array();
		foreach ( array( $a, $b ) as $team ) {
			$when[ $team ] = (string) $wpdb->get_var(
				$wpdb->prepare(
					"SELECT MAX(COALESCE(played_at, completed_at)) FROM {$table} WHERE group_id = %d AND tenant_id = %d AND status IN ( 'completed', 'bye' ) AND ( winner_team_id = %d OR loser_team_id = %d )",
					(int) $row['group_id'],
					$tenant_id,
					$team,
					$team
				)
			);
		}
		if ( '' !== $when[ $a ] && '' !== $when[ $b ] && $when[ $a ] !== $when[ $b ] ) {
			return $when[ $a ] < $when[ $b ] ? $a : $b;
		}
		if ( '' !== $when[ $a ] && '' === $when[ $b ] ) {
			return $a;
		}
		if ( '' === $when[ $a ] && '' !== $when[ $b ] ) {
			return $b;
		}
		return 0 === random_int( 0, 1 ) ? $a : $b;
	}

	/**
	 * Tells both teams how the match ended.
	 *
	 * @param array<string, mixed> $fixture     Match row.
	 * @param int|null             $winner    Winner.
	 * @param string               $method    Method.
	 * @param int                  $tenant_id Tenant.
	 * @param string               $margin    Margin of a played match, such as 3&2.
	 */
	private static function notify( array $fixture, ?int $winner, string $method, int $tenant_id, string $margin = '' ): void {
		foreach ( array( (int) $fixture['team_a_id'], (int) $fixture['team_b_id'] ) as $team ) {
			if ( in_array( $method, self::PLAYED, true ) ) {
				$message = sprintf(
					/* translators: 1: winning team, 2: margin. */
					__( '%1$s won the match (%2$s).', 'cgc' ),
					MatchRepository::team_name( (int) $winner ),
					'' === $margin ? __( 'result confirmed', 'cgc' ) : $margin
				);
			} elseif ( null === $winner ) {
				$message = __( 'Neither team arranged the match before the deadline, so it ends as a double forfeit.', 'cgc' );
			} elseif ( 'coin_toss' === $method ) {
				$message = $team === $winner
					? __( 'The organiser tossed a coin for the match and your team won.', 'cgc' )
					: __( 'The organiser tossed a coin for the match and your team lost.', 'cgc' );
			} else {
				$message = $team === $winner
					? __( 'Your opponent did not arrange the match, so your team wins by walkover.', 'cgc' )
					: __( 'Your team did not arrange the match before the deadline, so your opponent wins by walkover.', 'cgc' );
			}
			NotificationService::team(
				$team,
				'match.' . $method,
				sprintf(
					/* translators: %s: match code. */
					__( 'Match %s has ended', 'cgc' ),
					(string) $fixture['code']
				),
				$message,
				(int) $fixture['id'],
				array(),
				$tenant_id
			);
		}
	}
}
