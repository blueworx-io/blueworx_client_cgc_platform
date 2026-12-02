<?php
/**
 * Background jobs for matches (Action Scheduler, group "cgc").
 *
 * @package CGC\Championship
 */

declare(strict_types=1);

namespace CGC\Championship\Jobs;

use CGC\Championship\Clock;
use CGC\Championship\Domain\Scheduling\Escalation;
use CGC\Championship\Infrastructure\DeadlineService;
use CGC\Championship\Infrastructure\EscalationService;
use CGC\Championship\Infrastructure\MatchRepository;
use CGC\Championship\Infrastructure\Schema;

// Table names come from Schema::table(), never from input.
// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared

/**
 * BUILD_BRIEF section 5, background jobs. Every hook is idempotent. The 15-minute sweeper catches anything a
 * single action missed, so a lost action never costs a forfeit. Every "now" comes from CGC\Clock.
 */
final class MatchJobs {

	public const GROUP    = 'cgc';
	public const INTERVAL = 900;

	/**
	 * Hooks the jobs.
	 */
	public static function register(): void {
		add_action( 'cgc_round_open', array( self::class, 'round_open' ) );
		add_action( 'cgc_proposal_escalate', array( self::class, 'proposal_escalate' ) );
		add_action( 'cgc_round_reminder', array( self::class, 'round_reminder' ) );
		add_action( 'cgc_match_deadline', array( self::class, 'match_deadline' ) );
		add_action( 'cgc_sweeper', array( self::class, 'run_sweeper' ) );
		add_action( 'cgc_match_changed', array( self::class, 'schedule_match' ), 10, 2 );
		add_action( 'cgc_draw_published', array( self::class, 'schedule_group' ), 10, 2 );
		add_action( 'action_scheduler_init', array( self::class, 'ensure_sweeper' ) );
	}

	/**
	 * Keeps the 15-minute sweeper scheduled.
	 */
	public static function ensure_sweeper(): void {
		if ( function_exists( 'as_has_scheduled_action' ) && function_exists( 'as_schedule_recurring_action' ) && ! as_has_scheduled_action( 'cgc_sweeper', array(), self::GROUP ) ) {
			as_schedule_recurring_action( Clock::now()->getTimestamp(), self::INTERVAL, 'cgc_sweeper', array(), self::GROUP );
		}
	}

	/**
	 * Hook cgc_round_open: activates the round's fixtures.
	 *
	 * @param int $round_id Round.
	 */
	public static function round_open( $round_id ): void {
		EscalationService::open_round( (int) $round_id );
	}

	/**
	 * Hook cgc_proposal_escalate.
	 *
	 * @param int $match_id Match.
	 */
	public static function proposal_escalate( $match_id ): void {
		EscalationService::escalate( (int) $match_id );
	}

	/**
	 * Hook cgc_round_reminder.
	 *
	 * @param int $match_id Match.
	 */
	public static function round_reminder( $match_id ): void {
		EscalationService::remind( (int) $match_id );
	}

	/**
	 * Hook cgc_match_deadline.
	 *
	 * @param int $match_id Match.
	 */
	public static function match_deadline( $match_id ): void {
		DeadlineService::apply( (int) $match_id );
	}

	/**
	 * Hook cgc_sweeper: runs one sweep.
	 */
	public static function run_sweeper(): void {
		self::sweep();
	}

	/**
	 * Finds everything that is due and runs it. Also callable directly (the demo console and tests).
	 *
	 * @param int $tenant_id Tenant.
	 * @return array{rounds: int, escalated: int, reminded: int, deadlines: int}
	 */
	public static function sweep( $tenant_id = 1 ): array {
		global $wpdb;

		$tenant_id = (int) $tenant_id > 0 ? (int) $tenant_id : 1;
		$now       = Clock::mysql();
		$matches   = Schema::table( 'matches' );
		$rounds    = Schema::table( 'rounds' );
		$events    = Schema::table( 'match_events' );
		$out       = array(
			'rounds'    => 0,
			'escalated' => 0,
			'reminded'  => 0,
			'deadlines' => 0,
		);

		$round_ids = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT DISTINCT r.id FROM {$rounds} r JOIN {$matches} m ON m.group_id = r.group_id AND m.bracket = r.bracket AND m.round_no = r.round_no
				WHERE r.tenant_id = %d AND r.opens_at <= %s AND m.status = 'open' AND m.team_a_id IS NOT NULL AND m.team_b_id IS NOT NULL
				AND NOT EXISTS ( SELECT 1 FROM {$events} e WHERE e.match_id = m.id AND e.kind = 'activated' )",
				$tenant_id,
				$now
			)
		);
		foreach ( is_array( $round_ids ) ? $round_ids : array() as $id ) {
			$out['rounds'] += EscalationService::open_round( (int) $id, $tenant_id );
		}

		$waiting = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT DISTINCT m.id FROM {$matches} m JOIN {$events} e ON e.match_id = m.id AND e.kind = 'activated'
				WHERE m.tenant_id = %d AND m.status IN ( 'open', 'proposing' ) ORDER BY m.id ASC LIMIT 500",
				$tenant_id
			)
		);
		foreach ( is_array( $waiting ) ? $waiting : array() as $id ) {
			$out['escalated'] += count( EscalationService::escalate( (int) $id, $tenant_id ) );
		}

		$soon = Clock::now()->modify( '+14 days' )->format( 'Y-m-d H:i:s' );
		$near = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT id FROM {$matches} WHERE tenant_id = %d AND status IN ( 'open', 'proposing', 'agreed', 'suspended' ) AND deadline_at > %s AND deadline_at <= %s ORDER BY id ASC LIMIT 500",
				$tenant_id,
				$now,
				$soon
			)
		);
		foreach ( is_array( $near ) ? $near : array() as $id ) {
			$out['reminded'] += count( EscalationService::remind( (int) $id, $tenant_id ) );
		}

		$late = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT id FROM {$matches} WHERE tenant_id = %d AND status IN ( 'open', 'proposing', 'agreed', 'suspended' ) AND deadline_at <= %s ORDER BY deadline_at ASC, id ASC LIMIT 500",
				$tenant_id,
				$now
			)
		);
		foreach ( is_array( $late ) ? $late : array() as $id ) {
			if ( '' !== DeadlineService::apply( (int) $id, $tenant_id ) ) {
				++$out['deadlines'];
			}
		}
		return $out;
	}

	/**
	 * Schedules the single actions of a match: its deadline, its reminders and the next escalation step.
	 * Already scheduled actions are skipped, and a stale one does nothing when it runs.
	 *
	 * @param int $match_id  Match.
	 * @param int $tenant_id Tenant.
	 */
	public static function schedule_match( $match_id, $tenant_id = 1 ): void {
		if ( ! function_exists( 'as_schedule_single_action' ) ) {
			return;
		}
		$match    = MatchRepository::get( (int) $match_id, (int) $tenant_id );
		$deadline = null === $match ? null : MatchRepository::time( (string) $match['deadline_at'] );
		if ( null === $match || null === $deadline || empty( $match['team_a_id'] ) || empty( $match['team_b_id'] ) || ! in_array( (string) $match['status'], MatchRepository::ARRANGING, true ) ) {
			return;
		}
		$args = array( (int) $match_id );
		as_schedule_single_action( $deadline->getTimestamp(), 'cgc_match_deadline', $args, self::GROUP, true );
		foreach ( Escalation::reminder_offsets() as $interval ) {
			$when = $deadline->sub( new \DateInterval( $interval ) );
			if ( $when > Clock::now() ) {
				as_schedule_single_action( $when->getTimestamp(), 'cgc_round_reminder', $args, self::GROUP, true );
			}
		}
		$next = EscalationService::next_step_due( (int) $match_id, (int) $tenant_id );
		if ( null !== $next ) {
			as_schedule_single_action( $next->getTimestamp(), 'cgc_proposal_escalate', $args, self::GROUP, true );
		}
	}

	/**
	 * Schedules the round openings and every match of a group whose draw was just published.
	 *
	 * @param int $group_id  Group.
	 * @param int $tenant_id Tenant.
	 */
	public static function schedule_group( $group_id, $tenant_id = 1 ): void {
		global $wpdb;

		if ( ! function_exists( 'as_schedule_single_action' ) ) {
			return;
		}
		$rounds = Schema::table( 'rounds' );
		$rows   = $wpdb->get_results( $wpdb->prepare( "SELECT id, opens_at FROM {$rounds} WHERE group_id = %d AND tenant_id = %d", (int) $group_id, (int) $tenant_id ), ARRAY_A );
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$opens = MatchRepository::time( (string) $row['opens_at'] );
			if ( null !== $opens ) {
				as_schedule_single_action( $opens->getTimestamp(), 'cgc_round_open', array( (int) $row['id'] ), self::GROUP, true );
			}
		}
		$matches = Schema::table( 'matches' );
		$ids     = $wpdb->get_col( $wpdb->prepare( "SELECT id FROM {$matches} WHERE group_id = %d AND tenant_id = %d", (int) $group_id, (int) $tenant_id ) );
		foreach ( is_array( $ids ) ? $ids : array() as $id ) {
			self::schedule_match( (int) $id, (int) $tenant_id );
		}
	}
}
