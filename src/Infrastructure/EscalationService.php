<?php
/**
 * Round opening, escalation of silent opponents and deadline reminders.
 *
 * @package CGC\Championship
 */

declare(strict_types=1);

namespace CGC\Championship\Infrastructure;

use CGC\Championship\Clock;
use CGC\Championship\Domain\Scheduling\Escalation;
use CGC\Championship\Settings;
use WP_Error;

// Table names come from Schema::table(), never from input.
// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared

/**
 * The work of the background jobs (BUILD_BRIEF section 5). Each method is safe to run again: it records an event
 * for what it did and checks for that event first. All times come from CGC\Clock.
 */
final class EscalationService {

	/**
	 * Opens the fixtures of a round whose time has come: records that each match is active and tells both teams.
	 *
	 * @param int $round_id  Round.
	 * @param int $tenant_id Tenant.
	 * @return int Matches activated.
	 */
	public static function open_round( int $round_id, int $tenant_id = 1 ): int {
		global $wpdb;

		$rounds = Schema::table( 'rounds' );
		$round  = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$rounds} WHERE id = %d AND tenant_id = %d", $round_id, $tenant_id ), ARRAY_A );
		$opens  = is_array( $round ) ? MatchRepository::time( (string) $round['opens_at'] ) : null;
		if ( null === $opens || $opens > Clock::now() ) {
			return 0;
		}
		$matches = Schema::table( 'matches' );
		$ids     = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT id FROM {$matches} WHERE group_id = %d AND bracket = %s AND round_no = %d AND tenant_id = %d AND status = %s AND team_a_id IS NOT NULL AND team_b_id IS NOT NULL",
				(int) $round['group_id'],
				(string) $round['bracket'],
				(int) $round['round_no'],
				$tenant_id,
				MatchRepository::OPEN
			)
		);
		$done    = 0;
		foreach ( is_array( $ids ) ? $ids : array() as $id ) {
			$result = MatchTransaction::run(
				$tenant_id,
				static function () use ( $id, $round, $tenant_id ): bool|WP_Error {
					$fixture = MatchRepository::get( (int) $id, $tenant_id );
					if ( null === $fixture || MatchRepository::OPEN !== $fixture['status'] ) {
						return false;
					}
					return self::activate( $fixture, (string) $round['opens_at'], $tenant_id );
				}
			);
			if ( true === $result ) {
				++$done;
			}
		}
		return $done;
	}

	/**
	 * Records that a match is active (its round is open and both teams are known) and tells both teams. Does nothing
	 * when that was already recorded. Runs inside a MatchTransaction. The opening job calls it, and so does the first
	 * proposal, so a team that proposes before the job runs does not skip the notice or the 48-hour clock.
	 *
	 * @param array<string, mixed> $fixture   Match row.
	 * @param string               $at        When the match became active (UTC database time).
	 * @param int                  $tenant_id Tenant.
	 * @return bool|WP_Error True when it was activated now, false when it already was.
	 */
	public static function activate( array $fixture, string $at, int $tenant_id = 1 ): bool|WP_Error {
		$id = (int) $fixture['id'];
		if ( array() !== MatchRepository::events( $id, 'activated', $tenant_id ) ) {
			return false;
		}
		if ( false === MatchRepository::add_event( $id, 'activated', 0, 0, array( 'at' => $at ), $tenant_id ) ) {
			return MatchTransaction::db_error();
		}
		foreach ( array( (int) $fixture['team_a_id'], (int) $fixture['team_b_id'] ) as $team ) {
			NotificationService::team(
				$team,
				'match.round_open',
				__( 'Your round is open', 'cgc' ),
				sprintf(
					/* translators: 1: match code, 2: opponent, 3: deadline (UTC). */
					__( 'Match %1$s against %2$s must be played by %3$s UTC. Propose at least 3 dates, 2 on separate weekends.', 'cgc' ),
					(string) $fixture['code'],
					MatchRepository::team_name( MatchRepository::opponent( $fixture, $team ) ),
					(string) $fixture['deadline_at']
				),
				$id,
				array(),
				$tenant_id
			);
		}
		do_action( 'cgc_match_changed', $id, $tenant_id );
		return true;
	}

	/**
	 * Runs the escalation steps that are due for a match nobody has answered: step 1 a reminder, step 2 a
	 * call or text nudge with the phone number, step 3 a flag for the organiser. Each step is due one escalation
	 * period (default 48 hours) after the last proposal, or after the match opened.
	 *
	 * @param int $match_id  Match.
	 * @param int $tenant_id Tenant.
	 * @return list<int> The steps that ran.
	 */
	public static function escalate( int $match_id, int $tenant_id = 1 ): array {
		// A cheap read first: the sweeper asks about every waiting match, and most have nothing due.
		$next = self::next_step_due( $match_id, $tenant_id );
		if ( null === $next || $next > Clock::now() ) {
			return array();
		}
		$ran = MatchTransaction::run(
			$tenant_id,
			static function () use ( $match_id, $tenant_id ): array|WP_Error {
				$fixture = MatchRepository::get( $match_id, $tenant_id );
				if ( null === $fixture || ! in_array( (string) $fixture['status'], array( MatchRepository::OPEN, MatchRepository::PROPOSING ), true ) || empty( $fixture['team_a_id'] ) || empty( $fixture['team_b_id'] ) ) {
					return array();
				}
				$base = self::base( $match_id, $tenant_id );
				if ( null === $base ) {
					return array();
				}
				$key  = $base->format( 'Y-m-d H:i:s' );
				$done = 0;
				foreach ( MatchRepository::events( $match_id, 'escalation', $tenant_id ) as $event ) {
					if ( ( $event['payload']['base'] ?? '' ) === $key ) {
						$done = max( $done, (int) ( $event['payload']['step'] ?? 0 ) );
					}
				}
				$steps = Escalation::steps_due( $base, Clock::now(), (int) Settings::get( 'escalation_hours', 48 ), $done );
				foreach ( $steps as $step ) {
					if ( false === MatchRepository::add_event(
						$match_id,
						'escalation',
						0,
						0,
						array(
							'base' => $key,
							'step' => $step,
						),
						$tenant_id
					) ) {
						return MatchTransaction::db_error();
					}
					self::notify_step( $fixture, $step, $tenant_id );
					if ( Escalation::STEP_ADMIN === $step ) {
						AuditLogger::log( 'match.escalated', 'match', $match_id, 'No answer after three escalation steps: flagged for the organiser.', null, array( 'base' => $key ), $tenant_id );
					}
				}
				if ( array() !== $steps ) {
					do_action( 'cgc_match_changed', $match_id, $tenant_id );
				}
				return $steps;
			}
		);
		return is_wp_error( $ran ) ? array() : array_values( $ran );
	}

	/**
	 * When the next escalation step of a match is due, or null when none is.
	 *
	 * @param int $match_id  Match.
	 * @param int $tenant_id Tenant.
	 */
	public static function next_step_due( int $match_id, int $tenant_id = 1 ): ?\DateTimeImmutable {
		$fixture = MatchRepository::get( $match_id, $tenant_id );
		$base    = null === $fixture || ! in_array( (string) $fixture['status'], array( MatchRepository::OPEN, MatchRepository::PROPOSING ), true ) ? null : self::base( $match_id, $tenant_id );
		if ( null === $base ) {
			return null;
		}
		$key  = $base->format( 'Y-m-d H:i:s' );
		$done = 0;
		foreach ( MatchRepository::events( $match_id, 'escalation', $tenant_id ) as $event ) {
			if ( ( $event['payload']['base'] ?? '' ) === $key ) {
				$done = max( $done, (int) ( $event['payload']['step'] ?? 0 ) );
			}
		}
		return $done >= Escalation::LAST_STEP ? null : Escalation::due_at( $base, $done + 1, (int) Settings::get( 'escalation_hours', 48 ) );
	}

	/**
	 * Sends the deadline reminders that are due (14 days, 72 hours and 24 hours before), once each.
	 *
	 * @param int $match_id  Match.
	 * @param int $tenant_id Tenant.
	 * @return list<string> The reminders sent.
	 */
	public static function remind( int $match_id, int $tenant_id = 1 ): array {
		if ( array() === self::reminders_pending( $match_id, $tenant_id ) ) {
			return array();
		}
		$sent = MatchTransaction::run(
			$tenant_id,
			static function () use ( $match_id, $tenant_id ): array|WP_Error {
				$fixture  = MatchRepository::get( $match_id, $tenant_id );
				$deadline = null === $fixture ? null : MatchRepository::time( (string) $fixture['deadline_at'] );
				if ( null === $fixture || null === $deadline || ! in_array( (string) $fixture['status'], MatchRepository::ARRANGING, true ) || empty( $fixture['team_a_id'] ) || empty( $fixture['team_b_id'] ) ) {
					return array();
				}
				$already = self::reminders_sent( $match_id, (string) $fixture['deadline_at'], $tenant_id );
				$due     = Escalation::reminders_due( $deadline, Clock::now(), $already );
				foreach ( $due as $offset ) {
					if ( false === MatchRepository::add_event(
						$match_id,
						'reminder',
						0,
						0,
						array(
							'offset'   => $offset,
							'deadline' => (string) $fixture['deadline_at'],
						),
						$tenant_id
					) ) {
						return MatchTransaction::db_error();
					}
					$text = array(
						'14d' => __( '14 days', 'cgc' ),
						'72h' => __( '72 hours', 'cgc' ),
						'24h' => __( '24 hours', 'cgc' ),
					);
					foreach ( array( (int) $fixture['team_a_id'], (int) $fixture['team_b_id'] ) as $team ) {
						NotificationService::team(
							$team,
							'match.reminder',
							__( 'Match deadline reminder', 'cgc' ),
							sprintf(
								/* translators: 1: match code, 2: time left, 3: deadline (UTC). */
								__( 'Match %1$s has %2$s left. It must be played by %3$s UTC or it can be forfeited.', 'cgc' ),
								(string) $fixture['code'],
								$text[ $offset ] ?? $offset,
								(string) $fixture['deadline_at']
							),
							$match_id,
							array(),
							$tenant_id
						);
					}
				}
				return $due;
			}
		);
		return is_wp_error( $sent ) ? array() : array_values( $sent );
	}

	/**
	 * Reminders that are due and not yet sent (a read only; the sending re-checks under the lock).
	 *
	 * @param int $match_id  Match.
	 * @param int $tenant_id Tenant.
	 * @return array<int, string>
	 */
	private static function reminders_pending( int $match_id, int $tenant_id ): array {
		$fixture  = MatchRepository::get( $match_id, $tenant_id );
		$deadline = null === $fixture ? null : MatchRepository::time( (string) $fixture['deadline_at'] );
		if ( null === $fixture || null === $deadline || ! in_array( (string) $fixture['status'], MatchRepository::ARRANGING, true ) ) {
			return array();
		}
		return Escalation::reminders_due( $deadline, Clock::now(), self::reminders_sent( $match_id, (string) $fixture['deadline_at'], $tenant_id ) );
	}

	/**
	 * Reminders already sent for the match's current deadline. A replay or an extension gives a new deadline, which
	 * gets its own reminders.
	 *
	 * @param int    $match_id  Match.
	 * @param string $deadline  The match's deadline (UTC database time).
	 * @param int    $tenant_id Tenant.
	 * @return array<int, string> Offsets such as 14d.
	 */
	private static function reminders_sent( int $match_id, string $deadline, int $tenant_id ): array {
		$sent = array();
		foreach ( MatchRepository::events( $match_id, 'reminder', $tenant_id ) as $event ) {
			// Reminders recorded before the deadline was kept with them count for the deadline they were sent for.
			if ( ( $event['payload']['deadline'] ?? $deadline ) === $deadline ) {
				$sent[] = (string) ( $event['payload']['offset'] ?? '' );
			}
		}
		return $sent;
	}

	/**
	 * Start of the silence: the latest of when the match was drawn, when its round opened and the last proposal. Nobody
	 * can propose before the round opens, so nobody is silent until then.
	 *
	 * @param int $match_id  Match.
	 * @param int $tenant_id Tenant.
	 */
	public static function base( int $match_id, int $tenant_id = 1 ): ?\DateTimeImmutable {
		$base = null;
		foreach ( MatchRepository::events( $match_id, 'activated', $tenant_id ) as $event ) {
			$at   = MatchRepository::time( (string) ( $event['payload']['at'] ?? '' ) );
			$base = null !== $at && ( null === $base || $at > $base ) ? $at : $base;
		}
		$fixture = null === $base ? null : MatchRepository::get( $match_id, $tenant_id );
		$opens   = null === $fixture ? null : MatchRepository::opens_at( $fixture, $tenant_id );
		if ( null !== $base && null !== $opens && $opens > $base ) {
			$base = $opens;
		}
		$proposed = MatchRepository::time( ProposalService::last_proposed_at( $match_id, $tenant_id ) );
		if ( null !== $proposed && ( null === $base || $proposed > $base ) ) {
			$base = $proposed;
		}
		return $base;
	}

	/**
	 * Sends one escalation step to the team that has to answer (both teams when nobody proposed yet).
	 *
	 * @param array<string, mixed> $fixture     Match row.
	 * @param int                  $step      1 to 3.
	 * @param int                  $tenant_id Tenant.
	 */
	private static function notify_step( array $fixture, int $step, int $tenant_id ): void {
		global $wpdb;

		$waiting = array( (int) $fixture['team_a_id'], (int) $fixture['team_b_id'] );
		$table   = Schema::table( 'match_proposals' );
		$open    = $wpdb->get_var( $wpdb->prepare( "SELECT team_id FROM {$table} WHERE match_id = %d AND tenant_id = %d AND status = 'open' ORDER BY id DESC LIMIT 1", (int) $fixture['id'], $tenant_id ) );
		if ( null !== $open ) {
			$waiting = array( MatchRepository::opponent( $fixture, (int) $open ) );
		}
		foreach ( $waiting as $team ) {
			$other = MatchRepository::opponent( $fixture, $team );
			if ( Escalation::STEP_REMINDER === $step ) {
				$subject = __( 'Your opponent is waiting to hear from you', 'cgc' );
				$message = sprintf(
					/* translators: 1: match code, 2: opponent. */
					__( 'Match %1$s against %2$s still has no agreed date. Reply in the match chat or propose dates.', 'cgc' ),
					(string) $fixture['code'],
					MatchRepository::team_name( $other )
				);
			} elseif ( Escalation::STEP_CALL === $step ) {
				$subject = __( 'Call or text your opponent', 'cgc' );
				$message = sprintf(
					/* translators: 1: match code, 2: opponent, 3: their contact. */
					__( 'Match %1$s still has no agreed date. Please call or text %2$s: %3$s', 'cgc' ),
					(string) $fixture['code'],
					MatchRepository::team_name( $other ),
					self::contact( $other, $tenant_id )
				);
			} else {
				$subject = __( 'Support has been told about your match', 'cgc' );
				$message = sprintf(
					/* translators: %s: match code. */
					__( 'Match %s still has no agreed date after three reminders. The organiser has been told and may step in. A match nobody arranges can be forfeited.', 'cgc' ),
					(string) $fixture['code']
				);
			}
			NotificationService::team( $team, 'match.escalation_' . $step, $subject, $message, (int) $fixture['id'], array( 'step' => $step ), $tenant_id );
		}
	}

	/**
	 * The captain's name and phone, shown to the opponent from step 2 (the T&Cs share contact details for scheduling).
	 *
	 * @param int $team_id   Team.
	 * @param int $tenant_id Tenant.
	 */
	private static function contact( int $team_id, int $tenant_id ): string {
		$captain = null;
		foreach ( TeamRepository::members( $team_id, true, $tenant_id ) as $member ) {
			if ( 'captain' === (string) $member['role'] ) {
				$captain = PlayerRepository::get( (int) $member['player_id'], $tenant_id );
				break;
			}
		}
		if ( null === $captain ) {
			return '';
		}
		$phone = trim( (string) ( $captain['phone'] ?? '' ) );
		return (string) $captain['display_name'] . ( '' === $phone ? '' : ', ' . $phone );
	}
}
