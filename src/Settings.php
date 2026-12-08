<?php
/**
 * Plugin settings.
 *
 * @package CGC\Championship
 */

declare(strict_types=1);

namespace CGC\Championship;

/**
 * Typed access to the single cgc_settings option. Defaults live here.
 *
 * Rules that CGC has not confirmed are settings, not constants (see HANDOVER.md).
 */
final class Settings {

	public const OPTION = 'cgc_settings';

	/**
	 * Default values for every setting.
	 *
	 * @return array<string, scalar>
	 */
	public static function defaults(): array {
		return array(
			// "cgc" applies the allowance before subtracting the lowest handicap; "whs" after.
			'handicap_method'             => 'cgc',
			'confirm_window_hours'        => 48,
			'escalation_hours'            => 48,
			// A coin toss at the deadline decides the winner (Rule 5.7) or the date (the FAQ). The sources disagree: winner or date.
			'coin_toss_mode'              => 'winner',
			'second_chance_rule'          => 'first_played_match',
			// When true a confirmed result moves the winner on at once; when false an organiser approves each advance (CGC > Progression).
			'auto_advance'                => true,
			// Strokes taken off each 2nd Chance player's playing handicap at the Regional Final (Rule 9.2). CGC: one stroke per player.
			'second_chance_penalty'       => 1,
			// per_player: every 2nd Chance player gets one stroke fewer. per_team: only the team's highest handicap does. CGC has not said (Rule 9.2).
			'second_chance_penalty_scope' => 'per_player',
			// Days a Golden Ticket winner has to answer before the ticket expires and is reassigned (Seb: 7 days).
			'golden_ticket_days'          => 7,
			// A pro's playing handicap. CGC: +2, held as -2 (a plus handicap is below zero). See Settings::format_handicap().
			'pro_playing_handicap'        => -2,
			// Entry fee per team, in pence. CGC: £150. New tournaments take it; a tournament keeps its own fee once made.
			'entry_fee_pence'             => 15000,
			// Integration mode switches (Super Admin > Platform). Payments: mock only (Stripe is not switched on). Handicap: manual
			// (the mock lookup is not built). Email: "log" keeps every message in the outbox, "wp_mail" sends (never in demo mode).
			// Wedge: "simulator" shows the demo button, "webhook" leaves only the real signed route.
			'payments_mode'               => 'mock',
			'handicap_provider'           => 'manual',
			'email_mode'                  => 'wp_mail',
			'wedge_mode'                  => 'simulator',
			'default_tenant_id'           => 1,
			// Demo switch: when true the mock payment gateway reports a failed payment.
			'mock_payment_fail'           => false,
			// Page that holds the player portal block. 0 = find it from the page content.
			'portal_page_id'              => 0,
		);
	}

	/**
	 * All settings, with defaults filled in.
	 *
	 * @return array<string, mixed>
	 */
	public static function all(): array {
		$stored = get_option( self::OPTION, array() );
		if ( ! is_array( $stored ) ) {
			$stored = array();
		}
		return array_merge( self::defaults(), $stored );
	}

	/**
	 * One setting. Unknown keys return the supplied fallback.
	 *
	 * @param string $key      Setting key.
	 * @param mixed  $fallback Value for unknown keys.
	 * @return mixed
	 */
	public static function get( string $key, mixed $fallback = null ): mixed {
		$all = self::all();
		return array_key_exists( $key, $all ) ? $all[ $key ] : $fallback;
	}

	/**
	 * A playing handicap as golfers write it: -2 is "+2", 0 is "0", 3 is "3".
	 *
	 * @param int $handicap Playing handicap (a plus handicap is negative).
	 */
	public static function format_handicap( int $handicap ): string {
		return $handicap < 0 ? '+' . abs( $handicap ) : (string) $handicap;
	}

	/**
	 * Reads a playing handicap as golfers write it: "+2" is -2, "0" is 0, "3" is 3. Null when it is not a whole number.
	 *
	 * @param string $text What was typed.
	 */
	public static function parse_handicap( string $text ): ?int {
		$text = trim( $text );
		if ( 1 !== preg_match( '/^([+-]?)(\d{1,2})$/', $text, $found ) ) {
			return null;
		}
		return '+' === $found[1] ? -1 * (int) $found[2] : (int) $text;
	}

	/**
	 * Saves one setting. Only known keys are accepted.
	 *
	 * @param string $key   Setting key.
	 * @param mixed  $value New value.
	 * @return bool False for an unknown key, a value that is not allowed, or a failed save.
	 */
	public static function set( string $key, mixed $value ): bool {
		if ( ! self::valid( $key, $value ) ) {
			return false;
		}
		$all = self::all();
		if ( $all[ $key ] === $value ) {
			return true;
		}
		$all[ $key ] = $value;
		// False when WordPress could not save it (update_option() also says false when nothing changed, handled above).
		return update_option( self::OPTION, $all );
	}

	/**
	 * Whether a value is allowed for a setting, without saving it. A form checks every value with this first, so it
	 * saves all of them or none.
	 *
	 * @param string $key   Setting key.
	 * @param mixed  $value Value.
	 */
	public static function valid( string $key, mixed $value ): bool {
		if ( ! array_key_exists( $key, self::defaults() ) ) {
			return false;
		}
		if ( 'coin_toss_mode' === $key && ! in_array( $value, array( 'winner', 'date' ), true ) ) {
			return false;
		}
		if ( 'second_chance_penalty_scope' === $key && ! in_array( $value, array( 'per_player', 'per_team' ), true ) ) {
			return false;
		}
		if ( 'golden_ticket_days' === $key && ( ! is_int( $value ) || $value < 1 || $value > 60 ) ) {
			return false;
		}
		if ( 'auto_advance' === $key && ! is_bool( $value ) ) {
			return false;
		}
		if ( 'second_chance_penalty' === $key && ( ! is_int( $value ) || $value < 0 || $value > 5 ) ) {
			return false;
		}
		if ( 'pro_playing_handicap' === $key && ( ! is_int( $value ) || $value < -10 || $value > 54 ) ) {
			return false;
		}
		if ( 'entry_fee_pence' === $key && ( ! is_int( $value ) || $value < 0 || $value > 1000000 ) ) {
			return false;
		}
		$modes = array(
			'payments_mode'     => array( 'mock' ),
			'handicap_provider' => array( 'manual' ),
			'email_mode'        => array( 'log', 'wp_mail' ),
			'wedge_mode'        => array( 'simulator', 'webhook' ),
		);
		return ! isset( $modes[ $key ] ) || in_array( $value, $modes[ $key ], true );
	}
}
