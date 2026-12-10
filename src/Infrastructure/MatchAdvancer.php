<?php
/**
 * Ends a match and moves the teams on.
 *
 * @package CGC\Championship
 */

declare(strict_types=1);

namespace CGC\Championship\Infrastructure;

use CGC\Championship\Clock;
use CGC\Championship\Domain\Bracket\HomeRule;
use CGC\Championship\Domain\Bracket\ResultOverride;
use CGC\Championship\Settings;
use WP_Error;

// Table names come from Schema::table(), never from input.
// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared

/**
 * Records the end of a match by walkover, forfeit, double forfeit, coin toss or a played result, puts the winner in the
 * next fixture, and settles the fixtures that depend on it (BUILD_BRIEF section 6, auto-advance). The loser of a team's
 * first played match drops to the 2nd Chance Bracket; a bye team that loses in Main Round 2 enters a reserved 2nd Chance
 * Round 2 place when the group's bye policy is late_entry, and when none is free the advance is held for an organiser
 * decision. With "Auto-advance winners" off, every advance waits for an organiser's approval. A fixture whose other
 * place can never be filled gives its team a walkover, and two dead places make a double forfeit. Must run inside a
 * MatchTransaction.
 */
final class MatchAdvancer {

	/**
	 * Match statuses where nothing has been played or recorded yet, so a team can still be taken out of a place.
	 *
	 * @var list<string>
	 */
	public const UNPLAYED = array( 'draft', 'pending_opponent', MatchRepository::OPEN, MatchRepository::PROPOSING, MatchRepository::AGREED, MatchRepository::AWAITING_ADMIN );

	public const HELD     = 'held';
	public const OVERFLOW = 'overflow';

	/**
	 * Result methods of a match that was played (the result milestone).
	 *
	 * @var list<string>
	 */
	private const PLAYED = array( 'regulation', 'sudden_death', 'putt_off', 'admin_override' );

	/**
	 * Later matches a team should have moved into but that were already played or finished, since take_flagged() was last called.
	 *
	 * @var list<int>
	 */
	private static array $flagged = array();

	/**
	 * Ends a match.
	 *
	 * @param array<string, mixed> $fixture     Match row.
	 * @param int|null             $winner    Winning team, or null for a double forfeit.
	 * @param string               $method    walkover, double_forfeit or coin_toss.
	 * @param string               $reason    Why, for the audit log.
	 * @param int                  $tenant_id Tenant.
	 * @param array<string, mixed> $extra     More match columns to set at the same time (margin_text, holes_played, played_at, source).
	 * @param bool                 $force     True when an organiser decided this (an override, a disqualification): the teams move on at once, whatever "Auto-advance winners" says.
	 * @param bool                 $move_on   False when the teams are already where this result sends them (an override that keeps the winner): only the result is recorded.
	 * @return bool|WP_Error
	 */
	public static function finish( array $fixture, ?int $winner, string $method, string $reason, int $tenant_id = 1, array $extra = array(), bool $force = false, bool $move_on = true ): bool|WP_Error {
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

		if ( $move_on ) {
			$moved = self::advance( array_merge( $fixture, $set ), $winner, $method, $tenant_id, $force, false );
			if ( true !== $moved ) {
				return $moved;
			}
		}
		do_action( 'cgc_match_changed', $match_id, $tenant_id );
		return true;
	}

	/**
	 * Moves the teams of a finished match on, or holds the advance. A held match keeps its result: only the
	 * winner's and the loser's next places wait.
	 *
	 * @param array<string, mixed> $fixture    The finished match (with its result in place).
	 * @param int|null             $winner     Winning team or null.
	 * @param string               $method     Result method.
	 * @param int                  $tenant_id  Tenant.
	 * @param bool                 $force      Move on whatever the auto-advance setting says.
	 * @param bool                 $skip_loser True after an organiser decided the overflow: the loser is not placed.
	 * @return bool|WP_Error
	 */
	private static function advance( array $fixture, ?int $winner, string $method, int $tenant_id, bool $force, bool $skip_loser ): bool|WP_Error {
		$match_id = (int) $fixture['id'];
		$loser    = (int) ( $fixture['loser_team_id'] ?? 0 );
		$plan     = $skip_loser ? array(
			'kind'   => 'none',
			'target' => 0,
			'slot'   => 0,
			'team'   => null,
		) : self::loser_plan( $fixture, $method, $tenant_id );

		if ( self::OVERFLOW === $plan['kind'] ) {
			return self::hold( $fixture, self::OVERFLOW, array( 'loser_team_id' => $loser ), $tenant_id );
		}
		if ( ! $force && ! (bool) Settings::get( 'auto_advance', true ) ) {
			return self::hold( $fixture, self::HELD, array(), $tenant_id );
		}
		if ( '' !== (string) ( $fixture['advance_state'] ?? '' ) && false === self::set_state( $match_id, '', $tenant_id ) ) {
			return MatchTransaction::db_error();
		}
		$moves = array( array( (int) ( $fixture['next_match_id'] ?? 0 ), (int) ( $fixture['next_slot'] ?? 0 ), $winner, false ) );
		if ( 'none' !== $plan['kind'] ) {
			$moves[] = array( $plan['target'], $plan['slot'], $plan['team'], true );
		}
		foreach ( $moves as list( $target, $slot, $team, $dropped ) ) {
			if ( $target <= 0 ) {
				continue;
			}
			if ( null !== $team && $team > 0 ) {
				$row = MatchRepository::get( $target, $tenant_id );
				if ( null === $row ) {
					continue;
				}
				$holder = (int) ( 1 === $slot ? $row['team_a_id'] : $row['team_b_id'] );
				// A place that already holds another team (a played match an override could not take its old team out of) is left alone.
				if ( $holder > 0 && $holder !== $team ) {
					continue;
				}
				// A match that has been played or finished is never changed: the team is not put in, and the match is flagged for an organiser.
				if ( $holder !== $team && ! in_array( (string) $row['status'], self::UNPLAYED, true ) ) {
					if ( ! self::flag_closed( $row, $team, $fixture, $tenant_id ) ) {
						return MatchTransaction::db_error();
					}
					continue;
				}
				// A team that has since left (a refund, a disqualification) is not placed; settle() then treats its place as empty.
				if ( $holder !== $team && ! self::team_gone( $team, $tenant_id ) ) {
					if ( ! self::place( $target, $slot, $team, $tenant_id ) ) {
						return MatchTransaction::db_error();
					}
					if ( $dropped ) {
						NotificationService::dropped_to_second_chance( $team, (string) $fixture['code'], $target, $tenant_id );
					} else {
						NotificationService::advanced( $team, (string) $fixture['code'], $target, $tenant_id );
					}
				}
			}
			$settled = self::settle( $target, $tenant_id, $force );
			if ( true !== $settled ) {
				return $settled;
			}
		}
		return self::close_late_entry_if_ready( (int) $fixture['group_id'], $tenant_id, $force );
	}

	/**
	 * Flags a later match a team should have moved into but that was already played or finished.
	 *
	 * @param array<string, mixed> $target    The later match.
	 * @param int                  $team      Team that was not moved in.
	 * @param array<string, mixed> $source    The match whose result would have moved it.
	 * @param int                  $tenant_id Tenant.
	 */
	private static function flag_closed( array $target, int $team, array $source, int $tenant_id ): bool {
		$event = MatchRepository::add_event(
			(int) $target['id'],
			'override_flag',
			$team,
			0,
			array(
				'source_match_id' => (int) $source['id'],
				'reason'          => sprintf( '%1$s was not moved into this match from match %2$s because it was already played or finished.', MatchRepository::team_name( $team ), (string) ( $source['code'] ?? $source['id'] ) ),
			),
			$tenant_id
		);
		if ( false === $event ) {
			return false;
		}
		self::$flagged[] = (int) $target['id'];
		return true;
	}

	/**
	 * Later matches flagged since the last call, because a team could not be moved into them. Clears the list.
	 *
	 * @return list<int>
	 */
	public static function take_flagged(): array {
		$out           = array_values( array_unique( self::$flagged ) );
		self::$flagged = array();
		return $out;
	}

	/**
	 * Where the loser of a finished match goes. The loser of a pre-linked match (Main Round 1) goes where the link says,
	 * when the match was played. Under late_entry a bye team that loses its first played match, in Main Round 2, takes
	 * the first free reserved 2nd Chance Round 2 place; when there is none that is an overflow. Every other Main loser is out.
	 *
	 * @param array<string, mixed> $fixture   The finished match.
	 * @param string               $method    Result method.
	 * @param int                  $tenant_id Tenant.
	 * @return array{kind: string, target: int, slot: int, team: int|null} Kind: link, late, overflow or none.
	 */
	private static function loser_plan( array $fixture, string $method, int $tenant_id ): array {
		$none   = array(
			'kind'   => 'none',
			'target' => 0,
			'slot'   => 0,
			'team'   => null,
		);
		$loser  = (int) ( $fixture['loser_team_id'] ?? 0 );
		$played = ResultOverride::counts_as_played( $method ) && $loser > 0;
		$link   = (int) ( $fixture['loser_next_match_id'] ?? 0 );
		if ( $link > 0 ) {
			return array(
				'kind'   => 'link',
				'target' => $link,
				'slot'   => (int) ( $fixture['loser_next_slot'] ?? 0 ),
				'team'   => $played ? $loser : null,
			);
		}
		if ( ! $played || 'main' !== (string) $fixture['bracket'] || 2 !== (int) $fixture['round_no'] || self::team_gone( $loser, $tenant_id ) ) {
			return $none;
		}
		$group_id = (int) $fixture['group_id'];
		if ( 'late_entry' !== self::group_policy( $group_id, $tenant_id ) || self::played_before( $fixture, $loser, $tenant_id ) ) {
			return $none;
		}
		$place = self::free_late_place( $group_id, $tenant_id );
		if ( null !== $place ) {
			return array(
				'kind'   => 'late',
				'target' => $place[0],
				'slot'   => $place[1],
				'team'   => $loser,
			);
		}
		return self::has_second_chance_round_two( $group_id, $tenant_id ) ? array_merge( $none, array( 'kind' => 'overflow' ) ) : $none;
	}

	/**
	 * Whether a team has already played a match (a result, not a bye, walkover or forfeit) in the group.
	 *
	 * @param array<string, mixed> $fixture   The match just finished.
	 * @param int                  $team      Team.
	 * @param int                  $tenant_id Tenant.
	 */
	private static function played_before( array $fixture, int $team, int $tenant_id ): bool {
		global $wpdb;

		$table = Schema::table( 'matches' );
		return (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$table} WHERE group_id = %d AND tenant_id = %d AND id <> %d AND status = 'completed' AND result_method IN ( 'regulation', 'sudden_death', 'putt_off', 'admin_override' ) AND ( winner_team_id = %d OR loser_team_id = %d )",
				(int) $fixture['group_id'],
				$tenant_id,
				(int) $fixture['id'],
				$team,
				$team
			)
		) > 0;
	}

	/**
	 * A group's bye policy.
	 *
	 * @param int $group_id  Group.
	 * @param int $tenant_id Tenant.
	 */
	public static function group_policy( int $group_id, int $tenant_id = 1 ): string {
		global $wpdb;

		$table = Schema::table( 'groups' );
		return (string) $wpdb->get_var( $wpdb->prepare( "SELECT bye_policy FROM {$table} WHERE id = %d AND tenant_id = %d", $group_id, $tenant_id ) );
	}

	/**
	 * Whether a group has a 2nd Chance Round 2 at all (a 4-team group has only one 2nd Chance round).
	 *
	 * @param int $group_id  Group.
	 * @param int $tenant_id Tenant.
	 */
	private static function has_second_chance_round_two( int $group_id, int $tenant_id ): bool {
		global $wpdb;

		$table = Schema::table( 'matches' );
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE group_id = %d AND tenant_id = %d AND bracket = 'second_chance' AND round_no = 2", $group_id, $tenant_id ) ) > 0;
	}

	/**
	 * The first empty 2nd Chance Round 2 place that no match feeds, in a match nobody has played: a place the draw kept for a late entry.
	 *
	 * @param int $group_id  Group.
	 * @param int $tenant_id Tenant.
	 * @return array{0: int, 1: int}|null Match id and slot (1 or 2), or null when none is free.
	 */
	public static function free_late_place( int $group_id, int $tenant_id = 1 ): ?array {
		global $wpdb;

		$table = Schema::table( 'matches' );
		$rows  = $wpdb->get_results(
			$wpdb->prepare( "SELECT id, team_a_id, team_b_id, status FROM {$table} WHERE group_id = %d AND tenant_id = %d AND bracket = 'second_chance' AND round_no = 2 ORDER BY slot ASC, id ASC", $group_id, $tenant_id ),
			ARRAY_A
		);
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			// A place whose match was already settled (closed as a walkover once late entry closed) is not free.
			if ( ! in_array( (string) $row['status'], self::UNPLAYED, true ) ) {
				continue;
			}
			foreach ( array(
				1 => 'team_a_id',
				2 => 'team_b_id',
			) as $slot => $column ) {
				if ( (int) $row[ $column ] > 0 ) {
					continue;
				}
				$fed = (int) $wpdb->get_var(
					$wpdb->prepare(
						"SELECT COUNT(*) FROM {$table} WHERE tenant_id = %d AND ( ( next_match_id = %d AND next_slot = %d ) OR ( loser_next_match_id = %d AND loser_next_slot = %d ) )",
						$tenant_id,
						(int) $row['id'],
						$slot,
						(int) $row['id'],
						$slot
					)
				);
				if ( 0 === $fed ) {
					return array( (int) $row['id'], $slot );
				}
			}
		}
		return null;
	}

	/**
	 * Holds the advance of a finished match until an organiser acts.
	 *
	 * @param array<string, mixed> $fixture   The finished match.
	 * @param string               $state     held or overflow.
	 * @param array<string, mixed> $detail    What the organiser needs to see.
	 * @param int                  $tenant_id Tenant.
	 * @return bool|WP_Error
	 */
	private static function hold( array $fixture, string $state, array $detail, int $tenant_id ): bool|WP_Error {
		$match_id = (int) $fixture['id'];
		if ( false === self::set_state( $match_id, $state, $tenant_id ) || false === MatchRepository::add_event( $match_id, 'advance_held', 0, 0, array_merge( array( 'reason' => $state ), $detail ), $tenant_id ) ) {
			return MatchTransaction::db_error();
		}
		return true;
	}

	/**
	 * Sets the advance state of a match.
	 *
	 * @param int    $match_id  Match.
	 * @param string $state     Empty, held or overflow.
	 * @param int    $tenant_id Tenant.
	 */
	private static function set_state( int $match_id, string $state, int $tenant_id ): bool {
		global $wpdb;

		return false !== $wpdb->update(
			Schema::table( 'matches' ),
			array(
				'advance_state' => $state,
				'updated_at'    => Clock::mysql(),
			),
			array(
				'id'        => $match_id,
				'tenant_id' => $tenant_id,
			)
		);
	}

	/**
	 * Lets a held match move its teams on (the organiser approved it).
	 *
	 * @param int $match_id  Match.
	 * @param int $tenant_id Tenant.
	 * @return bool|WP_Error
	 */
	public static function release( int $match_id, int $tenant_id = 1 ): bool|WP_Error {
		$fixture = MatchRepository::get( $match_id, $tenant_id );
		if ( null === $fixture || self::HELD !== (string) $fixture['advance_state'] ) {
			return new WP_Error( 'cgc_not_held', __( 'That match is not waiting for approval.', 'cgc' ) );
		}
		$winner = (int) ( $fixture['winner_team_id'] ?? 0 );
		$moved  = self::advance( $fixture, $winner > 0 ? $winner : null, (string) $fixture['result_method'], $tenant_id, true, false );
		if ( true === $moved ) {
			do_action( 'cgc_match_changed', $match_id, $tenant_id );
		}
		return $moved;
	}

	/**
	 * Moves the winner of an overflowed match on after an organiser decided what happens to the loser.
	 *
	 * @param int $match_id  Match.
	 * @param int $tenant_id Tenant.
	 * @return bool|WP_Error
	 */
	public static function release_overflow( int $match_id, int $tenant_id = 1 ): bool|WP_Error {
		$fixture = MatchRepository::get( $match_id, $tenant_id );
		if ( null === $fixture || self::OVERFLOW !== (string) $fixture['advance_state'] ) {
			return new WP_Error( 'cgc_not_overflow', __( 'That match is not waiting for a 2nd Chance decision.', 'cgc' ) );
		}
		$winner = (int) ( $fixture['winner_team_id'] ?? 0 );
		$moved  = self::advance( $fixture, $winner > 0 ? $winner : null, (string) $fixture['result_method'], $tenant_id, true, true );
		if ( true === $moved ) {
			do_action( 'cgc_match_changed', $match_id, $tenant_id );
		}
		return $moved;
	}

	/**
	 * Once every Main Round 2 match of a late_entry group has finished and nothing is held, the reserved 2nd Chance
	 * Round 2 places nobody took can never be filled: their opponents get walkovers.
	 *
	 * @param int  $group_id  Group.
	 * @param int  $tenant_id Tenant.
	 * @param bool $force     Move on whatever the auto-advance setting says.
	 * @return bool|WP_Error
	 */
	public static function close_late_entry_if_ready( int $group_id, int $tenant_id = 1, bool $force = false ): bool|WP_Error {
		global $wpdb;

		if ( ! self::late_entry_closed( $group_id, $tenant_id ) ) {
			return true;
		}
		$table = Schema::table( 'matches' );
		$ids   = $wpdb->get_col( $wpdb->prepare( "SELECT id FROM {$table} WHERE group_id = %d AND tenant_id = %d AND bracket = 'second_chance' AND round_no = 2 ORDER BY slot ASC", $group_id, $tenant_id ) );
		foreach ( is_array( $ids ) ? $ids : array() as $id ) {
			$settled = self::settle( (int) $id, $tenant_id, $force );
			if ( true !== $settled ) {
				return $settled;
			}
		}
		return true;
	}

	/**
	 * Whether a late_entry group has no more late entrants to come: all of Main Round 2 is finished and no advance is on hold.
	 *
	 * @param int $group_id  Group.
	 * @param int $tenant_id Tenant.
	 */
	public static function late_entry_closed( int $group_id, int $tenant_id = 1 ): bool {
		global $wpdb;

		if ( 'late_entry' !== self::group_policy( $group_id, $tenant_id ) ) {
			return false;
		}
		$table = Schema::table( 'matches' );
		$round = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT COUNT(*) AS total, SUM( CASE WHEN status IN ( 'completed', 'bye' ) THEN 1 ELSE 0 END ) AS done FROM {$table} WHERE group_id = %d AND tenant_id = %d AND bracket = 'main' AND round_no = 2",
				$group_id,
				$tenant_id
			),
			ARRAY_A
		);
		if ( ! is_array( $round ) || (int) $round['total'] <= 0 || (int) $round['total'] !== (int) $round['done'] ) {
			return false;
		}
		return 0 === (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE group_id = %d AND tenant_id = %d AND advance_state <> ''", $group_id, $tenant_id ) );
	}

	/**
	 * Takes a team out of its place in a match nobody has played, so the place can be filled again. The match goes
	 * back to waiting for its opponent, its home team and open proposals are cleared.
	 *
	 * @param int $match_id  Match.
	 * @param int $team_id   Team to take out.
	 * @param int $tenant_id Tenant.
	 * @return bool|WP_Error True when the team was taken out, a WP_Error when the match has been played or the database failed.
	 */
	public static function vacate( int $match_id, int $team_id, int $tenant_id = 1 ): bool|WP_Error {
		global $wpdb;

		$row = MatchRepository::get( $match_id, $tenant_id );
		if ( null === $row || ! in_array( (string) $row['status'], self::UNPLAYED, true ) ) {
			return new WP_Error( 'cgc_played', __( 'That match has already been played or started.', 'cgc' ) );
		}
		$set = array(
			'home_team_id' => null,
			'status'       => 'draft' === (string) $row['status'] ? 'draft' : 'pending_opponent',
			'scheduled_at' => null,
			'updated_at'   => Clock::mysql(),
		);
		if ( (int) $row['team_a_id'] === $team_id ) {
			$set['team_a_id'] = null;
		} elseif ( (int) $row['team_b_id'] === $team_id ) {
			$set['team_b_id'] = null;
		} else {
			return true;
		}
		$proposals = Schema::table( 'match_proposals' );
		$now       = Clock::mysql();
		if ( false === $wpdb->update(
			Schema::table( 'matches' ),
			$set,
			array(
				'id'        => $match_id,
				'tenant_id' => $tenant_id,
			)
		) || false === $wpdb->query( $wpdb->prepare( "UPDATE {$proposals} SET status = 'expired', responded_at = %s, updated_at = %s WHERE match_id = %d AND tenant_id = %d AND status = 'open'", $now, $now, $match_id, $tenant_id ) ) ) {
			return MatchTransaction::db_error();
		}
		return false === MatchRepository::add_event( $match_id, 'place_vacated', $team_id, 0, array(), $tenant_id ) ? MatchTransaction::db_error() : true;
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
	 * @param int  $target    Fixture id.
	 * @param int  $tenant_id Tenant.
	 * @param bool $force     Let a walkover that follows move on whatever the auto-advance setting says.
	 * @return bool|WP_Error
	 */
	public static function settle( int $target, int $tenant_id, bool $force = false ): bool|WP_Error {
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
			$now   = Clock::mysql();
			$home  = (int) ( $row['home_team_id'] ?? 0 );
			$basis = array();
			if ( $home <= 0 ) {
				$picked = self::home_for( $row, $a, $b, $tenant_id );
				$home   = $picked['home'];
				$basis  = $picked['basis'];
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
			if ( array() !== $basis && false === MatchRepository::add_event( $target, 'home_set', $home, 0, $basis, $tenant_id ) ) {
				return MatchTransaction::db_error();
			}
			$opens = MatchRepository::opens_at( $row, $tenant_id );
			$early = null !== $opens && $opens > Clock::now();
			foreach ( array( $a, $b ) as $team ) {
				$opponent = MatchRepository::team_name( MatchRepository::opponent( $row, $team ) );
				NotificationService::team(
					$team,
					'match.opened',
					$early ? __( 'You know your next opponent', 'cgc' ) : __( 'Your next match is open', 'cgc' ),
					$early ? sprintf(
						/* translators: 1: match code, 2: opponent, 3: when the round opens (UTC). */
						__( 'Your opponent for match %1$s is %2$s. You can propose dates from %3$s UTC, when the round opens.', 'cgc' ),
						(string) $row['code'],
						$opponent,
						$opens->format( 'Y-m-d H:i' )
					) : sprintf(
						/* translators: 1: match code, 2: opponent. */
						__( 'Your opponent for match %1$s is %2$s. Propose at least 3 dates, 2 on separate weekends.', 'cgc' ),
						(string) $row['code'],
						$opponent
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
			return self::finish( $row, $a, 'walkover', 'Walkover: the opponent place can never be filled (its earlier match ended without a team for it).', $tenant_id, array(), $force );
		}
		if ( $b > 0 && $dead[1] ) {
			return self::finish( $row, $b, 'walkover', 'Walkover: the opponent place can never be filled (its earlier match ended without a team for it).', $tenant_id, array(), $force );
		}
		if ( $dead[1] && $dead[2] ) {
			return self::finish( $row, null, 'double_forfeit', 'Double forfeit: neither place can ever be filled.', $tenant_id, array(), $force );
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
		if ( ! is_array( $feeders ) ) {
			return false;
		}
		if ( array() === $feeders ) {
			// A place no match feeds is one the draw kept for a late entry: dead once no more late entrants can come.
			return 'second_chance' === (string) $target['bracket'] && 2 === (int) $target['round_no'] && self::late_entry_closed( (int) $target['group_id'], $tenant_id );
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
			if ( ! $winner_feed && MatchRepository::COMPLETED === (string) $feeder['status'] && (int) ( $feeder['loser_team_id'] ?? 0 ) > 0 && ResultOverride::counts_as_played( (string) $feeder['result_method'] ) && ! self::team_gone( (int) $feeder['loser_team_id'], $tenant_id ) ) {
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
	 * Home team of a fixture that has just got its second team: the team that finished its previous match first
	 * (Rule 5.2). An exact tie, or a team whose previous match was a bye or that has none, is a random pick, and
	 * the basis is returned so it can be recorded.
	 *
	 * @param array<string, mixed> $row       The fixture.
	 * @param int                  $a         Team A.
	 * @param int                  $b         Team B.
	 * @param int                  $tenant_id Tenant.
	 * @return array{home: int, basis: array<string, mixed>}
	 */
	private static function home_for( array $row, int $a, int $b, int $tenant_id ): array {
		global $wpdb;

		$table = Schema::table( 'matches' );
		$when  = array();
		foreach ( array( $a, $b ) as $team ) {
			$last = $wpdb->get_row(
				$wpdb->prepare(
					"SELECT COALESCE(played_at, completed_at) AS finished_at, result_method FROM {$table} WHERE group_id = %d AND tenant_id = %d AND id <> %d AND status IN ( 'completed', 'bye' ) AND ( winner_team_id = %d OR loser_team_id = %d ) ORDER BY COALESCE(played_at, completed_at) DESC, id DESC LIMIT 1",
					(int) $row['group_id'],
					$tenant_id,
					(int) $row['id'],
					$team,
					$team
				),
				ARRAY_A
			);
			// A bye is not a finished match: the team did not play, so it has no finish time to compare.
			$when[ $team ] = is_array( $last ) && 'bye' !== (string) $last['result_method'] && ! empty( $last['finished_at'] ) ? (string) $last['finished_at'] : null;
		}
		$rule = HomeRule::decide( $when[ $a ], $when[ $b ] );
		$home = HomeRule::SIDE_A === $rule['side'] ? $a : ( HomeRule::SIDE_B === $rule['side'] ? $b : ( 0 === random_int( 0, 1 ) ? $a : $b ) );
		return array(
			'home'  => $home,
			'basis' => array(
				'method'       => $rule['method'],
				'team_a'       => $a,
				'team_b'       => $b,
				'finished_a'   => $when[ $a ],
				'finished_b'   => $when[ $b ],
				'home_team_id' => $home,
			),
		);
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
			} elseif ( null === $winner && 'double_forfeit' !== $method ) {
				$message = __( 'The match ended without a winner.', 'cgc' );
			} elseif ( null === $winner ) {
				$message = __( 'Neither team arranged the match before the deadline, so it ends as a double forfeit.', 'cgc' );
			} elseif ( 'forfeit' === $method ) {
				$message = $team === $winner
					? __( 'Your opponent forfeited the match, so your team wins.', 'cgc' )
					: __( 'Your team forfeited the match, so your opponent wins.', 'cgc' );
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
