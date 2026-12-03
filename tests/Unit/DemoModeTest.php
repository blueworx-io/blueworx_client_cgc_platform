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
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;

/**
 * The wp-config constant wins and locks the switch; otherwise the switch counts only on a site the deployment
 * allows (never judged from anything stored in the database). Constants cannot be undefined, so each case that
 * sets one runs in its own process.
 */
final class DemoModeTest extends TestCase {

	protected function setUp(): void {
		$GLOBALS['cgc_test_options']     = array();
		$GLOBALS['cgc_test_environment'] = 'production';
	}

	public function test_off_by_default(): void {
		$this->assertFalse( DemoMode::enabled() );
		$this->assertFalse( DemoMode::locked() );
	}

	public function test_a_saved_switch_does_nothing_on_a_production_site(): void {
		// A demo database restored onto the live site: the saved switch is on, and so is any allow-list in it.
		Settings::set( 'demo_mode', true );
		update_option( 'cgc_demo_allowed_hosts', 'www.example.com' );
		update_option( 'home', 'https://demo.localhost' );
		$this->assertFalse( DemoMode::allowed() );
		$this->assertFalse( DemoMode::enabled(), 'Nothing saved in the database may turn demo mode on.' );
	}

	public function test_the_switch_works_on_a_local_or_development_environment(): void {
		foreach ( array( 'local', 'development' ) as $type ) {
			$GLOBALS['cgc_test_environment'] = $type;
			Settings::set( 'demo_mode', false );
			$this->assertTrue( DemoMode::allowed() );
			$this->assertFalse( DemoMode::enabled(), 'Allowed is not the same as on.' );
			Settings::set( 'demo_mode', true );
			$this->assertTrue( DemoMode::enabled() );
		}
		foreach ( array( 'staging', 'production' ) as $type ) {
			$GLOBALS['cgc_test_environment'] = $type;
			$this->assertFalse( DemoMode::enabled() );
		}
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_a_wp_config_value_of_false_wins_over_the_switch(): void {
		define( 'CGC_DEMO_MODE', false );
		$GLOBALS['cgc_test_environment'] = 'local';
		Settings::set( 'demo_mode', true );
		$this->assertTrue( DemoMode::locked() );
		$this->assertFalse( DemoMode::enabled() );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_a_wp_config_value_of_true_wins_over_the_switch(): void {
		define( 'CGC_DEMO_MODE', true );
		Settings::set( 'demo_mode', false );
		$this->assertTrue( DemoMode::locked() );
		$this->assertTrue( DemoMode::enabled() );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_the_allowed_constant_allows_a_production_environment(): void {
		define( 'CGC_DEMO_ALLOWED', true );
		Settings::set( 'demo_mode', true );
		$this->assertTrue( DemoMode::enabled() );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_the_allowed_constant_set_to_false_blocks_even_a_local_environment(): void {
		define( 'CGC_DEMO_ALLOWED', false );
		$GLOBALS['cgc_test_environment'] = 'local';
		Settings::set( 'demo_mode', true );
		$this->assertFalse( DemoMode::allowed() );
		$this->assertFalse( DemoMode::enabled() );
	}
}
