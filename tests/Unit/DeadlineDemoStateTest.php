<?php
/**
 * Deadline jobs wait when the demo switch cannot be read.
 *
 * @package CGC\Championship
 */

declare(strict_types=1);

namespace CGC\Championship\Tests\Unit;

use CGC\Championship\DemoMode;
use CGC\Championship\Infrastructure\DeadlineService;
use CGC\Championship\Infrastructure\MatchTransaction;
use CGC\Championship\Infrastructure\ResultService;
use CGC\Championship\Jobs\MatchJobs;
use CGC\Championship\Tests\Support\FakeWpdb;
use PHPUnit\Framework\TestCase;

/**
 * With the demo clock set back, a failed read of the switch makes the clock fall back to real time. No forfeit may
 * be recorded then: the job does nothing and the next sweep tries again.
 */
final class DeadlineDemoStateTest extends TestCase {

	protected function setUp(): void {
		$GLOBALS['cgc_test_options']     = array();
		$GLOBALS['cgc_test_environment'] = 'local';
	}

	public function test_the_deadline_is_not_applied_while_the_switch_cannot_be_read(): void {
		// The lock is given and the tables can roll back, so the job reaches the work under the lock, where it reads the switch again.
		$db = new FakeWpdb();
		$db->when( '/GET_LOCK/', '1' )->all_innodb( MatchTransaction::TABLES )->connection_ids( array( '42' ) );
		$db->when( '/cgc_demo_mode/', FakeWpdb::demo_switch( '1' ), true );
		$GLOBALS['wpdb'] = $db; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		DemoMode::forget();

		$this->assertSame( '', DeadlineService::apply( 7 ) );
		$this->assertNotEmpty( $db->matching( '/GET_LOCK/' ), 'The job got as far as the lock.' );
		$this->assertSame( array(), $db->inserts, 'Nothing was written.' );
		$this->assertSame( array(), $db->updates, 'Nothing was changed.' );
	}

	private function unreadable_switch(): FakeWpdb {
		$db = new FakeWpdb();
		$db->when( '/cgc_demo_mode/', FakeWpdb::demo_switch( '1' ), true );
		$GLOBALS['wpdb'] = $db; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		DemoMode::forget();
		return $db;
	}

	public function test_the_sweeper_does_nothing_while_the_switch_cannot_be_read(): void {
		$db  = $this->unreadable_switch();
		$out = MatchJobs::sweep();
		$this->assertSame( 0, array_sum( $out ) );
		$this->assertSame( array(), $db->inserts );
		$this->assertSame( array(), $db->updates );
		$this->assertCount( count( $db->matching( '/cgc_demo_mode/' ) ), $db->log, 'Only the switch was read.' );
	}

	public function test_results_are_not_confirmed_while_the_switch_cannot_be_read(): void {
		$db  = $this->unreadable_switch();
		$out = ResultService::sweep( '2030-01-01 00:00:00' );
		$this->assertSame(
			array(
				'confirmed' => 0,
				'overdue'   => 0,
			),
			$out
		);
		$this->assertCount( count( $db->matching( '/cgc_demo_mode/' ) ), $db->log, 'Only the switch was read.' );
	}
}
