<?php
/**
 * Regional Finals and the Grand Final: events, entries, handicaps, scores, leaderboards and closing.
 *
 * @package CGC\Championship
 */

declare(strict_types=1);

namespace CGC\Championship\Infrastructure;

use CGC\Championship\Clock;
use CGC\Championship\Domain\Course\Tee;
use CGC\Championship\Domain\Finals\FinalsHandicaps;
use CGC\Championship\Domain\Finals\GrandFinalStandings;
use CGC\Championship\Domain\Finals\Leaderboard;
use CGC\Championship\Domain\Finals\QualificationRules;
use CGC\Championship\Domain\Handicap\HandicapProfile;
use CGC\Championship\Domain\Handicap\PlayerHandicapInput;
use CGC\Championship\Domain\Scoring\StablefordScorer;
use CGC\Championship\Settings;
use InvalidArgumentException;
use WP_Error;

// Table names come from Schema::table(), never from input.
// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared

/**
 * BUILD_BRIEF section 6. A Regional Final is one round of four-ball Stableford (a team scores its better partner's points
 * on each hole). The Grand Final has three rounds, each with its own format, feeding one leaderboard. Methods that write
 * must run inside a MatchTransaction (the admin handlers and QualificationService do that).
 */
final class FinalsService {

	public const REGIONAL = 'regional_final';
	public const GRAND    = 'grand_final';

	public const OPEN     = 'open';
	public const COMPLETE = 'complete';

	public const GRAND_ROUNDS = 3;

	/**
	 * Entry statuses that still count on the leaderboard.
	 *
	 * @var list<string>
	 */
	public const LIVE = array( 'entered', 'qualified', 'eliminated', 'finished' );

	/**
	 * A tournament's stage of one type.
	 *
	 * @param int    $tournament_id Tournament.
	 * @param string $type          group_ko, regional_final, group_final or grand_final.
	 * @param int    $tenant_id     Tenant.
	 * @return array<string, mixed>|null
	 */
	public static function stage( int $tournament_id, string $type, int $tenant_id = 1 ): ?array {
		global $wpdb;

		$table = Schema::table( 'stages' );
		$row   = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE tournament_id = %d AND type = %s AND tenant_id = %d ORDER BY seq ASC LIMIT 1", $tournament_id, $type, $tenant_id ), ARRAY_A );
		return is_array( $row ) ? $row : null;
	}

	/**
	 * The qualification rule of a tournament's stage.
	 *
	 * @param int    $tournament_id Tournament.
	 * @param string $type          Stage type.
	 * @param int    $tenant_id     Tenant.
	 * @return array<string, mixed>
	 */
	public static function rule( int $tournament_id, string $type, int $tenant_id = 1 ): array {
		$stage = self::stage( $tournament_id, $type, $tenant_id );
		return QualificationRules::for_stage( $type, null === $stage ? null : (string) $stage['qualification_rule_json'] );
	}

	/**
	 * One event.
	 *
	 * @param int $id        Event id.
	 * @param int $tenant_id Tenant.
	 * @return array<string, mixed>|null
	 */
	public static function event( int $id, int $tenant_id = 1 ): ?array {
		global $wpdb;

		$table = Schema::table( 'final_events' );
		$row   = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d AND tenant_id = %d", $id, $tenant_id ), ARRAY_A );
		return is_array( $row ) ? $row : null;
	}

	/**
	 * Every event of a tournament: Regional Finals by name, then the Grand Final.
	 *
	 * @param int $tournament_id Tournament.
	 * @param int $tenant_id     Tenant.
	 * @return list<array<string, mixed>> Event rows with region_name and venue_name.
	 */
	public static function events( int $tournament_id, int $tenant_id = 1 ): array {
		global $wpdb;

		$events  = Schema::table( 'final_events' );
		$regions = Schema::table( 'regions' );
		$venues  = Schema::table( 'venues' );
		$courses = Schema::table( 'courses' );
		$rows    = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT e.*, r.name AS region_name, c.name AS venue_name FROM {$events} e LEFT JOIN {$regions} r ON r.id = e.region_id LEFT JOIN {$venues} v ON v.id = e.venue_id LEFT JOIN {$courses} c ON c.id = v.course_id
				WHERE e.tournament_id = %d AND e.tenant_id = %d ORDER BY e.kind = 'grand_final' ASC, e.name ASC",
				$tournament_id,
				$tenant_id
			),
			ARRAY_A
		);
		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Finds or makes the event of a region (a Regional Final) or the tournament's Grand Final, with its rounds.
	 *
	 * @param int      $tournament_id Tournament.
	 * @param string   $kind          regional_final or grand_final.
	 * @param int|null $region_id     Region, for a Regional Final.
	 * @param int      $tenant_id     Tenant.
	 * @return array<string, mixed>|WP_Error
	 */
	public static function ensure_event( int $tournament_id, string $kind, ?int $region_id = null, int $tenant_id = 1 ): array|WP_Error {
		global $wpdb;

		$table  = Schema::table( 'final_events' );
		$is_reg = self::REGIONAL === $kind;
		if ( $is_reg && ( null === $region_id || $region_id < 1 ) ) {
			return new WP_Error( 'cgc_no_region', __( 'This group has no region, so there is no Regional Final to send its teams to. Set the group\'s region first.', 'cgc' ) );
		}
		if ( $is_reg ) {
			$query = $wpdb->prepare( "SELECT * FROM {$table} WHERE tournament_id = %d AND kind = %s AND region_id = %d AND tenant_id = %d", $tournament_id, $kind, (int) $region_id, $tenant_id );
		} else {
			$query = $wpdb->prepare( "SELECT * FROM {$table} WHERE tournament_id = %d AND kind = %s AND tenant_id = %d", $tournament_id, $kind, $tenant_id );
		}
		$existing = $wpdb->get_row( $query, ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Both queries above are prepared.
		if ( is_array( $existing ) ) {
			return $existing;
		}
		$stage = self::stage( $tournament_id, $kind, $tenant_id );
		if ( null === $stage ) {
			return new WP_Error( 'cgc_no_stage', __( 'The tournament has no stage for this final yet.', 'cgc' ) );
		}

		$name   = __( 'Grand Final', 'cgc' );
		$venue  = null;
		$date   = null;
		$course = null;
		if ( $is_reg ) {
			$regions = Schema::table( 'regions' );
			$venues  = Schema::table( 'venues' );
			$region  = $wpdb->get_row( $wpdb->prepare( "SELECT r.name, r.regional_final_venue_id, v.event_date, v.course_id FROM {$regions} r LEFT JOIN {$venues} v ON v.id = r.regional_final_venue_id WHERE r.id = %d AND r.tenant_id = %d", (int) $region_id, $tenant_id ), ARRAY_A );
			if ( ! is_array( $region ) ) {
				return new WP_Error( 'cgc_no_region', __( 'That region does not exist.', 'cgc' ) );
			}
			/* translators: %s: region name. */
			$name   = sprintf( __( '%s Regional Final', 'cgc' ), (string) $region['name'] );
			$venue  = empty( $region['regional_final_venue_id'] ) ? null : (int) $region['regional_final_venue_id'];
			$date   = empty( $region['event_date'] ) ? null : (string) $region['event_date'];
			$course = empty( $region['course_id'] ) ? null : (int) $region['course_id'];
		}
		$ok = $wpdb->insert(
			$table,
			MatchRepository::base_row( $tenant_id ) + array(
				'tournament_id' => $tournament_id,
				'stage_id'      => (int) $stage['id'],
				'kind'          => $kind,
				'region_id'     => $is_reg ? (int) $region_id : null,
				'name'          => $name,
				'venue_id'      => $venue,
				'event_date'    => $date,
				'status'        => self::OPEN,
				// The recorded random draw for ties nothing else can split: fixed from the start, so the order shown before the event closes is the final one and a matchplay pairing cannot move.
				'tie_seed'      => bin2hex( random_bytes( 8 ) ),
			)
		);
		if ( false === $ok ) {
			return MatchTransaction::db_error();
		}
		$event_id = (int) $wpdb->insert_id;
		$formats  = $is_reg ? array( GrandFinalStandings::STABLEFORD ) : GrandFinalStandings::default_formats( self::GRAND_ROUNDS );
		foreach ( $formats as $i => $format ) {
			$round = $wpdb->insert(
				Schema::table( 'final_rounds' ),
				MatchRepository::base_row( $tenant_id ) + array(
					'event_id'  => $event_id,
					'round_no'  => $i + 1,
					'format'    => $format,
					'course_id' => $course,
					'play_date' => $date,
				)
			);
			if ( false === $round ) {
				return MatchTransaction::db_error();
			}
		}
		$event = self::event( $event_id, $tenant_id );
		return null === $event ? MatchTransaction::db_error() : $event;
	}

	/**
	 * The rounds of an event, in order.
	 *
	 * @param int $event_id  Event.
	 * @param int $tenant_id Tenant.
	 * @return list<array<string, mixed>>
	 */
	public static function rounds( int $event_id, int $tenant_id = 1 ): array {
		global $wpdb;

		$table = Schema::table( 'final_rounds' );
		$rows  = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} WHERE event_id = %d AND tenant_id = %d ORDER BY round_no ASC", $event_id, $tenant_id ), ARRAY_A );
		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * One round of an event.
	 *
	 * @param int $round_id  Round.
	 * @param int $tenant_id Tenant.
	 * @return array<string, mixed>|null
	 */
	public static function round( int $round_id, int $tenant_id = 1 ): ?array {
		global $wpdb;

		$table = Schema::table( 'final_rounds' );
		$row   = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d AND tenant_id = %d", $round_id, $tenant_id ), ARRAY_A );
		return is_array( $row ) ? $row : null;
	}

	/**
	 * The teams in an event, with their names, route and status.
	 *
	 * @param int  $event_id  Event.
	 * @param bool $live_only Leave out withdrawn and superseded entries.
	 * @param int  $tenant_id Tenant.
	 * @return list<array<string, mixed>>
	 */
	public static function entries( int $event_id, bool $live_only = true, int $tenant_id = 1 ): array {
		global $wpdb;

		$entries = Schema::table( 'final_entries' );
		$teams   = Schema::table( 'teams' );
		$rows    = $wpdb->get_results(
			$wpdb->prepare( "SELECT e.*, t.name AS team_name, t.status AS team_status FROM {$entries} e JOIN {$teams} t ON t.id = e.team_id WHERE e.event_id = %d AND e.tenant_id = %d ORDER BY e.id ASC", $event_id, $tenant_id ),
			ARRAY_A
		);
		$rows    = is_array( $rows ) ? $rows : array();
		// A team that has since withdrawn (a refund) or been disqualified is not in the field any more.
		return $live_only ? array_values( array_filter( $rows, static fn( array $r ): bool => in_array( (string) $r['status'], self::LIVE, true ) && ! in_array( (string) $r['team_status'], array( 'withdrawn', 'dq' ), true ) ) ) : $rows;
	}

	/**
	 * Puts a team in an event. A team already in it keeps its row (a withdrawn one comes back). A route earned by playing
	 * replaces a Golden Ticket route; a ticket never replaces a play route.
	 *
	 * @param int      $event_id        Event.
	 * @param int      $team_id         Team.
	 * @param string   $route           main, second_chance, golden_ticket or group_final.
	 * @param int|null $source_group_id Group the team qualified from.
	 * @param int|null $ticket_id       Golden Ticket the team holds.
	 * @param int      $tenant_id       Tenant.
	 * @return int|WP_Error Entry id.
	 */
	public static function add_entry( int $event_id, int $team_id, string $route, ?int $source_group_id = null, ?int $ticket_id = null, int $tenant_id = 1 ): int|WP_Error {
		global $wpdb;

		$event = self::event( $event_id, $tenant_id );
		if ( null === $event || ! in_array( $route, QualificationRules::routes(), true ) ) {
			return new WP_Error( 'cgc_bad_entry', __( 'That entry is not valid.', 'cgc' ) );
		}
		$table   = Schema::table( 'final_entries' );
		$current = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE event_id = %d AND team_id = %d AND tenant_id = %d", $event_id, $team_id, $tenant_id ), ARRAY_A );
		$penalty = QualificationRules::penalty_applies( $route, (string) $event['kind'] ) ? 1 : 0;
		$now     = Clock::mysql();
		if ( self::OPEN !== (string) $event['status'] ) {
			// A finished event is not changed by a late qualifier: an organiser has to decide what to do.
			if ( is_array( $current ) && in_array( (string) $current['status'], self::LIVE, true ) ) {
				return (int) $current['id'];
			}
			return new WP_Error( 'cgc_event_closed', __( 'That event is already closed, so a late qualifier cannot be added to it. An organiser has to rule on it.', 'cgc' ) );
		}
		if ( is_array( $current ) ) {
			$live   = in_array( (string) $current['status'], self::LIVE, true );
			$keep   = $live && QualificationRules::ROUTE_GOLDEN_TICKET === $route && QualificationRules::ROUTE_GOLDEN_TICKET !== (string) $current['route'];
			$change = array( 'updated_at' => $now );
			if ( ! $live ) {
				$change['status'] = 'entered';
			}
			if ( null !== $ticket_id ) {
				$change['golden_ticket_id'] = $ticket_id;
			}
			if ( ! $keep ) {
				$change['route']           = $route;
				$change['penalty']         = $penalty;
				$change['source_group_id'] = $source_group_id ?? ( empty( $current['source_group_id'] ) ? null : (int) $current['source_group_id'] );
			}
			if ( false === $wpdb->update(
				$table,
				$change,
				array(
					'id'        => (int) $current['id'],
					'tenant_id' => $tenant_id,
				)
			) ) {
				return MatchTransaction::db_error();
			}
			if ( $live && ! $keep && (int) $current['penalty'] !== $penalty ) {
				// The penalty changed (a ticket holder who now plays as a 2nd Chance team): a saved card is worked out again with the new strokes.
				$again = self::rescore_team( $event_id, $team_id, $tenant_id );
				if ( is_wp_error( $again ) ) {
					return $again;
				}
			}
			return (int) $current['id'];
		}
		$ok = $wpdb->insert(
			$table,
			MatchRepository::base_row( $tenant_id ) + array(
				'event_id'         => $event_id,
				'team_id'          => $team_id,
				'route'            => $route,
				'penalty'          => $penalty,
				'source_group_id'  => $source_group_id,
				'golden_ticket_id' => $ticket_id,
				'status'           => 'entered',
			)
		);
		return false === $ok ? MatchTransaction::db_error() : (int) $wpdb->insert_id;
	}

	/**
	 * Works a team's saved cards out again from the gross scores on them (after its strokes changed).
	 *
	 * @param int $event_id  Event.
	 * @param int $team_id   Team.
	 * @param int $tenant_id Tenant.
	 * @return bool|WP_Error
	 */
	private static function rescore_team( int $event_id, int $team_id, int $tenant_id ): bool|WP_Error {
		foreach ( self::rounds( $event_id, $tenant_id ) as $round ) {
			$gross = self::saved_gross( (int) $round['id'], $team_id, $tenant_id );
			if ( array() === $gross || GrandFinalStandings::STABLEFORD !== (string) $round['format'] ) {
				continue;
			}
			$done = self::record_scores( (int) $round['id'], $team_id, $gross, get_current_user_id(), $tenant_id );
			if ( is_wp_error( $done ) ) {
				return $done;
			}
		}
		return true;
	}

	/**
	 * Makes the Regional Final of every UK and Europe region, so an organiser can assign Golden Tickets to them before any
	 * group has finished.
	 *
	 * @param int $tournament_id Tournament.
	 * @param int $tenant_id     Tenant.
	 * @return bool|WP_Error
	 */
	public static function ensure_regional_events( int $tournament_id, int $tenant_id = 1 ): bool|WP_Error {
		global $wpdb;

		$regions = Schema::table( 'regions' );
		$ids     = $wpdb->get_col( $wpdb->prepare( "SELECT id FROM {$regions} WHERE tournament_id = %d AND tenant_id = %d AND kind IN ( 'uk_region', 'europe' ) ORDER BY id ASC", $tournament_id, $tenant_id ) );
		foreach ( is_array( $ids ) ? $ids : array() as $id ) {
			$event = self::ensure_event( $tournament_id, self::REGIONAL, (int) $id, $tenant_id );
			if ( is_wp_error( $event ) ) {
				return $event;
			}
		}
		return true;
	}

	/**
	 * The Rest of World Group Finals of a tournament, with both team names.
	 *
	 * @param int $tournament_id Tournament.
	 * @param int $tenant_id     Tenant.
	 * @return list<array<string, mixed>>
	 */
	public static function group_finals( int $tournament_id, int $tenant_id = 1 ): array {
		global $wpdb;

		$matches = Schema::table( 'matches' );
		$stages  = Schema::table( 'stages' );
		$teams   = Schema::table( 'teams' );
		$rows    = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT m.*, ta.name AS team_a_name, tb.name AS team_b_name FROM {$matches} m JOIN {$stages} s ON s.id = m.stage_id AND s.tournament_id = %d LEFT JOIN {$teams} ta ON ta.id = m.team_a_id LEFT JOIN {$teams} tb ON tb.id = m.team_b_id
				WHERE m.bracket = 'final' AND m.tenant_id = %d ORDER BY m.deadline_at ASC, m.id ASC",
				$tournament_id,
				$tenant_id
			),
			ARRAY_A
		);
		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Checks a change of Grand Final places without saving it.
	 *
	 * @param int $region_id Region.
	 * @param int $places    1 to 16.
	 * @param int $tenant_id Tenant.
	 * @return array<string, mixed>|WP_Error The region row (id, name, grand_final_places), or why the change is refused.
	 */
	public static function check_places( int $region_id, int $places, int $tenant_id = 1 ): array|WP_Error {
		global $wpdb;

		if ( $places < 1 || $places > 16 ) {
			return new WP_Error( 'cgc_bad_places', __( 'Choose between 1 and 16 Grand Final places.', 'cgc' ) );
		}
		$table  = Schema::table( 'regions' );
		$region = $wpdb->get_row( $wpdb->prepare( "SELECT id, name, grand_final_places FROM {$table} WHERE id = %d AND tenant_id = %d", $region_id, $tenant_id ), ARRAY_A );
		if ( ! is_array( $region ) ) {
			return new WP_Error( 'cgc_no_region', __( 'That region does not exist.', 'cgc' ) );
		}
		return $region;
	}

	/**
	 * Changes how many teams a region's Regional Final sends to the Grand Final.
	 *
	 * @param int $region_id Region.
	 * @param int $places    1 to 16.
	 * @param int $user_id   Who.
	 * @param int $tenant_id Tenant.
	 * @return bool|WP_Error
	 */
	public static function set_places( int $region_id, int $places, int $user_id, int $tenant_id = 1 ): bool|WP_Error {
		global $wpdb;

		unset( $user_id ); // The audit log records the signed-in user itself.
		$region = self::check_places( $region_id, $places, $tenant_id );
		if ( is_wp_error( $region ) ) {
			return $region;
		}
		$table = Schema::table( 'regions' );
		return MatchTransaction::run(
			$tenant_id,
			static function () use ( $wpdb, $table, $region, $places, $region_id, $tenant_id ): bool|WP_Error {
				if ( false === $wpdb->update(
					$table,
					array(
						'grand_final_places' => $places,
						'updated_at'         => Clock::mysql(),
					),
					array(
						'id'        => $region_id,
						'tenant_id' => $tenant_id,
					)
				) ) {
					return MatchTransaction::db_error();
				}
				$logged = AuditLogger::log( 'finals.places', 'region', $region_id, __( 'Grand Final places changed', 'cgc' ), array( 'places' => (int) $region['grand_final_places'] ), array( 'places' => $places ), $tenant_id );
				return false === $logged ? MatchTransaction::db_error() : true;
			}
		);
	}

	/**
	 * How many teams an event sends to the Grand Final.
	 *
	 * @param array<string, mixed> $event     Regional Final event row.
	 * @param int                  $tenant_id Tenant.
	 */
	public static function places( array $event, int $tenant_id = 1 ): int {
		global $wpdb;

		$table = Schema::table( 'regions' );
		$set   = empty( $event['region_id'] ) ? 0 : (int) $wpdb->get_var( $wpdb->prepare( "SELECT grand_final_places FROM {$table} WHERE id = %d AND tenant_id = %d", (int) $event['region_id'], $tenant_id ) );
		$rule  = self::rule( (int) $event['tournament_id'], self::REGIONAL, $tenant_id );
		return QualificationRules::places( $set, $rule );
	}

	/**
	 * Changes a round's format, course and date. Only before any score is entered for the round.
	 *
	 * @param int    $round_id  Round.
	 * @param string $format    fourball_stableford or matchplay (matchplay only in the Grand Final).
	 * @param int    $course_id Course, 0 for none.
	 * @param string $play_date Y-m-d or empty.
	 * @param int    $tenant_id Tenant.
	 * @return bool|WP_Error
	 */
	public static function configure_round( int $round_id, string $format, int $course_id, string $play_date, int $tenant_id = 1 ): bool|WP_Error {
		global $wpdb;

		$round = self::round( $round_id, $tenant_id );
		$event = null === $round ? null : self::event( (int) $round['event_id'], $tenant_id );
		if ( null === $round || null === $event || self::OPEN !== (string) $event['status'] ) {
			return new WP_Error( 'cgc_bad_round', __( 'That round cannot be changed.', 'cgc' ) );
		}
		if ( ! in_array( $format, GrandFinalStandings::formats(), true ) || ( self::REGIONAL === $event['kind'] && GrandFinalStandings::STABLEFORD !== $format ) || ( GrandFinalStandings::MATCHPLAY === $format && (int) $round['round_no'] < 2 ) ) {
			return new WP_Error( 'cgc_bad_format', __( 'Choose a format this round can have.', 'cgc' ) );
		}
		if ( '' !== $play_date && 1 !== preg_match( '/^\d{4}-\d{2}-\d{2}$/', $play_date ) ) {
			return new WP_Error( 'cgc_bad_date', __( 'Use a date such as 2027-11-24.', 'cgc' ) );
		}
		if ( $course_id > 0 && null === CourseRepository::get_course( $course_id, $tenant_id ) ) {
			return new WP_Error( 'cgc_bad_course', __( 'That course does not exist.', 'cgc' ) );
		}
		$scores = Schema::table( 'final_scores' );
		if ( ! empty( $round['winner_team_id'] ) ) {
			return new WP_Error( 'cgc_round_scored', __( 'A matchplay result is already recorded for this round, so its format and course are fixed.', 'cgc' ) );
		}
		if ( (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$scores} WHERE round_id = %d AND tenant_id = %d", $round_id, $tenant_id ) ) > 0 ) {
			return new WP_Error( 'cgc_round_scored', __( 'Scores are already in for this round, so its format and course are fixed.', 'cgc' ) );
		}
		return MatchTransaction::run(
			$tenant_id,
			static function () use ( $wpdb, $round, $format, $course_id, $play_date, $tenant_id ): bool|WP_Error {
				$after = array(
					'format'    => $format,
					'course_id' => $course_id > 0 ? $course_id : null,
					'play_date' => '' === $play_date ? null : $play_date,
				);
				if ( false === $wpdb->update(
					Schema::table( 'final_rounds' ),
					$after + array( 'updated_at' => Clock::mysql() ),
					array(
						'id'        => (int) $round['id'],
						'tenant_id' => $tenant_id,
					)
				) ) {
					return MatchTransaction::db_error();
				}
				$before = array(
					'format'    => (string) $round['format'],
					'course_id' => $round['course_id'],
					'play_date' => $round['play_date'],
				);
				return false === AuditLogger::log( 'finals.round', 'final_round', (int) $round['id'], __( 'Final round settings changed', 'cgc' ), $before, $after, $tenant_id ) ? MatchTransaction::db_error() : true;
			}
		);
	}

	/**
	 * The two players who play for a team (captain first), as player rows.
	 *
	 * @param int $team_id   Team.
	 * @param int $tenant_id Tenant.
	 * @return list<array<string, mixed>>
	 */
	public static function core_players( int $team_id, int $tenant_id = 1 ): array {
		$roles = ScheduleService::roles( $team_id, $tenant_id );
		$out   = array();
		foreach ( array( 'captain', 'player2' ) as $role ) {
			foreach ( $roles as $player_id => $has ) {
				if ( $has === $role ) {
					$row = PlayerRepository::get( (int) $player_id, $tenant_id );
					if ( null !== $row ) {
						$out[] = $row;
					}
				}
			}
		}
		return $out;
	}

	/**
	 * The two core players' indexes added together, for the tie-break. Null when either has none.
	 *
	 * @param int $team_id   Team.
	 * @param int $tenant_id Tenant.
	 */
	public static function combined_index( int $team_id, int $tenant_id = 1 ): ?float {
		$total   = 0.0;
		$players = self::core_players( $team_id, $tenant_id );
		if ( count( $players ) < 2 ) {
			return null;
		}
		foreach ( $players as $player ) {
			if ( null === $player['handicap_index'] || '' === (string) $player['handicap_index'] ) {
				return null;
			}
			$total += (float) $player['handicap_index'];
		}
		return $total;
	}

	/**
	 * Every core player's strokes for a team in a round, with the 2nd Chance penalty when the entry has it.
	 *
	 * @param array<string, mixed> $round     Round row.
	 * @param array<string, mixed> $entry     Entry row (team_id and penalty).
	 * @param int                  $tenant_id Tenant.
	 * @return list<array{player_id: int, name: string, index: float, strokes: int, penalty: int, tee: Tee}>|WP_Error
	 */
	public static function playing_handicaps( array $round, array $entry, int $tenant_id = 1 ): array|WP_Error {
		global $wpdb;

		$event = self::event( (int) $round['event_id'], $tenant_id );
		if ( null === $event ) {
			return new WP_Error( 'cgc_bad_round', __( 'That round does not exist.', 'cgc' ) );
		}
		if ( empty( $round['course_id'] ) ) {
			return new WP_Error( 'cgc_no_course', __( 'This round has no course yet. Choose its course first.', 'cgc' ) );
		}
		$tees = CourseRepository::tees_for_course( (int) $round['course_id'], $tenant_id );
		if ( array() === $tees ) {
			return new WP_Error( 'cgc_no_tee', __( 'The course of this round has no tee with a scorecard yet, so strokes cannot be worked out.', 'cgc' ) );
		}
		$players = self::core_players( (int) $entry['team_id'], $tenant_id );
		if ( array() === $players ) {
			return new WP_Error( 'cgc_no_lineup', __( 'This team has no players to score.', 'cgc' ) );
		}
		$stages = Schema::table( 'stages' );
		$json   = $wpdb->get_var( $wpdb->prepare( "SELECT handicap_profile_json FROM {$stages} WHERE id = %d AND tenant_id = %d", (int) $event['stage_id'], $tenant_id ) );
		try {
			$data    = is_string( $json ) && '' !== $json ? json_decode( $json, true ) : null;
			$base    = is_array( $data ) && array() !== $data ? HandicapProfile::from_array( $data ) : HandicapProfile::from_setting( (string) Settings::get( 'handicap_method', 'cgc' ) );
			$profile = FinalsHandicaps::profile( $base, (int) Settings::get( 'second_chance_penalty', 1 ), (string) Settings::get( 'second_chance_penalty_scope', 'per_player' ) );
			$inputs  = array();
			$by_tee  = array();
			foreach ( $players as $player ) {
				if ( null === $player['handicap_index'] || '' === (string) $player['handicap_index'] ) {
					return new WP_Error( 'cgc_no_index', __( 'A player in this team has no handicap index, so strokes cannot be worked out.', 'cgc' ) );
				}
				$tee                           = self::tee_for( $tees, (string) ( $player['gender'] ?? '' ) );
				$inputs[]                      = new PlayerHandicapInput(
					(int) $player['id'],
					(float) $player['handicap_index'],
					(int) ( $player['rounds_12m'] ?? 0 ),
					$tee,
					! empty( $player['is_pro'] ),
					isset( $player['esr_pct'] ) && '' !== (string) $player['esr_pct'] ? (float) $player['esr_pct'] : null,
					isset( $player['tier_override'] ) && '' !== (string) $player['tier_override'] ? (int) $player['tier_override'] : null,
					! empty( $entry['penalty'] ),
					(int) $entry['team_id'],
					'a'
				);
				$by_tee[ (int) $player['id'] ] = $tee;
			}
			$results = FinalsHandicaps::calculate( $inputs, $profile );
		} catch ( InvalidArgumentException $e ) {
			return new WP_Error( 'cgc_handicap', $e->getMessage() );
		}
		$out = array();
		foreach ( $results as $result ) {
			$id    = $result->input->player_id;
			$out[] = array(
				'player_id' => $id,
				'name'      => (string) ( PlayerRepository::get( $id, $tenant_id )['display_name'] ?? '' ),
				'index'     => $result->input->index,
				'strokes'   => $result->strokes,
				'penalty'   => $result->penalty,
				'tee'       => $by_tee[ $id ],
			);
		}
		return $out;
	}

	/**
	 * The tee a player plays from: the one for their gender, else the first.
	 *
	 * @param array<int, Tee> $tees   Tees of the course.
	 * @param string          $gender Player gender.
	 */
	private static function tee_for( array $tees, string $gender ): Tee {
		foreach ( $tees as $tee ) {
			if ( '' !== $gender && strtolower( $tee->gender ) === strtolower( $gender ) ) {
				return $tee;
			}
		}
		return $tees[0];
	}

	/**
	 * An entry of a team in an event.
	 *
	 * @param int $event_id  Event.
	 * @param int $team_id   Team.
	 * @param int $tenant_id Tenant.
	 * @return array<string, mixed>|null
	 */
	public static function entry_of( int $event_id, int $team_id, int $tenant_id = 1 ): ?array {
		foreach ( self::entries( $event_id, true, $tenant_id ) as $entry ) {
			if ( (int) $entry['team_id'] === $team_id ) {
				return $entry;
			}
		}
		return null;
	}

	/**
	 * Works out and saves a team's better-ball Stableford score for a round from each player's gross scores. Run it
	 * inside a MatchTransaction. A score entered again replaces the old one.
	 *
	 * @param int                                     $round_id  Round.
	 * @param int                                     $team_id   Team.
	 * @param array<int, array<int, int|string|null>> $gross     Gross score by player id then hole 1 to 18. Blank is a pick-up.
	 * @param int                                     $user_id   Who entered it.
	 * @param int                                     $tenant_id Tenant.
	 * @return array{points: int, holes: array<int, int>}|WP_Error
	 */
	public static function record_scores( int $round_id, int $team_id, array $gross, int $user_id, int $tenant_id = 1 ): array|WP_Error {
		global $wpdb;

		$round = self::round( $round_id, $tenant_id );
		$event = null === $round ? null : self::event( (int) $round['event_id'], $tenant_id );
		if ( null === $round || null === $event || self::OPEN !== (string) $event['status'] ) {
			return new WP_Error( 'cgc_bad_round', __( 'Scores can only be entered for a round of an open event.', 'cgc' ) );
		}
		if ( GrandFinalStandings::STABLEFORD !== (string) $round['format'] ) {
			return new WP_Error( 'cgc_not_stableford', __( 'This round is not a Stableford round. Record its matchplay result instead.', 'cgc' ) );
		}
		foreach ( self::rounds( (int) $round['event_id'], $tenant_id ) as $later ) {
			if ( (int) $later['round_no'] > (int) $round['round_no'] && ! empty( $later['winner_team_id'] ) ) {
				return new WP_Error( 'cgc_later_result', __( 'A later matchplay round has a result, which depends on these scores. Its result has to be cleared before scores here can change.', 'cgc' ) );
			}
		}
		$entry = self::entry_of( (int) $round['event_id'], $team_id, $tenant_id );
		if ( null === $entry ) {
			return new WP_Error( 'cgc_not_entered', __( 'That team is not in this event.', 'cgc' ) );
		}
		$players = self::playing_handicaps( $round, $entry, $tenant_id );
		if ( is_wp_error( $players ) ) {
			return $players;
		}
		$scoring = array();
		$card    = array();
		foreach ( $players as $player ) {
			$holes = array();
			for ( $hole = 1; $hole <= 18; $hole++ ) {
				$value = $gross[ $player['player_id'] ][ $hole ] ?? null;
				if ( null === $value || '' === $value ) {
					$holes[ $hole ] = null;
					continue;
				}
				$clean = trim( (string) $value );
				if ( ! ctype_digit( $clean ) || (int) $clean < 1 || (int) $clean > 20 ) {
					return new WP_Error( 'cgc_bad_score', __( 'A gross score must be a whole number from 1 to 20, or blank for a pick-up.', 'cgc' ) );
				}
				$holes[ $hole ] = (int) $clean;
			}
			$scoring[] = array(
				'tee'     => $player['tee'],
				'strokes' => $player['strokes'],
				'gross'   => $holes,
			);
			$card[]    = array(
				'player_id' => $player['player_id'],
				'name'      => $player['name'],
				'strokes'   => $player['strokes'],
				'penalty'   => $player['penalty'],
				'tee_id'    => $player['tee']->id,
				'gross'     => $holes,
			);
		}
		try {
			$worked = StablefordScorer::score_fourball( $scoring );
		} catch ( InvalidArgumentException $e ) {
			return new WP_Error( 'cgc_bad_score', $e->getMessage() );
		}
		$per_hole = array();
		foreach ( $worked['holes'] as $row ) {
			$per_hole[ $row['hole'] ] = $row['points'];
		}
		$table = Schema::table( 'final_scores' );
		$old   = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE round_id = %d AND team_id = %d AND tenant_id = %d", $round_id, $team_id, $tenant_id ), ARRAY_A );
		$data  = array(
			'points'     => $worked['total'],
			'holes_json' => wp_json_encode( $per_hole ),
			'card_json'  => wp_json_encode( array( 'players' => $card ) ),
			'entered_by' => $user_id,
			'updated_at' => Clock::mysql(),
		);
		if ( is_array( $old ) ) {
			$saved = $wpdb->update(
				$table,
				$data,
				array(
					'id'        => (int) $old['id'],
					'tenant_id' => $tenant_id,
				)
			);
		} else {
			$saved = $wpdb->insert(
				$table,
				MatchRepository::base_row( $tenant_id ) + $data + array(
					'round_id' => $round_id,
					'team_id'  => $team_id,
				)
			);
		}
		if ( false === $saved ) {
			return MatchTransaction::db_error();
		}
		$logged = AuditLogger::log(
			'finals.score',
			'final_round',
			$round_id,
			__( 'Final round score entered', 'cgc' ),
			is_array( $old ) ? array(
				'team_id' => $team_id,
				'points'  => (int) $old['points'],
			) : null,
			array(
				'team_id' => $team_id,
				'points'  => $worked['total'],
			),
			$tenant_id
		);
		if ( false === $logged ) {
			return MatchTransaction::db_error();
		}
		return array(
			'points' => $worked['total'],
			'holes'  => $per_hole,
		);
	}

	/**
	 * Each player's gross scores as last saved for a team in a round, by player id then hole.
	 *
	 * @param int $round_id  Round.
	 * @param int $team_id   Team.
	 * @param int $tenant_id Tenant.
	 * @return array<int, array<int, int|null>>
	 */
	public static function saved_gross( int $round_id, int $team_id, int $tenant_id = 1 ): array {
		global $wpdb;

		$table = Schema::table( 'final_scores' );
		$saved = $wpdb->get_var( $wpdb->prepare( "SELECT card_json FROM {$table} WHERE round_id = %d AND team_id = %d AND tenant_id = %d", $round_id, $team_id, $tenant_id ) );
		$card  = is_string( $saved ) ? json_decode( $saved, true ) : null;
		$out   = array();
		foreach ( is_array( $card ) && is_array( $card['players'] ?? null ) ? $card['players'] : array() as $player ) {
			foreach ( is_array( $player['gross'] ?? null ) ? $player['gross'] : array() as $hole => $gross ) {
				$out[ (int) $player['player_id'] ][ (int) $hole ] = null === $gross ? null : (int) $gross;
			}
		}
		return $out;
	}

	/**
	 * Records who won a matchplay round of the Grand Final: one of the two best teams after the rounds before it.
	 *
	 * @param int    $round_id  Round.
	 * @param int    $winner_id Winning team.
	 * @param string $margin    Margin text, such as "3&2".
	 * @param int    $tenant_id Tenant.
	 * @return bool|WP_Error
	 */
	public static function record_matchplay( int $round_id, int $winner_id, string $margin, int $tenant_id = 1 ): bool|WP_Error {
		global $wpdb;

		$round = self::round( $round_id, $tenant_id );
		$event = null === $round ? null : self::event( (int) $round['event_id'], $tenant_id );
		if ( null === $round || null === $event || self::OPEN !== (string) $event['status'] || GrandFinalStandings::MATCHPLAY !== (string) $round['format'] ) {
			return new WP_Error( 'cgc_bad_round', __( 'That is not a matchplay round of an open event.', 'cgc' ) );
		}
		if ( (int) $round['round_no'] < 2 || ! self::rounds_complete_before( (int) $event['id'], (int) $round['round_no'], $tenant_id ) ) {
			return new WP_Error( 'cgc_rounds_open', __( 'A matchplay result needs every earlier round scored for every team first.', 'cgc' ) );
		}
		if ( ! in_array( $winner_id, self::finalists( $event, $round, $tenant_id ), true ) ) {
			return new WP_Error( 'cgc_not_finalist', __( 'The winner must be one of the top two teams after the earlier rounds.', 'cgc' ) );
		}
		$before = array( 'winner_team_id' => $round['winner_team_id'] );
		if ( false === $wpdb->update(
			Schema::table( 'final_rounds' ),
			array(
				'winner_team_id' => $winner_id,
				'margin_text'    => '' === $margin ? null : mb_substr( $margin, 0, 40 ),
				'updated_at'     => Clock::mysql(),
			),
			array(
				'id'        => $round_id,
				'tenant_id' => $tenant_id,
			)
		) ) {
			return MatchTransaction::db_error();
		}
		return false === AuditLogger::log( 'finals.matchplay', 'final_round', $round_id, __( 'Matchplay final result recorded', 'cgc' ), $before, array( 'winner_team_id' => $winner_id ), $tenant_id ) ? MatchTransaction::db_error() : true;
	}

	/**
	 * Whether every round before a round number is complete: every team scored in each Stableford round and each matchplay
	 * round decided.
	 *
	 * @param int $event_id  Event.
	 * @param int $round_no  Round number.
	 * @param int $tenant_id Tenant.
	 */
	private static function rounds_complete_before( int $event_id, int $round_no, int $tenant_id ): bool {
		$data = self::round_data( $event_id, $tenant_id );
		foreach ( $data['rounds'] as $round ) {
			if ( $round['round_no'] >= $round_no ) {
				continue;
			}
			if ( GrandFinalStandings::MATCHPLAY === $round['format'] ) {
				if ( null === $round['winner_team_id'] ) {
					return false;
				}
				continue;
			}
			if ( count( $round['scores'] ) < count( $data['teams'] ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * The two teams that play a matchplay round: the top two of the rounds before it.
	 *
	 * @param array<string, mixed> $event     Event row.
	 * @param array<string, mixed> $round     The matchplay round.
	 * @param int                  $tenant_id Tenant.
	 * @return list<int>
	 */
	public static function finalists( array $event, array $round, int $tenant_id = 1 ): array {
		$data = self::round_data( (int) $event['id'], $tenant_id );
		$prev = array_values( array_filter( $data['rounds'], static fn( array $r ): bool => $r['round_no'] < (int) $round['round_no'] ) );
		return GrandFinalStandings::finalists( self::sets( $prev ), $data['indexes'], $data['teams'], self::seed( $event ) );
	}

	/**
	 * The rounds in the shape GrandFinalStandings reads.
	 *
	 * @param list<array<string, mixed>> $rounds From round_data().
	 * @return list<array{format: string, scores: list<array{team_id: int, points: int, holes: array<int, int>}>, winner_team_id: int|null}>
	 */
	private static function sets( array $rounds ): array {
		return array_map(
			static fn( array $r ): array => array(
				'format'         => $r['format'],
				'scores'         => $r['scores'],
				'winner_team_id' => $r['winner_team_id'],
			),
			$rounds
		);
	}

	/**
	 * The rounds of an event with every team's score, plus the team list and indexes the ranking needs.
	 *
	 * @param int $event_id  Event.
	 * @param int $tenant_id Tenant.
	 * @return array{rounds: list<array{id: int, round_no: int, format: string, winner_team_id: int|null, scores: list<array{team_id: int, points: int, holes: array<int, int>}>}>, teams: list<int>, indexes: array<int, float|null>}
	 */
	private static function round_data( int $event_id, int $tenant_id ): array {
		global $wpdb;

		$table   = Schema::table( 'final_scores' );
		$teams   = array();
		$indexes = array();
		foreach ( self::entries( $event_id, true, $tenant_id ) as $entry ) {
			$teams[]                            = (int) $entry['team_id'];
			$indexes[ (int) $entry['team_id'] ] = self::combined_index( (int) $entry['team_id'], $tenant_id );
		}
		$out = array();
		foreach ( self::rounds( $event_id, $tenant_id ) as $round ) {
			$rows   = $wpdb->get_results( $wpdb->prepare( "SELECT team_id, points, holes_json FROM {$table} WHERE round_id = %d AND tenant_id = %d", (int) $round['id'], $tenant_id ), ARRAY_A );
			$scores = array();
			foreach ( is_array( $rows ) ? $rows : array() as $row ) {
				if ( ! in_array( (int) $row['team_id'], $teams, true ) ) {
					continue;
				}
				$holes = json_decode( (string) $row['holes_json'], true );
				$map   = array();
				foreach ( is_array( $holes ) ? $holes : array() as $hole => $points ) {
					$map[ (int) $hole ] = (int) $points;
				}
				$scores[] = array(
					'team_id' => (int) $row['team_id'],
					'points'  => (int) $row['points'],
					'holes'   => $map,
				);
			}
			$out[] = array(
				'id'             => (int) $round['id'],
				'round_no'       => (int) $round['round_no'],
				'format'         => (string) $round['format'],
				'winner_team_id' => empty( $round['winner_team_id'] ) ? null : (int) $round['winner_team_id'],
				'scores'         => $scores,
			);
		}
		return array(
			'rounds'  => $out,
			'teams'   => $teams,
			'indexes' => $indexes,
		);
	}

	/**
	 * The seed of an event's tie-break draw: the recorded one, or a fixed preview seed until the event is closed.
	 *
	 * @param array<string, mixed> $event Event row.
	 */
	public static function seed( array $event ): string {
		return '' !== (string) ( $event['tie_seed'] ?? '' ) ? (string) $event['tie_seed'] : 'preview-' . (int) $event['id'];
	}

	/**
	 * The leaderboard of an event: Stableford points in each round, the rank, and how each tie was split.
	 *
	 * @param int $event_id  Event.
	 * @param int $tenant_id Tenant.
	 * @return array{rows: list<array<string, mixed>>, complete: bool, needs_draw: bool, missing: list<string>}|WP_Error
	 */
	public static function leaderboard( int $event_id, int $tenant_id = 1 ): array|WP_Error {
		$event = self::event( $event_id, $tenant_id );
		if ( null === $event ) {
			return new WP_Error( 'cgc_bad_event', __( 'That event does not exist.', 'cgc' ) );
		}
		$data    = self::round_data( $event_id, $tenant_id );
		$entries = array();
		foreach ( self::entries( $event_id, true, $tenant_id ) as $entry ) {
			$entries[ (int) $entry['team_id'] ] = $entry;
		}

		$ranked  = GrandFinalStandings::standings( self::sets( $data['rounds'] ), $data['indexes'], $data['teams'], self::seed( $event ) );
		$missing = array();
		foreach ( $data['rounds'] as $round ) {
			if ( GrandFinalStandings::MATCHPLAY === $round['format'] ) {
				if ( null === $round['winner_team_id'] ) {
					$missing[] = sprintf(
						/* translators: %d: round number. */
						__( 'Round %d (matchplay result)', 'cgc' ),
						$round['round_no']
					);
				}
				continue;
			}
			$scored = array_map( static fn( array $s ): int => $s['team_id'], $round['scores'] );
			foreach ( $data['teams'] as $team ) {
				if ( ! in_array( $team, $scored, true ) ) {
					$missing[] = sprintf(
						/* translators: 1: team name, 2: round number. */
						__( '%1$s, round %2$d', 'cgc' ),
						(string) $entries[ $team ]['team_name'],
						$round['round_no']
					);
				}
			}
		}
		if ( self::COMPLETE === (string) $event['status'] ) {
			// A finished event shows the order that was stored when it closed, not one worked out again from today's indexes.
			$position = array();
			foreach ( $entries as $team => $entry ) {
				$position[ $team ] = (int) ( $entry['position'] ?? 0 );
			}
			if ( ! in_array( 0, $position, true ) ) {
				usort( $ranked, static fn( array $a, array $b ): int => $position[ $a['team_id'] ] <=> $position[ $b['team_id'] ] );
				foreach ( $ranked as $i => $row ) {
					$ranked[ $i ]['rank']  = $position[ $row['team_id'] ];
					$ranked[ $i ]['drawn'] = false;
				}
			}
		}
		$rows = array();
		foreach ( $ranked as $row ) {
			$entry     = $entries[ $row['team_id'] ];
			$per_round = array();
			foreach ( $data['rounds'] as $round ) {
				$per_round[ $round['round_no'] ] = null;
				foreach ( $round['scores'] as $score ) {
					if ( $score['team_id'] === $row['team_id'] ) {
						$per_round[ $round['round_no'] ] = $score['points'];
					}
				}
			}
			$rows[] = $row + array(
				'name'    => (string) $entry['team_name'],
				'route'   => (string) $entry['route'],
				'penalty' => ! empty( $entry['penalty'] ),
				'rounds'  => $per_round,
				'status'  => (string) $entry['status'],
			);
		}
		return array(
			'rows'       => $rows,
			'complete'   => array() === $missing && array() !== $rows,
			'needs_draw' => Leaderboard::needs_draw( $ranked ),
			'missing'    => $missing,
		);
	}

	/**
	 * Closes an event: records the final order, and for a Regional Final sends the top places to the Grand Final with the
	 * penalty removed. A tie that nothing else splits is settled by a random draw whose seed is stored and audited.
	 *
	 * @param int $event_id  Event.
	 * @param int $user_id   Who.
	 * @param int $tenant_id Tenant.
	 * @return array{qualified: list<int>}|WP_Error
	 */
	public static function close_event( int $event_id, int $user_id, int $tenant_id = 1 ): array|WP_Error {
		return MatchTransaction::run(
			$tenant_id,
			static function () use ( $event_id, $user_id, $tenant_id ): array|WP_Error {
				return self::close_in_transaction( $event_id, $user_id, $tenant_id );
			}
		);
	}

	/**
	 * The work of close_event(), inside the caller's transaction.
	 *
	 * @param int $event_id  Event.
	 * @param int $user_id   Who.
	 * @param int $tenant_id Tenant.
	 * @return array{qualified: list<int>}|WP_Error
	 */
	private static function close_in_transaction( int $event_id, int $user_id, int $tenant_id ): array|WP_Error {
		global $wpdb;

		$event = self::event( $event_id, $tenant_id );
		if ( null === $event || self::OPEN !== (string) $event['status'] ) {
			return new WP_Error( 'cgc_bad_event', __( 'That event is already closed.', 'cgc' ) );
		}
		$waiting = QualificationService::pending( $event, $tenant_id );
		if ( array() !== $waiting ) {
			return new WP_Error( 'cgc_qualification_pending', __( 'Not everyone has qualified yet: ', 'cgc' ) . implode( '; ', array_slice( $waiting, 0, 6 ) ) . '.' );
		}
		$board = self::leaderboard( $event_id, $tenant_id );
		if ( is_wp_error( $board ) ) {
			return $board;
		}
		if ( ! $board['complete'] ) {
			return new WP_Error( 'cgc_scores_missing', __( 'Scores are missing: ', 'cgc' ) . implode( '; ', array_slice( $board['missing'], 0, 6 ) ) );
		}
		if ( $board['needs_draw'] && '' === (string) $event['tie_seed'] ) {
			$event['tie_seed'] = bin2hex( random_bytes( 8 ) );
			if ( false === $wpdb->update(
				Schema::table( 'final_events' ),
				array(
					'tie_seed'   => $event['tie_seed'],
					'updated_at' => Clock::mysql(),
				),
				array(
					'id'        => $event_id,
					'tenant_id' => $tenant_id,
				)
			) ) {
				return MatchTransaction::db_error();
			}
			$board = self::leaderboard( $event_id, $tenant_id );
			if ( is_wp_error( $board ) ) {
				return $board;
			}
		}
		$regional  = self::REGIONAL === (string) $event['kind'];
		$places    = $regional ? self::places( $event, $tenant_id ) : 0;
		$entries   = Schema::table( 'final_entries' );
		$qualified = array();
		foreach ( $board['rows'] as $row ) {
			$goes   = $regional && $row['rank'] <= $places;
			$status = $regional ? ( $goes ? 'qualified' : 'eliminated' ) : 'finished';
			if ( false === $wpdb->query( $wpdb->prepare( "UPDATE {$entries} SET status = %s, position = %d, updated_at = %s WHERE event_id = %d AND team_id = %d AND tenant_id = %d", $status, $row['rank'], Clock::mysql(), $event_id, $row['team_id'], $tenant_id ) ) ) {
				return MatchTransaction::db_error();
			}
			if ( $goes ) {
				$qualified[ (int) $row['team_id'] ] = (string) $row['route'];
			}
		}
		if ( array() !== $qualified ) {
			$grand = self::ensure_event( (int) $event['tournament_id'], self::GRAND, null, $tenant_id );
			if ( is_wp_error( $grand ) ) {
				return $grand;
			}
			foreach ( $qualified as $team => $route ) {
				$had  = null !== self::entry_of( (int) $grand['id'], $team, $tenant_id );
				$made = self::add_entry( (int) $grand['id'], $team, $route, null, null, $tenant_id );
				if ( is_wp_error( $made ) ) {
					return $made;
				}
				TeamRepository::set_status( $team, 'qualified', $tenant_id );
				if ( ! $had ) {
					NotificationService::qualified( $team, (string) $grand['name'], $tenant_id );
				}
			}
		}
		$closed = $wpdb->update(
			Schema::table( 'final_events' ),
			array(
				'status'     => self::COMPLETE,
				'closed_at'  => Clock::mysql(),
				'updated_at' => Clock::mysql(),
			),
			array(
				'id'        => $event_id,
				'tenant_id' => $tenant_id,
			)
		);
		if ( false === $closed ) {
			return MatchTransaction::db_error();
		}
		$order  = array_map(
			static fn( array $r ): array => array(
				'team_id'    => $r['team_id'],
				'rank'       => $r['rank'],
				'points'     => $r['points'],
				'decided_by' => $r['decided_by'],
			),
			$board['rows']
		);
		$logged = AuditLogger::log(
			'finals.close',
			'final_event',
			$event_id,
			sprintf(
				/* translators: %s: event name. */
				__( '%s closed', 'cgc' ),
				(string) $event['name']
			),
			array( 'status' => self::OPEN ),
			array(
				'order'    => $order,
				'tie_seed' => (string) $event['tie_seed'],
				'user_id'  => $user_id,
			),
			$tenant_id
		);
		return false === $logged ? MatchTransaction::db_error() : array( 'qualified' => array_keys( $qualified ) );
	}
}
