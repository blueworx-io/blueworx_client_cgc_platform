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
		// The audit table and the options table both roll back.
		$this->db->when(
			'/information_schema/',
			array(
				array(
					'name'   => 'wp_cgc_audit_log',
					'engine' => 'InnoDB',
				),
				array(
					'name'   => 'wp_options',
					'engine' => 'InnoDB',
				),
			)
		)->connection_ids( array( '5' ) );
	}

	public function test_turning_it_on_saves_it_and_writes_one_audit_row_with_who(): void {
		$this->assertTrue( SettingsAdmin::set_demo_mode( true ) );
		$this->assertTrue( Settings::get( 'demo_mode' ) );
		$this->assertCount( 1, $this->db->inserts );
		$row = $this->db->inserts[0][1];
		$this->assertSame( 'demo_mode.on', $row['action'] );
		$this->assertSame( 7, $row['actor_user_id'] );
		$this->assertNotNull( $this->db->position( '/^COMMIT/' ) );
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

	public function test_a_change_that_cannot_be_audited_is_rolled_back_and_never_saved(): void {
		$this->db->when( '/INSERT INTO/', false, true );
		$result = SettingsAdmin::set_demo_mode( true );
		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'cgc_demo_audit', $result->get_error_code() );
		$this->assertFalse( Settings::get( 'demo_mode' ), 'The setting is written only after its audit row, so it never changed.' );
		$this->assertNotNull( $this->db->position( '/^ROLLBACK/' ) );
		$this->assertNull( $this->db->position( '/^COMMIT/' ) );
	}

	public function test_a_commit_that_fails_reports_an_error_and_rolls_back(): void {
		$this->db->when( '/^COMMIT/', false, true );
		$result = SettingsAdmin::set_demo_mode( true );
		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'cgc_demo_db', $result->get_error_code() );
		$this->assertNotNull( $this->db->position( '/^ROLLBACK/' ) );
	}

	public function test_nothing_is_changed_when_the_options_table_cannot_roll_back(): void {
		$db = new FakeWpdb();
		$db->when(
			'/information_schema/',
			array(
				array(
					'name'   => 'wp_cgc_audit_log',
					'engine' => 'InnoDB',
				),
				array(
					'name'   => 'wp_options',
					'engine' => 'MyISAM',
				),
			)
		);
		$GLOBALS['wpdb'] = $db; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		$result          = SettingsAdmin::set_demo_mode( true );
		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertFalse( Settings::get( 'demo_mode' ) );
		$this->assertSame( array(), $db->inserts );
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
