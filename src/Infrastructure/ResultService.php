<?php
/**
 * Match results: scorecard submission, confirmation, dispute and auto-confirmation.
 *
 * @package CGC\Championship
 */

declare(strict_types=1);

namespace CGC\Championship\Infrastructure;

use CGC\Championship\Clock;
use CGC\Championship\DemoMode;
use CGC\Championship\Domain\Scoring\ScorecardEngine;
use CGC\Championship\Settings;
use InvalidArgumentException;
use WP_Error;

// Table names come from Schema::table(), never from input.
// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared

/**
 * BUILD_BRIEF sections 2 and 6. A captain or second player enters the gross score of every player on every hole;
 * the engine works out the winner and the margin, and the other team confirms or disputes. Silence for the
 * confirm window (48 hours) confirms. A dispute goes to the organisers' queue (DisputeService). Every change runs
 * in one MatchTransaction, so a result, its match and the next fixture never disagree.
 */
final class ResultService {

	public const SUBMITTED      = 'submitted';
	public const CONFIRMED      = 'confirmed';
	public const AUTO_CONFIRMED = 'auto_confirmed';
	public const DISPUTED       = 'disputed';
	public const SUPERSEDED     = 'superseded';

	/**
	 * Hours a team has to submit a result after the agreed date (Rule 5.10).
	 */
	public const SUBMISSION_HOURS = 48;

	/**
	 * Hours added to the start of play (the tee time, or the resume of a suspended match) for the round itself, because the
	 * finish is not known: a scorecard has 48 hours after play ends, and a round of golf takes up to this long.
	 */
	public const PLAY_ALLOWANCE_HOURS = 6;

	/**
	 * The highest hole number a scorecard may carry (18 holes and a long sudden death).
	 */
	public const MAX_HOLE = 100;

	/**
	 * Hours the other team has to confirm or dispute.
	 */
	public static function confirm_hours(): int {
		$hours = (int) Settings::get( 'confirm_window_hours', 48 );
		return $hours > 0 ? $hours : 48;
	}

	/**
	 * One result row with its JSON decoded.
	 *
	 * @param int $id        Result id.
	 * @param int $tenant_id Tenant.
	 * @return array<string, mixed>|null
	 */
	public static function get( int $id, int $tenant_id = 1 ): ?array {
		global $wpdb;

		$table = Schema::table( 'match_results' );
		$row   = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d AND tenant_id = %d", $id, $tenant_id ), ARRAY_A );
		return is_array( $row ) ? self::decode( $row ) : null;
	}

	/**
	 * Every result of a match, oldest first.
	 *
	 * @param int                $match_id  Match.
	 * @param array<int, string> $statuses  Only these statuses, or empty for all.
	 * @param int                $tenant_id Tenant.
	 * @return list<array<string, mixed>>
	 */
	public static function for_match( int $match_id, array $statuses = array(), int $tenant_id = 1 ): array {
		global $wpdb;

		$table  = Schema::table( 'match_results' );
		$holder = implode( ', ', array_fill( 0, max( 1, count( $statuses ) ), '%s' ) );
		$sql    = "SELECT * FROM {$table} WHERE match_id = %d AND tenant_id = %d" . ( array() === $statuses ? '' : " AND status IN ( {$holder} )" ) . ' ORDER BY id ASC';
		$rows   = $wpdb->get_results( $wpdb->prepare( $sql, array_merge( array( $match_id, $tenant_id ), $statuses ) ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- One %s per status.
		return array_map( array( self::class, 'decode' ), is_array( $rows ) ? array_values( $rows ) : array() );
	}

	/**
	 * Turns the posted scores into gross scores by player and hole.
	 *
	 * A blank box is a hole not played. P, X or a dash is a pick-up.
	 *
	 * @param mixed           $raw        Posted gross[player][hole] values.
	 * @param array<int, int> $player_ids Players of the match.
	 * @return array<int, array<int, int|null>>|WP_Error
	 */
	public static function clean_gross( mixed $raw, array $player_ids ): array|WP_Error {
		$out = array();
		foreach ( is_array( $raw ) ? $raw : array() as $player_id => $holes ) {
			if ( ! in_array( (int) $player_id, $player_ids, true ) || ! is_array( $holes ) ) {
				continue;
			}
			foreach ( $holes as $hole => $value ) {
				if ( (int) $hole < 1 || (int) $hole > self::MAX_HOLE ) {
					return new WP_Error( 'cgc_bad_score', __( 'That hole number is not on the scorecard.', 'cgc' ) );
				}
				$text = strtolower( trim( (string) $value ) );
				if ( '' === $text ) {
					continue;
				}
				if ( in_array( $text, array( 'p', 'x', '-' ), true ) ) {
					$out[ (int) $player_id ][ (int) $hole ] = null;
				} elseif ( 1 === preg_match( '/^[0-9]{1,2}$/', $text ) ) {
					$out[ (int) $player_id ][ (int) $hole ] = (int) $text;
				} else {
					return new WP_Error( 'cgc_bad_score', __( 'Scores must be whole numbers of shots, or P for a pick-up.', 'cgc' ) );
				}
			}
			if ( isset( $out[ (int) $player_id ] ) ) {
				ksort( $out[ (int) $player_id ] );
			}
		}
		if ( array() === $out ) {
			return new WP_Error( 'cgc_empty_scorecard', __( 'Enter the scores first.', 'cgc' ) );
		}
		return $out;
	}

	/**
	 * Works out the match from a scorecard.
	 *
	 * @param array<string, mixed>                       $fixture  Match row.
	 * @param array<string, mixed>                       $sides    From MatchHandicaps::for_match().
	 * @param array<int, array<int, int|null>>           $gross    Gross by player and hole.
	 * @param array{winner: string, detail: string}|null $putt_off Putt-off, when the match is level after the holes played.
	 * @return array<string, mixed>|WP_Error The engine output plus winner_team_id.
	 */
	public static function compute( array $fixture, array $sides, array $gross, ?array $putt_off ): array|WP_Error {
		$strip = static fn( array $side ): array => array_map(
			static fn( array $p ): array => array(
				'player_id' => $p['player_id'],
				'strokes'   => $p['strokes'],
			),
			$side
		);
		try {
			$out = ScorecardEngine::compute( $sides['tee'], $strip( $sides['a'] ), $strip( $sides['b'] ), $gross, $putt_off );
		} catch ( InvalidArgumentException $e ) {
			return new WP_Error( 'cgc_bad_scorecard', $e->getMessage() );
		}
		$out['winner_team_id'] = 'a' === $out['winner'] ? (int) $fixture['team_a_id'] : ( 'b' === $out['winner'] ? (int) $fixture['team_b_id'] : null );
		return $out;
	}

	/**
	 * A team submits a scorecard.
	 *
	 * @param int                                        $match_id  Match.
	 * @param int                                        $user_id   Captain or second player.
	 * @param array<int, array<int, int|null>>           $gross     Gross by player and hole.
	 * @param array{winner: string, detail: string}|null $putt_off  Putt-off when the match is level.
	 * @param int                                        $tenant_id Tenant.
	 * @param string|null                                $finished_at When play finished (UTC database time), or null for the moment of submission.
	 * @return array{result_id: int, computed: array<string, mixed>}|WP_Error
	 */
	public static function submit( int $match_id, int $user_id, array $gross, ?array $putt_off = null, int $tenant_id = 1, ?string $finished_at = null ): array|WP_Error {
		$fixture = MatchRepository::get( $match_id, $tenant_id );
		if ( null === $fixture || empty( $fixture['team_a_id'] ) || empty( $fixture['team_b_id'] ) ) {
			return new WP_Error( 'cgc_no_match', __( 'That match does not exist yet.', 'cgc' ) );
		}
		// Nothing is stored for someone who is not on one of the teams.
		if ( MatchRepository::team_of_user( $fixture, $user_id, true, $tenant_id ) <= 0 ) {
			return new WP_Error( 'cgc_not_your_match', __( 'Only the captain or the second player of one of the two teams can do that.', 'cgc' ) );
		}
		if ( ! in_array( (string) $fixture['status'], MatchRepository::ARRANGING, true ) ) {
			return new WP_Error( 'cgc_wrong_status', __( 'A result cannot be submitted at this stage of the match.', 'cgc' ) );
		}
		$early = self::not_started( $fixture, $tenant_id );
		if ( null !== $early ) {
			return $early;
		}
		// When play finished: given by the team (it decides who finished first, so who is home next), else the moment of submission.
		$finished = self::finish_time( $fixture, $finished_at, $tenant_id );
		if ( is_wp_error( $finished ) ) {
			return $finished;
		}
		// A card that does not score is refused before the lock is taken. Nothing is stored here.
		$preview = MatchHandicaps::for_match( $fixture, false, $tenant_id );
		if ( is_wp_error( $preview ) ) {
			return $preview;
		}
		$checked = self::compute( $fixture, $preview, $gross, $putt_off );
		if ( is_wp_error( $checked ) ) {
			return $checked;
		}
		$problem = self::unfinished( $checked );
		if ( null !== $problem ) {
			return $problem;
		}
		return MatchTransaction::run(
			$tenant_id,
			static function () use ( $match_id, $user_id, $gross, $putt_off, $tenant_id, $finished ): array|WP_Error {
				$fixture = MatchRepository::get( $match_id, $tenant_id );
				if ( null === $fixture ) {
					return new WP_Error( 'cgc_no_match', __( 'That match does not exist yet.', 'cgc' ) );
				}
				$team = MatchRepository::team_of_user( $fixture, $user_id, true, $tenant_id );
				if ( $team <= 0 ) {
					return new WP_Error( 'cgc_not_your_match', __( 'Only the captain or the second player of one of the two teams can do that.', 'cgc' ) );
				}
				if ( ! in_array( (string) $fixture['status'], MatchRepository::ARRANGING, true ) ) {
					return new WP_Error( 'cgc_wrong_status', __( 'A result cannot be submitted at this stage of the match.', 'cgc' ) );
				}
				$early = self::not_started( $fixture, $tenant_id );
				if ( null !== $early ) {
					return $early;
				}
				// The strokes are read once, under the lock, and the card is scored with exactly those. When the match has no
				// snapshot yet they are stored with the result, so a refused card stores nothing (MatchHandicaps::keep).
				$sides = MatchHandicaps::for_match( $fixture, false, $tenant_id );
				if ( is_wp_error( $sides ) ) {
					return $sides;
				}
				$computed = self::compute( $fixture, $sides, $gross, $putt_off );
				if ( is_wp_error( $computed ) ) {
					return $computed;
				}
				$problem = self::unfinished( $computed );
				if ( null !== $problem ) {
					return $problem;
				}
				$kept = MatchHandicaps::keep( $fixture, $sides, $tenant_id );
				if ( is_wp_error( $kept ) ) {
					return $kept;
				}
				$result_id = self::insert( $fixture, $user_id, $team, $gross, $computed, $sides, self::SUBMITTED, 'manual', Clock::mysql(), $tenant_id, array( 'played_at' => $finished ) );
				if ( is_wp_error( $result_id ) ) {
					return $result_id;
				}
				$now  = Clock::mysql();
				$done = self::set_match_status(
					$match_id,
					MatchRepository::SUBMITTED,
					array(
						'played_at'    => $finished,
						'holes_played' => $computed['holes_played'],
						'source'       => 'manual',
					),
					$tenant_id
				);
				if ( is_wp_error( $done ) ) {
					return $done;
				}
				if ( false === MatchRepository::add_event( $match_id, 'result_submitted', $team, $user_id, array( 'result_id' => $result_id ), $tenant_id )
					|| false === AuditLogger::log(
						'result.submit',
						'match',
						$match_id,
						'Scorecard submitted by ' . MatchRepository::team_name( $team ) . '.',
						array( 'status' => (string) $fixture['status'] ),
						array(
							'status'      => MatchRepository::SUBMITTED,
							'winner'      => $computed['winner_team_id'],
							'margin_text' => $computed['margin_text'],
							'method'      => $computed['method'],
						),
						$tenant_id
					) ) {
					return MatchTransaction::db_error();
				}
				$other = MatchRepository::opponent( $fixture, $team );
				NotificationService::team(
					$other,
					'result.submitted',
					sprintf(
						/* translators: %s: match code. */
						__( 'Confirm the result of match %s', 'cgc' ),
						(string) $fixture['code']
					),
					sprintf(
						/* translators: 1: team, 2: winner, 3: margin, 4: hours. */
						__( '%1$s submitted the scorecard: %2$s won (%3$s). Confirm it or dispute it within %4$d hours. If you say nothing, it is confirmed.', 'cgc' ),
						MatchRepository::team_name( $team ),
						MatchRepository::team_name( (int) $computed['winner_team_id'] ),
						(string) $computed['margin_text'],
						self::confirm_hours()
					),
					$match_id,
					array(),
					$tenant_id
				);
				unset( $now );
				do_action( 'cgc_result_submitted', $result_id, $match_id, $tenant_id );
				return array(
					'result_id' => $result_id,
					'computed'  => $computed,
				);
			}
		);
	}

	/**
	 * The team that did not submit confirms the result.
	 *
	 * @param int $match_id  Match.
	 * @param int $user_id   Captain or second player.
	 * @param int $tenant_id Tenant.
	 * @return bool|WP_Error
	 */
	public static function confirm( int $match_id, int $user_id, int $tenant_id = 1 ): bool|WP_Error {
		return MatchTransaction::run(
			$tenant_id,
			static function () use ( $match_id, $user_id, $tenant_id ): bool|WP_Error {
				$pending = self::pending_for( $match_id, $user_id, $tenant_id );
				if ( is_wp_error( $pending ) ) {
					return $pending;
				}
				return self::finalize( $pending['fixture'], $pending['result'], self::CONFIRMED, $user_id, 'Result confirmed by ' . MatchRepository::team_name( $pending['team'] ) . '.', (string) ( $pending['result']['computed']['source'] ?? 'manual' ), $tenant_id );
			}
		);
	}

	/**
	 * The team that did not submit says the result is wrong.
	 *
	 * @param int                                        $match_id  Match.
	 * @param int                                        $user_id   Captain or second player.
	 * @param string                                     $reason    Why it is wrong. Required.
	 * @param array<int, array<int, int|null>>           $gross     Their own scorecard (optional, may be empty).
	 * @param array{winner: string, detail: string}|null $putt_off  Putt-off on their scorecard.
	 * @param int                                        $tenant_id Tenant.
	 * @return int|WP_Error The dispute id.
	 */
	public static function dispute( int $match_id, int $user_id, string $reason, array $gross = array(), ?array $putt_off = null, int $tenant_id = 1 ): int|WP_Error {
		$reason = trim( $reason );
		if ( '' === $reason ) {
			return new WP_Error( 'cgc_reason_needed', __( 'Say what is wrong with the result.', 'cgc' ) );
		}
		$sides = null;
		if ( array() !== $gross ) {
			$fixture = MatchRepository::get( $match_id, $tenant_id );
			if ( null === $fixture || empty( $fixture['team_a_id'] ) || empty( $fixture['team_b_id'] ) ) {
				return new WP_Error( 'cgc_no_match', __( 'That match does not exist yet.', 'cgc' ) );
			}
			if ( MatchRepository::team_of_user( $fixture, $user_id, true, $tenant_id ) <= 0 || MatchRepository::SUBMITTED !== (string) $fixture['status'] ) {
				return new WP_Error( 'cgc_not_your_match', __( 'Only the captain or the second player of the team that did not submit the result can dispute it.', 'cgc' ) );
			}
			$preview = MatchHandicaps::for_match( $fixture, false, $tenant_id );
			if ( is_wp_error( $preview ) ) {
				return $preview;
			}
			$checked = self::compute( $fixture, $preview, $gross, $putt_off );
			if ( is_wp_error( $checked ) ) {
				return $checked;
			}
			$problem = self::unfinished( $checked );
			if ( null !== $problem ) {
				return $problem;
			}
			$sides = MatchHandicaps::for_match( $fixture, true, $tenant_id );
			if ( is_wp_error( $sides ) ) {
				return $sides;
			}
		}
		return MatchTransaction::run(
			$tenant_id,
			static function () use ( $match_id, $user_id, $reason, $gross, $putt_off, $tenant_id, $sides ): int|WP_Error {
				$pending = self::pending_for( $match_id, $user_id, $tenant_id );
				if ( is_wp_error( $pending ) ) {
					return $pending;
				}
				$fixture = $pending['fixture'];
				$team    = $pending['team'];
				// Decided under the same lock as the dispute itself, so a late background job cannot stretch the window.
				if ( self::due( $pending['result'] ) ) {
					return new WP_Error( 'cgc_window_closed', __( 'The time to dispute this result has passed, so it stands.', 'cgc' ) );
				}
				if ( array() !== $gross && is_array( $sides ) ) {
					$computed = self::compute( $fixture, $sides, $gross, $putt_off );
					if ( is_wp_error( $computed ) ) {
						return $computed;
					}
					$problem = self::unfinished( $computed );
					if ( null !== $problem ) {
						return $problem;
					}
					// The same match was played, so the counter card keeps the finish time of the card it disputes (it decides who is home next).
					$finish  = (string) ( $pending['result']['computed']['played_at'] ?? Clock::mysql() );
					$counter = self::insert( $fixture, $user_id, $team, $gross, $computed, $sides, self::DISPUTED, 'manual', Clock::mysql(), $tenant_id, array( 'played_at' => $finish ) );
					if ( is_wp_error( $counter ) ) {
						return $counter;
					}
				}
				return DisputeService::open( $fixture, $pending['result'], $user_id, $team, $reason, $tenant_id );
			}
		);
	}

	/**
	 * Confirms every result whose confirm window has passed with no answer. Runs from the job and the sweeper.
	 *
	 * @param int $result_id Result.
	 * @param int $tenant_id Tenant.
	 * @return bool Whether this call confirmed it.
	 */
	public static function auto_confirm( int $result_id, int $tenant_id = 1 ): bool {
		$result = self::get( $result_id, $tenant_id );
		if ( null === $result || self::SUBMITTED !== (string) $result['status'] || ! self::due( $result ) ) {
			return false;
		}
		$done = MatchTransaction::run(
			$tenant_id,
			static function () use ( $result_id, $tenant_id ): bool|WP_Error {
				// Read under the lock, and a switch that cannot be read means the clock cannot be trusted: wait for the next sweep.
				if ( null === DemoMode::state( true ) ) {
					return false;
				}
				// Read again under the lock: a confirm or a dispute may have got there first.
				$result = self::get( $result_id, $tenant_id );
				if ( null === $result || self::SUBMITTED !== (string) $result['status'] || ! self::due( $result ) ) {
					return false;
				}
				$fixture = MatchRepository::get( (int) $result['match_id'], $tenant_id );
				if ( null === $fixture || MatchRepository::SUBMITTED !== (string) $fixture['status'] ) {
					return false;
				}
				$done = self::finalize( $fixture, $result, self::AUTO_CONFIRMED, 0, 'Confirmed automatically: the other team did not answer within ' . self::confirm_hours() . ' hours.', (string) ( $result['computed']['source'] ?? 'manual' ), $tenant_id );
				return is_wp_error( $done ) ? $done : true;
			}
		);
		return true === $done;
	}

	/**
	 * Finds and runs what is due: results to auto-confirm and matches whose result is overdue. Used by the sweeper.
	 *
	 * @param string $now       UTC database time.
	 * @param int    $tenant_id Tenant.
	 * @return array{confirmed: int, overdue: int}
	 */
	public static function sweep( string $now, int $tenant_id = 1 ): array {
		global $wpdb;

		$out = array(
			'confirmed' => 0,
			'overdue'   => 0,
		);
		if ( null === DemoMode::state( true ) ) {
			return $out; // The clock cannot be trusted while the switch cannot be read; the next sweep retries.
		}
		$results = Schema::table( 'match_results' );
		$cut     = Clock::now()->modify( '-' . self::confirm_hours() . ' hours' )->format( 'Y-m-d H:i:s' );
		$ids     = $wpdb->get_col( $wpdb->prepare( "SELECT id FROM {$results} WHERE tenant_id = %d AND status = %s AND submitted_at <= %s ORDER BY id ASC LIMIT 200", $tenant_id, self::SUBMITTED, $cut ) );
		foreach ( is_array( $ids ) ? $ids : array() as $id ) {
			if ( self::auto_confirm( (int) $id, $tenant_id ) ) {
				++$out['confirmed'];
			}
		}
		$matches = Schema::table( 'matches' );
		$events  = Schema::table( 'match_events' );
		$late    = Clock::now()->modify( '-' . ( self::SUBMISSION_HOURS + self::PLAY_ALLOWANCE_HOURS ) . ' hours' )->format( 'Y-m-d H:i:s' );
		$ids     = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT m.id FROM {$matches} m WHERE m.tenant_id = %d AND m.status IN ( 'agreed' ) AND m.scheduled_at IS NOT NULL AND m.scheduled_at <= %s
				AND NOT EXISTS ( SELECT 1 FROM {$events} e WHERE e.match_id = m.id AND e.kind = 'result_overdue' AND NOT EXISTS ( SELECT 1 FROM {$events} r WHERE r.match_id = m.id AND r.kind IN ( 'resumed', 'replay', 'accepted', 'cancelled' ) AND r.id > e.id ) ) ORDER BY m.id ASC LIMIT 200",
				$tenant_id,
				$late
			)
		);
		unset( $now );
		foreach ( is_array( $ids ) ? $ids : array() as $id ) {
			if ( self::submission_check( (int) $id, $tenant_id ) ) {
				++$out['overdue'];
			}
		}
		return $out;
	}

	/**
	 * The 48 hour submission check (Rule 5.10): 48 hours after the agreed date with no scorecard, the match is
	 * flagged to the organisers as one that may be forfeited. Nothing is forfeited automatically. Runs once. A suspended
	 * match is not flagged: play has not finished, and the suspension rules (resume, replay or coin flip) apply to it.
	 *
	 * @param int $match_id  Match.
	 * @param int $tenant_id Tenant.
	 * @return bool Whether a flag was raised.
	 */
	public static function submission_check( int $match_id, int $tenant_id = 1 ): bool {
		$fixture = MatchRepository::get( $match_id, $tenant_id );
		$due     = null === $fixture ? null : self::submission_due( $fixture, $tenant_id );
		if ( null === $fixture || null === $due || ! in_array( (string) $fixture['status'], array( MatchRepository::AGREED ), true ) || Clock::now() < $due ) {
			return false;
		}
		$done = MatchTransaction::run(
			$tenant_id,
			static function () use ( $match_id, $tenant_id ): bool|WP_Error {
				// Read under the lock, and a switch that cannot be read means the clock cannot be trusted: wait for the next sweep.
				if ( null === DemoMode::state( true ) ) {
					return false;
				}
				$fixture = MatchRepository::get( $match_id, $tenant_id );
				$due_at  = null === $fixture ? null : self::submission_due( $fixture, $tenant_id );
				if ( null === $fixture || null === $due_at || Clock::now() < $due_at || self::flag_active( $match_id, $tenant_id ) || ! in_array( (string) $fixture['status'], array( MatchRepository::AGREED ), true ) ) {
					return false;
				}
				if ( false === MatchRepository::add_event( $match_id, 'result_overdue', 0, 0, array( 'scheduled_at' => (string) $fixture['scheduled_at'] ), $tenant_id ) ) {
					return MatchTransaction::db_error();
				}
				foreach ( array( (int) $fixture['team_a_id'], (int) $fixture['team_b_id'] ) as $team ) {
					NotificationService::team(
						$team,
						'result.overdue',
						sprintf(
							/* translators: %s: match code. */
							__( 'Submit the result of match %s', 'cgc' ),
							(string) $fixture['code']
						),
						__( 'The match date was more than 48 hours ago and no scorecard has been submitted. Submit it now. The organiser may forfeit the match (Rule 5.10).', 'cgc' ),
						$match_id,
						array(),
						$tenant_id
					);
				}
				return true;
			}
		);
		return true === $done;
	}

	/**
	 * Matches flagged as having no scorecard 48 hours after their date, still without a result.
	 *
	 * @param int $tenant_id Tenant.
	 * @return list<array<string, mixed>> Match rows with names.
	 */
	public static function overdue_matches( int $tenant_id = 1 ): array {
		global $wpdb;

		$matches = Schema::table( 'matches' );
		$events  = Schema::table( 'match_events' );
		$rows    = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT m.* FROM {$matches} m WHERE m.tenant_id = %d AND m.status IN ( 'agreed' )
				AND EXISTS ( SELECT 1 FROM {$events} e WHERE e.match_id = m.id AND e.kind = 'result_overdue' AND NOT EXISTS ( SELECT 1 FROM {$events} r WHERE r.match_id = m.id AND r.kind IN ( 'resumed', 'replay', 'accepted', 'cancelled' ) AND r.id > e.id ) ) ORDER BY m.scheduled_at ASC LIMIT 200",
				$tenant_id
			),
			ARRAY_A
		);
		return array_map( array( MatchRepository::class, 'with_names' ), is_array( $rows ) ? array_values( $rows ) : array() );
	}

	/**
	 * Results waiting for the other team, oldest first.
	 *
	 * @param int $tenant_id Tenant.
	 * @return list<array<string, mixed>> Results with match code and team names.
	 */
	public static function awaiting( int $tenant_id = 1 ): array {
		global $wpdb;

		$table = Schema::table( 'match_results' );
		$rows  = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} WHERE tenant_id = %d AND status = %s ORDER BY submitted_at ASC LIMIT 200", $tenant_id, self::SUBMITTED ), ARRAY_A );
		$out   = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$row     = self::decode( $row );
			$fixture = MatchRepository::get( (int) $row['match_id'], $tenant_id );
			if ( null !== $fixture ) {
				$row['match'] = MatchRepository::with_names( $fixture );
				$out[]        = $row;
			}
		}
		return $out;
	}

	/**
	 * Ends a match from a result: marks the result, supersedes the others, finishes the match and moves the winner on.
	 * Must run inside a MatchTransaction.
	 *
	 * @param array<string, mixed> $fixture      Match row.
	 * @param array<string, mixed> $result       Result row (decoded).
	 * @param string               $status       confirmed or auto_confirmed.
	 * @param int                  $confirmed_by User who confirmed (0 for the system or an organiser's ruling recorded elsewhere).
	 * @param string               $reason       Why, for the audit log.
	 * @param string               $source       manual, wedge or admin.
	 * @param int                  $tenant_id    Tenant.
	 * @return bool|WP_Error
	 */
	public static function finalize( array $fixture, array $result, string $status, int $confirmed_by, string $reason, string $source, int $tenant_id = 1 ): bool|WP_Error {
		global $wpdb;

		$now     = Clock::mysql();
		$table   = Schema::table( 'match_results' );
		$updated = $wpdb->update(
			$table,
			array(
				'status'       => $status,
				'confirmed_by' => $confirmed_by > 0 ? $confirmed_by : null,
				'confirmed_at' => $now,
				'updated_at'   => $now,
			),
			array(
				'id'        => (int) $result['id'],
				'tenant_id' => $tenant_id,
			)
		);
		if ( false === $updated || false === $wpdb->query( $wpdb->prepare( "UPDATE {$table} SET status = %s, updated_at = %s WHERE match_id = %d AND tenant_id = %d AND id <> %d AND status IN ( %s, %s )", self::SUPERSEDED, $now, (int) $result['match_id'], $tenant_id, (int) $result['id'], self::SUBMITTED, self::DISPUTED ) ) ) {
			return MatchTransaction::db_error();
		}
		$computed = is_array( $result['computed'] ?? null ) ? $result['computed'] : array();
		$winner   = (int) ( $result['winner_team_id'] ?? 0 );
		$method   = (string) ( $computed['method'] ?? ScorecardEngine::REGULATION );
		$done     = MatchAdvancer::finish(
			$fixture,
			$winner > 0 ? $winner : null,
			$method,
			$reason,
			$tenant_id,
			array(
				'margin_text'  => (string) ( $result['margin_text'] ?? '' ),
				'holes_played' => (int) ( $computed['holes_played'] ?? 0 ) > 0 ? (int) $computed['holes_played'] : null,
				'played_at'    => ! empty( $computed['played_at'] ) ? (string) $computed['played_at'] : null,
				'source'       => $source,
			)
		);
		if ( is_wp_error( $done ) ) {
			return $done;
		}
		if ( false === MatchRepository::add_event(
			(int) $fixture['id'],
			'result_final',
			0,
			$confirmed_by,
			array(
				'result_id' => (int) $result['id'],
				'status'    => $status,
			),
			$tenant_id
		) ) {
			return MatchTransaction::db_error();
		}
		return true;
	}

	/**
	 * Stores a result row.
	 *
	 * @param array<string, mixed>             $fixture      Match row.
	 * @param int                              $submitted_by User (0 for Wedge).
	 * @param int                              $team         Submitting team (0 for Wedge).
	 * @param array<int, array<int, int|null>> $gross        Gross by player and hole.
	 * @param array<string, mixed>             $computed     From compute().
	 * @param array<string, mixed>             $sides        From MatchHandicaps::for_match().
	 * @param string                           $status       Result status.
	 * @param string                           $source       manual, wedge or admin.
	 * @param string                           $submitted_at UTC database time.
	 * @param int                              $tenant_id    Tenant.
	 * @param array<string, mixed>             $extra        More values kept in computed_json (for example what Wedge claimed).
	 * @return int|WP_Error Result id.
	 */
	public static function insert( array $fixture, int $submitted_by, int $team, array $gross, array $computed, array $sides, string $status, string $source, string $submitted_at, int $tenant_id = 1, array $extra = array() ): int|WP_Error {
		global $wpdb;

		$players = array();
		foreach ( array( 'a', 'b' ) as $key ) {
			foreach ( $sides[ $key ] as $player ) {
				$players[ $player['player_id'] ] = array(
					'name'    => $player['name'],
					'strokes' => $player['strokes'],
					'side'    => $key,
				);
			}
		}
		$json = wp_json_encode(
			array_merge(
				array(
					'winner_side'       => $computed['winner'],
					'winner_team_id'    => $computed['winner_team_id'],
					'margin_text'       => $computed['margin_text'],
					'method'            => $computed['method'],
					'holes_played'      => $computed['holes_played'],
					'state_text'        => $computed['state_text'],
					'tiebreak'          => $computed['tiebreak'],
					'holes'             => $computed['holes'],
					'players'           => $players,
					'source'            => $source,
					'submitted_team_id' => $team,
					'played_at'         => self::played_at( $fixture ),
				),
				$extra
			)
		);
		$now  = Clock::mysql();
		$ok   = $wpdb->insert(
			Schema::table( 'match_results' ),
			MatchRepository::base_row( $tenant_id ) + array(
				'match_id'         => (int) $fixture['id'],
				'submitted_by'     => $submitted_by,
				'submitted_at'     => $submitted_at,
				'hole_scores_json' => (string) wp_json_encode( $gross ),
				'computed_json'    => (string) $json,
				'winner_team_id'   => $computed['winner_team_id'],
				'margin_text'      => $computed['margin_text'],
				'status'           => $status,
			)
		);
		unset( $now );
		return false === $ok ? MatchTransaction::db_error() : (int) $wpdb->insert_id;
	}

	/**
	 * Moves a match to a new status and sets a few columns with it.
	 *
	 * @param int                  $match_id  Match.
	 * @param string               $status    New status.
	 * @param array<string, mixed> $more      More columns.
	 * @param int                  $tenant_id Tenant.
	 * @return bool|WP_Error
	 */
	public static function set_match_status( int $match_id, string $status, array $more, int $tenant_id = 1 ): bool|WP_Error {
		global $wpdb;

		$done = $wpdb->update(
			Schema::table( 'matches' ),
			array_merge(
				array(
					'status'     => $status,
					'updated_at' => Clock::mysql(),
				),
				$more
			),
			array(
				'id'        => $match_id,
				'tenant_id' => $tenant_id,
			)
		);
		return false === $done ? MatchTransaction::db_error() : true;
	}

	/**
	 * When a match counts as finished, for "who finished first" (the next home team). It is when the scorecard came in, not
	 * the tee time: a match started on Monday and finished on Thursday after a suspension finished on Thursday. Wedge
	 * results use the time Wedge sent.
	 *
	 * @param array<string, mixed> $fixture Match row.
	 */
	public static function played_at( array $fixture ): string {
		unset( $fixture );
		return Clock::mysql();
	}

	/**
	 * The moment the 48 hour scorecard window counts from: the agreed tee time, or the latest resume of a suspended
	 * match when that is later (play finishes after the resume, not after the first tee time).
	 *
	 * @param array<string, mixed> $fixture   Match row.
	 * @param int                  $tenant_id Tenant.
	 */
	public static function play_anchor( array $fixture, int $tenant_id = 1 ): ?\DateTimeImmutable {
		$anchor = MatchRepository::time( (string) ( $fixture['scheduled_at'] ?? '' ) );
		foreach ( MatchRepository::events( (int) $fixture['id'], 'resumed', $tenant_id ) as $event ) {
			$at = MatchRepository::time( (string) $event['created_at'] );
			if ( null !== $at && ( null === $anchor || $at > $anchor ) ) {
				$anchor = $at;
			}
		}
		return $anchor;
	}

	/**
	 * The error for a scorecard that does not decide the match, or null when it does.
	 *
	 * @param array<string, mixed> $computed From compute().
	 */
	public static function unfinished( array $computed ): ?WP_Error {
		if ( ScorecardEngine::TIED === $computed['state'] ) {
			return new WP_Error( 'cgc_tied', __( 'The match is level. Add the extra holes (19 and on) if the course allows sudden death, or enter the putt-off result.', 'cgc' ) );
		}
		if ( ScorecardEngine::FINAL !== $computed['state'] ) {
			return new WP_Error(
				'cgc_unfinished',
				sprintf(
					/* translators: %s: match state such as "2 UP thru 12". */
					__( 'The scorecard does not finish the match yet (%s). Enter every hole that was played.', 'cgc' ),
					(string) $computed['state_text']
				)
			);
		}
		return null;
	}

	/**
	 * When a scorecard may be flagged as missing: the start of play plus the round and the 48 hours.
	 *
	 * @param array<string, mixed> $fixture   Match row.
	 * @param int                  $tenant_id Tenant.
	 */
	public static function submission_due( array $fixture, int $tenant_id = 1 ): ?\DateTimeImmutable {
		$anchor = self::play_anchor( $fixture, $tenant_id );
		return null === $anchor ? null : $anchor->modify( '+' . ( self::SUBMISSION_HOURS + self::PLAY_ALLOWANCE_HOURS ) . ' hours' );
	}

	/**
	 * Whether the match has a missing-scorecard flag that still stands. A flag raised before the match resumed, was replayed or
	 * was given a new date is stale.
	 *
	 * @param int $match_id  Match.
	 * @param int $tenant_id Tenant.
	 */
	private static function flag_active( int $match_id, int $tenant_id ): bool {
		$active = false;
		foreach ( MatchRepository::events( $match_id, '', $tenant_id ) as $event ) {
			if ( 'result_overdue' === $event['kind'] ) {
				$active = true;
			} elseif ( in_array( $event['kind'], array( 'resumed', 'replay', 'accepted', 'cancelled' ), true ) ) {
				// Play resumed, a replay was ordered, or a new date was agreed or the date cancelled: an older flag no longer stands.
				$active = false;
			}
		}
		return $active;
	}

	/**
	 * Whether a replay was ordered and no new date has been agreed yet (an ordered replay clears the tee time).
	 *
	 * @param array<string, mixed> $fixture   Match row.
	 * @param int                  $tenant_id Tenant.
	 */
	public static function awaiting_replay( array $fixture, int $tenant_id = 1 ): bool {
		return null === MatchRepository::time( (string) ( $fixture['scheduled_at'] ?? '' ) ) && array() !== MatchRepository::events( (int) $fixture['id'], 'replay', $tenant_id );
	}

	/**
	 * When play finished, as a UTC database time: what the team said, or the moment of submission. It cannot be in the future or
	 * before play started.
	 *
	 * @param array<string, mixed> $fixture     Match row.
	 * @param string|null          $finished_at UTC database time given by the team.
	 * @param int                  $tenant_id   Tenant.
	 * @return string|WP_Error
	 */
	private static function finish_time( array $fixture, ?string $finished_at, int $tenant_id ): string|WP_Error {
		if ( null === $finished_at || '' === $finished_at ) {
			return Clock::mysql();
		}
		$at     = MatchRepository::time( $finished_at );
		$anchor = self::play_anchor( $fixture, $tenant_id );
		if ( null === $at || $at > Clock::now() || ( null !== $anchor && $at < $anchor ) ) {
			return new WP_Error( 'cgc_bad_finish', __( 'The time you finished playing must be after the match started and not in the future.', 'cgc' ) );
		}
		return $at->format( 'Y-m-d H:i:s' );
	}

	/**
	 * The error for a match that has not started yet (its agreed tee time is still ahead), or null.
	 *
	 * @param array<string, mixed> $fixture   Match row.
	 * @param int                  $tenant_id Tenant.
	 */
	private static function not_started( array $fixture, int $tenant_id = 1 ): ?WP_Error {
		$start = MatchRepository::time( (string) ( $fixture['scheduled_at'] ?? '' ) );
		if ( null === $start ) {
			// An ordered replay clears the tee time: the teams must agree a new date before there is anything to score.
			return ! self::awaiting_replay( $fixture, $tenant_id )
				? null
				: new WP_Error( 'cgc_replay_not_arranged', __( 'This match is to be replayed. Agree a new date first, then submit the scorecard after it has been played.', 'cgc' ) );
		}
		if ( $start <= Clock::now() ) {
			return null;
		}
		return new WP_Error(
			'cgc_not_started',
			sprintf(
				/* translators: %s: date and time. */
				__( 'This match is not due to start until %s, so a scorecard cannot be submitted yet.', 'cgc' ),
				wp_date( 'j M Y H:i T', $start->getTimestamp() )
			)
		);
	}

	/**
	 * Whether a submitted result's confirm window has passed.
	 *
	 * @param array<string, mixed> $result Result row.
	 */
	private static function due( array $result ): bool {
		$at = MatchRepository::time( (string) $result['submitted_at'] );
		return null !== $at && Clock::now() >= $at->modify( '+' . self::confirm_hours() . ' hours' );
	}

	/**
	 * The submitted result a user may confirm or dispute: it must be waiting, and the user must be on the team that did not submit it.
	 *
	 * @param int $match_id  Match.
	 * @param int $user_id   User.
	 * @param int $tenant_id Tenant.
	 * @return array{fixture: array<string, mixed>, result: array<string, mixed>, team: int}|WP_Error
	 */
	private static function pending_for( int $match_id, int $user_id, int $tenant_id ): array|WP_Error {
		$fixture = MatchRepository::get( $match_id, $tenant_id );
		if ( null === $fixture || empty( $fixture['team_a_id'] ) || empty( $fixture['team_b_id'] ) ) {
			return new WP_Error( 'cgc_no_match', __( 'That match does not exist yet.', 'cgc' ) );
		}
		$team = MatchRepository::team_of_user( $fixture, $user_id, true, $tenant_id );
		if ( $team <= 0 ) {
			return new WP_Error( 'cgc_not_your_match', __( 'Only the captain or the second player of one of the two teams can do that.', 'cgc' ) );
		}
		$waiting = self::for_match( $match_id, array( self::SUBMITTED ), $tenant_id );
		if ( MatchRepository::SUBMITTED !== (string) $fixture['status'] || array() === $waiting ) {
			return new WP_Error( 'cgc_nothing_to_confirm', __( 'There is no result waiting to be confirmed.', 'cgc' ) );
		}
		$result = $waiting[ count( $waiting ) - 1 ];
		if ( (int) ( $result['computed']['submitted_team_id'] ?? 0 ) === $team ) {
			return new WP_Error( 'cgc_own_result', __( 'The other team has to confirm or dispute your scorecard.', 'cgc' ) );
		}
		return array(
			'fixture' => $fixture,
			'result'  => $result,
			'team'    => $team,
		);
	}

	/**
	 * A result row with its JSON columns decoded into "scores" and "computed".
	 *
	 * @param array<string, mixed> $row Row.
	 * @return array<string, mixed>
	 */
	private static function decode( array $row ): array {
		$scores          = json_decode( (string) ( $row['hole_scores_json'] ?? '' ), true );
		$computed        = json_decode( (string) ( $row['computed_json'] ?? '' ), true );
		$row['scores']   = is_array( $scores ) ? $scores : array();
		$row['computed'] = is_array( $computed ) ? $computed : array();
		return $row;
	}
}
