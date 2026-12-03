<?php
/**
 * Scheduling a match's jobs: every match gets its own.
 *
 * @package CGC\Championship
 */

declare(strict_types=1);

namespace CGC\Championship\Tests\Unit;

use CGC\Championship\Jobs\MatchJobs;
use PHPUnit\Framework\TestCase;

/**
 * Action Scheduler's "unique" flag compares only the hook and the group, so it cannot keep one job per match.
 */
final class MatchJobsScheduleTest extends TestCase {

	protected function setUp(): void {
		$GLOBALS['cgc_test_actions'] = array();
	}

	public function test_each_match_gets_its_own_missing_card_check(): void {
		MatchJobs::schedule_once( 1000, 'cgc_result_submission_due', array( 1 ) );
		MatchJobs::schedule_once( 1000, 'cgc_result_submission_due', array( 2 ) );

		$this->assertCount( 2, $GLOBALS['cgc_test_actions'], 'A check waiting for match 1 must not stop match 2 getting its own.' );
	}

	public function test_the_same_job_at_the_same_time_is_scheduled_once(): void {
		MatchJobs::schedule_once( 1000, 'cgc_match_deadline', array( 1 ) );
		MatchJobs::schedule_once( 1000, 'cgc_match_deadline', array( 1 ) );

		$this->assertCount( 1, $GLOBALS['cgc_test_actions'] );
	}

	public function test_a_moved_date_gets_a_job_at_the_new_time(): void {
		MatchJobs::schedule_once( 1000, 'cgc_result_submission_due', array( 1 ) );
		MatchJobs::schedule_once( 5000, 'cgc_result_submission_due', array( 1 ) );

		$this->assertSame( array( 1000, 5000 ), array_column( $GLOBALS['cgc_test_actions'], 'when' ), 'A replay or resume must not wait for the sweeper.' );
	}
}
