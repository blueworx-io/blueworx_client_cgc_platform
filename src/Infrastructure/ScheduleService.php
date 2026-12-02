<?php
/**
 * What a team can do with an arranged match: cancel, suspend, resume, and choose its lineup.
 *
 * @package CGC\Championship
 */

declare(strict_types=1);

namespace CGC\Championship\Infrastructure;

use CGC\Championship\Clock;
use CGC\Championship\Domain\Scheduling\CancellationRules;
use CGC\Championship\Domain\Scheduling\LineupRules;
use WP_Error;

/**
 * Rule 5.5 (late cancellation), Rule 5.15 (suspended matches) and Rules 3.1 to 3.3 (the lineup).
 */
final class ScheduleService {

	/**
	 * A team cancels an arranged match. Under 24 hours before the tee time it is a late cancellation: the match
	 * goes back to scheduling and is flagged for the organiser, who decides whether the team forfeits.
	 *
	 * @param int    $match_id  Match.
	 * @param int    $user_id   WordPress user (captain or second player).
	 * @param string $reason    Why. Required.
	 * @param bool   $emergency The team says it was a valid emergency.
	 * @param int    $tenant_id Tenant.
	 * @return array{late: bool}|WP_Error
	 */
	public static function cancel( int $match_id, int $user_id, string $reason, bool $emergency = false, int $tenant_id = 1 ): array|WP_Error {
		$reason = sanitize_text_field( $reason );
		if ( '' === $reason ) {
			return new WP_Error( 'cgc_reason_needed', __( 'Say why you are cancelling.', 'cgc' ) );
		}
		return MatchTransaction::run(
			$tenant_id,
			static function () use ( $match_id, $user_id, $reason, $emergency, $tenant_id ): array|WP_Error {
				global $wpdb;

				$fixture = self::match_for( $match_id, $user_id, $tenant_id, array( MatchRepository::AGREED ) );
				if ( is_wp_error( $fixture ) ) {
					return $fixture;
				}
				$team = (int) $fixture['acting_team'];
				$tee  = MatchRepository::time( (string) $fixture['scheduled_at'] );
				if ( null === $tee || $tee <= Clock::now() ) {
					return new WP_Error( 'cgc_past_tee_time', __( 'The tee time has passed. Tell the organiser if the match was not played.', 'cgc' ) );
				}
				$late    = CancellationRules::is_late( $tee, Clock::now() );
				$ok      = $wpdb->update(
					Schema::table( 'matches' ),
					array(
						'status'       => MatchRepository::PROPOSING,
						'scheduled_at' => null,
						'course_id'    => null,
						'updated_at'   => Clock::mysql(),
					),
					array(
						'id'        => $match_id,
						'tenant_id' => $tenant_id,
					)
				);
				$payload = array(
					'reason'    => $reason,
					'emergency' => $emergency,
					'late'      => $late,
					'tee_time'  => (string) $fixture['scheduled_at'],
				);
				if ( false === $ok
					|| false === MatchRepository::add_event( $match_id, 'cancelled', $team, $user_id, $payload, $tenant_id )
					|| ( $late && false === MatchRepository::add_event( $match_id, 'late_cancel', $team, $user_id, $payload, $tenant_id ) )
					|| false === AuditLogger::log( $late ? 'match.late_cancel' : 'match.cancel', 'match', $match_id, $reason, array( 'scheduled_at' => $fixture['scheduled_at'] ), $payload, $tenant_id ) ) {
					return MatchTransaction::db_error();
				}
				NotificationService::team(
					MatchRepository::opponent( $fixture, $team ),
					'match.cancelled',
					__( 'Your match was cancelled', 'cgc' ),
					sprintf(
						/* translators: 1: team name, 2: match code, 3: reason. */
						__( '%1$s cancelled the arranged date for match %2$s: %3$s. Propose new dates.', 'cgc' ),
						MatchRepository::team_name( $team ),
						(string) $fixture['code'],
						$reason
					),
					$match_id,
					array(),
					$tenant_id
				);
				do_action( 'cgc_match_changed', $match_id, $tenant_id );
				return array( 'late' => $late );
			}
		);
	}

	/**
	 * Play stopped part-way (weather, light, injury). The hole and score are kept so play resumes from there.
	 *
	 * @param int    $match_id  Match.
	 * @param int    $user_id   WordPress user.
	 * @param int    $hole      Hole play stopped on, 1 to 18.
	 * @param string $score     Score when play stopped, such as "Team A 2 up".
	 * @param int    $tenant_id Tenant.
	 * @return array{resume_by: string}|WP_Error
	 */
	public static function suspend( int $match_id, int $user_id, int $hole, string $score, int $tenant_id = 1 ): array|WP_Error {
		$score = sanitize_text_field( $score );
		if ( $hole < 1 || $hole > 18 || '' === $score ) {
			return new WP_Error( 'cgc_bad_suspension', __( 'Give the hole play stopped on (1 to 18) and the score at that point.', 'cgc' ) );
		}
		return MatchTransaction::run(
			$tenant_id,
			static function () use ( $match_id, $user_id, $hole, $score, $tenant_id ): array|WP_Error {
				global $wpdb;

				$fixture = self::match_for( $match_id, $user_id, $tenant_id, array( MatchRepository::AGREED ) );
				if ( is_wp_error( $fixture ) ) {
					return $fixture;
				}
				$now      = Clock::now();
				$tee_time = MatchRepository::time( (string) $fixture['scheduled_at'] );
				if ( null === $tee_time || $tee_time > $now ) {
					return new WP_Error( 'cgc_not_started', __( 'Play can only be suspended once the tee time has arrived. Cancel the date instead if you cannot play.', 'cgc' ) );
				}
				$resume_by = CancellationRules::resume_by( $now, MatchRepository::time( (string) $fixture['deadline_at'] ) );
				$ok        = $wpdb->update(
					Schema::table( 'matches' ),
					array(
						'status'     => MatchRepository::SUSPENDED,
						'updated_at' => Clock::mysql(),
					),
					array(
						'id'        => $match_id,
						'tenant_id' => $tenant_id,
					)
				);
				$payload   = array(
					'hole'      => $hole,
					'score'     => $score,
					'resume_by' => $resume_by->format( 'Y-m-d H:i:s' ),
				);
				if ( false === $ok
					|| false === MatchRepository::add_event( $match_id, 'suspended', (int) $fixture['acting_team'], $user_id, $payload, $tenant_id )
					|| false === AuditLogger::log( 'match.suspend', 'match', $match_id, 'Play suspended on hole ' . $hole . ': ' . $score, array( 'status' => MatchRepository::AGREED ), $payload, $tenant_id ) ) {
					return MatchTransaction::db_error();
				}
				NotificationService::team(
					MatchRepository::opponent( $fixture, (int) $fixture['acting_team'] ),
					'match.suspended',
					__( 'Your match was suspended', 'cgc' ),
					sprintf(
						/* translators: 1: hole, 2: score, 3: resume deadline (UTC). */
						__( 'Play stopped on hole %1$d (%2$s). It resumes from there, by %3$s UTC at the latest.', 'cgc' ),
						$hole,
						$score,
						$resume_by->format( 'j M Y H:i' )
					),
					$match_id,
					array(),
					$tenant_id
				);
				do_action( 'cgc_match_changed', $match_id, $tenant_id );
				return array( 'resume_by' => $resume_by->format( 'Y-m-d H:i:s' ) );
			}
		);
	}

	/**
	 * The teams resume a suspended match, from the same hole and score.
	 *
	 * @param int $match_id  Match.
	 * @param int $user_id   WordPress user.
	 * @param int $tenant_id Tenant.
	 * @return bool|WP_Error
	 */
	public static function resume( int $match_id, int $user_id, int $tenant_id = 1 ): bool|WP_Error {
		return MatchTransaction::run(
			$tenant_id,
			static function () use ( $match_id, $user_id, $tenant_id ): bool|WP_Error {
				global $wpdb;

				$fixture = self::match_for( $match_id, $user_id, $tenant_id, array( MatchRepository::SUSPENDED ) );
				if ( is_wp_error( $fixture ) ) {
					return $fixture;
				}
				$last = null;
				foreach ( MatchRepository::events( $match_id, 'suspended', $tenant_id ) as $event ) {
					$last = $event;
				}
				$by = null === $last ? null : MatchRepository::time( (string) ( $last['payload']['resume_by'] ?? '' ) );
				if ( null !== $by && $by < Clock::now() ) {
					return new WP_Error( 'cgc_resume_late', __( 'The resume window has passed. The organiser will decide: replay the match or flip a coin.', 'cgc' ) );
				}
				$ok = $wpdb->update(
					Schema::table( 'matches' ),
					array(
						'status'     => MatchRepository::AGREED,
						'updated_at' => Clock::mysql(),
					),
					array(
						'id'        => $match_id,
						'tenant_id' => $tenant_id,
					)
				);
				if ( false === $ok || false === MatchRepository::add_event( $match_id, 'resumed', (int) $fixture['acting_team'], $user_id, array(), $tenant_id ) ) {
					return MatchTransaction::db_error();
				}
				do_action( 'cgc_match_changed', $match_id, $tenant_id );
				return true;
			}
		);
	}

	/**
	 * A team chooses who plays. The captain or the second player must play, and the side must be the full team size.
	 *
	 * @param int             $match_id   Match.
	 * @param int             $user_id    WordPress user (captain or second player).
	 * @param array<int, int> $player_ids Players chosen.
	 * @param int             $tenant_id  Tenant.
	 * @return bool|WP_Error
	 */
	public static function set_lineup( int $match_id, int $user_id, array $player_ids, int $tenant_id = 1 ): bool|WP_Error {
		return MatchTransaction::run(
			$tenant_id,
			static function () use ( $match_id, $user_id, $player_ids, $tenant_id ): bool|WP_Error {
				$fixture = self::match_for( $match_id, $user_id, $tenant_id, MatchRepository::ARRANGING );
				if ( is_wp_error( $fixture ) ) {
					return $fixture;
				}
				$team       = (int) $fixture['acting_team'];
				$roles      = self::roles( $team, $tenant_id );
				$tournament = TeamRepository::get( $team, $tenant_id );
				$tournament = null === $tournament ? null : TournamentRepository::get( (int) $tournament['tournament_id'], $tenant_id );
				$chosen     = array_values( array_unique( array_map( 'intval', $player_ids ) ) );
				$problems   = LineupRules::problems( $roles, $chosen, (int) ( $tournament['team_size'] ?? 2 ) );
				if ( array() !== $problems ) {
					return new WP_Error( 'cgc_bad_lineup', implode( ' ', $problems ) );
				}
				if ( false === MatchRepository::add_event( $match_id, 'lineup', $team, $user_id, array( 'player_ids' => $chosen ), $tenant_id )
					|| false === AuditLogger::log(
						'match.lineup',
						'match',
						$match_id,
						'Lineup chosen by ' . MatchRepository::team_name( $team ) . '.',
						null,
						array(
							'team_id'    => $team,
							'player_ids' => $chosen,
						),
						$tenant_id
					) ) {
					return MatchTransaction::db_error();
				}
				return true;
			}
		);
	}

	/**
	 * The lineup a team chose (the latest one), or an empty list.
	 *
	 * @param int $match_id  Match.
	 * @param int $team_id   Team.
	 * @param int $tenant_id Tenant.
	 * @return list<int>
	 */
	public static function lineup( int $match_id, int $team_id, int $tenant_id = 1 ): array {
		$latest = array();
		foreach ( MatchRepository::events( $match_id, 'lineup', $tenant_id ) as $event ) {
			if ( (int) $event['team_id'] === $team_id ) {
				$latest = array_map( 'intval', (array) ( $event['payload']['player_ids'] ?? array() ) );
			}
		}
		return array_values( $latest );
	}

	/**
	 * Role of each joined member of a team, by player id.
	 *
	 * @param int $team_id   Team.
	 * @param int $tenant_id Tenant.
	 * @return array<int, string>
	 */
	public static function roles( int $team_id, int $tenant_id = 1 ): array {
		$roles = array();
		foreach ( TeamRepository::members( $team_id, true, $tenant_id ) as $member ) {
			if ( (int) $member['player_id'] > 0 ) {
				$roles[ (int) $member['player_id'] ] = (string) $member['role'];
			}
		}
		return $roles;
	}

	/**
	 * The match, when the user is the captain or second player of one of its teams and the status is one of those allowed.
	 *
	 * @param int                $match_id  Match.
	 * @param int                $user_id   User.
	 * @param int                $tenant_id Tenant.
	 * @param array<int, string> $statuses  Statuses that allow the action.
	 * @return array<string, mixed>|WP_Error The match row plus "acting_team".
	 */
	private static function match_for( int $match_id, int $user_id, int $tenant_id, array $statuses ): array|WP_Error {
		$fixture = MatchRepository::get( $match_id, $tenant_id );
		if ( null === $fixture || empty( $fixture['team_a_id'] ) || empty( $fixture['team_b_id'] ) ) {
			return new WP_Error( 'cgc_no_match', __( 'That match does not exist yet.', 'cgc' ) );
		}
		$team = MatchRepository::team_of_user( $fixture, $user_id, true, $tenant_id );
		if ( $team <= 0 ) {
			return new WP_Error( 'cgc_not_your_match', __( 'Only the captain or the second player of one of the two teams can do that.', 'cgc' ) );
		}
		if ( ! in_array( (string) $fixture['status'], $statuses, true ) ) {
			return new WP_Error( 'cgc_wrong_status', __( 'That is not possible at this stage of the match.', 'cgc' ) );
		}
		$fixture['acting_team'] = $team;
		return $fixture;
	}
}
