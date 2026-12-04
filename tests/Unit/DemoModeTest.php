<?php
/**
 * Demo mode switch tests.
 *
 * @package CGC\Championship
 */

declare(strict_types=1);

namespace CGC\Championship\Tests\Unit;

use CGC\Championship\DemoMode;
use CGC\Championship\Settings;
use CGC\Championship\Tests\Support\FakeWpdb;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;

/**
 * The wp-config constant wins and locks the switch; otherwise the switch counts only on a site the deployment
 * allows (never judged from anything stored in the database). The switch is read straight from the database,
 * never from a cached copy. Constants cannot be undefined, so each case that sets one runs in its own process.
 */
final class DemoModeTest extends TestCase {

	/**
	 * Fake database.
	 *
	 * @var FakeWpdb
	 */
	private FakeWpdb $db;

	protected function setUp(): void {
		$GLOBALS['cgc_test_options']     = array();
		$GLOBALS['cgc_test_environment'] = 'production';
		$this->saved_switch( null );
	}

	/**
	 * Sets what the options table holds for the switch, and forgets this request's copy.
	 *
	 * @param string|null $value The stored value, or null for no row.
	 */
	private function saved_switch( ?string $value ): FakeWpdb {
		$this->db = new FakeWpdb();
		$this->db->when( '/cgc_demo_mode/', FakeWpdb::demo_switch( $value ) );
		$GLOBALS['wpdb'] = $this->db; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		DemoMode::forget();
		return $this->db;
	}

	public function test_off_by_default(): void {
		$GLOBALS['cgc_test_environment'] = 'local';
		$this->assertFalse( DemoMode::enabled() );
		$this->assertFalse( DemoMode::locked() );
	}

	public function test_a_saved_switch_does_nothing_on_a_production_site(): void {
		// A demo database restored onto the live site: the saved switch is on, and so is any allow-list in it.
		$this->saved_switch( '1' );
		update_option( 'cgc_demo_allowed_hosts', 'www.example.com' );
		update_option( 'home', 'https://demo.localhost' );
		$this->assertFalse( DemoMode::allowed() );
		$this->assertFalse( DemoMode::enabled(), 'Nothing saved in the database may turn demo mode on.' );
		$this->assertSame( array(), $this->db->log, 'A site that is not allowed does not even read the switch.' );
	}

	public function test_the_switch_works_on_a_local_or_development_environment(): void {
		foreach ( array( 'local', 'development' ) as $type ) {
			$GLOBALS['cgc_test_environment'] = $type;
			$this->saved_switch( '0' );
			$this->assertTrue( DemoMode::allowed() );
			$this->assertFalse( DemoMode::enabled(), 'Allowed is not the same as on.' );
			$this->saved_switch( '1' );
			$this->assertTrue( DemoMode::enabled() );
		}
		foreach ( array( 'staging', 'production' ) as $type ) {
			$GLOBALS['cgc_test_environment'] = $type;
			$this->assertFalse( DemoMode::enabled() );
		}
	}

	public function test_a_stale_cached_copy_or_another_settings_save_cannot_hide_a_switch_saved_as_on(): void {
		$GLOBALS['cgc_test_environment'] = 'local';
		$this->saved_switch( '1' );
		// What a shared object cache could still hold from before the switch was saved.
		update_option( Settings::OPTION, array( 'demo_mode' => false ) );
		update_option( DemoMode::OPTION, '0' );
		$this->assertTrue( DemoMode::enabled(), 'The database says on.' );
		$this->assertCount( 1, $this->db->matching( '/' . preg_quote( "SELECT COUNT(*) AS found, MAX(option_value) AS option_value FROM wp_options WHERE option_name = 'cgc_demo_mode'", '/' ) . '/' ) );

		// Saving another setting rewrites cgc_settings, which no longer holds the switch.
		$this->assertFalse( Settings::set( 'demo_mode', false ), 'The switch is not a cgc_settings value.' );
		$this->assertTrue( Settings::set( 'coin_toss_mode', 'date' ) );
		DemoMode::forget();
		$this->assertTrue( DemoMode::enabled() );
	}

	public function test_it_is_read_once_per_request_unless_a_fresh_read_is_asked_for(): void {
		$GLOBALS['cgc_test_environment'] = 'local';
		$stored                          = '0';
		$db                              = new FakeWpdb();
		$db->when(
			'/cgc_demo_mode/',
			static function () use ( &$stored ): array {
				return FakeWpdb::demo_switch( $stored );
			}
		);
		$GLOBALS['wpdb'] = $db; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		DemoMode::forget();

		$this->assertFalse( DemoMode::enabled() );
		$stored = '1'; // Another request turns it on.
		$this->assertFalse( DemoMode::enabled(), 'This request keeps its copy.' );
		$this->assertTrue( DemoMode::enabled( true ), 'A fresh read, as before an email, sees the change.' );
		$this->assertTrue( DemoMode::enabled() );
		$this->assertCount( 2, $db->matching( '/cgc_demo_mode/' ) );
	}

	public function test_a_failed_read_is_unknown_not_off(): void {
		$GLOBALS['cgc_test_environment'] = 'local';
		$this->saved_switch( '1' );
		$this->assertTrue( DemoMode::state() );
		$this->db = new FakeWpdb();
		$this->db->when( '/cgc_demo_mode/', null, true );
		$GLOBALS['wpdb'] = $this->db; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		$this->assertNull( DemoMode::state( true ), 'The database did not answer: the state is unknown, not off.' );
		$this->assertNull( DemoMode::saved() );
		$this->assertFalse( DemoMode::enabled(), 'Screens treat unknown as off; sending email checks state() and stops.' );
	}

	public function test_a_query_that_fails_without_an_error_message_is_unknown_not_off(): void {
		$GLOBALS['cgc_test_environment'] = 'local';
		$this->db                        = new FakeWpdb();
		$this->db->when( '/cgc_demo_mode/', null ); // No row at all and last_error empty: the query failed quietly.
		$GLOBALS['wpdb'] = $this->db; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		DemoMode::forget();
		$this->assertNull( DemoMode::state() );
		$this->assertFalse( DemoMode::save( true ), 'Nothing is written when the current value is unknown.' );
		$this->assertSame( array(), $this->db->inserts );
	}

	public function test_an_earlier_answer_left_behind_by_a_quietly_failed_query_is_never_read_as_this_one(): void {
		$GLOBALS['cgc_test_environment'] = 'local';
		$answers                         = array( FakeWpdb::demo_switch( '0' ), null );
		$this->db                        = new FakeWpdb();
		$this->db->when(
			'/cgc_demo_mode/',
			static function () use ( &$answers ) {
				return array_shift( $answers );
			}
		);
		$GLOBALS['wpdb'] = $this->db; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		DemoMode::forget();
		$this->assertFalse( DemoMode::state() );
		$this->assertCount( 1, $this->db->last_result, 'The off answer is still lying around after the read.' );
		// Now the switch is on but the next query fails quietly: the old "off" must not come back.
		$this->assertNull( DemoMode::state( true ) );
		$this->assertNull( DemoMode::saved() );
	}

	public function test_an_unknown_state_is_read_again_next_time(): void {
		$GLOBALS['cgc_test_environment'] = 'local';
		$this->db                        = new FakeWpdb();
		$this->db->when( '/cgc_demo_mode/', null, true );
		$GLOBALS['wpdb'] = $this->db; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		DemoMode::forget();
		$this->assertNull( DemoMode::state() );
		$this->saved_switch( '1' ); // The database is back, and the switch was on all along.
		DemoMode::forget();
		$this->assertTrue( DemoMode::state() );
	}

	public function test_a_site_that_is_not_allowed_is_off_without_reading_the_database(): void {
		$db = $this->saved_switch( '1' );
		$this->assertFalse( DemoMode::state() );
		$this->assertSame( array(), $db->matching( '/cgc_demo_mode/' ) );
	}

	public function test_saving_with_no_row_creates_one_that_is_not_autoloaded(): void {
		$this->assertTrue( DemoMode::save( true ) );
		$this->assertCount( 1, $this->db->inserts );
		$this->assertSame( 'wp_options', $this->db->inserts[0][0] );
		$this->assertSame(
			array(
				'option_name'  => 'cgc_demo_mode',
				'option_value' => '1',
				'autoload'     => 'no',
			),
			$this->db->inserts[0][1]
		);
		$this->assertSame( array(), $this->db->updates );
	}

	public function test_saving_over_an_empty_value_updates_the_row_instead_of_creating_another(): void {
		$this->saved_switch( '' );
		$this->assertTrue( DemoMode::save( true ) );
		$this->assertSame( array(), $this->db->inserts, 'The row exists, so inserting would fail on every retry.' );
		$this->assertCount( 1, $this->db->updates );
		$this->assertSame( array( 'option_value' => '1' ), $this->db->updates[0][1] );
		$this->assertSame(
			array(
				'option_name'  => 'cgc_demo_mode',
				'option_value' => '',
			),
			$this->db->updates[0][2]
		);
		$this->assertFalse( DemoMode::save( false ), 'An empty value already counts as off.' );
	}

	public function test_saving_changes_only_the_value_that_was_read(): void {
		$this->saved_switch( '0' );
		$this->assertTrue( DemoMode::save( true ) );
		$this->assertSame( '0', $this->db->updates[0][2]['option_value'] );

		// Another request changed it between the read and the update: zero rows change.
		$this->saved_switch( '0' )->when( '/^UPDATE wp_options/', 0 );
		$this->assertFalse( DemoMode::save( true ) );
	}

	public function test_saving_the_same_value_or_after_a_failed_read_changes_nothing(): void {
		$this->saved_switch( '1' );
		$this->assertFalse( DemoMode::save( true ) );
		$this->assertSame( array(), $this->db->updates );
		$this->assertSame( array(), $this->db->inserts );

		$db = new FakeWpdb();
		$db->when( '/cgc_demo_mode/', null, true );
		$GLOBALS['wpdb'] = $db; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		$this->assertFalse( DemoMode::save( true ) );
		$this->assertSame( array(), $db->inserts, 'A failed read is not a missing row.' );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_a_wp_config_value_of_false_wins_over_the_switch(): void {
		define( 'CGC_DEMO_MODE', false );
		$GLOBALS['cgc_test_environment'] = 'local';
		$this->saved_switch( '1' );
		$this->assertTrue( DemoMode::locked() );
		$this->assertFalse( DemoMode::enabled() );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_a_wp_config_value_of_true_wins_over_the_switch(): void {
		define( 'CGC_DEMO_MODE', true );
		$this->saved_switch( '0' );
		$this->assertTrue( DemoMode::locked() );
		$this->assertTrue( DemoMode::enabled() );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_the_allowed_constant_allows_a_production_environment(): void {
		define( 'CGC_DEMO_ALLOWED', true );
		$this->saved_switch( '1' );
		$this->assertTrue( DemoMode::enabled() );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_the_allowed_constant_set_to_false_blocks_even_a_local_environment(): void {
		define( 'CGC_DEMO_ALLOWED', false );
		$GLOBALS['cgc_test_environment'] = 'local';
		$this->saved_switch( '1' );
		$this->assertFalse( DemoMode::allowed() );
		$this->assertFalse( DemoMode::enabled() );
	}

	public function test_the_switch_is_read_with_database_errors_hidden_and_the_setting_restored(): void {
		$GLOBALS['cgc_test_environment'] = 'local';
		$db                              = $this->saved_switch( '1' );
		$this->assertTrue( DemoMode::state() );
		$this->assertSame( array( true ), $db->suppressed_log, 'The query ran with errors suppressed.' );
		$this->assertFalse( $db->suppressed, 'The earlier setting is put back.' );

		$db = new FakeWpdb();
		$db->when( '/cgc_demo_mode/', FakeWpdb::demo_switch( '1' ), true );
		$db->suppress_errors( true );
		$GLOBALS['wpdb'] = $db; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		DemoMode::forget();
		$this->assertNull( DemoMode::state() );
		$this->assertTrue( $db->suppressed, 'A setting that was already on stays on, also after a failed read.' );
	}

	public function test_a_save_hides_database_errors_while_it_writes_and_puts_the_setting_back(): void {
		$GLOBALS['cgc_test_environment'] = 'local';
		$db                              = $this->saved_switch( null );
		$this->assertTrue( DemoMode::save( true ) );
		$this->assertContains( true, $db->suppressed_log, 'The write ran with errors suppressed.' );
		$this->assertSame( true, $db->suppressed_log[ count( $db->suppressed_log ) - 1 ] );
		$this->assertFalse( $db->suppressed, 'The earlier setting is put back.' );
	}
}
