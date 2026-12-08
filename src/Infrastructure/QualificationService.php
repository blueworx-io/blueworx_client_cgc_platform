<?php
/**
 * The qualification engine: sends the winners of a finished group to their final.
 *
 * @package CGC\Championship
 */

declare(strict_types=1);

namespace CGC\Championship\Infrastructure;

use CGC\Championship\Clock;
use CGC\Championship\Domain\Championship\ChampionshipTemplate;
use CGC\Championship\Domain\Finals\QualificationRules;
use WP_Error;

// Table names come from Schema::table(), never from input.
// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared

/**
 * BUILD_BRIEF section 6, "Stage qualification rules". When the Main final and the 2nd Chance final of a group are played:
 *
 * - UK and Europe group: the Main winner and the 2nd Chance winner are entered in that region's Regional Final (the 2nd
 *   Chance team carries the penalty there).
 * - Rest of World group: the two play a Group Final (Main winner at home, 28 Sep to 20 Oct) and the winner is entered in
 *   the Grand Final.
 *
 * Each team's route is stored on the team (main, second_chance, group_final). A team that qualifies by playing keeps that
 * route even if it also holds a Golden Ticket: the ticket entry is set aside and the spot is not passed down. Everything is
 * safe to run again: it only changes what differs. It writes with the caller's transaction (the cgc_match_changed hook runs
 * inside the match's), and the "Work out qualifiers" button runs it in its own.
 */
final class QualificationService {

	/**
	 * Hooks the engine to every finished match.
	 */
	public static function register(): void {
		add_action( 'cgc_match_changed', array( self::class, 'on_match_changed' ), 20, 2 );
	}

	/**
	 * Hook cgc_match_changed: when the last match of a group bracket or a Group Final is finished, qualifies the teams. A
	 * failure here never undoes the match: the Finals screen shows what is missing and its button runs this again.
	 *
	 * @param int $match_id  Match.
	 * @param int $tenant_id Tenant.
	 */
	public static function on_match_changed( $match_id, $tenant_id = 1 ): void {
		$fixture = MatchRepository::get( (int) $match_id, (int) $tenant_id );
		// A result that waits for an organiser's approval (Auto-advance winners off) qualifies nobody until it is released.
		if ( null === $fixture || MatchRepository::COMPLETED !== (string) $fixture['status'] || '' !== (string) ( $fixture['advance_state'] ?? '' ) || empty( $fixture['group_id'] ) ) {
			return;
		}
		if ( 'final' === (string) $fixture['bracket'] ) {
			self::group_final_done( $fixture, (int) $tenant_id );
			return;
		}
		if ( in_array( (string) $fixture['bracket'], array( 'main', 'second_chance' ), true ) && self::is_bracket_final( $fixture, (int) $tenant_id ) ) {
			self::evaluate_group( (int) $fixture['group_id'], (int) $tenant_id );
		}
	}

	/**
	 * Whether a match is the last round of its bracket.
	 *
	 * @param array<string, mixed> $fixture     Match row.
	 * @param int                  $tenant_id Tenant.
	 */
	private static function is_bracket_final( array $fixture, int $tenant_id ): bool {
		global $wpdb;

		$table = Schema::table( 'matches' );
		$last  = (int) $wpdb->get_var( $wpdb->prepare( "SELECT MAX(round_no) FROM {$table} WHERE group_id = %d AND bracket = %s AND tenant_id = %d", (int) $fixture['group_id'], (string) $fixture['bracket'], $tenant_id ) );
		return (int) $fixture['round_no'] === $last;
	}

	/**
	 * The winner of a bracket's last match, or null while it is not decided (or its winner has left).
	 *
	 * @param int    $group_id  Group.
	 * @param string $bracket   main or second_chance.
	 * @param int    $tenant_id Tenant.
	 */
	public static function bracket_winner( int $group_id, string $bracket, int $tenant_id = 1 ): ?int {
		global $wpdb;

		$table = Schema::table( 'matches' );
		$final = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE group_id = %d AND bracket = %s AND tenant_id = %d ORDER BY round_no DESC, slot ASC LIMIT 1", $group_id, $bracket, $tenant_id ), ARRAY_A );
		if ( ! is_array( $final ) || MatchRepository::COMPLETED !== (string) $final['status'] || '' !== (string) ( $final['advance_state'] ?? '' ) || empty( $final['winner_team_id'] ) ) {
			return null;
		}
		$team = TeamRepository::get( (int) $final['winner_team_id'], $tenant_id );
		if ( null === $team || in_array( (string) $team['status'], array( 'withdrawn', 'dq', 'draft' ), true ) ) {
			return null;
		}
		return (int) $final['winner_team_id'];
	}

	/**
	 * Works out where a group's winners go and records it. Safe to run again.
	 *
	 * @param int $group_id  Group.
	 * @param int $tenant_id Tenant.
	 * @return array{status: string, qualifiers: list<array{team_id: int, route: string, destination: string}>, changed: bool}|WP_Error status is waiting, qualified or no_region.
	 */
	public static function evaluate_group( int $group_id, int $tenant_id = 1 ): array|WP_Error {
		$group = GroupService::get( $group_id, $tenant_id );
		if ( null === $group || empty( $group['draw_published_at'] ) ) {
			return new WP_Error( 'cgc_bad_group', __( 'That group has no published draw.', 'cgc' ) );
		}
		$stage = self::tournament_of_stage( (int) $group['stage_id'], $tenant_id );
		if ( null === $stage ) {
			return new WP_Error( 'cgc_bad_group', __( 'That group has no stage.', 'cgc' ) );
		}
		$tournament = (int) $stage['tournament_id'];
		$kind       = (string) ( $group['region_kind'] ?? '' );
		$main       = self::bracket_winner( $group_id, 'main', $tenant_id );
		$second     = self::bracket_winner( $group_id, 'second_chance', $tenant_id );
		$rule       = QualificationRules::for_stage( 'group_ko', (string) $stage['qualification_rule_json'] );
		$qualifiers = QualificationRules::group_qualifiers( $kind, $main, $second, $rule );
		$result     = array(
			'status'     => array() === $qualifiers ? 'waiting' : 'qualified',
			'qualifiers' => $qualifiers,
			'changed'    => false,
		);
		if ( '' === $kind ) {
			$result['status'] = 'no_region';
			return $result;
		}
		$changed = false;

		// The route of each team, stored on the team.
		foreach ( $qualifiers as $q ) {
			$changed = self::set_route( $q['team_id'], $q['route'], $tenant_id ) || $changed;
		}

		if ( ChampionshipTemplate::KIND_ROW === $kind ) {
			if ( null !== $main && null !== $second ) {
				$made = self::ensure_group_final( $group, $stage, $main, $second, $tenant_id );
				if ( is_wp_error( $made ) ) {
					return $made;
				}
				$changed = $made || $changed;
			}
			// A Group Final that was settled without a result being entered (a refund's walkover) still sends its winner on.
			$changed = self::reconcile_group_final( $group, $tenant_id ) || $changed;
		} else {
			$wanted = array();
			$event  = null;
			if ( array() !== $qualifiers ) {
				$event = FinalsService::ensure_event( $tournament, FinalsService::REGIONAL, empty( $group['region_id'] ) ? null : (int) $group['region_id'], $tenant_id );
				if ( is_wp_error( $event ) ) {
					return $event;
				}
			}
			foreach ( $qualifiers as $q ) {
				$wanted[] = $q['team_id'];
				$had      = null !== FinalsService::entry_of( (int) $event['id'], $q['team_id'], $tenant_id );
				$entry    = FinalsService::add_entry( (int) $event['id'], $q['team_id'], $q['route'], $group_id, null, $tenant_id );
				if ( is_wp_error( $entry ) ) {
					return $entry;
				}
				$aside   = self::set_aside_ticket( $q['team_id'], (int) $event['id'], $tournament, $tenant_id );
				$changed = ( ! $had || $aside ) || $changed;
				if ( ! $had ) {
					NotificationService::qualified( $q['team_id'], (string) $event['name'], $tenant_id );
				}
			}
			$changed = self::withdraw_stale( $group_id, FinalsService::REGIONAL, $wanted, $tenant_id ) || $changed;
		}

		$result['changed'] = $changed;
		if ( $changed ) {
			$logged = AuditLogger::log(
				'qualification.group',
				'group',
				$group_id,
				__( 'Group winners sent to their final', 'cgc' ),
				null,
				array(
					'main_winner'          => $main,
					'second_chance_winner' => $second,
					'qualifiers'           => $qualifiers,
				),
				$tenant_id
			);
			if ( false === $logged ) {
				return MatchTransaction::db_error();
			}
		}
		return $result;
	}

	/**
	 * Runs evaluate_group() in its own transaction (the button on the Finals screen).
	 *
	 * @param int $group_id  Group.
	 * @param int $tenant_id Tenant.
	 * @return array{status: string, qualifiers: list<array{team_id: int, route: string, destination: string}>, changed: bool}|WP_Error
	 */
	public static function evaluate_group_now( int $group_id, int $tenant_id = 1 ): array|WP_Error {
		return MatchTransaction::run(
			$tenant_id,
			static fn(): array|WP_Error => self::evaluate_group( $group_id, $tenant_id )
		);
	}

	/**
	 * The group stage row of a stage id.
	 *
	 * @param int $stage_id  Stage.
	 * @param int $tenant_id Tenant.
	 * @return array<string, mixed>|null
	 */
	private static function tournament_of_stage( int $stage_id, int $tenant_id ): ?array {
		global $wpdb;

		$table = Schema::table( 'stages' );
		$row   = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d AND tenant_id = %d", $stage_id, $tenant_id ), ARRAY_A );
		return is_array( $row ) ? $row : null;
	}

	/**
	 * Stores a team's route when it differs.
	 *
	 * @param int    $team_id   Team.
	 * @param string $route     Route.
	 * @param int    $tenant_id Tenant.
	 * @return bool Whether it changed.
	 */
	private static function set_route( int $team_id, string $route, int $tenant_id ): bool {
		global $wpdb;

		$table = Schema::table( 'teams' );
		return 1 === $wpdb->query( $wpdb->prepare( "UPDATE {$table} SET route = %s, updated_at = %s WHERE id = %d AND tenant_id = %d AND route <> %s", $route, Clock::mysql(), $team_id, $tenant_id, $route ) );
	}

	/**
	 * A team that qualifies by playing keeps that route: its Golden Ticket entry in another event is set aside (the ticket
	 * stays accepted as the backup, and the spot is not passed down).
	 *
	 * @param int $team_id       Team.
	 * @param int $keep_event_id The event it now plays in.
	 * @param int $tournament_id Tournament.
	 * @param int $tenant_id     Tenant.
	 * @return bool Whether an entry was set aside.
	 */
	private static function set_aside_ticket( int $team_id, int $keep_event_id, int $tournament_id, int $tenant_id ): bool {
		global $wpdb;

		$entries = Schema::table( 'final_entries' );
		$events  = Schema::table( 'final_events' );
		$count   = $wpdb->query(
			$wpdb->prepare(
				"UPDATE {$entries} SET status = 'superseded', updated_at = %s WHERE team_id = %d AND tenant_id = %d AND route = 'golden_ticket' AND status = 'entered' AND event_id <> %d
				AND event_id IN ( SELECT id FROM {$events} WHERE tournament_id = %d AND kind = 'regional_final' AND status = 'open' )",
				Clock::mysql(),
				$team_id,
				$tenant_id,
				$keep_event_id,
				$tournament_id
			)
		);
		return is_int( $count ) && $count > 0;
	}

	/**
	 * Takes a group's entries out of an event kind when its winner is no longer the same team (an override), unless that
	 * team has scores already.
	 *
	 * @param int             $group_id  Group.
	 * @param string          $kind      regional_final or grand_final.
	 * @param array<int, int> $keep      Teams that stay.
	 * @param int             $tenant_id Tenant.
	 * @return bool Whether any entry was withdrawn.
	 */
	private static function withdraw_stale( int $group_id, string $kind, array $keep, int $tenant_id ): bool {
		global $wpdb;

		$entries = Schema::table( 'final_entries' );
		$events  = Schema::table( 'final_events' );
		$scores  = Schema::table( 'final_scores' );
		$rounds  = Schema::table( 'final_rounds' );
		$rows    = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT e.id, e.team_id FROM {$entries} e JOIN {$events} v ON v.id = e.event_id WHERE e.source_group_id = %d AND e.tenant_id = %d AND e.status = 'entered' AND v.kind = %s AND v.status = 'open'
				AND NOT EXISTS ( SELECT 1 FROM {$scores} s JOIN {$rounds} r ON r.id = s.round_id WHERE r.event_id = e.event_id AND s.team_id = e.team_id )",
				$group_id,
				$tenant_id,
				$kind
			),
			ARRAY_A
		);
		$any     = false;
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			if ( in_array( (int) $row['team_id'], $keep, true ) ) {
				continue;
			}
			$wpdb->update(
				$entries,
				array(
					'status'     => 'withdrawn',
					'updated_at' => Clock::mysql(),
				),
				array(
					'id'        => (int) $row['id'],
					'tenant_id' => $tenant_id,
				)
			);
			$any = true;
			if ( FinalsService::REGIONAL === $kind ) {
				self::restore_ticket( (int) $row['team_id'], $tenant_id );
			}
		}
		return $any;
	}

	/**
	 * A team that lost the place it earned by playing falls back on its accepted Golden Ticket (the automatic backup), unless
	 * it still holds another Regional Final place it earned by playing.
	 *
	 * @param int $team_id   Team.
	 * @param int $tenant_id Tenant.
	 */
	private static function restore_ticket( int $team_id, int $tenant_id ): void {
		global $wpdb;

		$tickets = Schema::table( 'golden_tickets' );
		$entries = Schema::table( 'final_entries' );
		$events  = Schema::table( 'final_events' );
		$ticket  = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$tickets} WHERE team_id = %d AND tenant_id = %d AND status = 'accepted' AND event_id IS NOT NULL ORDER BY id DESC LIMIT 1", $team_id, $tenant_id ), ARRAY_A );
		$event   = is_array( $ticket ) ? FinalsService::event( (int) $ticket['event_id'], $tenant_id ) : null;
		if ( null === $event || FinalsService::OPEN !== (string) $event['status'] ) {
			return;
		}
		$earned = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$entries} e JOIN {$events} v ON v.id = e.event_id WHERE e.team_id = %d AND e.tenant_id = %d AND e.route IN ( 'main', 'second_chance' ) AND e.status = 'entered' AND v.kind = 'regional_final'", $team_id, $tenant_id ) );
		if ( $earned > 0 ) {
			return;
		}
		if ( ! is_wp_error( FinalsService::add_entry( (int) $event['id'], $team_id, QualificationRules::ROUTE_GOLDEN_TICKET, null, (int) $ticket['id'], $tenant_id ) ) ) {
			self::set_route( $team_id, QualificationRules::ROUTE_GOLDEN_TICKET, $tenant_id );
		}
	}

	/**
	 * Makes (or updates) the Group Final of a Rest of World group: Main winner at home against the 2nd Chance winner, in the
	 * Group Final window (28 Sep to 20 Oct). A match already played is left alone.
	 *
	 * @param array<string, mixed> $group     Group row.
	 * @param array<string, mixed> $stage     The group's own stage row.
	 * @param int                  $main      Main winner.
	 * @param int                  $second    2nd Chance winner.
	 * @param int                  $tenant_id Tenant.
	 * @return bool|WP_Error Whether anything changed.
	 */
	private static function ensure_group_final( array $group, array $stage, int $main, int $second, int $tenant_id ): bool|WP_Error {
		global $wpdb;

		$final_stage = FinalsService::stage( (int) $stage['tournament_id'], 'group_final', $tenant_id );
		if ( null === $final_stage ) {
			return new WP_Error( 'cgc_no_stage', __( 'The tournament has no Group Final stage.', 'cgc' ) );
		}
		$matches  = Schema::table( 'matches' );
		$existing = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$matches} WHERE group_id = %d AND bracket = 'final' AND tenant_id = %d ORDER BY id ASC LIMIT 1", (int) $group['id'], $tenant_id ), ARRAY_A );
		if ( is_array( $existing ) ) {
			if ( (int) $existing['team_a_id'] === $main && (int) $existing['team_b_id'] === $second ) {
				return false;
			}
			if ( ! in_array( (string) $existing['status'], MatchAdvancer::UNPLAYED, true ) ) {
				return false; // Already played: an organiser decides (CGC > Progression).
			}
			$done      = $wpdb->update(
				$matches,
				array(
					'team_a_id'    => $main,
					'team_b_id'    => $second,
					'home_team_id' => $main,
					// A new opponent has not agreed the old tee time, course or dates.
					'status'       => MatchRepository::OPEN,
					'scheduled_at' => null,
					'course_id'    => null,
					'updated_at'   => Clock::mysql(),
				),
				array(
					'id'        => (int) $existing['id'],
					'tenant_id' => $tenant_id,
				)
			);
			$proposals = Schema::table( 'match_proposals' );
			$now       = Clock::mysql();
			if ( false === $done || false === $wpdb->query( $wpdb->prepare( "UPDATE {$proposals} SET status = 'expired', responded_at = %s, updated_at = %s WHERE match_id = %d AND tenant_id = %d AND status = 'open'", $now, $now, (int) $existing['id'], $tenant_id ) ) ) {
				return MatchTransaction::db_error();
			}
			return true;
		}

		$rounds = Schema::table( 'rounds' );
		$base   = MatchRepository::base_row( $tenant_id );
		$ok     = $wpdb->insert(
			$rounds,
			$base + array(
				'stage_id'  => (int) $final_stage['id'],
				'group_id'  => (int) $group['id'],
				'bracket'   => 'final',
				'round_no'  => 1,
				'opens_at'  => $final_stage['starts_at'],
				'closes_at' => $final_stage['ends_at'],
			)
		);
		if ( false === $ok ) {
			return MatchTransaction::db_error();
		}
		$round_id  = (int) $wpdb->insert_id;
		$main_last = $wpdb->get_var( $wpdb->prepare( "SELECT code FROM {$matches} WHERE group_id = %d AND bracket = 'main' AND tenant_id = %d ORDER BY round_no DESC LIMIT 1", (int) $group['id'], $tenant_id ) );
		$code      = is_string( $main_last ) && 1 === preg_match( '/-M-R\d+-\d+$/', $main_last ) ? (string) preg_replace( '/-M-R\d+-\d+$/', '-F-R1-01', $main_last ) : 'CGC-GF-' . (int) $group['id'];
		$ok        = $wpdb->insert(
			$matches,
			$base + array(
				'stage_id'     => (int) $final_stage['id'],
				'group_id'     => (int) $group['id'],
				'bracket'      => 'final',
				'round_no'     => 1,
				'slot'         => 1,
				'code'         => $code,
				'team_a_id'    => $main,
				'team_b_id'    => $second,
				'home_team_id' => $main,
				'status'       => MatchRepository::OPEN,
				'deadline_at'  => $final_stage['ends_at'],
				'source'       => 'admin',
			)
		);
		if ( false === $ok ) {
			return MatchTransaction::db_error();
		}
		$match_id = (int) $wpdb->insert_id;
		if ( function_exists( 'as_schedule_single_action' ) ) {
			$opens = MatchRepository::time( (string) $final_stage['starts_at'] );
			if ( null !== $opens && $opens > Clock::now() ) {
				as_schedule_single_action( $opens->getTimestamp(), 'cgc_round_open', array( $round_id ), 'cgc' );
			}
		}
		do_action( 'cgc_match_changed', $match_id, $tenant_id );
		return true;
	}

	/**
	 * A Group Final is finished or its result changed: its winner is entered in the Grand Final with the route group_final,
	 * and a team that is no longer the winner (a ruling made it a double forfeit, or the other team won) is taken out unless
	 * it already has scores.
	 *
	 * @param array<string, mixed> $fixture   The Group Final match.
	 * @param int                  $tenant_id Tenant.
	 * @return bool Whether anything changed.
	 */
	private static function group_final_done( array $fixture, int $tenant_id ): bool {
		$stage = self::tournament_of_stage( (int) $fixture['stage_id'], $tenant_id );
		if ( null === $stage || 'group_final' !== (string) $stage['type'] ) {
			return false;
		}
		$winner = empty( $fixture['winner_team_id'] ) ? 0 : (int) $fixture['winner_team_id'];
		$team   = $winner > 0 ? TeamRepository::get( $winner, $tenant_id ) : null;
		$valid  = null !== $team && ! in_array( (string) $team['status'], array( 'withdrawn', 'dq', 'draft' ), true );
		$grand  = FinalsService::ensure_event( (int) $stage['tournament_id'], FinalsService::GRAND, null, $tenant_id );
		if ( is_wp_error( $grand ) ) {
			return false;
		}
		$changed = self::withdraw_stale( (int) $fixture['group_id'], FinalsService::GRAND, $valid ? array( $winner ) : array(), $tenant_id );
		if ( ! $valid ) {
			return $changed;
		}
		$had   = null !== FinalsService::entry_of( (int) $grand['id'], $winner, $tenant_id );
		$entry = FinalsService::add_entry( (int) $grand['id'], $winner, QualificationRules::ROUTE_GROUP_FINAL, (int) $fixture['group_id'], null, $tenant_id );
		if ( is_wp_error( $entry ) ) {
			return $changed;
		}
		self::set_route( $winner, QualificationRules::ROUTE_GROUP_FINAL, $tenant_id );
		TeamRepository::set_status( $winner, 'qualified', $tenant_id );
		if ( ! $had ) {
			AuditLogger::log( 'qualification.group_final', 'group', (int) $fixture['group_id'], __( 'Group Final winner sent to the Grand Final', 'cgc' ), null, array( 'team_id' => $winner ), $tenant_id );
			NotificationService::qualified( $winner, (string) $grand['name'], $tenant_id );
		}
		return ! $had || $changed;
	}

	/**
	 * Sends on the winner of a group's finished Group Final, however its result was recorded (the hook may have missed a
	 * result a refund settled).
	 *
	 * @param array<string, mixed> $group     Group row.
	 * @param int                  $tenant_id Tenant.
	 * @return bool Whether anything changed.
	 */
	private static function reconcile_group_final( array $group, int $tenant_id ): bool {
		global $wpdb;

		$matches = Schema::table( 'matches' );
		$final   = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$matches} WHERE group_id = %d AND bracket = 'final' AND tenant_id = %d ORDER BY id ASC LIMIT 1", (int) $group['id'], $tenant_id ), ARRAY_A );
		if ( ! is_array( $final ) || MatchRepository::COMPLETED !== (string) $final['status'] || '' !== (string) ( $final['advance_state'] ?? '' ) ) {
			return false;
		}
		return self::group_final_done( $final, $tenant_id );
	}

	/**
	 * What still has to happen before an event can be closed: every group that feeds it must have its brackets decided and
	 * its winners entered (a Group Final played for a Rest of World group), and the Grand Final also waits for every
	 * Regional Final. Closing earlier would leave late qualifiers out of a finished event.
	 *
	 * @param array<string, mixed> $event     Event row.
	 * @param int                  $tenant_id Tenant.
	 * @return list<string> Plain-language reasons; empty when nothing is pending.
	 */
	public static function pending( array $event, int $tenant_id = 1 ): array {
		global $wpdb;

		$tournament = (int) $event['tournament_id'];
		$grand      = FinalsService::GRAND === (string) $event['kind'];
		$out        = array();
		if ( $grand ) {
			foreach ( FinalsService::events( $tournament, $tenant_id ) as $other ) {
				if ( FinalsService::REGIONAL === (string) $other['kind'] && FinalsService::OPEN === (string) $other['status'] ) {
					/* translators: %s: event name. */
					$out[] = sprintf( __( '%s is not closed yet', 'cgc' ), (string) $other['name'] );
				}
			}
		}
		$matches = Schema::table( 'matches' );
		foreach ( GroupService::all( $tournament, $tenant_id ) as $group ) {
			if ( empty( $group['draw_published_at'] ) ) {
				continue;
			}
			$kind = (string) ( $group['region_kind'] ?? '' );
			if ( ! $grand && ( ChampionshipTemplate::KIND_ROW === $kind || (int) $group['region_id'] !== (int) $event['region_id'] ) ) {
				continue;
			}
			$name = (string) $group['name'];
			foreach ( array( 'main', 'second_chance' ) as $bracket ) {
				// Decided means the last match is finished and released; a winner who has since left is not undecided.
				$last = $wpdb->get_row( $wpdb->prepare( "SELECT status, advance_state FROM {$matches} WHERE group_id = %d AND bracket = %s AND tenant_id = %d ORDER BY round_no DESC, slot ASC LIMIT 1", (int) $group['id'], $bracket, $tenant_id ), ARRAY_A );
				if ( is_array( $last ) && ( MatchRepository::COMPLETED !== (string) $last['status'] || '' !== (string) $last['advance_state'] ) ) {
					/* translators: 1: group name, 2: bracket. */
					$out[] = sprintf( __( '%1$s has not decided its %2$s final', 'cgc' ), $name, 'main' === $bracket ? __( 'Main', 'cgc' ) : __( '2nd Chance', 'cgc' ) );
				}
			}
			if ( $grand && ChampionshipTemplate::KIND_ROW === $kind ) {
				$final = $wpdb->get_row( $wpdb->prepare( "SELECT status, winner_team_id FROM {$matches} WHERE group_id = %d AND bracket = 'final' AND tenant_id = %d LIMIT 1", (int) $group['id'], $tenant_id ), ARRAY_A );
				if ( ! is_array( $final ) || MatchRepository::COMPLETED !== (string) $final['status'] || empty( $final['winner_team_id'] ) ) {
					/* translators: %s: group name. */
					$out[] = sprintf( __( '%s has not played its Group Final', 'cgc' ), $name );
				}
			}
		}
		return array_values( array_unique( $out ) );
	}

	/**
	 * The state of every group of a tournament for the Finals screen.
	 *
	 * @param int $tournament_id Tournament.
	 * @param int $tenant_id     Tenant.
	 * @return list<array<string, mixed>> Group rows with region kind, main and 2nd Chance winner names, the destination and how many teams were sent.
	 */
	public static function overview( int $tournament_id, int $tenant_id = 1 ): array {
		global $wpdb;

		$rule    = FinalsService::rule( $tournament_id, 'group_ko', $tenant_id );
		$out     = array();
		$entries = Schema::table( 'final_entries' );
		foreach ( GroupService::all( $tournament_id, $tenant_id ) as $group ) {
			if ( empty( $group['draw_published_at'] ) ) {
				continue;
			}
			$kind   = (string) ( $group['region_kind'] ?? '' );
			$main   = self::bracket_winner( (int) $group['id'], 'main', $tenant_id );
			$second = self::bracket_winner( (int) $group['id'], 'second_chance', $tenant_id );
			$sent   = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$entries} WHERE source_group_id = %d AND tenant_id = %d AND status NOT IN ( 'withdrawn', 'superseded' )", (int) $group['id'], $tenant_id ) );
			$dest   = QualificationRules::destination( $kind, QualificationRules::ROUTE_MAIN, $rule );
			$out[]  = array(
				'id'          => (int) $group['id'],
				'name'        => (string) $group['name'],
				'region'      => (string) ( $group['region_name'] ?? '' ),
				'kind'        => $kind,
				'main'        => null === $main ? '' : MatchRepository::team_name( $main ),
				'second'      => null === $second ? '' : MatchRepository::team_name( $second ),
				'destination' => (string) $dest,
				'sent'        => $sent,
				'expected'    => count( QualificationRules::group_qualifiers( $kind, $main, $second, $rule ) ),
			);
		}
		return $out;
	}
}
