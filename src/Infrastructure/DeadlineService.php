<?php
/**
 * The match deadline: the forfeit policy, the coin toss and the organiser's decisions on flagged matches.
 *
 * @package CGC\Championship
 */

declare(strict_types=1);

namespace CGC\Championship\Infrastructure;

use CGC\Championship\Clock;
use CGC\Championship\Domain\Scheduling\CancellationRules;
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

				$match    = MatchRepository::get( $match_id, $tenant_id );
				$deadline = null === $match ? null : MatchRepository::time( (string) $match['deadline_at'] );
				if ( null === $match || null === $deadline || $deadline > Clock::now() || empty( $match['team_a_id'] ) || empty( $match['team_b_id'] ) ) {
					return '';
				}
				if ( ! in_array( (string) $match['status'], MatchRepository::ARRANGING, true ) ) {
					return '';
				}
				$engaged = ProposalService::engaged( $match_id, $tenant_id );
				$outcome = ForfeitPolicy::decide( isset( $engaged[ (int) $match['team_a_id'] ] ), isset( $engaged[ (int) $match['team_b_id'] ] ) );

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
					$logged = AuditLogger::log( 'match.deadline_queue', 'match', $match_id, 'Deadline passed and both teams engaged: waiting for the organiser to toss a coin.', array( 'status' => (string) $match['status'] ), array( 'status' => MatchRepository::AWAITING_ADMIN ), $tenant_id );
					return false === $logged ? MatchTransaction::db_error() : $outcome;
				}

				if ( ForfeitPolicy::DOUBLE_FORFEIT === $outcome ) {
					$done = MatchAdvancer::finish( $match, null, 'double_forfeit', 'Deadline passed and neither team proposed valid dates: double forfeit.', $tenant_id );
				} else {
					$winner = ForfeitPolicy::WALKOVER_A === $outcome ? (int) $match['team_a_id'] : (int) $match['team_b_id'];
					$done   = MatchAdvancer::finish( $match, $winner, 'walkover', 'Deadline passed: only this team proposed valid dates, so it wins by walkover.', $tenant_id );
				}
				return true === $done ? $outcome : $done;
			}
		);
	}

	/**
	 * The organiser tosses the coin for a match that both teams engaged in. The setting coin_toss_mode says
	 * whether the toss decides the winner (Rule 5.7) or the date (the FAQ).
	 *
	 * @param int      $match_id  Match.
	 * @param string   $mode      winner or date. Empty uses the setting.
	 * @param int|null $roll      0 for team A, 1 for team B. Null (always, from a screen) tosses with random_int().
	 * @param string   $play_on   Date mode: when to play (UTC, Y-m-d H:i:s) if none of the winning team's dates is still ahead.
	 * @param int      $tenant_id Tenant.
	 * @return array{winner_team_id: int, mode: string}|WP_Error
	 */
	public static function coin_toss( int $match_id, string $mode = '', ?int $roll = null, string $play_on = '', int $tenant_id = 1 ): array|WP_Error {
		if ( ! current_user_can( 'cgc_override_results' ) ) {
			return new WP_Error( 'cgc_forbidden', __( 'Only an organiser can toss the coin.', 'cgc' ) );
		}
		return MatchTransaction::run(
			$tenant_id,
			static function () use ( $match_id, $mode, $roll, $play_on, $tenant_id ): array|WP_Error {
				global $wpdb;

				$match = MatchRepository::get( $match_id, $tenant_id );
				if ( null === $match || ! in_array( (string) $match['status'], array( MatchRepository::AWAITING_ADMIN, MatchRepository::SUSPENDED ), true ) ) {
					return new WP_Error( 'cgc_not_in_queue', __( 'This match is not waiting for a coin toss.', 'cgc' ) );
				}
				if ( ! in_array( $mode, array( 'winner', 'date' ), true ) ) {
					$mode = 'date' === Settings::get( 'coin_toss_mode', 'winner' ) ? 'date' : 'winner';
				}
				$roll   = null === $roll ? random_int( 0, 1 ) : ( 0 === $roll ? 0 : 1 );
				$winner = 0 === $roll ? (int) $match['team_a_id'] : (int) $match['team_b_id'];
				MatchRepository::add_event( $match_id, 'coin_toss', $winner, get_current_user_id(), array( 'mode' => $mode ), $tenant_id );

				if ( 'winner' === $mode ) {
					$done = MatchAdvancer::finish( $match, $winner, 'coin_toss', 'Organiser coin toss decided the winner: ' . MatchRepository::team_name( $winner ) . '.', $tenant_id );
					return true === $done ? array(
						'winner_team_id' => $winner,
						'mode'           => $mode,
					) : $done;
				}

				// Date mode: the toss picks whose proposed date is played. The deadline moves to the end of that day.
				$slot = null;
				foreach ( array_reverse( ProposalService::history( $match_id, $tenant_id ) ) as $proposal ) {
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
						return new WP_Error( 'cgc_no_date_left', __( 'None of the winning team\'s dates is still ahead. Enter the date the match will be played on (in the future), or toss for the winner instead.', 'cgc' ) );
					}
				}
				$courses = array_filter( array_column( ProposalService::history( $match_id, $tenant_id ), 'course_id' ) );
				$now     = Clock::mysql();
				$ok      = $wpdb->update(
					Schema::table( 'matches' ),
					array(
						'status'       => MatchRepository::AGREED,
						'scheduled_at' => $slot->format( 'Y-m-d H:i:s' ),
						'course_id'    => array() === $courses ? ( $match['course_id'] ?? null ) : (int) end( $courses ),
						'deadline_at'  => $slot->format( 'Y-m-d' ) . ' 23:59:00',
						'updated_at'   => $now,
					),
					array(
						'id'        => $match_id,
						'tenant_id' => $tenant_id,
					)
				);
				$logged  = false === $ok ? false : AuditLogger::log(
					'match.coin_toss',
					'match',
					$match_id,
					'Organiser coin toss decided the date: ' . MatchRepository::team_name( $winner ) . ' won, so its date is played.',
					array(
						'status'      => (string) $match['status'],
						'deadline_at' => (string) $match['deadline_at'],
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
				foreach ( array( (int) $match['team_a_id'], (int) $match['team_b_id'] ) as $team ) {
					NotificationService::team(
						$team,
						'match.coin_toss',
						__( 'The coin toss has set your match date', 'cgc' ),
						sprintf(
							/* translators: 1: match code, 2: date and time (UTC). */
							__( 'The organiser tossed a coin for match %1$s. It will be played on %2$s UTC.', 'cgc' ),
							(string) $match['code'],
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
			$match   = MatchRepository::get( (int) $id, $tenant_id );
			$reasons = null === $match ? array() : self::open_flags( $match, $tenant_id );
			if ( null !== $match && array() !== $reasons ) {
				$row            = MatchRepository::with_names( $match );
				$row['reasons'] = $reasons;
				$out[]          = $row;
			}
		}
		return $out;
	}

	/**
	 * What still needs an organiser's decision on a match.
	 *
	 * @param array<string, mixed> $match     Match row.
	 * @param int                  $tenant_id Tenant.
	 * @return array<string, string> Reason code => plain text.
	 */
	public static function open_flags( array $match, int $tenant_id = 1 ): array {
		$flags = array();
		if ( MatchRepository::AWAITING_ADMIN === (string) $match['status'] ) {
			$flags['coin_toss'] = __( 'The deadline passed and both teams engaged: toss a coin.', 'cgc' );
		}
		$events  = MatchRepository::events( (int) $match['id'], '', $tenant_id );
		$decided = array();
		foreach ( $events as $event ) {
			if ( 'late_cancel_decided' === $event['kind'] ) {
				$decided[ (int) ( $event['payload']['event_id'] ?? 0 ) ] = true;
			}
		}
		foreach ( $events as $event ) {
			if ( 'late_cancel' === $event['kind'] && ! isset( $decided[ (int) $event['id'] ] ) && in_array( (string) $match['status'], MatchRepository::ARRANGING, true ) ) {
				$flags['late_cancel'] = sprintf(
					/* translators: 1: team name, 2: reason given. */
					__( 'Late cancellation by %1$s. Reason given: %2$s', 'cgc' ),
					MatchRepository::team_name( (int) $event['team_id'] ),
					(string) ( $event['payload']['reason'] ?? '' )
				);
			}
			if ( 'escalation' === $event['kind'] && Escalation::STEP_ADMIN === (int) ( $event['payload']['step'] ?? 0 ) && in_array( (string) $match['status'], array( MatchRepository::OPEN, MatchRepository::PROPOSING ), true ) ) {
				$flags['silence'] = __( 'A team has not answered the reminders. Contact them.', 'cgc' );
			}
		}
		if ( MatchRepository::SUSPENDED === (string) $match['status'] ) {
			$last = null;
			foreach ( $events as $event ) {
				if ( 'suspended' === $event['kind'] ) {
					$last = $event;
				}
			}
			$by = null === $last ? null : MatchRepository::time( (string) ( $last['payload']['resume_by'] ?? '' ) );
			if ( null !== $by && $by < Clock::now() ) {
				$flags['suspended'] = __( 'A suspended match was not resumed in time: replay it or flip a coin.', 'cgc' );
			}
		}
		return $flags;
	}

	/**
	 * The organiser decides a late cancellation: the cancelling team forfeits, or the flag is dismissed.
	 *
	 * @param int    $match_id  Match.
	 * @param string $decision  forfeit or dismiss.
	 * @param string $reason    Why. Required.
	 * @param int    $tenant_id Tenant.
	 * @return bool|WP_Error
	 */
	public static function decide_late_cancel( int $match_id, string $decision, string $reason, int $tenant_id = 1 ): bool|WP_Error {
		if ( ! current_user_can( 'cgc_override_results' ) ) {
			return new WP_Error( 'cgc_forbidden', __( 'Only an organiser can decide a late cancellation.', 'cgc' ) );
		}
		$reason = sanitize_text_field( $reason );
		if ( '' === $reason || ! in_array( $decision, array( 'forfeit', 'dismiss' ), true ) ) {
			return new WP_Error( 'cgc_reason_needed', __( 'Choose a decision and give a reason.', 'cgc' ) );
		}
		return MatchTransaction::run(
			$tenant_id,
			static function () use ( $match_id, $decision, $reason, $tenant_id ): bool|WP_Error {
				$match = MatchRepository::get( $match_id, $tenant_id );
				if ( null === $match || ! isset( self::open_flags( $match, $tenant_id )['late_cancel'] ) ) {
					return new WP_Error( 'cgc_no_flag', __( 'This match has no late cancellation waiting for a decision.', 'cgc' ) );
				}
				$flag = null;
				foreach ( MatchRepository::events( $match_id, 'late_cancel', $tenant_id ) as $event ) {
					$flag = $event;
				}
				if ( null === $flag ) {
					return new WP_Error( 'cgc_no_flag', __( 'This match has no late cancellation waiting for a decision.', 'cgc' ) );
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
				return MatchAdvancer::finish( $match, MatchRepository::opponent( $match, (int) $flag['team_id'] ), 'walkover', 'Late cancellation forfeit: ' . $reason, $tenant_id );
			}
		);
	}

	/**
	 * The organiser decides a suspended match that was not resumed in time: replay it, or flip a coin.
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
		$match = MatchRepository::get( $match_id, $tenant_id );
		if ( null === $match || ! isset( self::open_flags( $match, $tenant_id )['suspended'] ) ) {
			return new WP_Error( 'cgc_no_flag', __( 'This suspended match is still inside its resume window.', 'cgc' ) );
		}
		if ( 'coin_flip' === $decision ) {
			$done = self::coin_toss( $match_id, 'winner', $roll, '', $tenant_id );
			return is_wp_error( $done ) ? $done : true;
		}
		return MatchTransaction::run(
			$tenant_id,
			static function () use ( $match_id, $reason, $match, $tenant_id ): bool|WP_Error {
				global $wpdb;

				$ok = $wpdb->update(
					Schema::table( 'matches' ),
					array(
						'status'       => MatchRepository::PROPOSING,
						'scheduled_at' => null,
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
				foreach ( array( (int) $match['team_a_id'], (int) $match['team_b_id'] ) as $team ) {
					NotificationService::team( $team, 'match.replay', __( 'Your suspended match will be replayed', 'cgc' ), __( 'The organiser decided the match is replayed from the start. Propose new dates.', 'cgc' ), $match_id, array(), $tenant_id );
				}
				$logged = AuditLogger::log( 'match.replay', 'match', $match_id, $reason, array( 'status' => MatchRepository::SUSPENDED ), array( 'status' => MatchRepository::PROPOSING ), $tenant_id );
				do_action( 'cgc_match_changed', $match_id, $tenant_id );
				return false === $logged ? MatchTransaction::db_error() : true;
			}
		);
	}

	/**
	 * Whether a late cancellation is late. Kept here so the screens and the service agree.
	 *
	 * @param array<string, mixed> $match Match row.
	 */
	public static function cancellation_is_late( array $match ): bool {
		$when = MatchRepository::time( (string) ( $match['scheduled_at'] ?? '' ) );
		return null !== $when && CancellationRules::is_late( $when, Clock::now() );
	}
}
