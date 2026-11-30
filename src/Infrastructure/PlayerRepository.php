<?php
/**
 * Players.
 *
 * @package CGC\Championship
 */

declare(strict_types=1);

namespace CGC\Championship\Infrastructure;

use CGC\Championship\Clock;
use CGC\Championship\DemoMode;

// Table names come from Schema::table(), never from input.
// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared

/**
 * Data layer for cgc_players. It does not check who is asking; the caller does.
 */
final class PlayerRepository {

	public const UNVERIFIED = 'unverified';
	public const PENDING    = 'pending';
	public const VERIFIED   = 'verified';
	public const REJECTED   = 'rejected';

	/**
	 * Fields a save may change.
	 *
	 * @var list<string>
	 */
	private const EDITABLE = array(
		'display_name',
		'gender',
		'dob',
		'is_pro',
		'home_club_name',
		'governing_body',
		'whs_id',
		'handicap_index',
		'rounds_12m',
		'tier',
		'verification_status',
		'guardian_player_id',
	);

	/**
	 * One player, or null.
	 *
	 * @param int $id        Player id.
	 * @param int $tenant_id Tenant.
	 * @return array<string, mixed>|null
	 */
	public static function get( int $id, int $tenant_id = 1 ): ?array {
		global $wpdb;

		$table = Schema::table( 'players' );
		$row   = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d AND tenant_id = %d", $id, $tenant_id ), ARRAY_A );
		return is_array( $row ) ? $row : null;
	}

	/**
	 * The player for a WordPress user, or null.
	 *
	 * @param int $user_id   WordPress user id.
	 * @param int $tenant_id Tenant.
	 * @return array<string, mixed>|null
	 */
	public static function get_by_user( int $user_id, int $tenant_id = 1 ): ?array {
		global $wpdb;

		$table = Schema::table( 'players' );
		$row   = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE user_id = %d AND tenant_id = %d", $user_id, $tenant_id ), ARRAY_A );
		return is_array( $row ) ? $row : null;
	}

	/**
	 * Adds a player for a user.
	 *
	 * @param int                  $user_id   WordPress user id.
	 * @param array<string, mixed> $data      Profile fields.
	 * @param int                  $tenant_id Tenant.
	 * @return int New player id, or 0 on failure.
	 */
	public static function create( int $user_id, array $data, int $tenant_id = 1 ): int {
		global $wpdb;

		$now = Clock::mysql();
		$row = array(
			'tenant_id'           => $tenant_id,
			'created_at'          => $now,
			'updated_at'          => $now,
			'is_demo'             => DemoMode::enabled() ? 1 : 0,
			'user_id'             => $user_id,
			'verification_status' => self::UNVERIFIED,
		);
		foreach ( self::EDITABLE as $field ) {
			if ( array_key_exists( $field, $data ) ) {
				$row[ $field ] = $data[ $field ];
			}
		}
		return false === $wpdb->insert( Schema::table( 'players' ), $row ) ? 0 : (int) $wpdb->insert_id;
	}

	/**
	 * Changes some fields.
	 *
	 * @param int                  $id        Player id.
	 * @param array<string, mixed> $data      Fields to change. Unknown names are ignored.
	 * @param int                  $tenant_id Tenant.
	 */
	public static function update( int $id, array $data, int $tenant_id = 1 ): bool {
		global $wpdb;

		$row = array( 'updated_at' => Clock::mysql() );
		foreach ( self::EDITABLE as $field ) {
			if ( array_key_exists( $field, $data ) ) {
				$row[ $field ] = $data[ $field ];
			}
		}
		$where = array(
			'id'        => $id,
			'tenant_id' => $tenant_id,
		);
		return false !== $wpdb->update( Schema::table( 'players' ), $row, $where );
	}
}
