<?php
/**
 * Demo mode switch handler tests.
 *
 * @package CGC\Championship
 */

declare(strict_types=1);

namespace CGC\Championship\Tests\Unit;

use CGC\Championship\Clock;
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

	/**
	 * Inserts and updates on the options table, in order.
	 *
	 * @return list<array{string, array<string, mixed>}>
	 */
	private function option_writes(): array {
		$writes = array();
		foreach ( array_merge( $this->db->inserts, array_map( static fn( $u ) => array( $u[0], $u[1] ), $this->db->updates ) ) as $write ) {
			if ( 'wp_options' === $write[0] ) {
				$writes[] = $write;
			}
		}
		return $writes;
	}

	public function test_turning_it_on_saves_it_and_the_audit_row_in_one_transaction_with_who_and_the_real_time(): void {
		$before = gmdate( 'Y-m-d H:i:s' );
		$this->assertTrue( SettingsAdmin::set_demo_mode( true ) );
		$after = gmdate( 'Y-m-d H:i:s' );
		$audit = $this->db->inserts[0][1];
		$this->assertSame( 'wp_cgc_audit_log', $this->db->inserts[0][0] );
		$this->assertSame( 'demo_mode.on', $audit['action'] );
		$this->assertSame( 7, $audit['actor_user_id'] );
		$this->assertStringContainsString( 'Test Admin', $audit['reason'] );
		$this->assertGreaterThanOrEqual( $before, $audit['created_at'], 'The real time, not the demo clock.' );
		$this->assertLessThanOrEqual( $after, $audit['created_at'] );
		$writes = $this->option_writes();
		$this->assertCount( 1, $writes );
		$this->assertStringContainsString( 'cgc_settings', (string) $writes[0][1]['option_name'] );
		$begin  = $this->db->position( '/^START TRANSACTION/' );
		$commit = $this->db->position( '/^COMMIT/' );
		$this->assertNotNull( $begin );
		$this->assertGreaterThan( $begin, $commit );
		$this->assertNull( $this->db->position( '/^ROLLBACK/' ) );
	}

	public function test_the_audit_time_ignores_a_moved_demo_clock(): void {
		Settings::set( 'demo_mode', true );
		update_option( Clock::DEMO_NOW_OPTION, '2031-06-01 12:00:00' );
		$this->assertSame( '2031', Clock::now()->format( 'Y' ), 'The demo clock is moved.' );
		SettingsAdmin::set_demo_mode( false );
		$this->assertSame( gmdate( 'Y' ), substr( $this->db->inserts[0][1]['created_at'], 0, 4 ) );
	}

	public function test_turning_it_off_is_audited_too_and_no_change_writes_nothing(): void {
		Settings::set( 'demo_mode', true );
		$this->db->when( '/SELECT option_value/', maybe_serialize( array( 'demo_mode' => true ) ) );
		$this->assertTrue( SettingsAdmin::set_demo_mode( false ) );
		$this->assertSame( 'demo_mode.off', $this->db->inserts[0][1]['action'] );
		Settings::set( 'demo_mode', false );
		$before = count( $this->db->inserts );
		$this->assertTrue( SettingsAdmin::set_demo_mode( false ) );
		$this->assertCount( $before, $this->db->inserts );
	}

	public function test_a_change_that_cannot_be_audited_is_rolled_back_and_never_saved(): void {
		$this->db->when( '/INSERT INTO wp_cgc_audit_log/', false, true );
		$result = SettingsAdmin::set_demo_mode( true );
		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'cgc_demo_audit', $result->get_error_code() );
		$this->assertSame( array(), $this->option_writes(), 'The setting is written only after its audit row.' );
		$this->assertNotNull( $this->db->position( '/^ROLLBACK/' ) );
		$this->assertNull( $this->db->position( '/^COMMIT/' ) );
	}

	public function test_a_setting_that_cannot_be_saved_rolls_back_its_audit_row(): void {
		$this->db->when( '/INSERT INTO wp_options/', false, true );
		$result = SettingsAdmin::set_demo_mode( true );
		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'cgc_demo_save', $result->get_error_code() );
		$this->assertNotNull( $this->db->position( '/^ROLLBACK/' ) );
		$this->assertNull( $this->db->position( '/^COMMIT/' ) );
	}

	public function test_a_commit_that_fails_reports_an_error(): void {
		$this->db->when( '/^COMMIT/', false, true );
		$result = SettingsAdmin::set_demo_mode( true );
		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'cgc_demo_db', $result->get_error_code() );
	}

	public function test_a_myisam_options_table_gets_an_explanation_that_trying_again_will_not_help(): void {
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
		$this->assertSame( 'cgc_demo_myisam', $result->get_error_code() );
		$this->assertStringContainsString( 'InnoDB', $result->get_error_message() );
		$this->assertSame( array(), $db->inserts );
	}

	public function test_it_cannot_be_turned_on_where_it_is_not_allowed_but_a_saved_on_can_be_cleared(): void {
		$GLOBALS['cgc_test_environment'] = 'production';
		$result                          = SettingsAdmin::set_demo_mode( true );
		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'cgc_demo_not_allowed', $result->get_error_code() );
		$this->assertSame( array(), $this->db->inserts );

		Settings::set( 'demo_mode', true ); // A restored database.
		$this->db->when( '/SELECT option_value/', maybe_serialize( array( 'demo_mode' => true ) ) );
		$this->assertTrue( SettingsAdmin::set_demo_mode( false ) );
		$this->assertSame( 'demo_mode.off', $this->db->inserts[0][1]['action'] );
	}

	public function test_a_save_that_changed_nothing_is_not_recorded_as_a_change(): void {
		// Another admin made the same change a moment ago: the stored value is already "on" (our cached read was stale).
		$stored = maybe_serialize( array( 'demo_mode' => true ) );
		$this->db->when( '/SELECT option_value/', $stored );
		$result = SettingsAdmin::set_demo_mode( true );
		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'cgc_demo_save', $result->get_error_code() );
		$this->assertNotNull( $this->db->position( '/^ROLLBACK/' ) );
		$this->assertSame( array(), $this->db->updates );
	}

	public function test_the_update_only_matches_the_value_that_was_read(): void {
		$stored = maybe_serialize( array( 'coin_toss_mode' => 'date' ) );
		$this->db->when( '/SELECT option_value/', $stored );
		$this->assertTrue( SettingsAdmin::set_demo_mode( true ) );
		$this->assertSame( $stored, $this->db->updates[0][2]['option_value'] );
		$this->assertStringContainsString( 's:14:"coin_toss_mode";s:4:"date"', $this->db->updates[0][1]['option_value'] );
	}

	public function test_a_table_check_that_failed_says_try_again_not_convert(): void {
		$db = new FakeWpdb();
		$db->when( '/information_schema/', null, true );
		$GLOBALS['wpdb'] = $db; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		$result          = SettingsAdmin::set_demo_mode( true );
		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'cgc_demo_db', $result->get_error_code() );
		$this->assertStringNotContainsString( 'InnoDB', $result->get_error_message() );
	}
}
