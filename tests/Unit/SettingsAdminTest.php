<?php
/**
 * Demo mode switch handler tests.
 *
 * @package CGC\Championship
 */

declare(strict_types=1);

namespace CGC\Championship\Tests\Unit;

use CGC\Championship\Http\SettingsAdmin;
use CGC\Championship\Settings;
use CGC\Championship\Tests\Support\FakeWpdb;
use PHPUnit\Framework\TestCase;

/**
 * Turning demo mode on or off is audited, and the setting and the audit row never disagree.
 */
final class SettingsAdminTest extends TestCase {

	/**
	 * Fake database.
	 *
	 * @var FakeWpdb
	 */
	private FakeWpdb $db;

	protected function setUp(): void {
		$GLOBALS['cgc_test_options']     = array();
		$GLOBALS['cgc_test_environment'] = 'local';
		$this->db                        = new FakeWpdb();
		$GLOBALS['wpdb']                 = $this->db; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
	}

	public function test_turning_it_on_saves_it_and_writes_one_audit_row_with_who(): void {
		$this->assertTrue( SettingsAdmin::set_demo_mode( true ) );
		$this->assertTrue( Settings::get( 'demo_mode' ) );
		$this->assertCount( 1, $this->db->inserts );
		$row = $this->db->inserts[0][1];
		$this->assertSame( 'demo_mode.on', $row['action'] );
		$this->assertSame( 7, $row['actor_user_id'] );
		$this->assertStringContainsString( 'Test Admin', $row['reason'] );
	}

	public function test_turning_it_off_is_audited_too_and_no_change_writes_nothing(): void {
		SettingsAdmin::set_demo_mode( true );
		$this->assertTrue( SettingsAdmin::set_demo_mode( false ) );
		$this->assertFalse( Settings::get( 'demo_mode' ) );
		$this->assertSame( 'demo_mode.off', $this->db->inserts[1][1]['action'] );
		$this->assertTrue( SettingsAdmin::set_demo_mode( false ) );
		$this->assertCount( 2, $this->db->inserts );
	}

	public function test_a_change_that_cannot_be_audited_is_put_back(): void {
		$this->db->when( '/INSERT INTO/', false, true );
		$result = SettingsAdmin::set_demo_mode( true );
		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'cgc_demo_audit', $result->get_error_code() );
		$this->assertFalse( Settings::get( 'demo_mode' ), 'A change nobody recorded must not stay in place.' );
	}

	public function test_it_cannot_be_turned_on_where_it_is_not_allowed_but_a_saved_on_can_be_cleared(): void {
		$GLOBALS['cgc_test_environment'] = 'production';
		$result                          = SettingsAdmin::set_demo_mode( true );
		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'cgc_demo_not_allowed', $result->get_error_code() );
		$this->assertFalse( Settings::get( 'demo_mode' ) );

		Settings::set( 'demo_mode', true ); // A restored database.
		$this->assertTrue( SettingsAdmin::set_demo_mode( false ) );
		$this->assertFalse( Settings::get( 'demo_mode' ) );
		$this->assertSame( 'demo_mode.off', $this->db->inserts[0][1]['action'] );
	}
}
