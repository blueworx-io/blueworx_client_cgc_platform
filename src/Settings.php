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
			'handicap_method'       => 'cgc',
			'confirm_window_hours'  => 48,
			'escalation_hours'      => 48,
			// A coin toss at the deadline decides the winner (Rule 5.7) or the date (the FAQ). The sources disagree: winner or date.
			'coin_toss_mode'        => 'winner',
			'second_chance_rule'    => 'first_played_match',
			'second_chance_penalty' => 1,
			'default_tenant_id'     => 1,
			// Demo switch: when true the mock payment gateway reports a failed payment.
			'mock_payment_fail'     => false,
			// Demo mode switch (CGC > Settings). A CGC_DEMO_MODE constant in wp-config.php overrides it, and it counts only on an allowed site.
			'demo_mode'             => false,
			// Page that holds the player portal block. 0 = find it from the page content.
			'portal_page_id'        => 0,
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
	 * Saves one setting. Only known keys are accepted.
	 *
	 * @param string $key   Setting key.
	 * @param mixed  $value New value.
	 * @return bool False for an unknown key.
	 */
	public static function set( string $key, mixed $value ): bool {
		if ( ! array_key_exists( $key, self::defaults() ) ) {
			return false;
		}
		if ( 'coin_toss_mode' === $key && ! in_array( $value, array( 'winner', 'date' ), true ) ) {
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
	 * Saves one setting straight to the options table, without touching WordPress's object cache.
	 *
	 * For a change that must be saved inside a database transaction together with something else:
	 * update_option() would put the new value in a shared cache (Redis, Memcached) before the transaction
	 * commits, and other requests would read it even if the transaction is rolled back. Call forget_cache()
	 * after the commit or rollback.
	 *
	 * @param string $key   Setting key.
	 * @param mixed  $value New value.
	 * @return bool True only when this call changed the stored value. False for an unknown key, when the database
	 *              could not save it, or when the value was already (or just became, by another request) the same.
	 */
	public static function save_without_cache( string $key, mixed $value ): bool {
		global $wpdb;
		if ( ! array_key_exists( $key, self::defaults() ) ) {
			return false;
		}
		// Direct queries on purpose: update_option() would publish the value to a shared cache before the commit.
		// phpcs:disable WordPress.DB.DirectDatabaseQuery
		// Read the stored value itself, not the cached copy, and change it only if it is still that value.
		$raw = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", self::OPTION ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Core's own table name.
		$all = self::defaults();
		if ( null !== $raw ) {
			$stored = maybe_unserialize( $raw );
			$all    = array_merge( $all, is_array( $stored ) ? $stored : array() );
		}
		if ( ( $all[ $key ] ?? null ) === $value ) {
			return false; // Already that value: this call changed nothing, so the caller must not record a change.
		}
		$all[ $key ] = $value;
		$row         = array( 'option_value' => maybe_serialize( $all ) );
		if ( null === $raw ) {
			return false !== $wpdb->insert(
				$wpdb->options,
				array(
					'option_name' => self::OPTION,
					'autoload'    => 'yes',
				) + $row
			);
		}
		// One row changed means this request made the change. Zero means another request got there first.
		return 1 === $wpdb->update(
			$wpdb->options,
			$row,
			array(
				'option_name'  => self::OPTION,
				'option_value' => (string) $raw,
			)
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery
	}

	/**
	 * Drops WordPress's cached copy of the settings, so the next read comes from the database.
	 */
	public static function forget_cache(): void {
		wp_cache_delete( self::OPTION, 'options' );
		wp_cache_delete( 'alloptions', 'options' );
		wp_cache_delete( 'notoptions', 'options' );
	}
}
