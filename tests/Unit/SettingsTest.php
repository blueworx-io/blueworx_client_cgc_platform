<?php
/**
 * Settings tests.
 *
 * @package CGC\Championship
 */

declare(strict_types=1);

namespace CGC\Championship\Tests\Unit;

use CGC\Championship\Domain\Handicap\HandicapEngine;
use CGC\Championship\Domain\Handicap\PlayerHandicapInput;
use CGC\Championship\Infrastructure\MatchHandicaps;
use CGC\Championship\Infrastructure\TournamentRepository;
use CGC\Championship\Settings;
use CGC\Championship\Tests\Support\Fixtures;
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

	public function test_the_mode_switches_default_to_mock_and_only_take_known_modes(): void {
		$this->assertSame( 'mock', Settings::get( 'payments_mode' ) );
		$this->assertSame( 'manual', Settings::get( 'handicap_provider' ) );
		$this->assertSame( 'wp_mail', Settings::get( 'email_mode' ) );
		$this->assertSame( 'simulator', Settings::get( 'wedge_mode' ) );
		$this->assertTrue( Settings::set( 'email_mode', 'log' ) );
		$this->assertTrue( Settings::set( 'wedge_mode', 'webhook' ) );
		$this->assertSame( 'log', Settings::get( 'email_mode' ) );
		// Stripe and the mock handicap lookup are not switched on, so they cannot be chosen.
		$this->assertFalse( Settings::set( 'payments_mode', 'stripe' ) );
		$this->assertFalse( Settings::set( 'handicap_provider', 'lookup' ) );
		$this->assertFalse( Settings::set( 'email_mode', 'smtp' ) );
		$this->assertSame( 'mock', Settings::get( 'payments_mode' ) );
	}

	public function test_unknown_keys_are_rejected(): void {
		$this->assertFalse( Settings::set( 'nope', 1 ) );
		$this->assertSame( 'fallback', Settings::get( 'nope', 'fallback' ) );
	}

	public function test_a_value_can_be_checked_without_saving_it(): void {
		// A form checks every value first and saves only when all are allowed.
		$this->assertTrue( Settings::valid( 'second_chance_penalty', 3 ) );
		$this->assertFalse( Settings::valid( 'second_chance_penalty', 9 ) );
		$this->assertTrue( Settings::valid( 'email_mode', 'log' ) );
		$this->assertFalse( Settings::valid( 'email_mode', 'smtp' ) );
		$this->assertFalse( Settings::valid( 'nope', 1 ) );
		$this->assertSame( array(), $GLOBALS['cgc_test_options'] );
	}
	public function test_cgc_s_answers_are_the_defaults(): void {
		$this->assertSame( 1, Settings::get( 'second_chance_penalty' ), 'One stroke per 2nd Chance player.' );
		$this->assertSame( -2, Settings::get( 'pro_playing_handicap' ), 'Pros play off +2, held as -2.' );
		$this->assertSame( 15000, Settings::get( 'entry_fee_pence' ), 'The entry fee is 150 pounds a team.' );
		$this->assertSame( 15000, TournamentRepository::entry_fee_pence() );
	}

	public function test_the_new_rule_settings_only_take_sensible_whole_numbers(): void {
		$this->assertFalse( Settings::set( 'second_chance_penalty', -1 ) );
		$this->assertFalse( Settings::set( 'second_chance_penalty', '1' ) );
		$this->assertTrue( Settings::set( 'second_chance_penalty', 2 ) );
		$this->assertFalse( Settings::set( 'pro_playing_handicap', 99 ) );
		$this->assertFalse( Settings::set( 'pro_playing_handicap', 1.5 ) );
		$this->assertFalse( Settings::set( 'entry_fee_pence', -5 ) );
		$this->assertFalse( Settings::set( 'entry_fee_pence', '15000' ) );
		$this->assertTrue( Settings::set( 'entry_fee_pence', 17500 ) );
		$this->assertSame( 17500, TournamentRepository::entry_fee_pence() );
	}

	public function test_a_handicap_is_written_and_read_the_way_golfers_write_it(): void {
		$this->assertSame( '+2', Settings::format_handicap( -2 ) );
		$this->assertSame( '0', Settings::format_handicap( 0 ) );
		$this->assertSame( '3', Settings::format_handicap( 3 ) );
		$this->assertSame( -2, Settings::parse_handicap( '+2' ) );
		$this->assertSame( 0, Settings::parse_handicap( ' 0 ' ) );
		$this->assertSame( 3, Settings::parse_handicap( '3' ) );
		$this->assertNull( Settings::parse_handicap( '2.5' ) );
		$this->assertNull( Settings::parse_handicap( 'two' ) );
	}

	public function test_the_match_rules_use_the_pro_and_penalty_settings(): void {
		$profile = MatchHandicaps::default_profile();
		$this->assertSame( -2, $profile->pro_playing_handicap );
		$this->assertSame( 1, $profile->penalty_shots );
		Settings::set( 'pro_playing_handicap', 0 );
		Settings::set( 'second_chance_penalty', 2 );
		$profile = MatchHandicaps::default_profile();
		$this->assertSame( 0, $profile->pro_playing_handicap );
		$this->assertSame( 2, $profile->penalty_shots );
		$pro     = new PlayerHandicapInput( 1, 2.0, 14, Fixtures::tee(), true );
		$results = HandicapEngine::calculate( array( $pro ), $profile );
		$this->assertSame( 0, $results[0]->playing_handicap );
	}
}
