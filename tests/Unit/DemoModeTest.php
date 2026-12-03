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
 * The wp-config constant wins and locks the switch; otherwise the switch counts only on an allowed site.
 * Constants cannot be undefined, so each case that sets one runs in its own process.
 */
final class DemoModeTest extends TestCase {

	protected function setUp(): void {
		$GLOBALS['cgc_test_options'] = array();
		$GLOBALS['cgc_test_home']    = 'https://www.example.com';
	}

	public function test_off_by_default(): void {
		$this->assertFalse( DemoMode::enabled() );
		$this->assertFalse( DemoMode::locked() );
	}

	public function test_the_switch_does_nothing_on_a_site_that_is_not_allowed(): void {
		Settings::set( 'demo_mode', true );
		$this->assertFalse( DemoMode::allowed() );
		$this->assertFalse( DemoMode::enabled(), 'A switch copied to the live site must not turn demo mode on.' );
	}

	public function test_the_switch_works_on_a_site_in_the_allow_list(): void {
		$GLOBALS['cgc_test_home'] = 'https://demo.cgc-site.com';
		update_option( DemoMode::ALLOWED_HOSTS_OPTION, ' Demo.CGC-site.com, other.example.org ' );
		$this->assertTrue( DemoMode::allowed() );
		$this->assertFalse( DemoMode::enabled(), 'Allowed is not the same as on.' );
		Settings::set( 'demo_mode', true );
		$this->assertTrue( DemoMode::enabled() );
		Settings::set( 'demo_mode', false );
		$this->assertFalse( DemoMode::enabled() );
	}

	public function test_local_addresses_are_allowed_and_the_live_one_is_not(): void {
		$this->assertTrue( DemoMode::host_allowed( 'localhost' ) );
		$this->assertTrue( DemoMode::host_allowed( '127.0.0.1' ) );
		$this->assertTrue( DemoMode::host_allowed( 'cgc.local' ) );
		$this->assertFalse( DemoMode::host_allowed( 'www.example.com' ) );
		$this->assertFalse( DemoMode::host_allowed( 'evil-localhost.com' ) );
		$this->assertFalse( DemoMode::host_allowed( '' ) );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_a_wp_config_value_of_false_wins_over_the_switch(): void {
		define( 'CGC_DEMO_MODE', false );
		$GLOBALS['cgc_test_home'] = 'http://localhost';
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
	public function test_the_allowed_constant_overrides_the_address_checks(): void {
		define( 'CGC_DEMO_ALLOWED', true );
		Settings::set( 'demo_mode', true );
		$this->assertTrue( DemoMode::enabled() );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_the_allowed_constant_set_to_false_blocks_even_a_local_site(): void {
		define( 'CGC_DEMO_ALLOWED', false );
		$GLOBALS['cgc_test_home'] = 'http://localhost';
		Settings::set( 'demo_mode', true );
		$this->assertFalse( DemoMode::allowed() );
		$this->assertFalse( DemoMode::enabled() );
	}
}
