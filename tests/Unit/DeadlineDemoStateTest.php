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
		$db = new FakeWpdb();
		$db->when( '/cgc_demo_mode/', FakeWpdb::demo_switch( '1' ), true );
		$GLOBALS['wpdb'] = $db; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		DemoMode::forget();

		$this->assertSame( '', DeadlineService::apply( 7 ) );
		$this->assertSame( array(), $db->inserts, 'Nothing was written.' );
		$this->assertSame( array(), $db->updates, 'Nothing was changed.' );
	}
}
