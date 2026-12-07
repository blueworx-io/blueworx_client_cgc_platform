<?php
/**
 * Settings tests.
 *
 * @package CGC\Championship
 */

declare(strict_types=1);

namespace CGC\Championship\Tests\Unit;

use CGC\Championship\Settings;
use PHPUnit\Framework\TestCase;

/**
 * Settings fall back to defaults and reject unknown keys.
 */
final class SettingsTest extends TestCase {

	protected function setUp(): void {
		$GLOBALS['cgc_test_options'] = array();
	}

	public function test_defaults_are_returned_when_nothing_is_saved(): void {
		$this->assertSame( 'cgc', Settings::get( 'handicap_method' ) );
		$this->assertSame( 48, Settings::get( 'confirm_window_hours' ) );
	}

	public function test_a_saved_value_wins_and_others_keep_their_default(): void {
		$this->assertTrue( Settings::set( 'handicap_method', 'whs' ) );
		$this->assertSame( 'whs', Settings::get( 'handicap_method' ) );
		$this->assertSame( 48, Settings::get( 'escalation_hours' ) );
	}

	public function test_auto_advance_is_on_by_default_and_only_takes_a_yes_or_no(): void {
		$this->assertTrue( Settings::get( 'auto_advance' ) );
		$this->assertTrue( Settings::set( 'auto_advance', false ) );
		$this->assertFalse( Settings::get( 'auto_advance' ) );
		$this->assertFalse( Settings::set( 'auto_advance', 'sometimes' ) );
		$this->assertFalse( Settings::get( 'auto_advance' ) );
	}

	public function test_the_finals_settings_have_defaults_and_refuse_bad_values(): void {
		$this->assertSame( 1, Settings::get( 'second_chance_penalty' ) );
		$this->assertSame( 'per_player', Settings::get( 'second_chance_penalty_scope' ) );
		$this->assertSame( 7, Settings::get( 'golden_ticket_days' ) );
		$this->assertTrue( Settings::set( 'second_chance_penalty_scope', 'per_team' ) );
		$this->assertFalse( Settings::set( 'second_chance_penalty_scope', 'everyone' ) );
		$this->assertTrue( Settings::set( 'golden_ticket_days', 10 ) );
		$this->assertFalse( Settings::set( 'golden_ticket_days', 0 ) );
		$this->assertFalse( Settings::set( 'golden_ticket_days', '7' ) );
		$this->assertSame( 10, Settings::get( 'golden_ticket_days' ) );
	}

	public function test_unknown_keys_are_rejected(): void {
		$this->assertFalse( Settings::set( 'nope', 1 ) );
		$this->assertSame( 'fallback', Settings::get( 'nope', 'fallback' ) );
	}
}
