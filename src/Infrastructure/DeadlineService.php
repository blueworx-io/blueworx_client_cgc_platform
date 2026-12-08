<?php
/**
 * The match deadline: the forfeit policy, the coin toss and the organiser's decisions on flagged matches.
 *
 * @package CGC\Championship
 */

declare(strict_types=1);

namespace CGC\Championship\Infrastructure;

use CGC\Championship\Clock;
use CGC\Championship\DemoMode;
use CGC\Championship\Domain\Scheduling\Escalation;
use CGC\Championship\Domain\Scheduling\ForfeitPolicy;
use CGC\Championship\Settings;
use WP_Error;

// Table names come from Schema::table(), never from input.
// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared

/**
 * BUILD_BRIEF section 6, "Deadline forfeit policy": at the deadline with no confirmed result, the team that
 * engaged wins by walkover, a match nobody engaged in is a double forfeit, and a match both teams engaged in goes
 * to the organiser for a coin toss. Every step is audited and safe to run twice.
 */
final class DeadlineService {

	/**
	 * Applies the forfeit policy to a match whose deadline has passed. Matches that are not past their deadline,
	 * or are no longer being arranged, are left alone.
	 *
	 * @param int $match_id  Match.
	 * @param int $tenant_id Tenant.
	 * @return string|WP_Error The outcome (a ForfeitPolicy constant), or an empty string when nothing was due.
	 */
	public static function apply( int $match_id, int $tenant_id = 1 ): string|WP_Error {
		return MatchTransaction::run(
			$tenant_id,
			static function () use ( $match_id, $tenant_id ): string|WP_Error {
				global $wpdb;

				// Read again now that the lock is held (the wait may have been long): the clock below follows this answer. When
				// the database will not say whether demo mode is on, the clock could be real time while the demo clock is set
				// back, and a forfeit could be recorded before the deadline on the demo clock. Do nothing; the next sweep retries.
				if ( null === DemoMode::state( true ) ) {
					return '';
				}
				$fixture  = MatchRepository::get( $match_id, $tenant_id );
				$deadline = null === $fixture ? null : MatchRepository::time( (string) $fixture['deadline_at'] );
				if ( null === $fixture || null === $deadline || $deadline > Clock::now() || empty( $fixture['team_a_id'] ) || empty( $fixture['team_b_id'] ) ) {
					return '';
				}
				if ( ! in_array( (string) $fixture['status'], MatchRepository::ARRANGING, true ) ) {
					return '';
				}
				// A Wedge card that is saved but not yet processed may be this match's result: wait for it before any forfeit.
				if ( WedgeService::has_pending( (string) $fixture['code'], $tenant_id ) ) {
					return '';
				}
				// A team that left (a refund, a disqualification) cannot be given a walkover for old proposals: the other team moves on.
				$left = self::finish_if_left( $fixture, 'Deadline passed', $tenant_id );
				if ( null !== $left ) {
					return true === $left['done'] ? $left['outcome'] : $left['done'];
				}
				// A match that teed off on or before the last day was played in time. Its scorecard has 48 hours after play ends
				// (Rule 5.10), and when play ends is not known, so the forfeit policy never closes it on a clock: it waits for the
				// card. A card still missing 48 hours after the round is flagged to the organisers (ResultService::submission_check),
				// and the organiser decides, as Rule 5.10 says the match "may" be forfeited.
				$played = ResultService::play_anchor( $fixture, $tenant_id );
				if ( MatchRepository::AGREED === (string) $fixture['status'] && null !== $played && $played <= $deadline ) {
					return '';
				}
				// An unreviewed late cancellation is decided first: the organiser may make the cancelling team forfeit.
				if ( null !== self::unresolved_late_cancel( $fixture, $tenant_id ) ) {
					return '';
				}
				if ( MatchRepository::SUSPENDED === (string) $fixture['status'] ) {
					// A suspended match stays suspended, so the organiser can still choose a replay or a coin flip. Queue it once.
					foreach ( MatchRepository::events( $match_id, 'admin_queue', $tenant_id ) as $event ) {
						if ( 'suspended' === ( $event['payload']['reason'] ?? '' ) ) {
							return '';
						}
					}
					if ( false === MatchRepository::add_event( $match_id, 'admin_queue', 0, 0, array( 'reason' => 'suspended' ), $tenant_id ) ) {
						return MatchTransaction::db_error();
					}
					return ForfeitPolicy::COIN_TOSS;
				}
				$engaged = ProposalService::engaged( $match_id, $tenant_id );
				$outcome = ForfeitPolicy::decide( isset( $engaged[ (int) $fixture['team_a_id'] ] ), isset( $engaged[ (int) $fixture['team_b_id'] ] ) );

				if ( ForfeitPolicy::COIN_TOSS === $outcome ) {
					$now = Clock::mysql();
					$ok  = $wpdb->update(
						Schema::table( 'matches' ),
						array(
							'status'     => MatchRepository::AWAITING_ADMIN,
							'updated_at' => $now,
						),
						array(
							'id'        => $match_id,
							'tenant_id' => $tenant_id,
						)
					);
					if ( false === $ok || false === MatchRepository::add_event( $match_id, 'admin_queue', 0, 0, array( 'reason' => 'coin_toss' ), $tenant_id ) ) {
						return MatchTransaction::db_error();
					}
					$logged = AuditLogger::log( 'match.deadline_queue', 'match', $match_id, 'Deadline passed and both teams engaged: waiting for the organiser to toss a coin.', array( 'status' => (string) $fixture['status'] ), array( 'status' => MatchRepository::AWAITING_ADMIN ), $tenant_id );
					return false === $logged ? MatchTransaction::db_error() : $outcome;
				}

				if ( ForfeitPolicy::DOUBLE_FORFEIT === $outcome ) {
					$done = MatchAdvancer::finish( $fixture, null, 'double_forfeit', 'Deadline passed and neither team proposed valid dates: double forfeit.', $tenant_id );
				} else {
					$winner = ForfeitPolicy::WALKOVER_A === $outcome ? (int) $fixture['team_a_id'] : (int) $fixture['team_b_id'];
					$done   = MatchAdvancer::finish( $fixture, $winner, 'walkover', 'Deadline passed: only this team proposed valid dates, so it wins by walkover.', $tenant_id );
				}
				return true === $done ? $outcome : $done;
			}
		);
	}

	/**
	 * The organiser tosses the coin for a match that both teams engaged in. The setting coin_toss_mode says
	 * whether the toss decides the winner (Rule 5.7) or the date (the FAQ). Seb's answer: for a deadlocked match the
	 * organiser chooses a coin toss for the winner or a Committee ruling on timing; "ruling" is that ruling: no coin,
	 * the match is set for the date (play_on, required) and course the organiser gives.
	 *
	 * @param int      $match_id  Match.
	 * @param string   $mode      winner, date or ruling. Empty uses the setting.
	 * @param int|null $roll      0 for team A, 1 for team B. Null (always, from a screen) tosses with random_int().
	 * @param string   $play_on   Date mode: when to play (UTC, Y-m-d H:i:s) if none of the winning team's dates is still ahead.
	 * @param int      $course_id Date mode: the course, when the teams have not chosen one.
	 * @param int      $tenant_id Tenant.
	 * @return array{winner_team_id: int, mode: string}|WP_Error
	 */
	public static function coin_toss( int $match_id, string $mode = '', ?int $roll = null, string $play_on = '', int $course_id = 0, int $tenant_id = 1 ): array|WP_Error {
		if ( ! current_user_can( 'cgc_override_results' ) ) {
			return new WP_Error( 'cgc_forbidden', __( 'Only an organiser can toss the coin.', 'cgc' ) );
		}
		return self::run_toss( $match_id, $mode, $roll, $play_on, $course_id, $tenant_id, false );
	}

	/**
	 * The toss itself, under the lock. The ordinary toss is only for a match waiting for it; a suspended match that
	 * ran out of time is flipped through decide_suspended() (which asks for a reason), never through the ordinary toss.
	 *
	 * @param int      $match_id       Match.
	 * @param string   $mode           winner or date.
	 * @param int|null $roll           0 for team A, 1 for team B, null for random.
	 * @param string   $play_on        Date mode: when to play.
	 * @param int      $course_id      Date mode: the course the organiser chose.
	 * @param int      $tenant_id      Tenant.
	 * @param bool     $via_suspension Whether this is the organiser's decision on a suspended match.
	 * @return array{winner_team_id: int, mode: string}|WP_Error
	 */
	private static function run_toss( int $match_id, string $mode, ?int $roll, string $play_on, int $course_id, int $tenant_id, bool $via_suspension ): array|WP_Error {
		return MatchTransaction::run(
			$tenant_id,
			static function () use ( $match_id, $mode, $roll, $play_on, $course_id, $tenant_id, $via_suspension ): array|WP_Error {
				global $wpdb;

				$fixture = MatchRepository::get( $match_id, $tenant_id );
				$allowed = $via_suspension ? array( MatchRepository::AWAITING_ADMIN, MatchRepository::SUSPENDED ) : array( MatchRepository::AWAITING_ADMIN );
				if ( null === $fixture || ! in_array( (string) $fixture['status'], $allowed, true ) ) {
					return new WP_Error( 'cgc_not_in_queue', __( 'This match is not waiting for a coin toss.', 'cgc' ) );
				}
				if ( ! $via_suspension && isset( self::open_flags( $fixture, $tenant_id )['suspended'] ) ) {
					return new WP_Error( 'cgc_use_suspension_decision', __( 'This match was suspended and not resumed in time. Use the suspended match decision (replay or coin flip) instead.', 'cgc' ) );
				}
				// A team that left cannot win a toss: its opponent moves on instead.
				$left = self::finish_if_left( $fixture, 'Coin toss not needed', $tenant_id );
				if ( null !== $left ) {
					return true === $left['done'] ? array(
						'winner_team_id' => $left['winner'],
						'mode'           => 0 === $left['winner'] ? 'double_forfeit' : 'walkover',
					) : $left['done'];
				}
				if ( null !== self::unresolved_late_cancel( $fixture, $tenant_id ) ) {
					return new WP_Error( 'cgc_decide_cancellation_first', __( 'A late cancellation on this match has not been decided. Decide it first: the cancelling team may have to forfeit.', 'cgc' ) );
				}
				$ruling = 'ruling' === $mode && ! $via_suspension;
				if ( ! $ruling && ! in_array( $mode, array( 'winner', 'date' ), true ) ) {
					$mode = 'date' === Settings::get( 'coin_toss_mode', 'winner' ) ? 'date' : 'winner';
				}
				if ( $ruling ) {
					$winner = 0;
					MatchRepository::add_event( $match_id, 'committee_ruling', 0, get_current_user_id(), array( 'play_on' => $play_on ), $tenant_id );
				} else {
					$roll   = null === $roll ? random_int( 0, 1 ) : ( 0 === $roll ? 0 : 1 );
					$winner = 0 === $roll ? (int) $fixture['team_a_id'] : (int) $fixture['team_b_id'];
					MatchRepository::add_event( $match_id, 'coin_toss', $winner, get_current_user_id(), array( 'mode' => $mode ), $tenant_id );
				}

				if ( 'winner' === $mode ) {
					$done = MatchAdvancer::finish( $fixture, $winner, 'coin_toss', 'Organiser coin toss decided the winner: ' . MatchRepository::team_name( $winner ) . '.', $tenant_id );
					return true === $done ? array(
						'winner_team_id' => $winner,
						'mode'           => $mode,
					) : $done;
				}

				// Date mode: the toss picks whose proposed date is played. The deadline moves to the end of that day.
				$slot = null;
				foreach ( $ruling ? array() : array_reverse( ProposalService::history( $match_id, $tenant_id ) ) as $proposal ) {
					if ( (int) $proposal['team_id'] !== $winner ) {
						continue;
					}
					foreach ( $proposal['slots'] as $text ) {
						$time = MatchRepository::time( (string) $text );
						if ( null !== $time && $time > Clock::now() ) {
							$slot = $time;
							break 2;
						}
					}
				}
				if ( null === $slot ) {
					$slot = '' === $play_on ? null : MatchRepository::time( $play_on );
					if ( null === $slot || $slot <= Clock::now() ) {
						return $ruling
							? new WP_Error( 'cgc_ruling_date', __( 'A Committee ruling needs the date and time the match will be played on, in the future.', 'cgc' ) )
							: new WP_Error( 'cgc_no_date_left', __( 'None of the winning team\'s dates is still ahead. Enter the date the match will be played on (in the future), or toss for the winner instead.', 'cgc' ) );
					}
				}
				// The organiser's choice first, then the teams' (newest proposal first), then the match's own; a course that was deleted is skipped.
				$candidates = array_merge( array( $course_id ), array_reverse( array_map( 'intval', array_filter( array_column( ProposalService::history( $match_id, $tenant_id ), 'course_id' ) ) ) ), array( (int) ( $fixture['course_id'] ?? 0 ) ) );
				$course     = 0;
				foreach ( $candidates as $candidate ) {
					if ( $candidate > 0 && null !== CourseRepository::get_course( $candidate, $tenant_id ) ) {
						$course = $candidate;
						break;
					}
				}
				if ( $course <= 0 ) {
					return new WP_Error( 'cgc_course_needed', __( 'No course has been chosen for this match. Choose the course it will be played on.', 'cgc' ) );
				}
				$now    = Clock::mysql();
				$ok     = $wpdb->update(
					Schema::table( 'matches' ),
					array(
						'status'       => MatchRepository::AGREED,
						'scheduled_at' => $slot->format( 'Y-m-d H:i:s' ),
						'course_id'    => $course,
						'deadline_at'  => $slot->format( 'Y-m-d' ) . ' 23:59:00',
						'updated_at'   => $now,
					),
					array(
						'id'        => $match_id,
						'tenant_id' => $tenant_id,
					)
				);
				$logged = false === $ok ? false : AuditLogger::log(
					$ruling ? 'match.committee_ruling' : 'match.coin_toss',
					'match',
					$match_id,
					$ruling ? 'Committee ruling on timing: the match is set for ' . $slot->format( 'j M Y H:i' ) . ' UTC.' : 'Organiser coin toss decided the date: ' . MatchRepository::team_name( $winner ) . ' won, so its date is played.',
					array(
						'status'      => (string) $fixture['status'],
						'deadline_at' => (string) $fixture['deadline_at'],
					),
					array(
						'status'       => MatchRepository::AGREED,
						'scheduled_at' => $slot->format( 'Y-m-d H:i:s' ),
						'deadline_at'  => $slot->format( 'Y-m-d' ) . ' 23:59:00',
					),
					$tenant_id
				);
				if ( false === $logged ) {
					return MatchTransaction::db_error();
				}
				foreach ( array( (int) $fixture['team_a_id'], (int) $fixture['team_b_id'] ) as $team ) {
					NotificationService::team(
						$team,
						'match.coin_toss',
						$ruling ? __( 'The Committee has set your match date', 'cgc' ) : __( 'The coin toss has set your match date', 'cgc' ),
						sprintf(
							/* translators: 1: match code, 2: date and time (UTC). */
							$ruling ? __( 'The Committee ruled on the timing of match %1$s. It will be played on %2$s UTC.', 'cgc' ) : __( 'The organiser tossed a coin for match %1$s. It will be played on %2$s UTC.', 'cgc' ),
							(string) $fixture['code'],
							$slot->format( 'j M Y H:i' )
						),
						$match_id,
						array(),
						$tenant_id
					);
				}
				do_action( 'cgc_match_changed', $match_id, $tenant_id );
				return array(
					'winner_team_id' => $winner,
					'mode'           => $mode,
				);
			}
		);
	}

	/**
	 * Matches waiting for the organiser, with the reason.
	 *
	 * @param int $tenant_id Tenant.
	 * @return list<array<string, mixed>> Match rows with names, plus "reasons": list of strings.
	 */
	public static function queue( int $tenant_id = 1 ): array {
		global $wpdb;

		$matches = Schema::table( 'matches' );
		$events  = Schema::table( 'match_events' );
		$ids     = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT DISTINCT m.id FROM {$matches} m JOIN {$events} e ON e.match_id = m.id
				WHERE m.tenant_id = %d AND m.status NOT IN ( 'completed', 'bye', 'draft' ) AND e.kind IN ( 'admin_queue', 'late_cancel', 'escalation', 'suspended' )
				ORDER BY m.deadline_at ASC, m.id ASC",
				$tenant_id
			)
		);
		$out     = array();
		foreach ( is_array( $ids ) ? $ids : array() as $id ) {
			$fixture = MatchRepository::get( (int) $id, $tenant_id );
			$late    = null === $fixture ? null : self::unresolved_late_cancel( $fixture, $tenant_id );
			$reasons = null === $fixture ? array() : self::open_flags( $fixture, $tenant_id, $late ?? false );
			if ( null !== $fixture && array() !== $reasons ) {
				$row                  = MatchRepository::with_names( $fixture );
				$row['reasons']       = $reasons;
				$row['late_event_id'] = null === $late ? 0 : (int) $late['id'];
				$out[]                = $row;
			}
		}
		return $out;
	}


	/**
	 * What still needs an organiser's decision on a match.
	 *
	 * @param array<string, mixed>            $fixture   Match row.
	 * @param int                             $tenant_id Tenant.
	 * @param array<string, mixed>|false|null $late The undecided late cancellation, when the caller already read it (false for none); null reads it here.
	 * @return array<string, string> Reason code => plain text.
	 */
	public static function open_flags( array $fixture, int $tenant_id = 1, array|false|null $late = null ): array {
		$flags  = array();
		$id     = (int) $fixture['id'];
		$status = (string) $fixture['status'];
		if ( MatchRepository::AWAITING_ADMIN === $status ) {
			$flags['coin_toss'] = __( 'The deadline passed and both teams engaged: toss a coin.', 'cgc' );
		}
		if ( null === $late ) {
			$late = self::unresolved_late_cancel( $fixture, $tenant_id );
		}
		if ( is_array( $late ) && in_array( $status, array_merge( MatchRepository::ARRANGING, array( MatchRepository::AWAITING_ADMIN ) ), true ) ) {
			$flags['late_cancel'] = sprintf(
				/* translators: 1: team name, 2: reason given. */
				__( 'Late cancellation by %1$s. Reason given: %2$s', 'cgc' ),
				MatchRepository::team_name( (int) $late['team_id'] ),
				(string) ( $late['payload']['reason'] ?? '' )
			);
		}
		if ( in_array( $status, array( MatchRepository::OPEN, MatchRepository::PROPOSING ), true ) ) {
			// Only the current wait counts: a proposal after the third step starts a new one, and the old flag is gone.
			$base = EscalationService::base( $id, $tenant_id );
			$key  = null === $base ? '' : $base->format( 'Y-m-d H:i:s' );
			foreach ( MatchRepository::events( $id, 'escalation', $tenant_id ) as $event ) {
				if ( Escalation::STEP_ADMIN === (int) ( $event['payload']['step'] ?? 0 ) && ( $event['payload']['base'] ?? '' ) === $key ) {
					$flags['silence'] = __( 'A team has not answered the reminders. Contact them.', 'cgc' );
				}
			}
		}
		if ( in_array( $status, array( MatchRepository::SUSPENDED, MatchRepository::AWAITING_ADMIN ), true ) ) {
			// Still suspended (even if an earlier version moved it to the coin-toss queue): the last of suspended, resumed or replay decides.
			$last = null;
			foreach ( MatchRepository::events( $id, '', $tenant_id ) as $event ) {
				if ( in_array( $event['kind'], array( 'suspended', 'resumed', 'replay' ), true ) ) {
					$last = $event;
				}
			}
			$by = null === $last || 'suspended' !== $last['kind'] ? null : MatchRepository::time( (string) ( $last['payload']['resume_by'] ?? '' ) );
			if ( null !== $by && $by < Clock::now() ) {
				$flags['suspended'] = __( 'A suspended match was not resumed in time: replay it or flip a coin.', 'cgc' );
				unset( $flags['coin_toss'] );
			}
		}
		return $flags;
	}

	/**
	 * The oldest late cancellation of a match that the organiser has not decided yet.
	 *
	 * @param array<string, mixed> $fixture   Match row.
	 * @param int                  $tenant_id Tenant.
	 * @return array<string, mixed>|null The event row (with "payload"), or null.
	 */
	public static function unresolved_late_cancel( array $fixture, int $tenant_id = 1 ): ?array {
		$events  = MatchRepository::events( (int) $fixture['id'], '', $tenant_id );
		$decided = array();
		foreach ( $events as $event ) {
			if ( 'late_cancel_decided' === $event['kind'] ) {
				$decided[ (int) ( $event['payload']['event_id'] ?? 0 ) ] = true;
			}
		}
		foreach ( $events as $event ) {
			if ( 'late_cancel' === $event['kind'] && ! isset( $decided[ (int) $event['id'] ] ) ) {
				return $event;
			}
		}
		return null;
	}

	/**
	 * The organiser decides a late cancellation: the cancelling team forfeits, or the flag is dismissed.
	 *
	 * @param int    $match_id  Match.
	 * @param int    $event_id  The cancellation being decided (the one the screen showed).
	 * @param string $decision  forfeit or dismiss.
	 * @param string $reason    Why. Required.
	 * @param int    $tenant_id Tenant.
	 * @return bool|WP_Error
	 */
	public static function decide_late_cancel( int $match_id, int $event_id, string $decision, string $reason, int $tenant_id = 1 ): bool|WP_Error {
		if ( ! current_user_can( 'cgc_override_results' ) ) {
			return new WP_Error( 'cgc_forbidden', __( 'Only an organiser can decide a late cancellation.', 'cgc' ) );
		}
		$reason = sanitize_text_field( $reason );
		if ( '' === $reason || ! in_array( $decision, array( 'forfeit', 'dismiss' ), true ) ) {
			return new WP_Error( 'cgc_reason_needed', __( 'Choose a decision and give a reason.', 'cgc' ) );
		}
		return MatchTransaction::run(
			$tenant_id,
			static function () use ( $match_id, $event_id, $decision, $reason, $tenant_id ): bool|WP_Error {
				$fixture = MatchRepository::get( $match_id, $tenant_id );
				$flag    = null === $fixture || ! in_array( (string) $fixture['status'], array_merge( MatchRepository::ARRANGING, array( MatchRepository::AWAITING_ADMIN ) ), true ) ? null : self::unresolved_late_cancel( $fixture, $tenant_id );
				if ( null === $fixture || null === $flag || (int) $flag['id'] !== $event_id ) {
					return new WP_Error( 'cgc_no_flag', __( 'That late cancellation was already decided, or the match has moved on. Reload the page.', 'cgc' ) );
				}
				if ( false === MatchRepository::add_event(
					$match_id,
					'late_cancel_decided',
					(int) $flag['team_id'],
					get_current_user_id(),
					array(
						'event_id' => (int) $flag['id'],
						'decision' => $decision,
						'reason'   => $reason,
					),
					$tenant_id
				) ) {
					return MatchTransaction::db_error();
				}
				if ( 'dismiss' === $decision ) {
					$logged = AuditLogger::log( 'match.late_cancel_dismissed', 'match', $match_id, $reason, null, array( 'team_id' => (int) $flag['team_id'] ), $tenant_id );
					return false === $logged ? MatchTransaction::db_error() : true;
				}
				return MatchAdvancer::finish( $fixture, MatchRepository::opponent( $fixture, (int) $flag['team_id'] ), 'walkover', 'Late cancellation forfeit: ' . $reason, $tenant_id );
			}
		);
	}

	/**
	 * The organiser decides a suspended match that was not resumed in time: replay it, or flip a coin.
	 * A replay gives the teams a new deadline of 14 days from now (two weekends, as the proposal rule needs) (or the old deadline, if it is later).
	 *
	 * @param int      $match_id  Match.
	 * @param string   $decision  replay or coin_flip.
	 * @param string   $reason    Why. Required.
	 * @param int|null $roll      Coin roll for tests; null tosses at random.
	 * @param int      $tenant_id Tenant.
	 * @return bool|WP_Error
	 */
	public static function decide_suspended( int $match_id, string $decision, string $reason, ?int $roll = null, int $tenant_id = 1 ): bool|WP_Error {
		if ( ! current_user_can( 'cgc_override_results' ) ) {
			return new WP_Error( 'cgc_forbidden', __( 'Only an organiser can decide a suspended match.', 'cgc' ) );
		}
		$reason = sanitize_text_field( $reason );
		if ( '' === $reason || ! in_array( $decision, array( 'replay', 'coin_flip' ), true ) ) {
			return new WP_Error( 'cgc_reason_needed', __( 'Choose a decision and give a reason.', 'cgc' ) );
		}
		$pending = MatchRepository::get( $match_id, $tenant_id );
		if ( null !== $pending && null !== self::unresolved_late_cancel( $pending, $tenant_id ) ) {
			return new WP_Error( 'cgc_decide_cancellation_first', __( 'A late cancellation on this match has not been decided. Decide it first.', 'cgc' ) );
		}
		if ( 'coin_flip' === $decision ) {
			// The toss checks the match is still suspended under the lock.
			$fixture = MatchRepository::get( $match_id, $tenant_id );
			if ( null === $fixture || ! isset( self::open_flags( $fixture, $tenant_id )['suspended'] ) ) {
				return new WP_Error( 'cgc_no_flag', __( 'This suspended match is still inside its resume window, or was already decided.', 'cgc' ) );
			}
			$done = self::run_toss( $match_id, 'winner', $roll, '', 0, $tenant_id, true );
			return is_wp_error( $done ) ? $done : true;
		}
		return MatchTransaction::run(
			$tenant_id,
			static function () use ( $match_id, $reason, $tenant_id ): bool|WP_Error {
				global $wpdb;

				// Checked again under the lock: another organiser may have decided it a moment ago.
				$fixture = MatchRepository::get( $match_id, $tenant_id );
				if ( null === $fixture || ! isset( self::open_flags( $fixture, $tenant_id )['suspended'] ) ) {
					return new WP_Error( 'cgc_no_flag', __( 'This suspended match is still inside its resume window, or was already decided.', 'cgc' ) );
				}
				$new_deadline = Clock::now()->modify( '+14 days' )->format( 'Y-m-d H:i:s' );
				$old_deadline = (string) $fixture['deadline_at'];
				$ok           = $wpdb->update(
					Schema::table( 'matches' ),
					array(
						'status'       => MatchRepository::PROPOSING,
						'scheduled_at' => null,
						'deadline_at'  => $old_deadline > $new_deadline ? $old_deadline : $new_deadline,
						'updated_at'   => Clock::mysql(),
					),
					array(
						'id'        => $match_id,
						'tenant_id' => $tenant_id,
					)
				);
				if ( false === $ok || false === MatchRepository::add_event( $match_id, 'replay', 0, get_current_user_id(), array( 'reason' => $reason ), $tenant_id ) ) {
					return MatchTransaction::db_error();
				}
				foreach ( array( (int) $fixture['team_a_id'], (int) $fixture['team_b_id'] ) as $team ) {
					NotificationService::team( $team, 'match.replay', __( 'Your suspended match will be replayed', 'cgc' ), __( 'The organiser decided the match is replayed from the start. Propose new dates. You have 14 days from now (enough for two weekends), or until the old deadline if that is later.', 'cgc' ), $match_id, array(), $tenant_id );
				}
				$logged = AuditLogger::log( 'match.replay', 'match', $match_id, $reason, array( 'status' => MatchRepository::SUSPENDED ), array( 'status' => MatchRepository::PROPOSING ), $tenant_id );
				do_action( 'cgc_match_changed', $match_id, $tenant_id );
				return false === $logged ? MatchTransaction::db_error() : true;
			}
		);
	}

	/**
	 * When a team of the match has left the championship, ends the match for the one that stayed (or as a double forfeit).
	 *
	 * @param array<string, mixed> $fixture   Match row.
	 * @param string               $why       Start of the audit reason.
	 * @param int                  $tenant_id Tenant.
	 * @return array{done: bool|WP_Error, outcome: string, winner: int}|null Null when both teams are still in.
	 */
	private static function finish_if_left( array $fixture, string $why, int $tenant_id ): ?array {
		$a_gone = self::team_gone( (int) $fixture['team_a_id'], $tenant_id );
		$b_gone = self::team_gone( (int) $fixture['team_b_id'], $tenant_id );
		if ( null === $a_gone || null === $b_gone ) {
			return array(
				'done'    => MatchTransaction::db_error(),
				'outcome' => '',
				'winner'  => 0,
			);
		}
		if ( ! $a_gone && ! $b_gone ) {
			return null;
		}
		if ( $a_gone && $b_gone ) {
			return array(
				'done'    => MatchAdvancer::finish( $fixture, null, 'double_forfeit', $why . ' and both teams have left the championship: double forfeit.', $tenant_id ),
				'outcome' => ForfeitPolicy::DOUBLE_FORFEIT,
				'winner'  => 0,
			);
		}
		$winner = $a_gone ? (int) $fixture['team_b_id'] : (int) $fixture['team_a_id'];
		return array(
			'done'    => MatchAdvancer::finish( $fixture, $winner, 'walkover', $why . ' and the opposing team has left the championship: walkover.', $tenant_id ),
			'outcome' => $a_gone ? ForfeitPolicy::WALKOVER_B : ForfeitPolicy::WALKOVER_A,
			'winner'  => $winner,
		);
	}

	/**
	 * Whether a team has left the championship (withdrawn or disqualified).
	 *
	 * @param int $team_id   Team.
	 * @param int $tenant_id Tenant.
	 * @return bool|null Null when the status could not be read.
	 */
	private static function team_gone( int $team_id, int $tenant_id ): ?bool {
		global $wpdb;

		// A locking read (where the database has one): a refund that withdraws the team waits until this result is saved,
		// so a team cannot be given a win after it has left.
		$teams  = Schema::table( 'teams' );
		$status = $wpdb->get_var( $wpdb->prepare( "SELECT status FROM {$teams} WHERE id = %d AND tenant_id = %d" . ( Db::is_sqlite() ? '' : ' FOR UPDATE' ), $team_id, $tenant_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name from Schema.
		if ( null === $status && Db::last_query_failed() ) {
			// Not knowing is not the same as the team being in: nothing is decided on a status that could not be read.
			return null;
		}
		return null !== $status && in_array( (string) $status, array( 'withdrawn', 'dq' ), true );
	}
}
