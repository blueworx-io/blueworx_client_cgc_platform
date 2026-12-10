<?php
/**
 * Background jobs for matches (Action Scheduler, group "cgc").
 *
 * @package CGC\Championship
 */

declare(strict_types=1);

namespace CGC\Championship\Jobs;

use CGC\Championship\Clock;
use CGC\Championship\DemoMode;
use CGC\Championship\Domain\Scheduling\Escalation;
use CGC\Championship\Infrastructure\DeadlineService;
use CGC\Championship\Infrastructure\EscalationService;
use CGC\Championship\Infrastructure\MatchQueries;
use CGC\Championship\Infrastructure\MatchRepository;
use CGC\Championship\Infrastructure\ResultService;
use CGC\Championship\Infrastructure\WedgeService;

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
		add_action( 'cgc_round_reminder', array( self::class, 'round_reminder' ), 10, 2 );
		add_action( 'cgc_match_deadline', array( self::class, 'match_deadline' ) );
		add_action( 'cgc_result_autoconfirm', array( self::class, 'result_autoconfirm' ) );
		add_action( 'cgc_result_submission_due', array( self::class, 'result_submission_due' ) );
		add_action( 'cgc_result_submitted', array( self::class, 'schedule_result' ), 10, 3 );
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
	 * @param int    $match_id Match.
	 * @param string $offset   Which reminder this job is for (14d, 72h or 24h).
	 */
	public static function round_reminder( $match_id, $offset = '' ): void {
		unset( $offset ); // Only tells the three jobs apart; remind() sends whichever reminders are due.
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
	 * Hook cgc_result_autoconfirm: confirms a result the other team did not answer.
	 *
	 * @param int $result_id Result.
	 */
	public static function result_autoconfirm( $result_id ): void {
		ResultService::auto_confirm( (int) $result_id );
	}

	/**
	 * Hook cgc_result_submission_due: flags a match with no scorecard 48 hours after its date.
	 *
	 * @param int $match_id Match.
	 */
	public static function result_submission_due( $match_id ): void {
		ResultService::submission_check( (int) $match_id );
	}

	/**
	 * Schedules the auto-confirmation of a submitted result.
	 *
	 * @param int $result_id Result.
	 * @param int $match_id  Match.
	 * @param int $tenant_id Tenant.
	 */
	public static function schedule_result( $result_id, $match_id = 0, $tenant_id = 1 ): void {
		unset( $match_id );
		if ( ! function_exists( 'as_schedule_single_action' ) ) {
			return;
		}
		$result = ResultService::get( (int) $result_id, (int) $tenant_id );
		$at     = null === $result ? null : MatchRepository::time( (string) $result['submitted_at'] );
		if ( null !== $at ) {
			self::schedule_once( $at->modify( '+' . ResultService::confirm_hours() . ' hours' )->getTimestamp(), 'cgc_result_autoconfirm', array( (int) $result_id ) );
		}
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
	 * @return array{rounds: int, escalated: int, reminded: int, deadlines: int, confirmed: int, overdue: int, wedge: int}
	 */
	public static function sweep( $tenant_id = 1 ): array {
		$tenant_id = (int) $tenant_id > 0 ? (int) $tenant_id : 1;
		$out       = array(
			'rounds'    => 0,
			'escalated' => 0,
			'reminded'  => 0,
			'deadlines' => 0,
			'confirmed' => 0,
			'overdue'   => 0,
			'wedge'     => 0,
		);
		// When the database will not say whether demo mode is on, the clock could be real time while the demo clock is
		// set back, and a job would act too early. Do nothing; the next sweep retries.
		if ( null === DemoMode::state( true ) ) {
			return $out;
		}
		$now = Clock::mysql();

		// Saved Wedge cards are finished first, so a deadline below never closes a match that already has a card waiting.
		$out['wedge'] = WedgeService::recover_stuck( $tenant_id );

		foreach ( MatchQueries::rounds_to_open( $now, $tenant_id ) as $id ) {
			$out['rounds'] += EscalationService::open_round( $id, $tenant_id );
		}
		$soon = Clock::now()->modify( '+14 days' )->format( 'Y-m-d H:i:s' );
		// Batches by id, so matches that wait for an organiser (and so stay eligible) can never crowd later ones out.
		self::batches(
			static fn( int $after ): array => MatchQueries::waiting_ids( $tenant_id, $after ),
			static function ( int $id ) use ( &$out, $tenant_id ): void {
				$out['escalated'] += count( EscalationService::escalate( $id, $tenant_id ) );
			}
		);
		self::batches(
			static fn( int $after ): array => MatchQueries::due_between( $now, $soon, $tenant_id, $after ),
			static function ( int $id ) use ( &$out, $tenant_id ): void {
				$out['reminded'] += count( EscalationService::remind( $id, $tenant_id ) );
			}
		);
		self::batches(
			static fn( int $after ): array => MatchQueries::overdue_ids( $now, $tenant_id, $after ),
			static function ( int $id ) use ( &$out, $tenant_id ): void {
				if ( '' !== DeadlineService::apply( $id, $tenant_id ) ) {
					++$out['deadlines'];
				}
			}
		);
		$results          = ResultService::sweep( $now, $tenant_id );
		$out['confirmed'] = $results['confirmed'];
		$out['overdue']   = $results['overdue'];

		return $out;
	}

	/**
	 * Runs a job over every match a query lists, one batch at a time (each batch starts after the last id of the one before).
	 *
	 * @param callable $fetch Returns the next batch of match ids (an array) after the given id.
	 * @param callable $run   Runs the job for one match id.
	 */
	private static function batches( callable $fetch, callable $run ): void {
		$after = 0;
		$more  = true;
		while ( $more ) {
			$ids  = $fetch( $after );
			$more = count( $ids ) >= 500;
			foreach ( $ids as $id ) {
				$run( $id );
				$after = max( $after, $id );
			}
		}
	}

	/**
	 * Schedules one action unless the same action (hook and arguments) is already waiting for the same moment. Action
	 * Scheduler's own "unique" flag cannot be used: it compares only the hook and the group, so one match's pending job
	 * would stop every other match from getting its own. An action for an older moment (a date that has since moved) does
	 * not block the new one, and does nothing when it runs.
	 *
	 * @param int               $when Unix time.
	 * @param string            $hook Hook.
	 * @param array<int, mixed> $args Arguments.
	 */
	public static function schedule_once( int $when, string $hook, array $args ): void {
		if ( ! function_exists( 'as_schedule_single_action' ) || ! function_exists( 'as_get_scheduled_actions' ) ) {
			return;
		}
		/**
		 * Lets the demo simulator switch off single actions: it runs the sweeper at every step instead.
		 *
		 * @param bool $schedule Whether to schedule the action.
		 */
		if ( ! apply_filters( 'cgc_schedule_jobs', true ) ) {
			return;
		}
		$waiting = as_get_scheduled_actions(
			array(
				'hook'         => $hook,
				'args'         => $args,
				'group'        => self::GROUP,
				'status'       => 'pending',
				'date'         => $when,
				'date_compare' => '=',
				'per_page'     => 1,
			),
			'ids'
		);
		if ( is_array( $waiting ) && array() !== $waiting ) {
			return;
		}
		as_schedule_single_action( $when, $hook, $args, self::GROUP );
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
		$fixture  = MatchRepository::get( (int) $match_id, (int) $tenant_id );
		$deadline = null === $fixture ? null : MatchRepository::time( (string) $fixture['deadline_at'] );
		if ( null === $fixture || null === $deadline || empty( $fixture['team_a_id'] ) || empty( $fixture['team_b_id'] ) || ! in_array( (string) $fixture['status'], MatchRepository::ARRANGING, true ) ) {
			return;
		}
		$args = array( (int) $match_id );
		self::schedule_once( $deadline->getTimestamp(), 'cgc_match_deadline', $args );
		foreach ( Escalation::reminder_offsets() as $offset => $interval ) {
			$when = $deadline->sub( new \DateInterval( $interval ) );
			if ( $when > Clock::now() ) {
				// The offset is part of the arguments, so the three reminders are three different jobs.
				self::schedule_once( $when->getTimestamp(), 'cgc_round_reminder', array( (int) $match_id, $offset ) );
			}
		}
		$played = MatchRepository::time( (string) ( $fixture['scheduled_at'] ?? '' ) );
		$due    = ResultService::submission_due( $fixture, (int) $tenant_id );
		if ( null !== $played && null !== $due && MatchRepository::AGREED === (string) $fixture['status'] ) {
			if ( $due > Clock::now() ) {
				self::schedule_once( $due->getTimestamp(), 'cgc_result_submission_due', $args );
			}
		}
		$next = EscalationService::next_step_due( (int) $match_id, (int) $tenant_id );
		if ( null !== $next ) {
			self::schedule_once( $next->getTimestamp(), 'cgc_proposal_escalate', $args );
		}
	}

	/**
	 * Schedules the round openings of a group whose draw was just published. Each match gets its own deadline, reminder and escalation jobs when its round opens (cgc_match_changed), and the sweeper covers any that are missed.
	 *
	 * @param int $group_id  Group.
	 * @param int $tenant_id Tenant.
	 */
	public static function schedule_group( $group_id, $tenant_id = 1 ): void {
		if ( ! function_exists( 'as_schedule_single_action' ) ) {
			return;
		}
		foreach ( MatchQueries::group_rounds( (int) $group_id, (int) $tenant_id ) as $row ) {
			$opens = MatchRepository::time( (string) $row['opens_at'] );
			if ( null !== $opens ) {
				self::schedule_once( $opens->getTimestamp(), 'cgc_round_open', array( (int) $row['id'] ) );
			}
		}
	}
}
