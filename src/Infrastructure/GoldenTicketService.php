<?php
/**
 * Golden Tickets: the draw, the organiser's venue, the answer, expiry and reassigning.
 *
 * @package CGC\Championship
 */

declare(strict_types=1);

namespace CGC\Championship\Infrastructure;

use CGC\Championship\Clock;
use CGC\Championship\DemoMode;
use CGC\Championship\Domain\Championship\ChampionshipTemplate;
use CGC\Championship\Domain\Finals\GoldenTicketDraw;
use CGC\Championship\Domain\Finals\QualificationRules;
use CGC\Championship\Settings;
use DateInterval;
use WP_Error;

// Table names come from Schema::table(), never from input.
// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared

/**
 * BUILD_BRIEF section 2, Golden Tickets. Four tickets are drawn from the UK, Ireland and Europe teams that paid before
 * the cut-off; the seed is stored and the whole eligible list is stored in drawn order, so the draw repeats exactly and a
 * reassigned ticket goes to the next team in that order. The organiser assigns each ticket's Regional Final. A winner has 7
 * days (a setting) to answer; a ticket nobody answers expires and is reassigned. Seb's answers: a ticket is not passed down
 * when its holder qualifies by playing (playing overrides it and the ticket stays as the automatic backup).
 */
final class GoldenTicketService {

	public const OFFERED  = 'offered';
	public const ACCEPTED = 'accepted';
	public const DECLINED = 'declined';
	public const EXPIRED  = 'expired';

	/**
	 * Hooks the expiry check to the 15-minute sweeper.
	 */
	public static function register(): void {
		add_action( 'cgc_sweeper', array( self::class, 'sweep' ) );
	}

	/**
	 * The cut-off as a UTC database time: the saved one, else 23:59 on 8 April of the season (Europe/London).
	 *
	 * @param int $tournament_id Tournament.
	 * @param int $tenant_id     Tenant.
	 */
	public static function cutoff( int $tournament_id, int $tenant_id = 1 ): string {
		$row = TournamentRepository::get( $tournament_id, $tenant_id );
		if ( null !== $row && ! empty( $row['golden_ticket_cutoff_at'] ) ) {
			return (string) $row['golden_ticket_cutoff_at'];
		}
		$year = null === $row ? (int) gmdate( 'Y' ) : (int) $row['season_year'];
		return ChampionshipTemplate::utc( sprintf( '%04d-04-08', $year ), true );
	}

	/**
	 * Saves the cut-off (the last day on which a paid team is eligible, 23:59 Europe/London).
	 *
	 * @param int    $tournament_id Tournament.
	 * @param string $date          Y-m-d.
	 * @param int    $tenant_id     Tenant.
	 * @return bool|WP_Error
	 */
	public static function set_cutoff( int $tournament_id, string $date, int $tenant_id = 1 ): bool|WP_Error {
		global $wpdb;

		if ( 1 !== preg_match( '/^\d{4}-\d{2}-\d{2}$/', $date ) || false === strtotime( $date ) ) {
			return new WP_Error( 'cgc_bad_date', __( 'Use a date such as 2027-04-08.', 'cgc' ) );
		}
		if ( null !== self::draw_for( $tournament_id, $tenant_id ) ) {
			return new WP_Error( 'cgc_draw_done', __( 'The draw has been made, so the cut-off can no longer change.', 'cgc' ) );
		}
		$before = self::cutoff( $tournament_id, $tenant_id );
		$after  = ChampionshipTemplate::utc( $date, true );
		return MatchTransaction::run(
			$tenant_id,
			static function () use ( $wpdb, $tournament_id, $before, $after, $tenant_id ): bool|WP_Error {
				if ( false === $wpdb->update(
					Schema::table( 'tournaments' ),
					array(
						'golden_ticket_cutoff_at' => $after,
						'updated_at'              => Clock::mysql(),
					),
					array(
						'id'        => $tournament_id,
						'tenant_id' => $tenant_id,
					)
				) ) {
					return MatchTransaction::db_error();
				}
				return false === AuditLogger::log( 'golden_ticket.cutoff', 'tournament', $tournament_id, __( 'Golden Ticket cut-off changed', 'cgc' ), array( 'cutoff' => $before ), array( 'cutoff' => $after ), $tenant_id ) ? MatchTransaction::db_error() : true;
			}
		);
	}

	/**
	 * Ids of the teams that may be drawn now.
	 *
	 * @param int $tournament_id Tournament.
	 * @param int $tenant_id     Tenant.
	 * @return list<int>
	 */
	public static function eligible( int $tournament_id, int $tenant_id = 1 ): array {
		global $wpdb;

		$teams     = Schema::table( 'teams' );
		$locations = Schema::table( 'locations' );
		$regions   = Schema::table( 'regions' );
		$rows      = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT t.id, t.status, t.paid_at, COALESCE( l.country, '' ) AS country, COALESCE( r.kind, '' ) AS region_kind FROM {$teams} t LEFT JOIN {$locations} l ON l.id = t.location_id LEFT JOIN {$regions} r ON r.id = t.region_id WHERE t.tournament_id = %d AND t.tenant_id = %d",
				$tournament_id,
				$tenant_id
			),
			ARRAY_A
		);
		$list      = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$list[] = array(
				'id'          => (int) $row['id'],
				'status'      => (string) $row['status'],
				'paid_at'     => null === $row['paid_at'] ? null : (string) $row['paid_at'],
				'country'     => (string) $row['country'],
				'region_kind' => (string) $row['region_kind'],
			);
		}
		return GoldenTicketDraw::eligible( $list, self::cutoff( $tournament_id, $tenant_id ) );
	}

	/**
	 * The tournament's draw, if made.
	 *
	 * @param int $tournament_id Tournament.
	 * @param int $tenant_id     Tenant.
	 * @return array<string, mixed>|null
	 */
	public static function draw_for( int $tournament_id, int $tenant_id = 1 ): ?array {
		global $wpdb;

		$table = Schema::table( 'golden_ticket_draws' );
		$row   = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE tournament_id = %d AND tenant_id = %d ORDER BY id ASC LIMIT 1", $tournament_id, $tenant_id ), ARRAY_A );
		return is_array( $row ) ? $row : null;
	}

	/**
	 * Runs the draw: four tickets from the eligible teams. Done once for a tournament. The seed is stored; with the same
	 * eligible teams the same seed gives the same winners.
	 *
	 * @param int    $tournament_id Tournament.
	 * @param string $seed          Seed text, or empty for a new random one.
	 * @param int    $user_id       Who ran it.
	 * @param int    $tenant_id     Tenant.
	 * @return array{draw_id: int, seed: string, teams: list<int>}|WP_Error
	 */
	public static function draw( int $tournament_id, string $seed, int $user_id, int $tenant_id = 1 ): array|WP_Error {
		return MatchTransaction::run(
			$tenant_id,
			static function () use ( $tournament_id, $seed, $user_id, $tenant_id ): array|WP_Error {
				global $wpdb;

				if ( null !== self::draw_for( $tournament_id, $tenant_id ) ) {
					return new WP_Error( 'cgc_draw_done', __( 'The Golden Ticket draw has already been made.', 'cgc' ) );
				}
				// Teams can still pay until the cut-off, and a team that pays later but before it must be in the draw.
				if ( Clock::mysql() <= self::cutoff( $tournament_id, $tenant_id ) ) {
					return new WP_Error( 'cgc_draw_early', __( 'The draw can only be made once the payment cut-off has passed, so every team that paid in time is in it.', 'cgc' ) );
				}
				$eligible = self::eligible( $tournament_id, $tenant_id );
				if ( array() === $eligible ) {
					return new WP_Error( 'cgc_nobody_eligible', __( 'No team is eligible yet: it must be paid before the cut-off and play in the UK, Ireland or Europe.', 'cgc' ) );
				}
				$seed  = '' === trim( $seed ) ? bin2hex( random_bytes( 8 ) ) : mb_substr( trim( $seed ), 0, 100 );
				$order = GoldenTicketDraw::order( $eligible, $seed );
				$now   = Clock::mysql();
				$ok    = $wpdb->insert(
					Schema::table( 'golden_ticket_draws' ),
					MatchRepository::base_row( $tenant_id ) + array(
						'tournament_id'  => $tournament_id,
						'rng_seed'       => $seed,
						'eligible_count' => count( $eligible ),
						'drawn_by'       => $user_id,
						'drawn_at'       => $now,
						'order_json'     => wp_json_encode( $order ),
					)
				);
				if ( false === $ok ) {
					return MatchTransaction::db_error();
				}
				$draw_id = (int) $wpdb->insert_id;
				// The Regional Finals exist before the tickets are offered, so the organiser can assign them and a team can accept inside its 7 days.
				$events = FinalsService::ensure_regional_events( $tournament_id, $tenant_id );
				if ( is_wp_error( $events ) ) {
					return $events;
				}
				$winners = array_slice( $order, 0, GoldenTicketDraw::TICKETS );
				foreach ( $winners as $team ) {
					$made = self::offer( $draw_id, $team, null, null, $tenant_id );
					if ( is_wp_error( $made ) ) {
						return $made;
					}
				}
				$logged = AuditLogger::log(
					'golden_ticket.draw',
					'tournament',
					$tournament_id,
					__( 'Golden Ticket draw made', 'cgc' ),
					null,
					array(
						'seed'           => $seed,
						'eligible_count' => count( $eligible ),
						'winners'        => $winners,
					),
					$tenant_id
				);
				return false === $logged ? MatchTransaction::db_error() : array(
					'draw_id' => $draw_id,
					'seed'    => $seed,
					'teams'   => $winners,
				);
			}
		);
	}

	/**
	 * Gives a team a ticket with the respond-by deadline.
	 *
	 * @param int      $draw_id    Draw.
	 * @param int      $team_id    Team.
	 * @param int|null $event_id   Regional Final already chosen (a reassigned ticket keeps the old one).
	 * @param int|null $replaces   The ticket this one replaces.
	 * @param int      $tenant_id  Tenant.
	 * @return int|WP_Error Ticket id.
	 */
	private static function offer( int $draw_id, int $team_id, ?int $event_id, ?int $replaces, int $tenant_id ): int|WP_Error {
		global $wpdb;

		$now   = Clock::now();
		$event = null === $event_id ? null : FinalsService::event( $event_id, $tenant_id );
		$ok    = $wpdb->insert(
			Schema::table( 'golden_tickets' ),
			MatchRepository::base_row( $tenant_id ) + array(
				'draw_id'     => $draw_id,
				'team_id'     => $team_id,
				'event_id'    => null === $event ? null : (int) $event['id'],
				'venue_id'    => null === $event || empty( $event['venue_id'] ) ? null : (int) $event['venue_id'],
				'status'      => self::OFFERED,
				'respond_by'  => $now->add( new DateInterval( 'P' . max( 1, (int) Settings::get( 'golden_ticket_days', 7 ) ) . 'D' ) )->format( 'Y-m-d H:i:s' ),
				'offered_at'  => $now->format( 'Y-m-d H:i:s' ),
				'replaces_id' => $replaces,
			)
		);
		if ( false === $ok ) {
			return MatchTransaction::db_error();
		}
		$id = (int) $wpdb->insert_id;
		if ( false === $wpdb->update(
			Schema::table( 'teams' ),
			array(
				'golden_ticket_id' => $id,
				'updated_at'       => Clock::mysql(),
			),
			array(
				'id'        => $team_id,
				'tenant_id' => $tenant_id,
			)
		) ) {
			return MatchTransaction::db_error();
		}
		// The team is told (M8 template golden-ticket); sent once the transaction is saved.
		$respond_by = MatchRepository::time( $now->add( new DateInterval( 'P' . max( 1, (int) Settings::get( 'golden_ticket_days', 7 ) ) . 'D' ) )->format( 'Y-m-d H:i:s' ) );
		NotificationService::golden_ticket(
			$team_id,
			null === $event ? __( 'a Regional Final (the organisers will confirm which)', 'cgc' ) : (string) $event['name'],
			null === $respond_by ? '' : $respond_by->format( 'j M Y' ),
			null !== $replaces,
			$tenant_id
		);
		return $id;
	}

	/**
	 * One ticket with its team and event names.
	 *
	 * @param int $id        Ticket.
	 * @param int $tenant_id Tenant.
	 * @return array<string, mixed>|null
	 */
	public static function ticket( int $id, int $tenant_id = 1 ): ?array {
		global $wpdb;

		$table = Schema::table( 'golden_tickets' );
		$row   = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d AND tenant_id = %d", $id, $tenant_id ), ARRAY_A );
		return is_array( $row ) ? $row : null;
	}

	/**
	 * Every ticket of a tournament, oldest first, with the team and the assigned Regional Final.
	 *
	 * @param int $tournament_id Tournament.
	 * @param int $tenant_id     Tenant.
	 * @return list<array<string, mixed>>
	 */
	public static function tickets( int $tournament_id, int $tenant_id = 1 ): array {
		global $wpdb;

		$tickets = Schema::table( 'golden_tickets' );
		$draws   = Schema::table( 'golden_ticket_draws' );
		$teams   = Schema::table( 'teams' );
		$events  = Schema::table( 'final_events' );
		$rows    = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT k.*, t.name AS team_name, e.name AS event_name FROM {$tickets} k JOIN {$draws} d ON d.id = k.draw_id JOIN {$teams} t ON t.id = k.team_id LEFT JOIN {$events} e ON e.id = k.event_id
				WHERE d.tournament_id = %d AND k.tenant_id = %d ORDER BY k.id ASC",
				$tournament_id,
				$tenant_id
			),
			ARRAY_A
		);
		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * The organiser assigns (or changes) the Regional Final of a ticket.
	 *
	 * @param int $ticket_id Ticket.
	 * @param int $event_id  Regional Final event.
	 * @param int $tenant_id Tenant.
	 * @return bool|WP_Error
	 */
	public static function assign( int $ticket_id, int $event_id, int $tenant_id = 1 ): bool|WP_Error {
		return MatchTransaction::run(
			$tenant_id,
			static function () use ( $ticket_id, $event_id, $tenant_id ): bool|WP_Error {
				global $wpdb;

				$ticket = self::ticket( $ticket_id, $tenant_id );
				$event  = FinalsService::event( $event_id, $tenant_id );
				if ( null === $ticket || ! in_array( (string) $ticket['status'], array( self::OFFERED, self::ACCEPTED ), true ) ) {
					return new WP_Error( 'cgc_bad_ticket', __( 'This ticket can no longer be changed.', 'cgc' ) );
				}
				if ( null === $event || FinalsService::REGIONAL !== (string) $event['kind'] || FinalsService::OPEN !== (string) $event['status'] ) {
					return new WP_Error( 'cgc_bad_event', __( 'Choose a Regional Final that is still open.', 'cgc' ) );
				}
				if ( false === $wpdb->update(
					Schema::table( 'golden_tickets' ),
					array(
						'event_id'   => $event_id,
						'venue_id'   => empty( $event['venue_id'] ) ? null : (int) $event['venue_id'],
						'updated_at' => Clock::mysql(),
					),
					array(
						'id'        => $ticket_id,
						'tenant_id' => $tenant_id,
					)
				) ) {
					return MatchTransaction::db_error();
				}
				if ( false === AuditLogger::log( 'golden_ticket.assign', 'golden_ticket', $ticket_id, __( 'Golden Ticket venue assigned', 'cgc' ), array( 'event_id' => $ticket['event_id'] ), array( 'event_id' => $event_id ), $tenant_id ) ) {
					return MatchTransaction::db_error();
				}
				return self::ACCEPTED === (string) $ticket['status'] ? self::enter( array_merge( $ticket, array( 'event_id' => $event_id ) ), $tenant_id ) : true;
			}
		);
	}

	/**
	 * The team's answer. Accepting needs the organiser to have assigned a Regional Final. Declining reassigns the ticket.
	 *
	 * @param int  $ticket_id Ticket.
	 * @param bool $accept    True to accept.
	 * @param int  $tenant_id Tenant.
	 * @return bool|WP_Error
	 */
	public static function respond( int $ticket_id, bool $accept, int $tenant_id = 1 ): bool|WP_Error {
		return MatchTransaction::run(
			$tenant_id,
			static function () use ( $ticket_id, $accept, $tenant_id ): bool|WP_Error {
				global $wpdb;

				$ticket = self::ticket( $ticket_id, $tenant_id );
				if ( null === $ticket || self::OFFERED !== (string) $ticket['status'] ) {
					return new WP_Error( 'cgc_bad_ticket', __( 'This ticket is no longer waiting for an answer.', 'cgc' ) );
				}
				$due = MatchRepository::time( (string) $ticket['respond_by'] );
				if ( null !== $due && $due <= Clock::now() ) {
					return new WP_Error( 'cgc_ticket_late', __( 'The time to answer has passed, so this ticket expires and goes to the next team.', 'cgc' ) );
				}
				if ( $accept && empty( $ticket['event_id'] ) ) {
					return new WP_Error( 'cgc_no_venue', __( 'The organiser has not chosen this ticket\'s Regional Final yet.', 'cgc' ) );
				}
				$status = $accept ? self::ACCEPTED : self::DECLINED;
				if ( false === $wpdb->update(
					Schema::table( 'golden_tickets' ),
					array(
						'status'       => $status,
						'responded_at' => Clock::mysql(),
						'updated_at'   => Clock::mysql(),
					),
					array(
						'id'        => $ticket_id,
						'tenant_id' => $tenant_id,
					)
				) ) {
					return MatchTransaction::db_error();
				}
				if ( false === AuditLogger::log( 'golden_ticket.' . $status, 'golden_ticket', $ticket_id, __( 'Golden Ticket answered', 'cgc' ), array( 'status' => self::OFFERED ), array( 'status' => $status ), $tenant_id ) ) {
					return MatchTransaction::db_error();
				}
				if ( $accept ) {
					return self::enter( $ticket, $tenant_id );
				}
				$next = self::reassign_in_transaction( $ticket, $tenant_id );
				// Nobody left to give it to is not a failure of the answer.
				return is_wp_error( $next ) && 'cgc_no_reserve' !== $next->get_error_code() ? $next : true;
			}
		);
	}

	/**
	 * Puts an accepted ticket's team in its Regional Final, unless the team already earned a place by playing.
	 *
	 * @param array<string, mixed> $ticket    Ticket row (with event_id).
	 * @param int                  $tenant_id Tenant.
	 * @return bool|WP_Error
	 */
	private static function enter( array $ticket, int $tenant_id ): bool|WP_Error {
		global $wpdb;

		$entries = Schema::table( 'final_entries' );
		$events  = Schema::table( 'final_events' );
		$team_id = (int) $ticket['team_id'];
		$played  = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$entries} e JOIN {$events} v ON v.id = e.event_id WHERE e.team_id = %d AND e.tenant_id = %d AND e.route IN ( 'main', 'second_chance' ) AND e.status IN ( 'entered', 'qualified', 'eliminated' ) AND v.kind = 'regional_final'",
				$team_id,
				$tenant_id
			)
		);
		if ( $played > 0 ) {
			return true; // Playing overrides the ticket: it stays as the backup and is not passed down.
		}
		// A changed assignment sets the old ticket entry aside.
		$wpdb->query( $wpdb->prepare( "UPDATE {$entries} SET status = 'withdrawn', updated_at = %s WHERE team_id = %d AND tenant_id = %d AND route = 'golden_ticket' AND status = 'entered' AND event_id <> %d", Clock::mysql(), $team_id, $tenant_id, (int) $ticket['event_id'] ) );
		$made = FinalsService::add_entry( (int) $ticket['event_id'], $team_id, QualificationRules::ROUTE_GOLDEN_TICKET, null, (int) $ticket['id'], $tenant_id );
		if ( is_wp_error( $made ) ) {
			return $made;
		}
		$wpdb->update(
			Schema::table( 'teams' ),
			array(
				'route'      => QualificationRules::ROUTE_GOLDEN_TICKET,
				'updated_at' => Clock::mysql(),
			),
			array(
				'id'        => $team_id,
				'tenant_id' => $tenant_id,
			)
		);
		return true;
	}

	/**
	 * Gives the ticket of an expired or declined answer to the next team in the draw's order. Run inside a transaction.
	 *
	 * @param array<string, mixed> $ticket    The ticket that came back.
	 * @param int                  $tenant_id Tenant.
	 * @return int|WP_Error The new ticket id.
	 */
	private static function reassign_in_transaction( array $ticket, int $tenant_id ): int|WP_Error {
		global $wpdb;

		$draws = Schema::table( 'golden_ticket_draws' );
		$draw  = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$draws} WHERE id = %d AND tenant_id = %d", (int) $ticket['draw_id'], $tenant_id ), ARRAY_A );
		if ( ! is_array( $draw ) ) {
			return MatchTransaction::db_error();
		}
		$tickets = Schema::table( 'golden_tickets' );
		if ( 0 < (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$tickets} WHERE replaces_id = %d AND tenant_id = %d", (int) $ticket['id'], $tenant_id ) ) ) {
			return new WP_Error( 'cgc_already_reassigned', __( 'This ticket has already been reassigned.', 'cgc' ) );
		}
		$order = json_decode( (string) $draw['order_json'], true );
		$order = is_array( $order ) ? array_map( 'intval', $order ) : array();
		$held  = $wpdb->get_col( $wpdb->prepare( "SELECT team_id FROM {$tickets} WHERE draw_id = %d AND tenant_id = %d", (int) $ticket['draw_id'], $tenant_id ) );
		$held  = array_map( 'intval', is_array( $held ) ? $held : array() );
		// Teams that left since the draw (a refund, a disqualification) are skipped: the draw's order is checked against who is eligible now.
		$tournament = (int) $draw['tournament_id'];
		$still      = self::eligible( $tournament, $tenant_id );
		foreach ( $order as $team ) {
			if ( in_array( $team, $held, true ) || ! in_array( $team, $still, true ) ) {
				continue;
			}
			$new = self::offer( (int) $ticket['draw_id'], $team, empty( $ticket['event_id'] ) ? null : (int) $ticket['event_id'], (int) $ticket['id'], $tenant_id );
			if ( is_wp_error( $new ) ) {
				return $new;
			}
			$logged = AuditLogger::log(
				'golden_ticket.reassign',
				'golden_ticket',
				(int) $ticket['id'],
				__( 'Golden Ticket reassigned', 'cgc' ),
				array( 'team_id' => (int) $ticket['team_id'] ),
				array(
					'team_id'       => $team,
					'new_ticket_id' => $new,
				),
				$tenant_id
			);
			return false === $logged ? MatchTransaction::db_error() : $new;
		}
		return new WP_Error( 'cgc_no_reserve', __( 'There is no other eligible team left to give this ticket to.', 'cgc' ) );
	}

	/**
	 * Expires every ticket whose time to answer has passed and gives each to the next team. Safe to run again.
	 *
	 * @param int $tenant_id Tenant.
	 * @return int How many tickets expired.
	 */
	public static function expire_due( int $tenant_id = 1 ): int {
		global $wpdb;

		$table = Schema::table( 'golden_tickets' );
		$ids   = $wpdb->get_col( $wpdb->prepare( "SELECT id FROM {$table} WHERE tenant_id = %d AND status = %s AND respond_by IS NOT NULL AND respond_by <= %s ORDER BY id ASC", $tenant_id, self::OFFERED, Clock::mysql() ) );
		$done  = 0;
		foreach ( is_array( $ids ) ? $ids : array() as $id ) {
			$result = MatchTransaction::run(
				$tenant_id,
				static function () use ( $id, $tenant_id ): bool|WP_Error {
					global $wpdb;

					$ticket = self::ticket( (int) $id, $tenant_id );
					if ( null === $ticket || self::OFFERED !== (string) $ticket['status'] ) {
						return false;
					}
					if ( false === $wpdb->update(
						Schema::table( 'golden_tickets' ),
						array(
							'status'     => self::EXPIRED,
							'updated_at' => Clock::mysql(),
						),
						array(
							'id'        => (int) $id,
							'tenant_id' => $tenant_id,
						)
					) ) {
						return MatchTransaction::db_error();
					}
					if ( false === AuditLogger::log( 'golden_ticket.expired', 'golden_ticket', (int) $id, __( 'Golden Ticket expired unanswered', 'cgc' ), array( 'status' => self::OFFERED ), array( 'status' => self::EXPIRED ), $tenant_id ) ) {
						return MatchTransaction::db_error();
					}
					$next = self::reassign_in_transaction( $ticket, $tenant_id );
					return is_wp_error( $next ) && 'cgc_no_reserve' !== $next->get_error_code() ? $next : true;
				}
			);
			if ( true === $result ) {
				++$done;
			}
		}
		return $done;
	}

	/**
	 * Hook cgc_sweeper: expires tickets that were not answered in time. Does nothing while the demo state is unknown (the
	 * clock would fall back to real time).
	 */
	public static function sweep(): void {
		if ( null === DemoMode::state( true ) ) {
			return;
		}
		self::expire_due();
	}
}
