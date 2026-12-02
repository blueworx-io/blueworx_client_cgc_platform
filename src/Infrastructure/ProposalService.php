<?php
/**
 * Date proposals: propose, accept, counter, decline, and the history.
 *
 * @package CGC\Championship
 */

declare(strict_types=1);

namespace CGC\Championship\Infrastructure;

use CGC\Championship\Clock;
use CGC\Championship\Domain\Scheduling\ProposalRules;
use DateTimeImmutable;
use DateTimeZone;
use WP_Error;

// Table names come from Schema::table(), never from input.
// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared

/**
 * Rule 5.4: each team proposes at least 3 dates, 2 on separate weekends. The home team picks the course
 * (its own, or a neutral course by agreement). The other team can accept a date, counter with its own
 * proposal, or decline. Every proposal stays in the history (FACEIT pattern).
 */
final class ProposalService {

	public const OPEN      = 'open';
	public const ACCEPTED  = 'accepted';
	public const COUNTERED = 'countered';
	public const DECLINED  = 'declined';
	public const EXPIRED   = 'expired';

	/**
	 * A team proposes dates. When the other team has an open proposal this is a counter and the old one is closed.
	 *
	 * @param int                $match_id  Match.
	 * @param int                $user_id   WordPress user making the proposal.
	 * @param array<int, string> $slots     Dates and times as typed ("Y-m-d H:i", the site's time zone).
	 * @param int                $course_id Course. Required from the home team, ignored from the other team.
	 * @param int                $tenant_id Tenant.
	 * @return int|WP_Error New proposal id.
	 */
	public static function propose( int $match_id, int $user_id, array $slots, int $course_id = 0, int $tenant_id = 1 ): int|WP_Error {
		return MatchTransaction::run(
			$tenant_id,
			static function () use ( $match_id, $user_id, $slots, $course_id, $tenant_id ): int|WP_Error {
				global $wpdb;

				$fixture = self::open_match( $match_id, $user_id, $tenant_id );
				if ( is_wp_error( $fixture ) ) {
					return $fixture;
				}
				$team    = (int) $fixture['acting_team'];
				$is_home = MatchRepository::home_team( $fixture ) === $team;
				if ( $is_home ) {
					if ( null === CourseRepository::get_course( $course_id, $tenant_id ) ) {
						return new WP_Error( 'cgc_course_needed', __( 'The home team picks the course. Choose one.', 'cgc' ) );
					}
				} else {
					$course_id = 0;
				}

				$zone  = wp_timezone();
				$times = array();
				foreach ( $slots as $text ) {
					$text = trim( (string) $text );
					if ( '' === $text ) {
						continue;
					}
					$parsed = ProposalRules::parse( $text, $zone );
					if ( null === $parsed ) {
						return new WP_Error( 'cgc_bad_date', __( 'One of the dates is not a real date and time.', 'cgc' ) );
					}
					$times[] = $parsed;
				}
				$window   = MatchRepository::window( $fixture, $tenant_id );
				$earliest = Clock::now();
				$opens    = MatchRepository::time( $window['opens_at'] );
				if ( null !== $opens && $opens > $earliest ) {
					$earliest = $opens;
				}
				$problems = ProposalRules::problems( $times, $earliest, MatchRepository::time( (string) $fixture['deadline_at'] ) );
				if ( array() !== $problems ) {
					return new WP_Error( 'cgc_bad_proposal', implode( ' ', $problems ) );
				}

				$utc = new DateTimeZone( 'UTC' );
				usort( $times, static fn( DateTimeImmutable $a, DateTimeImmutable $b ): int => $a <=> $b );
				$stored = array();
				foreach ( $times as $time ) {
					$stored[ $time->getTimestamp() ] = $time->setTimezone( $utc )->format( 'Y-m-d H:i:s' );
				}

				$table = Schema::table( 'match_proposals' );
				$now   = Clock::mysql();
				// Whatever is open is closed: the other team's proposal is countered, this team's own is replaced.
				$open_rows = self::rows( $match_id, $tenant_id, self::OPEN );
				foreach ( $open_rows as $row ) {
					$status = (int) $row['team_id'] === $team ? self::EXPIRED : self::COUNTERED;
					if ( false === $wpdb->update(
						$table,
						array(
							'status'       => $status,
							'responded_at' => $now,
							'updated_at'   => $now,
						),
						array(
							'id'        => (int) $row['id'],
							'tenant_id' => $tenant_id,
						)
					) ) {
						return MatchTransaction::db_error();
					}
				}
				$ok = $wpdb->insert(
					$table,
					MatchRepository::base_row( $tenant_id ) + array(
						'match_id'   => $match_id,
						'team_id'    => $team,
						'slots_json' => (string) wp_json_encode( array_values( $stored ) ),
						'course_id'  => $course_id > 0 ? $course_id : null,
						'status'     => self::OPEN,
					)
				);
				if ( false === $ok ) {
					return MatchTransaction::db_error();
				}
				$proposal_id = (int) $wpdb->insert_id;
				if ( false === $wpdb->update(
					Schema::table( 'matches' ),
					array(
						'status'     => MatchRepository::PROPOSING,
						'updated_at' => $now,
					),
					array(
						'id'        => $match_id,
						'tenant_id' => $tenant_id,
					)
				) ) {
					return MatchTransaction::db_error();
				}
				NotificationService::team(
					MatchRepository::opponent( $fixture, $team ),
					'match.proposal',
					__( 'New dates proposed for your match', 'cgc' ),
					sprintf(
						/* translators: 1: team name, 2: match code. */
						__( '%1$s proposed dates for match %2$s. Accept one, counter with your own dates, or decline.', 'cgc' ),
						MatchRepository::team_name( $team ),
						(string) $fixture['code']
					),
					$match_id,
					array(),
					$tenant_id
				);
				do_action( 'cgc_match_changed', $match_id, $tenant_id );
				return $proposal_id;
			}
		);
	}

	/**
	 * The other team accepts one date of an open proposal. That fixes the date and the course.
	 *
	 * @param int $match_id    Match.
	 * @param int $user_id     WordPress user accepting.
	 * @param int $proposal_id Proposal.
	 * @param int $slot_index  Which date (0 for the first).
	 * @param int $course_id   Course, when the proposal came from the away team (the home team picks it).
	 * @param int $tenant_id   Tenant.
	 * @return array{scheduled_at: string, course_id: int}|WP_Error
	 */
	public static function accept( int $match_id, int $user_id, int $proposal_id, int $slot_index, int $course_id = 0, int $tenant_id = 1 ): array|WP_Error {
		return MatchTransaction::run(
			$tenant_id,
			static function () use ( $match_id, $user_id, $proposal_id, $slot_index, $course_id, $tenant_id ): array|WP_Error {
				global $wpdb;

				$fixture = self::open_match( $match_id, $user_id, $tenant_id );
				if ( is_wp_error( $fixture ) ) {
					return $fixture;
				}
				$team     = (int) $fixture['acting_team'];
				$proposal = self::open_proposal( $match_id, $proposal_id, $team, $tenant_id );
				if ( is_wp_error( $proposal ) ) {
					return $proposal;
				}
				$slots = json_decode( (string) $proposal['slots_json'], true );
				$slots = is_array( $slots ) ? array_values( $slots ) : array();
				if ( ! isset( $slots[ $slot_index ] ) ) {
					return new WP_Error( 'cgc_no_slot', __( 'Choose one of the proposed dates.', 'cgc' ) );
				}
				$when = MatchRepository::time( (string) $slots[ $slot_index ] );
				if ( null === $when || $when < Clock::now() ) {
					return new WP_Error( 'cgc_slot_past', __( 'That date has passed. Counter with new dates.', 'cgc' ) );
				}
				$course = (int) ( $proposal['course_id'] ?? 0 );
				if ( $course <= 0 ) {
					// The away team proposed, so the home team (the one accepting) picks the course.
					$course = $course_id;
					if ( null === CourseRepository::get_course( $course, $tenant_id ) ) {
						return new WP_Error( 'cgc_course_needed', __( 'The home team picks the course. Choose one.', 'cgc' ) );
					}
				}

				$now = Clock::mysql();
				foreach ( self::rows( $match_id, $tenant_id, self::OPEN ) as $row ) {
					$status = (int) $row['id'] === $proposal_id ? self::ACCEPTED : self::EXPIRED;
					if ( false === $wpdb->update(
						Schema::table( 'match_proposals' ),
						array(
							'status'       => $status,
							'responded_at' => $now,
							'updated_at'   => $now,
						),
						array(
							'id'        => (int) $row['id'],
							'tenant_id' => $tenant_id,
						)
					) ) {
						return MatchTransaction::db_error();
					}
				}
				if ( false === $wpdb->update(
					Schema::table( 'matches' ),
					array(
						'status'       => MatchRepository::AGREED,
						'scheduled_at' => $when->format( 'Y-m-d H:i:s' ),
						'course_id'    => $course,
						'updated_at'   => $now,
					),
					array(
						'id'        => $match_id,
						'tenant_id' => $tenant_id,
					)
				) || false === MatchRepository::add_event(
					$match_id,
					'accepted',
					$team,
					$user_id,
					array(
						'proposal_id' => $proposal_id,
						'slot'        => $when->format( 'Y-m-d H:i:s' ),
					),
					$tenant_id
				) ) {
					return MatchTransaction::db_error();
				}
				foreach ( array( (int) $fixture['team_a_id'], (int) $fixture['team_b_id'] ) as $notify ) {
					NotificationService::team(
						$notify,
						'match.agreed',
						__( 'Your match is arranged', 'cgc' ),
						sprintf(
							/* translators: 1: match code, 2: date and time (UTC), 3: course name. */
							__( 'Match %1$s will be played on %2$s UTC at %3$s.', 'cgc' ),
							(string) $fixture['code'],
							$when->format( 'j M Y H:i' ),
							(string) ( CourseRepository::get_course( $course, $tenant_id )['name'] ?? '' )
						),
						$match_id,
						array(),
						$tenant_id
					);
				}
				do_action( 'cgc_match_changed', $match_id, $tenant_id );
				return array(
					'scheduled_at' => $when->format( 'Y-m-d H:i:s' ),
					'course_id'    => $course,
				);
			}
		);
	}

	/**
	 * The other team declines an open proposal (the dates do not work and it has none to offer yet).
	 *
	 * @param int    $match_id    Match.
	 * @param int    $user_id     WordPress user declining.
	 * @param int    $proposal_id Proposal.
	 * @param string $reason      Why. Shown to the other team.
	 * @param int    $tenant_id   Tenant.
	 * @return bool|WP_Error
	 */
	public static function decline( int $match_id, int $user_id, int $proposal_id, string $reason, int $tenant_id = 1 ): bool|WP_Error {
		return MatchTransaction::run(
			$tenant_id,
			static function () use ( $match_id, $user_id, $proposal_id, $reason, $tenant_id ): bool|WP_Error {
				global $wpdb;

				$reason  = sanitize_text_field( $reason );
				$fixture = self::open_match( $match_id, $user_id, $tenant_id );
				if ( is_wp_error( $fixture ) ) {
					return $fixture;
				}
				$team     = (int) $fixture['acting_team'];
				$proposal = self::open_proposal( $match_id, $proposal_id, $team, $tenant_id );
				if ( is_wp_error( $proposal ) ) {
					return $proposal;
				}
				if ( '' === $reason ) {
					return new WP_Error( 'cgc_reason_needed', __( 'Say why the dates do not work, so the other team can offer better ones.', 'cgc' ) );
				}
				$now = Clock::mysql();
				if ( false === $wpdb->update(
					Schema::table( 'match_proposals' ),
					array(
						'status'       => self::DECLINED,
						'responded_at' => $now,
						'updated_at'   => $now,
					),
					array(
						'id'        => $proposal_id,
						'tenant_id' => $tenant_id,
					)
				) || false === MatchRepository::add_event(
					$match_id,
					'declined',
					$team,
					$user_id,
					array(
						'proposal_id' => $proposal_id,
						'reason'      => $reason,
					),
					$tenant_id
				) ) {
					return MatchTransaction::db_error();
				}
				NotificationService::team(
					(int) $proposal['team_id'],
					'match.declined',
					__( 'Your proposed dates were declined', 'cgc' ),
					sprintf(
						/* translators: 1: team name, 2: reason. */
						__( '%1$s declined your dates: %2$s. Propose new dates.', 'cgc' ),
						MatchRepository::team_name( $team ),
						$reason
					),
					$match_id,
					array(),
					$tenant_id
				);
				do_action( 'cgc_match_changed', $match_id, $tenant_id );
				return true;
			}
		);
	}

	/**
	 * Every proposal of a match, oldest first, with the dates decoded.
	 *
	 * @param int $match_id  Match.
	 * @param int $tenant_id Tenant.
	 * @return list<array<string, mixed>> Rows with "slots" (list of UTC times) and "team_name".
	 */
	public static function history( int $match_id, int $tenant_id = 1 ): array {
		$out = array();
		foreach ( self::rows( $match_id, $tenant_id ) as $row ) {
			$slots            = json_decode( (string) $row['slots_json'], true );
			$row['slots']     = is_array( $slots ) ? array_values( $slots ) : array();
			$row['team_name'] = MatchRepository::team_name( (int) $row['team_id'] );
			$out[]            = $row;
		}
		return $out;
	}

	/**
	 * Teams that engaged: they proposed dates (every stored proposal passed the rules) or accepted a date.
	 *
	 * @param int $match_id  Match.
	 * @param int $tenant_id Tenant.
	 * @return array<int, true> Team id => true.
	 */
	public static function engaged( int $match_id, int $tenant_id = 1 ): array {
		$engaged = array();
		foreach ( self::rows( $match_id, $tenant_id ) as $row ) {
			$engaged[ (int) $row['team_id'] ] = true;
		}
		foreach ( MatchRepository::events( $match_id, 'accepted', $tenant_id ) as $event ) {
			if ( (int) $event['team_id'] > 0 ) {
				$engaged[ (int) $event['team_id'] ] = true;
			}
		}
		return $engaged;
	}

	/**
	 * Time of the last proposal, or null when there is none.
	 *
	 * @param int $match_id  Match.
	 * @param int $tenant_id Tenant.
	 */
	public static function last_proposed_at( int $match_id, int $tenant_id = 1 ): ?string {
		$last = null;
		foreach ( self::rows( $match_id, $tenant_id ) as $row ) {
			$last = (string) $row['created_at'];
		}
		return $last;
	}

	/**
	 * Proposal rows of a match, oldest first.
	 *
	 * @param int    $match_id  Match.
	 * @param int    $tenant_id Tenant.
	 * @param string $status    Only this status, or empty for all.
	 * @return list<array<string, mixed>>
	 */
	private static function rows( int $match_id, int $tenant_id, string $status = '' ): array {
		global $wpdb;

		$table = Schema::table( 'match_proposals' );
		$sql   = "SELECT * FROM {$table} WHERE match_id = %d AND tenant_id = %d" . ( '' === $status ? '' : ' AND status = %s' ) . ' ORDER BY id ASC';
		$args  = '' === $status ? array( $match_id, $tenant_id ) : array( $match_id, $tenant_id, $status );
		$rows  = $wpdb->get_results( $wpdb->prepare( $sql, $args ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Built from fixed text above.
		return is_array( $rows ) ? array_values( $rows ) : array();
	}

	/**
	 * The match, when it is open for proposals and the user is the captain or second player of one of its teams.
	 *
	 * @param int $match_id  Match.
	 * @param int $user_id   User.
	 * @param int $tenant_id Tenant.
	 * @return array<string, mixed>|WP_Error The match row plus "acting_team".
	 */
	private static function open_match( int $match_id, int $user_id, int $tenant_id ): array|WP_Error {
		$fixture = MatchRepository::get( $match_id, $tenant_id );
		if ( null === $fixture || empty( $fixture['team_a_id'] ) || empty( $fixture['team_b_id'] ) ) {
			return new WP_Error( 'cgc_no_match', __( 'That match does not exist yet.', 'cgc' ) );
		}
		$team = MatchRepository::team_of_user( $fixture, $user_id, true, $tenant_id );
		if ( $team <= 0 ) {
			return new WP_Error( 'cgc_not_your_match', __( 'Only the captain or the second player of one of the two teams can arrange this match.', 'cgc' ) );
		}
		if ( ! in_array( (string) $fixture['status'], array( MatchRepository::OPEN, MatchRepository::PROPOSING ), true ) ) {
			return new WP_Error( 'cgc_not_arranging', __( 'This match is not waiting for dates.', 'cgc' ) );
		}
		// Dates can be proposed once the round has opened, so the opening job (and the 48-hour clock) starts from the same moment for everyone.
		$opens = MatchRepository::time( MatchRepository::window( $fixture, $tenant_id )['opens_at'] );
		if ( null !== $opens && $opens > Clock::now() ) {
			return new WP_Error( 'cgc_round_not_open', __( 'This round has not opened yet. You can propose dates once it does.', 'cgc' ) );
		}
		// A team that proposes before the opening job has run activates the match itself (once), so the notice and the 48-hour clock are not skipped.
		if ( MatchRepository::OPEN === (string) $fixture['status'] ) {
			$activated = EscalationService::activate( $fixture, null !== $opens ? $opens->format( 'Y-m-d H:i:s' ) : Clock::mysql(), $tenant_id );
			if ( is_wp_error( $activated ) ) {
				return $activated;
			}
		}
		$fixture['acting_team'] = $team;
		return $fixture;
	}

	/**
	 * An open proposal from the other team.
	 *
	 * @param int $match_id    Match.
	 * @param int $proposal_id Proposal.
	 * @param int $team        Team responding.
	 * @param int $tenant_id   Tenant.
	 * @return array<string, mixed>|WP_Error
	 */
	private static function open_proposal( int $match_id, int $proposal_id, int $team, int $tenant_id ): array|WP_Error {
		foreach ( self::rows( $match_id, $tenant_id, self::OPEN ) as $row ) {
			if ( (int) $row['id'] === $proposal_id ) {
				if ( (int) $row['team_id'] === $team ) {
					return new WP_Error( 'cgc_own_proposal', __( 'You cannot respond to your own proposal. Wait for the other team, or propose new dates.', 'cgc' ) );
				}
				return $row;
			}
		}
		return new WP_Error( 'cgc_proposal_closed', __( 'That proposal is no longer open. Reload the page to see the latest one.', 'cgc' ) );
	}
}
