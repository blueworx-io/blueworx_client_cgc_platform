<?php
/**
 * Demo mode switch handler tests.
 *
 * @package CGC\Championship
 */

declare(strict_types=1);

namespace CGC\Championship\Tests\Unit;

use CGC\Championship\Clock;
use CGC\Championship\DemoMode;
use CGC\Championship\Http\SettingsAdmin;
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
		// What one request remembers must not leak into the next test.
		foreach ( array( 'written', 'asked' ) as $name ) {
			( new \ReflectionClass( SettingsAdmin::class ) )->getProperty( $name )->setValue( null, null );
		}
		$this->use_db( null );
	}

	/**
	 * A fresh fake database where the audit table and the options table both roll back.
	 *
	 * @param string|\Closure|null $stored The stored switch value (or a closure giving it), null for no row.
	 */
	private function use_db( string|\Closure|null $stored ): FakeWpdb {
		$this->db = new FakeWpdb();
		if ( $stored instanceof \Closure ) {
			$this->db->when( '/cgc_demo_mode/', static fn() => FakeWpdb::demo_switch( $stored() ) );
		} else {
			$this->db->when( '/cgc_demo_mode/', FakeWpdb::demo_switch( $stored ) );
		}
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
		$GLOBALS['wpdb'] = $this->db; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		DemoMode::forget();
		return $this->db;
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

	/**
	 * Asserts the change was committed, not rolled back.
	 */
	private function assert_committed(): void {
		$begin  = $this->db->position( '/^START TRANSACTION/' );
		$commit = $this->db->position( '/^COMMIT/' );
		$this->assertNotNull( $begin );
		$this->assertNotNull( $commit );
		$this->assertGreaterThan( $begin, $commit );
		$this->assertNull( $this->db->position( '/^ROLLBACK/' ) );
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
		$this->assertSame( 'cgc_demo_mode', $writes[0][1]['option_name'] );
		$this->assertSame( '1', $writes[0][1]['option_value'] );
		$this->assert_committed();
	}

	public function test_the_audit_time_ignores_a_moved_demo_clock(): void {
		$this->use_db( '1' );
		update_option( Clock::DEMO_NOW_OPTION, '2031-06-01 12:00:00' );
		$this->assertSame( '2031', Clock::now()->format( 'Y' ), 'The demo clock is moved.' );
		$before = gmdate( 'Y-m-d H:i:s' );
		$this->assertTrue( SettingsAdmin::set_demo_mode( false ), 'The save itself must work, or the audit row was rolled back.' );
		$after = gmdate( 'Y-m-d H:i:s' );
		$this->assert_committed();
		$audit = $this->db->inserts[0][1];
		$this->assertSame( 'demo_mode.off', $audit['action'] );
		$this->assertGreaterThanOrEqual( $before, $audit['created_at'] );
		$this->assertLessThanOrEqual( $after, $audit['created_at'] );
	}

	public function test_turning_it_off_is_audited_too_and_no_change_writes_nothing(): void {
		$this->use_db( '1' );
		$this->assertTrue( SettingsAdmin::set_demo_mode( false ) );
		$this->assertSame( 'demo_mode.off', $this->db->inserts[0][1]['action'] );
		$this->assert_committed();

		$this->use_db( '0' );
		$this->assertTrue( SettingsAdmin::set_demo_mode( false ) );
		$this->assertSame( array(), $this->db->inserts );
		$this->assertSame( array(), $this->db->updates );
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
		$db->when( '/cgc_demo_mode/', FakeWpdb::demo_switch( null ) );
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

		$this->use_db( '1' ); // A restored database.
		$this->assertTrue( SettingsAdmin::set_demo_mode( false ) );
		$this->assertSame( 'demo_mode.off', $this->db->inserts[0][1]['action'] );
		$this->assert_committed();
	}

	public function test_a_read_that_fails_without_an_error_message_is_not_taken_for_off_either(): void {
		$this->db = new FakeWpdb();
		$this->db->when( '/cgc_demo_mode/', null ); // WordPress can fail a query and leave last_error empty.
		$GLOBALS['wpdb'] = $this->db; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		DemoMode::forget();
		$result = SettingsAdmin::set_demo_mode( false );
		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'cgc_demo_read', $result->get_error_code() );
		$this->assertSame( array(), $this->db->updates );
	}

	/**
	 * Runs the editor's write the way a save does: the raw values are noted first, then write() is called.
	 *
	 * @param mixed $sent The values as the browser sent them.
	 */
	private function save_sent( mixed $sent ): bool {
		SettingsAdmin::accept_value( $sent );
		return SettingsAdmin::write( array( 'demo_mode' => false ) ); // The editor always hands over a cleaned value: off for a blank one.
	}

	public function test_a_save_without_a_real_on_or_off_changes_nothing_and_says_so(): void {
		$this->use_db( '1' );
		foreach ( array( array(), array( 'other' => true ), array( 'demo_mode' => null ), array( 'demo_mode' => '' ), array( 'demo_mode' => '0' ), array( 'demo_mode' => 0 ), 'text', null ) as $sent ) {
			$this->assertFalse( $this->save_sent( $sent ), 'A missing, blank or null value is not an "off".' );
		}
		$this->assertSame( array(), $this->db->inserts );
		$this->assertSame( array(), $this->db->updates );
		// The value is used once: a later save that sends nothing cannot reuse an old one.
		SettingsAdmin::accept_value( array( 'demo_mode' => true ) );
		SettingsAdmin::write( array( 'demo_mode' => true ) );
		$this->assertFalse( SettingsAdmin::write( array( 'demo_mode' => false ) ) );
	}

	public function test_a_demo_account_cannot_change_the_demo_switch(): void {
		// Anyone can become the demo Super Admin with the role switcher: turning demo mode off from there would leave
		// that visitor signed in as a Super Admin of a site that is no longer a demo.
		$this->use_db( '1' );
		$GLOBALS['cgc_test_user_meta'] = array( 7 => array( 'cgc_demo_seeded' => '1' ) );
		try {
			$this->assertFalse( $this->save_sent( array( 'demo_mode' => false ) ) );
		} finally {
			$GLOBALS['cgc_test_user_meta'] = array();
		}
		$this->assertSame( array(), $this->db->inserts );
		$this->assertSame( array(), $this->db->updates );
	}

	public function test_a_save_with_an_explicit_value_works(): void {
		$this->use_db( '1' );
		$this->assertTrue( $this->save_sent( array( 'demo_mode' => false ) ) );
		$this->assertSame( 'demo_mode.off', $this->db->inserts[0][1]['action'] );
	}

	public function test_after_a_save_whose_read_back_fails_the_screen_shows_the_value_that_was_saved(): void {
		$this->use_db( '1' );
		$this->assertTrue( $this->save_sent( array( 'demo_mode' => false ) ), 'Turned off and committed.' );
		$this->db = new FakeWpdb();
		$this->db->when( '/cgc_demo_mode/', null ); // The read-back fails quietly.
		$GLOBALS['wpdb'] = $this->db; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		DemoMode::forget();
		$this->assertSame( array( 'demo_mode' => false ), SettingsAdmin::read(), 'Off was saved, so Off is shown, not a guess and not the old On.' );
		$this->assertFalse( ( new \ReflectionClass( SettingsAdmin::class ) )->getProperty( 'unreadable' )->getValue() );

		$this->use_db( '0' );
		$this->assertTrue( $this->save_sent( array( 'demo_mode' => true ) ) );
		$this->db = new FakeWpdb();
		$this->db->when( '/cgc_demo_mode/', null );
		$GLOBALS['wpdb'] = $this->db; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		DemoMode::forget();
		$this->assertSame( array( 'demo_mode' => true ), SettingsAdmin::read() );
	}

	public function test_the_settings_route_is_recognised_whatever_the_capitals_or_a_closing_slash(): void {
		$this->assertTrue( SettingsAdmin::is_route( '/blueworx-page-editor/v1/cgc-settings' ) );
		$this->assertTrue( SettingsAdmin::is_route( '/Blueworx-Page-Editor/V1/CGC-Settings' ) );
		$this->assertTrue( SettingsAdmin::is_route( '/blueworx-page-editor/v1/cgc-settings/' ) );
		$this->assertFalse( SettingsAdmin::is_route( '/blueworx-page-editor/v1/other' ) );
		$this->assertFalse( SettingsAdmin::is_route( '/blueworx-page-editor/v1/cgc-settings-more' ) );
	}

	public function test_the_screen_says_when_the_switch_cannot_be_read_and_disables_it_where_it_cannot_be_used(): void {
		$this->db = new FakeWpdb();
		$this->db->when( '/cgc_demo_mode/', null ); // Quiet failure.
		$GLOBALS['wpdb'] = $this->db; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		DemoMode::forget();
		$this->assertSame( array( 'demo_mode' => false ), SettingsAdmin::read() );
		$this->assertTrue( ( new \ReflectionClass( SettingsAdmin::class ) )->getProperty( 'unreadable' )->getValue() );

		$this->use_db( '0' );
		$GLOBALS['cgc_test_environment'] = 'production'; // Not allowed, and nothing saved as on.
		$this->assertSame( array( 'demo_mode' => false ), SettingsAdmin::read() );
		$this->assertTrue( ( new \ReflectionClass( SettingsAdmin::class ) )->getProperty( 'frozen' )->getValue() );
		$this->assertFalse( ( new \ReflectionClass( SettingsAdmin::class ) )->getProperty( 'unreadable' )->getValue() );

		$this->use_db( '1' ); // A restored database: the leftover "on" is shown so it can be turned off.
		$this->assertSame( array( 'demo_mode' => true ), SettingsAdmin::read() );
		$this->assertFalse( ( new \ReflectionClass( SettingsAdmin::class ) )->getProperty( 'frozen' )->getValue() );
	}

	public function test_a_failed_read_is_not_taken_for_off_and_is_never_reported_as_saved(): void {
		$this->db = new FakeWpdb();
		$this->db->when( '/cgc_demo_mode/', null, true );
		$GLOBALS['wpdb'] = $this->db; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		DemoMode::forget();
		$result = SettingsAdmin::set_demo_mode( false );
		$this->assertInstanceOf( \WP_Error::class, $result, 'Turning it off cannot say Saved when nothing was read or changed.' );
		$this->assertSame( 'cgc_demo_read', $result->get_error_code() );
		$this->assertSame( array(), $this->db->inserts );
		$this->assertSame( array(), $this->db->updates );
	}

	public function test_a_save_that_changed_nothing_is_not_recorded_as_a_change(): void {
		// Another admin turns it on after this request took the lock, between its read and its save.
		$reads = 0;
		$this->use_db(
			static function () use ( &$reads ): string {
				return $reads++ < 2 ? '0' : '1';
			}
		);
		$result = SettingsAdmin::set_demo_mode( true );
		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'cgc_demo_save', $result->get_error_code() );
		$this->assertNotNull( $this->db->position( '/^ROLLBACK/' ) );
		$this->assertSame( array(), $this->option_writes() );
	}

	public function test_the_update_only_matches_the_value_that_was_read(): void {
		$this->use_db( '0' );
		$this->assertTrue( SettingsAdmin::set_demo_mode( true ) );
		$this->assertSame( array( 'option_value' => '1' ), $this->db->updates[0][1] );
		$this->assertSame(
			array(
				'option_name'  => 'cgc_demo_mode',
				'option_value' => '0',
			),
			$this->db->updates[0][2]
		);
	}

	public function test_a_stored_empty_value_does_not_block_turning_it_on(): void {
		// WordPress's get_var() gives null for an empty value, the same as for a missing row.
		$this->use_db( '' );
		$this->assertTrue( SettingsAdmin::set_demo_mode( true ) );
		$this->assertCount( 1, $this->db->updates );
		$this->assertSame( '', $this->db->updates[0][2]['option_value'] );
		$this->assertCount( 1, $this->option_writes(), 'Updated, not inserted a second time.' );
		$this->assert_committed();
	}

	public function test_a_table_check_that_failed_says_try_again_not_convert(): void {
		$db = new FakeWpdb();
		$db->when( '/cgc_demo_mode/', FakeWpdb::demo_switch( null ) );
		$db->when( '/information_schema/', null, true );
		$GLOBALS['wpdb'] = $db; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		$result          = SettingsAdmin::set_demo_mode( true );
		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'cgc_demo_db', $result->get_error_code() );
		$this->assertStringNotContainsString( 'InnoDB', $result->get_error_message() );
	}

	public function test_the_save_takes_the_match_lock_and_lets_it_go(): void {
		$this->use_db( '0' );
		$this->assertTrue( SettingsAdmin::set_demo_mode( true ) );
		$lock    = $this->db->position( '/GET_LOCK.*/' );
		$release = $this->db->position( '/RELEASE_LOCK/' );
		$this->assertNotNull( $lock );
		$this->assertNotNull( $release );
		$this->assertLessThan( $this->db->position( '/^START TRANSACTION/' ), $lock, 'Locked before the change.' );
		$this->assertGreaterThan( $this->db->position( '/^COMMIT/' ), $release, 'Released after the commit.' );
		$this->assertStringContainsString( 'cgc_structure_1', $this->db->matching( '/GET_LOCK/' )[0] );
	}

	public function test_a_save_waits_no_longer_than_the_lock_allows_and_changes_nothing(): void {
		$this->use_db( '0' );
		$this->db->when( '/GET_LOCK/', '0' );
		$result = SettingsAdmin::set_demo_mode( true );
		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'cgc_demo_busy', $result->get_error_code() );
		$this->assertSame( array(), $this->option_writes() );
	}

	public function test_a_change_made_by_another_admin_while_this_one_waited_is_not_saved_again(): void {
		$reads = 0;
		$this->use_db(
			static function () use ( &$reads ): string {
				return 0 === $reads++ ? '0' : '1';
			}
		);
		$this->assertTrue( SettingsAdmin::set_demo_mode( true ) );
		$this->assertSame( array(), $this->option_writes() );
		$this->assertNull( $this->db->position( '/^START TRANSACTION/' ) );
	}

	public function test_a_database_that_refuses_named_locks_can_still_save_the_switch(): void {
		$this->use_db( '0' );
		$this->db->when( '/GET_LOCK/', null, true );
		$this->assertTrue( SettingsAdmin::set_demo_mode( true ) );
		$this->assertNotEmpty( $this->option_writes() );
		$this->assertNull( $this->db->position( '/RELEASE_LOCK/' ), 'No lock was held, so none is released.' );
	}
}
