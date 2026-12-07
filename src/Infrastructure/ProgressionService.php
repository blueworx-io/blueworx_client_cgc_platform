<?php
/**
 * Organiser actions on how the brackets move: overrides, disqualification, approvals and 2nd Chance overflow decisions.
 *
 * @package CGC\Championship
 */

declare(strict_types=1);

namespace CGC\Championship\Infrastructure;

use CGC\Championship\Clock;
use CGC\Championship\Domain\Bracket\ResultOverride;
use CGC\Championship\Settings;
use WP_Error;

// Table names come from Schema::table(), never from input.
// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared

/**
 * Every change here runs in one MatchTransaction, needs a reason, and writes an audit row with the state before and
 * after (BUILD_BRIEF section 6, manual override). Only fixtures nobody has played are changed again: a downstream match
 * that was played, or started, is flagged for an organiser instead.
 */
final class ProgressionService {

	public const DECISION_PLAY_IN   = 'play_in';
	public const DECISION_GUARANTEE = 'guarantee';
	public const DECISION_ELIMINATE = 'eliminate';

	/**
	 * Sets the winner and method of a match by hand and moves the teams on again.
	 *
	 * @param int    $match_id  Match.
	 * @param string $method    One of ResultOverride::methods().
	 * @param int    $winner    Winning team, 0 for a double forfeit.
	 * @param string $reason    Why. Required.
	 * @param int    $user_id   Organiser.
	 * @param int    $tenant_id Tenant.
	 * @return array{flagged: list<int>}|WP_Error Ids of later matches that were already played and were left alone.
	 */
	public static function override( int $match_id, string $method, int $winner, string $reason, int $user_id, int $tenant_id = 1 ): array|WP_Error {
		$reason = trim( $reason );
		if ( '' === $reason ) {
			return new WP_Error( 'cgc_reason_needed', __( 'Give a reason. It is kept in the audit log.', 'cgc' ) );
		}
		return MatchTransaction::run(
			$tenant_id,
			static function () use ( $match_id, $method, $winner, $reason, $user_id, $tenant_id ): array|WP_Error {
				global $wpdb;

				$fixture = MatchRepository::get( $match_id, $tenant_id );
				if ( null === $fixture ) {
					return new WP_Error( 'cgc_no_match', __( 'That match does not exist.', 'cgc' ) );
				}
				$a = (int) $fixture['team_a_id'];
				$b = (int) $fixture['team_b_id'];
				if ( $a <= 0 || $b <= 0 || in_array( (string) $fixture['status'], array( 'bye', 'draft', 'pending_opponent' ), true ) ) {
					return new WP_Error( 'cgc_override_not_ready', __( 'Both teams must be known before a result can be set. Wait until the earlier matches are finished.', 'cgc' ) );
				}
				MatchAdvancer::take_flagged(); // Start with an empty list.
				$problem = ResultOverride::problem( $method, $winner, $a, $b );
				if ( '' !== $problem ) {
					$messages = array(
						'bad_method'          => __( 'Choose how the match ended.', 'cgc' ),
						'winner_needed'       => __( 'Choose the winner.', 'cgc' ),
						'winner_not_allowed'  => __( 'A double forfeit has no winner.', 'cgc' ),
						'winner_not_in_match' => __( 'The winner must be one of the two teams in this match.', 'cgc' ),
					);
					return new WP_Error( 'cgc_override_invalid', $messages[ $problem ] ?? $messages['bad_method'] );
				}
				$info   = (array) ResultOverride::describe( $method );
				$stored = (string) $info['stored'];
				$new_w  = $winner > 0 ? $winner : null;
				$done   = MatchRepository::COMPLETED === (string) $fixture['status'];
				if ( $done && (int) ( $fixture['winner_team_id'] ?? 0 ) === $winner && (string) $fixture['result_method'] === $stored ) {
					return new WP_Error( 'cgc_override_same', __( 'The match already has that winner and method, so nothing would change.', 'cgc' ) );
				}
				$before = array(
					'status'         => (string) $fixture['status'],
					'winner_team_id' => $fixture['winner_team_id'] ?? null,
					'loser_team_id'  => $fixture['loser_team_id'] ?? null,
					'result_method'  => $fixture['result_method'] ?? null,
					'advance_state'  => (string) ( $fixture['advance_state'] ?? '' ),
				);

				// Teams already moved on from this match: the winner kept means its next match stays as it is, and the
				// loser keeps its 2nd Chance place unless the new method changes whether the match counts as played.
				$moved       = $done && '' === (string) ( $fixture['advance_state'] ?? '' );
				$same_winner = $moved && $winner > 0 && (int) ( $fixture['winner_team_id'] ?? 0 ) === $winner;
				$same_drop   = ResultOverride::counts_as_played( (string) ( $fixture['result_method'] ?? '' ) ) === ResultOverride::counts_as_played( $stored );
				$move_on     = ! ( $same_winner && $same_drop );

				// Take the old winner and loser out of the places they were moved to, but only where that match is still unplayed.
				$flagged  = array();
				$reopened = array();
				if ( $moved && $move_on ) {
					$flagged = self::unwind( $fixture, $reason, $user_id, $tenant_id, $same_winner, $reopened );
					if ( is_wp_error( $flagged ) ) {
						return $flagged;
					}
				}

				// A result that was waiting for confirmation, and a dispute about it, are replaced by this decision.
				$now      = Clock::mysql();
				$results  = Schema::table( 'match_results' );
				$disputes = Schema::table( 'disputes' );
				if ( false === $wpdb->query( $wpdb->prepare( "UPDATE {$results} SET status = %s, updated_at = %s WHERE match_id = %d AND tenant_id = %d AND status IN ( %s, %s )", ResultService::SUPERSEDED, $now, $match_id, $tenant_id, ResultService::SUBMITTED, ResultService::DISPUTED ) )
					|| false === $wpdb->query( $wpdb->prepare( "UPDATE {$disputes} SET status = %s, resolution = %s, updated_at = %s WHERE match_id = %d AND tenant_id = %d AND status = %s", DisputeService::RESOLVED, $reason, $now, $match_id, $tenant_id, DisputeService::OPEN ) ) ) {
					return MatchTransaction::db_error();
				}

				$finished = MatchAdvancer::finish(
					$fixture,
					$new_w,
					$stored,
					$reason,
					$tenant_id,
					array(
						'margin_text'  => null,
						'holes_played' => null,
						'played_at'    => null,
						'source'       => 'admin',
					),
					true,
					$move_on
				);
				if ( is_wp_error( $finished ) ) {
					return $finished;
				}
				// Later matches the new winner or loser should have gone into but that were already played or finished.
				$flagged = array_values( array_unique( array_merge( $flagged, MatchAdvancer::take_flagged() ) ) );
				$after   = MatchRepository::get( $match_id, $tenant_id ) ?? array();
				$state   = array(
					'status'         => (string) ( $after['status'] ?? '' ),
					'winner_team_id' => $after['winner_team_id'] ?? null,
					'loser_team_id'  => $after['loser_team_id'] ?? null,
					'result_method'  => $after['result_method'] ?? null,
					'advance_state'  => (string) ( $after['advance_state'] ?? '' ),
				);
				$audited = $state + array(
					'flagged_match_ids'  => $flagged,
					'reopened_match_ids' => $reopened,
				);
				$logged  = AuditLogger::log( 'match.override', 'match', $match_id, $reason, $before, $audited, $tenant_id );
				if ( false === $logged || false === MatchRepository::add_event( $match_id, 'override', 0, $user_id, array( 'method' => $method ) + $state, $tenant_id ) ) {
					return MatchTransaction::db_error();
				}
				return array( 'flagged' => $flagged );
			}
		);
	}

	/**
	 * Takes the old winner and loser of a finished match out of their next places. A later match that is no longer
	 * unplayed keeps its teams and is flagged, except a walkover the team got only because the other place could never
	 * be filled: nobody played it, so it is undone and reopened, and the override then settles it again.
	 *
	 * @param array<string, mixed> $fixture     The finished match, as it was.
	 * @param string               $reason      The organiser's reason.
	 * @param int                  $user_id     Organiser.
	 * @param int                  $tenant_id   Tenant.
	 * @param bool                 $keep_winner True when the override keeps the winner: its next match is left alone.
	 * @param int[]                $reopened    Filled with the ids of the automatic walkovers that were reopened.
	 * @return list<int>|WP_Error Flagged match ids.
	 */
	private static function unwind( array $fixture, string $reason, int $user_id, int $tenant_id, bool $keep_winner, array &$reopened ): array|WP_Error {
		global $wpdb;

		$candidates = array();
		$winner     = (int) ( $fixture['winner_team_id'] ?? 0 );
		$loser      = (int) ( $fixture['loser_team_id'] ?? 0 );
		if ( ! $keep_winner && $winner > 0 && (int) ( $fixture['next_match_id'] ?? 0 ) > 0 ) {
			$candidates[] = array( (int) $fixture['next_match_id'], $winner );
		}
		if ( $loser > 0 ) {
			if ( (int) ( $fixture['loser_next_match_id'] ?? 0 ) > 0 ) {
				$candidates[] = array( (int) $fixture['loser_next_match_id'], $loser );
			} elseif ( 'main' === (string) $fixture['bracket'] && 2 === (int) $fixture['round_no'] ) {
				// A late entry went to a reserved 2nd Chance Round 2 place.
				$table = Schema::table( 'matches' );
				$ids   = $wpdb->get_col( $wpdb->prepare( "SELECT id FROM {$table} WHERE group_id = %d AND tenant_id = %d AND bracket = 'second_chance' AND round_no = 2", (int) $fixture['group_id'], $tenant_id ) );
				foreach ( is_array( $ids ) ? $ids : array() as $id ) {
					$candidates[] = array( (int) $id, $loser );
				}
			}
		}
		$flagged = array();
		foreach ( $candidates as list( $target_id, $team ) ) {
			$target = MatchRepository::get( $target_id, $tenant_id );
			if ( null === $target || ( (int) $target['team_a_id'] !== $team && (int) $target['team_b_id'] !== $team ) ) {
				continue;
			}
			if ( self::automatic_walkover( $target, $team ) ) {
				$further = self::reopen_walkover( $target, $team, $fixture, $reason, $user_id, $tenant_id, $reopened );
				if ( is_wp_error( $further ) ) {
					return $further;
				}
				$flagged = array_merge( $flagged, $further );
				continue;
			}
			if ( in_array( (string) $target['status'], MatchAdvancer::UNPLAYED, true ) ) {
				$vacated = MatchAdvancer::vacate( $target_id, $team, $tenant_id );
				if ( is_wp_error( $vacated ) ) {
					return $vacated;
				}
				continue;
			}
			// Played or started: never rewritten. An organiser decides.
			$event = MatchRepository::add_event(
				$target_id,
				'override_flag',
				$team,
				0,
				array(
					'source_match_id' => (int) $fixture['id'],
					'reason'          => $reason,
				),
				$tenant_id
			);
			if ( false === $event ) {
				return MatchTransaction::db_error();
			}
			$flagged[] = $target_id;
		}
		return $flagged;
	}

	/**
	 * Whether a finished match is a walkover a team got only because the other place could never be filled
	 * (MatchAdvancer::settle()): the team is alone in the match and there is no loser. A walkover between two real
	 * teams, such as one for missing the scheduling deadline, is a real result and is not one of these.
	 *
	 * @param array<string, mixed> $target The later match.
	 * @param int                  $team   The team that was moved into it.
	 */
	public static function automatic_walkover( array $target, int $team ): bool {
		$a = (int) ( $target['team_a_id'] ?? 0 );
		$b = (int) ( $target['team_b_id'] ?? 0 );
		return $team > 0
			&& MatchRepository::COMPLETED === (string) ( $target['status'] ?? '' )
			&& 'walkover' === (string) ( $target['result_method'] ?? '' )
			&& (int) ( $target['loser_team_id'] ?? 0 ) <= 0
			&& (int) ( $target['winner_team_id'] ?? 0 ) === $team
			&& ( ( $a === $team && $b <= 0 ) || ( $b === $team && $a <= 0 ) );
	}

	/**
	 * Undoes an automatic walkover. The team is first taken out of the places the walkover moved it on to (undoing any
	 * further automatic walkovers the same way); then the result is cleared, so the match waits for its opponent
	 * again, and the team is taken out of it.
	 *
	 * @param array<string, mixed> $target    The automatic walkover.
	 * @param int                  $team      Its winner, the team being taken out.
	 * @param array<string, mixed> $source    The match whose override started this.
	 * @param string               $reason    The organiser's reason.
	 * @param int                  $user_id   Organiser.
	 * @param int                  $tenant_id Tenant.
	 * @param int[]                $reopened  Filled with the ids of the matches reopened.
	 * @return list<int>|WP_Error Later matches flagged on the way.
	 */
	private static function reopen_walkover( array $target, int $team, array $source, string $reason, int $user_id, int $tenant_id, array &$reopened ): array|WP_Error {
		global $wpdb;

		$target_id = (int) $target['id'];
		// A walkover still waiting for approval ("Auto-advance winners" off) has not moved its winner on yet.
		$flagged = '' === (string) ( $target['advance_state'] ?? '' ) ? self::unwind( $target, $reason, $user_id, $tenant_id, false, $reopened ) : array();
		if ( is_wp_error( $flagged ) ) {
			return $flagged;
		}
		$done  = $wpdb->update(
			Schema::table( 'matches' ),
			array(
				'status'         => 'pending_opponent',
				'winner_team_id' => null,
				'loser_team_id'  => null,
				'result_method'  => null,
				'completed_at'   => null,
				'home_team_id'   => null,
				'advance_state'  => '',
				'updated_at'     => Clock::mysql(),
			),
			array(
				'id'        => $target_id,
				'tenant_id' => $tenant_id,
			)
		);
		$event = false === $done ? false : MatchRepository::add_event(
			$target_id,
			'walkover_reopened',
			$team,
			$user_id,
			array(
				'source_match_id' => (int) $source['id'],
				'reason'          => $reason,
				'completed_at'    => $target['completed_at'] ?? null,
			),
			$tenant_id
		);
		if ( false === $event ) {
			return MatchTransaction::db_error();
		}
		$vacated = MatchAdvancer::vacate( $target_id, $team, $tenant_id );
		if ( is_wp_error( $vacated ) ) {
			return $vacated;
		}
		$reopened[] = $target_id;
		return $flagged;
	}

	/**
	 * Turns "Auto-advance winners" on or off. A real change is written to the audit log with the value before and after.
	 *
	 * @param bool $on        The new value.
	 * @param int  $tenant_id Tenant.
	 * @return bool|WP_Error True when saved, or when nothing changed. A WP_Error when it could not be saved, or when it
	 *                       was saved but the audit entry could not be written.
	 */
	public static function set_auto_advance( bool $on, int $tenant_id = 1 ): bool|WP_Error {
		$was = (bool) Settings::get( 'auto_advance', true );
		if ( ! Settings::set( 'auto_advance', $on ) ) {
			return new WP_Error( 'cgc_bad_setting', __( 'That setting could not be saved.', 'cgc' ) );
		}
		if ( $was === $on ) {
			return true;
		}
		$logged = AuditLogger::log(
			'settings.auto_advance',
			'settings',
			0,
			$on ? 'Auto-advance winners switched on.' : 'Auto-advance winners switched off.',
			array( 'auto_advance' => $was ),
			array( 'auto_advance' => $on ),
			$tenant_id
		);
		if ( false === $logged ) {
			return new WP_Error( 'cgc_setting_not_audited', __( 'The setting was saved, but the change could not be written to the audit log.', 'cgc' ) );
		}
		return true;
	}

	/**
	 * Approves a held advance ("Auto-advance winners" is off).
	 *
	 * @param int    $match_id  Match.
	 * @param string $reason    Note for the audit log.
	 * @param int    $user_id   Organiser.
	 * @param int    $tenant_id Tenant.
	 * @return bool|WP_Error
	 */
	public static function approve( int $match_id, string $reason, int $user_id, int $tenant_id = 1 ): bool|WP_Error {
		return MatchTransaction::run(
			$tenant_id,
			static function () use ( $match_id, $reason, $user_id, $tenant_id ): bool|WP_Error {
				$moved = MatchAdvancer::release( $match_id, $tenant_id );
				if ( is_wp_error( $moved ) ) {
					return $moved;
				}
				$after = MatchRepository::get( $match_id, $tenant_id );
				$text  = '' === trim( $reason ) ? 'Advance approved.' : trim( $reason );
				$log   = AuditLogger::log( 'match.advance_approved', 'match', $match_id, $text, array( 'advance_state' => MatchAdvancer::HELD ), array( 'advance_state' => (string) ( $after['advance_state'] ?? '' ) ), $tenant_id );
				return false === $log || false === MatchRepository::add_event( $match_id, 'advance_approved', 0, $user_id, array(), $tenant_id ) ? MatchTransaction::db_error() : true;
			}
		);
	}

	/**
	 * Approves every held advance, oldest first.
	 *
	 * @param int $user_id   Organiser.
	 * @param int $tenant_id Tenant.
	 * @return int|WP_Error How many moved on.
	 */
	public static function approve_all( int $user_id, int $tenant_id = 1 ): int|WP_Error {
		$count = 0;
		foreach ( self::held( $tenant_id ) as $row ) {
			$done = self::approve( (int) $row['id'], 'Advance approved (all).', $user_id, $tenant_id );
			if ( is_wp_error( $done ) ) {
				return $done;
			}
			++$count;
		}
		return $count;
	}

	/**
	 * Settles a 2nd Chance overflow: a bye team lost in Main Round 2 and no reserved place is free.
	 *
	 * @param int    $match_id    The Main Round 2 match that is waiting.
	 * @param string $decision    play_in, guarantee or eliminate.
	 * @param int    $opponent_id For play_in: the team in 2nd Chance Round 2 whose place the loser plays for. For guarantee: the opponent of the extra match.
	 * @param string $reason      Why. Required.
	 * @param int    $user_id     Organiser.
	 * @param int    $tenant_id   Tenant.
	 * @return array{match_id: int}|WP_Error The extra match that was created (0 for eliminate).
	 */
	public static function decide_overflow( int $match_id, string $decision, int $opponent_id, string $reason, int $user_id, int $tenant_id = 1 ): array|WP_Error {
		$reason = trim( $reason );
		if ( '' === $reason ) {
			return new WP_Error( 'cgc_reason_needed', __( 'Give a reason. It is kept in the audit log.', 'cgc' ) );
		}
		if ( ! in_array( $decision, array( self::DECISION_PLAY_IN, self::DECISION_GUARANTEE, self::DECISION_ELIMINATE ), true ) ) {
			return new WP_Error( 'cgc_bad_decision', __( 'Choose what happens to the team.', 'cgc' ) );
		}
		return MatchTransaction::run(
			$tenant_id,
			static function () use ( $match_id, $decision, $opponent_id, $reason, $user_id, $tenant_id ): array|WP_Error {
				$fixture = MatchRepository::get( $match_id, $tenant_id );
				if ( null === $fixture || MatchAdvancer::OVERFLOW !== (string) $fixture['advance_state'] ) {
					return new WP_Error( 'cgc_not_overflow', __( 'That match is not waiting for a 2nd Chance decision.', 'cgc' ) );
				}
				$loser = (int) ( $fixture['loser_team_id'] ?? 0 );
				$extra = 0;
				if ( self::DECISION_PLAY_IN === $decision ) {
					$extra = self::create_play_in( $fixture, $loser, $opponent_id, $tenant_id );
				} elseif ( self::DECISION_GUARANTEE === $decision ) {
					$extra = self::create_guarantee( $fixture, $loser, $opponent_id, $tenant_id );
				}
				if ( is_wp_error( $extra ) ) {
					return $extra;
				}
				$moved = MatchAdvancer::release_overflow( $match_id, $tenant_id );
				if ( is_wp_error( $moved ) ) {
					return $moved;
				}
				$log   = AuditLogger::log(
					'match.overflow_decision',
					'match',
					$match_id,
					$reason,
					array(
						'advance_state' => MatchAdvancer::OVERFLOW,
						'loser_team_id' => $loser,
					),
					array(
						'decision'      => $decision,
						'opponent_id'   => $opponent_id,
						'new_match_id'  => $extra,
						'advance_state' => '',
					),
					$tenant_id
				);
				$event = MatchRepository::add_event(
					$match_id,
					'overflow_decided',
					$loser,
					$user_id,
					array(
						'decision'     => $decision,
						'new_match_id' => $extra,
					),
					$tenant_id
				);
				if ( false === $log || false === $event ) {
					return MatchTransaction::db_error();
				}
				return array( 'match_id' => $extra );
			}
		);
	}

	/**
	 * Creates the play-in: the bye team that has no place plays a team that is waiting in 2nd Chance Round 2, and the
	 * winner takes that team's place. Only possible while the other team's 2nd Chance Round 2 match has not been played.
	 *
	 * @param array<string, mixed> $source    The Main Round 2 match.
	 * @param int                  $loser     The bye team that lost.
	 * @param int                  $opponent  The team already in 2nd Chance Round 2.
	 * @param int                  $tenant_id Tenant.
	 * @return int|WP_Error New match id.
	 */
	private static function create_play_in( array $source, int $loser, int $opponent, int $tenant_id ): int|WP_Error {
		global $wpdb;

		$table = Schema::table( 'matches' );
		$home  = $opponent > 0 ? $wpdb->get_row(
			$wpdb->prepare( "SELECT * FROM {$table} WHERE group_id = %d AND tenant_id = %d AND bracket = 'second_chance' AND round_no = 2 AND ( team_a_id = %d OR team_b_id = %d ) LIMIT 1", (int) $source['group_id'], $tenant_id, $opponent, $opponent ),
			ARRAY_A
		) : null;
		if ( ! is_array( $home ) ) {
			return new WP_Error( 'cgc_play_in_opponent', __( 'Choose a team that is waiting in 2nd Chance Round 2 in this group.', 'cgc' ) );
		}
		if ( ! in_array( (string) $home['status'], MatchAdvancer::UNPLAYED, true ) ) {
			return new WP_Error( 'cgc_play_in_played', __( 'That team has already started its 2nd Chance Round 2 match. Choose another team.', 'cgc' ) );
		}
		$slot = (int) $home['team_a_id'] === $opponent ? 1 : 2;
		$max  = (int) $wpdb->get_var( $wpdb->prepare( "SELECT MAX(slot) FROM {$table} WHERE group_id = %d AND tenant_id = %d AND bracket = 'second_chance' AND round_no = 2", (int) $source['group_id'], $tenant_id ) );
		$vac  = MatchAdvancer::vacate( (int) $home['id'], $opponent, $tenant_id );
		if ( is_wp_error( $vac ) ) {
			return $vac;
		}
		return self::insert_extra(
			$home,
			array(
				'bracket'       => 'second_chance',
				'round_no'      => 2,
				'slot'          => $max + 1,
				'code'          => (string) $home['code'] . '-PI',
				'next_match_id' => (int) $home['id'],
				'next_slot'     => $slot,
			),
			$loser,
			$opponent,
			__( 'It is a 2nd Chance play-in: the winner takes the place in 2nd Chance Round 2.', 'cgc' ),
			$tenant_id
		);
	}

	/**
	 * Creates a guarantee match: an extra match that keeps the two-match promise but does not qualify anyone.
	 *
	 * @param array<string, mixed> $source    The Main Round 2 match.
	 * @param int                  $loser     The bye team that lost.
	 * @param int                  $opponent  Opponent chosen by the organiser.
	 * @param int                  $tenant_id Tenant.
	 * @return int|WP_Error New match id.
	 */
	private static function create_guarantee( array $source, int $loser, int $opponent, int $tenant_id ): int|WP_Error {
		global $wpdb;

		$team = $opponent > 0 ? TeamRepository::get( $opponent, $tenant_id ) : null;
		if ( null === $team || $opponent === $loser || (int) ( $team['group_id'] ?? 0 ) !== (int) $source['group_id'] || in_array( (string) $team['status'], array( 'withdrawn', 'dq' ), true ) ) {
			return new WP_Error( 'cgc_guarantee_opponent', __( 'Choose another team from this group to play the guarantee match.', 'cgc' ) );
		}
		$table = Schema::table( 'matches' );
		$count = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE group_id = %d AND tenant_id = %d AND bracket = 'guarantee'", (int) $source['group_id'], $tenant_id ) );
		return self::insert_extra(
			$source,
			array(
				'bracket'       => 'guarantee',
				'round_no'      => 2,
				'slot'          => $count + 1,
				'code'          => (string) $source['code'] . '-G' . ( $count + 1 ),
				'next_match_id' => null,
				'next_slot'     => null,
			),
			$loser,
			$opponent,
			__( 'It is a guarantee match: it does not qualify anyone for the next stage.', 'cgc' ),
			$tenant_id
		);
	}

	/**
	 * Inserts an extra match for two teams, open at once, and tells both teams.
	 *
	 * @param array<string, mixed> $like      A match of the same group to copy the stage, group and deadline from.
	 * @param array<string, mixed> $values    Bracket, round, slot, code and links of the new match.
	 * @param int                  $team_a    First team.
	 * @param int                  $team_b    Second team.
	 * @param string               $note      What the match is, for the notification.
	 * @param int                  $tenant_id Tenant.
	 * @return int|WP_Error Match id.
	 */
	private static function insert_extra( array $like, array $values, int $team_a, int $team_b, string $note, int $tenant_id ): int|WP_Error {
		global $wpdb;

		// Neither team has finished an earlier match that counts, so the home team is a recorded random pick.
		$home = 0 === random_int( 0, 1 ) ? $team_a : $team_b;
		$ok   = $wpdb->insert(
			Schema::table( 'matches' ),
			MatchRepository::base_row( $tenant_id ) + $values + array(
				'stage_id'     => (int) $like['stage_id'],
				'group_id'     => (int) $like['group_id'],
				'team_a_id'    => $team_a,
				'team_b_id'    => $team_b,
				'home_team_id' => $home,
				'status'       => MatchRepository::OPEN,
				'deadline_at'  => $like['deadline_at'] ?? null,
				'source'       => 'admin',
			)
		);
		if ( false === $ok ) {
			return MatchTransaction::db_error();
		}
		$id    = (int) $wpdb->insert_id;
		$basis = array(
			'method'       => 'random',
			'team_a'       => $team_a,
			'team_b'       => $team_b,
			'home_team_id' => $home,
		);
		if ( false === MatchRepository::add_event( $id, 'activated', 0, 0, array( 'at' => Clock::mysql() ), $tenant_id ) || false === MatchRepository::add_event( $id, 'home_set', $home, 0, $basis, $tenant_id ) ) {
			return MatchTransaction::db_error();
		}
		foreach ( array( $team_a, $team_b ) as $team ) {
			NotificationService::team(
				$team,
				'match.opened',
				__( 'An extra match has been arranged for you', 'cgc' ),
				sprintf(
					/* translators: 1: opponent, 2: what the match is. */
					__( 'Your opponent is %1$s. %2$s Propose at least 3 dates, 2 on separate weekends.', 'cgc' ),
					MatchRepository::team_name( $team === $team_a ? $team_b : $team_a ),
					$note
				),
				$id,
				array(),
				$tenant_id
			);
		}
		do_action( 'cgc_match_changed', $id, $tenant_id );
		return $id;
	}

	/**
	 * Disqualifies a team. Each unplayed match of the team ends as a forfeit for its opponent, who moves on; a team
	 * waiting alone is taken out of its place. Matches that already have a result in flight are listed for a ruling.
	 *
	 * @param int    $team_id   Team.
	 * @param string $reason    Why. Required.
	 * @param int    $user_id   Organiser.
	 * @param int    $tenant_id Tenant.
	 * @return array{forfeits: int, needs_ruling: list<int>}|WP_Error
	 */
	public static function disqualify( int $team_id, string $reason, int $user_id, int $tenant_id = 1 ): array|WP_Error {
		$reason = trim( $reason );
		if ( '' === $reason ) {
			return new WP_Error( 'cgc_reason_needed', __( 'Give a reason. It is kept in the audit log.', 'cgc' ) );
		}
		$out = MatchTransaction::run(
			$tenant_id,
			static function () use ( $team_id, $reason, $tenant_id ): array|WP_Error {
				global $wpdb;

				$team = TeamRepository::get( $team_id, $tenant_id );
				if ( null === $team ) {
					return new WP_Error( 'cgc_no_team', __( 'That team does not exist.', 'cgc' ) );
				}
				if ( 'dq' === (string) $team['status'] ) {
					return new WP_Error( 'cgc_already_dq', __( 'That team is already disqualified.', 'cgc' ) );
				}
				if ( false === $wpdb->update(
					Schema::table( 'teams' ),
					array(
						'status'     => 'dq',
						'updated_at' => Clock::mysql(),
					),
					array(
						'id'        => $team_id,
						'tenant_id' => $tenant_id,
					)
				) || false === AuditLogger::log( 'team.disqualify', 'team', $team_id, $reason, array( 'status' => (string) $team['status'] ), array( 'status' => 'dq' ), $tenant_id ) ) {
					return MatchTransaction::db_error();
				}
				NotificationService::team( $team_id, 'team.disqualified', __( 'Your team has been disqualified', 'cgc' ), $reason, 0, array(), $tenant_id );

				$table    = Schema::table( 'matches' );
				$forfeits = 0;
				for ( $guard = 0; $guard < 200; $guard++ ) {
					$row = $wpdb->get_row(
						$wpdb->prepare(
							"SELECT * FROM {$table} WHERE tenant_id = %d AND ( team_a_id = %d OR team_b_id = %d ) AND status IN ( 'pending_opponent', 'open', 'proposing', 'agreed', 'awaiting_admin', 'suspended' ) ORDER BY round_no ASC, id ASC LIMIT 1",
							$tenant_id,
							$team_id,
							$team_id
						),
						ARRAY_A
					);
					if ( ! is_array( $row ) ) {
						break;
					}
					$a        = (int) $row['team_a_id'];
					$b        = (int) $row['team_b_id'];
					$opponent = $a === $team_id ? $b : $a;
					if ( $opponent <= 0 ) {
						// Waiting alone for an opponent: the team is taken out of the place, which then counts as empty.
						$vacated = MatchAdvancer::vacate( (int) $row['id'], $team_id, $tenant_id );
						if ( is_wp_error( $vacated ) ) {
							return $vacated;
						}
						$settled = MatchAdvancer::settle( (int) $row['id'], $tenant_id, true );
						if ( true !== $settled ) {
							return $settled;
						}
						continue;
					}
					$other = TeamRepository::get( $opponent, $tenant_id );
					$both  = null !== $other && in_array( (string) $other['status'], array( 'withdrawn', 'dq' ), true );
					$done  = MatchAdvancer::finish(
						$row,
						$both ? null : $opponent,
						$both ? 'double_forfeit' : 'forfeit',
						sprintf( 'Forfeit: %s was disqualified. %s', (string) $team['name'], $reason ),
						$tenant_id,
						array( 'source' => 'admin' ),
						true
					);
					if ( true !== $done ) {
						return $done;
					}
					++$forfeits;
				}
				$ruling = $wpdb->get_col(
					$wpdb->prepare( "SELECT id FROM {$table} WHERE tenant_id = %d AND ( team_a_id = %d OR team_b_id = %d ) AND status IN ( 'result_submitted', 'disputed' )", $tenant_id, $team_id, $team_id )
				);
				return array(
					'forfeits'     => $forfeits,
					'needs_ruling' => array_map( 'intval', is_array( $ruling ) ? $ruling : array() ),
					'group_id'     => (int) ( $team['group_id'] ?? 0 ),
				);
			}
		);
		if ( is_wp_error( $out ) ) {
			return $out;
		}
		// A group whose draw is still a draft has no fixtures to forfeit: it is drawn again without the team.
		$group = $out['group_id'] > 0 ? GroupService::get( $out['group_id'], $tenant_id ) : null;
		if ( null !== $group && empty( $group['draw_published_at'] ) ) {
			DrawService::resolve_withdrawal( $team_id, $tenant_id );
		}
		return array(
			'forfeits'     => $out['forfeits'],
			'needs_ruling' => $out['needs_ruling'],
		);
	}

	/**
	 * Matches whose advance waits for approval.
	 *
	 * @param int $tenant_id Tenant.
	 * @return list<array<string, mixed>>
	 */
	public static function held( int $tenant_id = 1 ): array {
		return self::with_state( MatchAdvancer::HELD, $tenant_id );
	}

	/**
	 * Matches waiting for a 2nd Chance overflow decision, with the teams that could be chosen as the opponent.
	 *
	 * @param int $tenant_id Tenant.
	 * @return list<array<string, mixed>>
	 */
	public static function overflows( int $tenant_id = 1 ): array {
		global $wpdb;

		$table = Schema::table( 'matches' );
		$rows  = array();
		foreach ( self::with_state( MatchAdvancer::OVERFLOW, $tenant_id ) as $row ) {
			$waiting = $wpdb->get_results(
				$wpdb->prepare( "SELECT team_a_id, team_b_id, status FROM {$table} WHERE group_id = %d AND tenant_id = %d AND bracket = 'second_chance' AND round_no = 2 AND status IN ( 'pending_opponent', 'open', 'proposing', 'agreed', 'awaiting_admin' )", (int) $row['group_id'], $tenant_id ),
				ARRAY_A
			);
			$teams   = array();
			foreach ( is_array( $waiting ) ? $waiting : array() as $place ) {
				foreach ( array( 'team_a_id', 'team_b_id' ) as $column ) {
					if ( (int) $place[ $column ] > 0 ) {
						$teams[ (int) $place[ $column ] ] = MatchRepository::team_name( (int) $place[ $column ] );
					}
				}
			}
			$group_teams = array();
			foreach ( GroupService::teams( (int) $row['group_id'], $tenant_id ) as $team ) {
				if ( (int) $team['id'] !== (int) $row['loser_team_id'] ) {
					$group_teams[ (int) $team['id'] ] = (string) $team['name'];
				}
			}
			$row['play_in_teams'] = $teams;
			$row['group_teams']   = $group_teams;
			$row['loser_name']    = MatchRepository::team_name( (int) $row['loser_team_id'] );
			$rows[]               = $row;
		}
		return $rows;
	}

	/**
	 * Later matches that were already played when an override changed their feeder, and nobody has looked at yet.
	 *
	 * @param int $tenant_id Tenant.
	 * @return list<array<string, mixed>>
	 */
	public static function flags( int $tenant_id = 1 ): array {
		global $wpdb;

		$matches = Schema::table( 'matches' );
		$events  = Schema::table( 'match_events' );
		$rows    = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT e.id AS event_id, e.payload_json, m.* FROM {$events} e JOIN {$matches} m ON m.id = e.match_id
				WHERE e.tenant_id = %d AND e.kind = 'override_flag' AND NOT EXISTS ( SELECT 1 FROM {$events} c WHERE c.match_id = e.match_id AND c.kind = 'override_flag_cleared' AND c.id > e.id )
				ORDER BY e.id ASC LIMIT 100",
				$tenant_id
			),
			ARRAY_A
		);
		$out     = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$payload            = json_decode( (string) $row['payload_json'], true );
			$row['reason']      = is_array( $payload ) ? (string) ( $payload['reason'] ?? '' ) : '';
			$row['team_a_name'] = MatchRepository::team_name( (int) $row['team_a_id'] );
			$row['team_b_name'] = MatchRepository::team_name( (int) $row['team_b_id'] );
			$out[]              = $row;
		}
		return $out;
	}

	/**
	 * Marks the flags on a match as looked at.
	 *
	 * @param int    $match_id  Match.
	 * @param string $reason    What the organiser did about it.
	 * @param int    $user_id   Organiser.
	 * @param int    $tenant_id Tenant.
	 * @return bool|WP_Error
	 */
	public static function clear_flag( int $match_id, string $reason, int $user_id, int $tenant_id = 1 ): bool|WP_Error {
		if ( '' === trim( $reason ) ) {
			return new WP_Error( 'cgc_reason_needed', __( 'Give a reason. It is kept in the audit log.', 'cgc' ) );
		}
		return MatchTransaction::run(
			$tenant_id,
			static function () use ( $match_id, $reason, $user_id, $tenant_id ): bool|WP_Error {
				$log = AuditLogger::log( 'match.flag_cleared', 'match', $match_id, trim( $reason ), null, null, $tenant_id );
				return false === $log || false === MatchRepository::add_event( $match_id, 'override_flag_cleared', 0, $user_id, array(), $tenant_id ) ? MatchTransaction::db_error() : true;
			}
		);
	}

	/**
	 * Published groups on r1_losers_only, with the bye teams that lost their first played match in Main Round 2 and so
	 * were not given a 2nd Chance match: the two-match guarantee is missed for them.
	 *
	 * @param int $tenant_id Tenant.
	 * @return list<array{group_id: int, name: string, teams: int}>
	 */
	public static function guarantee_misses( int $tenant_id = 1 ): array {
		global $wpdb;

		$groups  = Schema::table( 'groups' );
		$matches = Schema::table( 'matches' );
		$rows    = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT g.id, g.name, COUNT( DISTINCT m.loser_team_id ) AS teams FROM {$groups} g JOIN {$matches} m ON m.group_id = g.id AND m.tenant_id = g.tenant_id
				WHERE g.tenant_id = %d AND g.bye_policy = 'r1_losers_only' AND g.draw_published_at IS NOT NULL AND m.bracket = 'main' AND m.round_no = 2 AND m.status = 'completed'
				AND m.result_method IN ( 'regulation', 'sudden_death', 'putt_off', 'admin_override' ) AND m.loser_team_id IS NOT NULL
				AND EXISTS ( SELECT 1 FROM {$matches} b WHERE b.group_id = g.id AND b.status = 'bye' AND b.winner_team_id = m.loser_team_id )
				GROUP BY g.id, g.name",
				$tenant_id
			),
			ARRAY_A
		);
		$out     = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$out[] = array(
				'group_id' => (int) $row['id'],
				'name'     => (string) $row['name'],
				'teams'    => (int) $row['teams'],
			);
		}
		return $out;
	}

	/**
	 * Matches in one advance state, with names.
	 *
	 * @param string $state     held or overflow.
	 * @param int    $tenant_id Tenant.
	 * @return list<array<string, mixed>>
	 */
	private static function with_state( string $state, int $tenant_id ): array {
		global $wpdb;

		$table = Schema::table( 'matches' );
		$rows  = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} WHERE tenant_id = %d AND advance_state = %s ORDER BY id ASC LIMIT 200", $tenant_id, $state ), ARRAY_A );
		$out   = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$out[] = MatchRepository::with_names( $row );
		}
		return $out;
	}
}
