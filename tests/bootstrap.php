<?php
/**
 * PHPUnit bootstrap. Unit tests run without WordPress, so the few WordPress
 * functions the code under test calls are stubbed here.
 *
 * @package CGC\Championship
 */

declare(strict_types=1);

require_once dirname( __DIR__ ) . '/vendor/autoload.php';

$GLOBALS['cgc_test_options'] = array();

if ( ! function_exists( 'get_option' ) ) {
	/**
	 * Stub of get_option().
	 *
	 * @param string $name     Option name.
	 * @param mixed  $fallback Default.
	 * @return mixed
	 */
	function get_option( string $name, mixed $fallback = false ): mixed {
		return $GLOBALS['cgc_test_options'][ $name ] ?? $fallback;
	}
}

if ( ! function_exists( 'update_option' ) ) {
	/**
	 * Stub of update_option().
	 *
	 * @param string $name  Option name.
	 * @param mixed  $value Value.
	 */
	function update_option( string $name, mixed $value ): bool {
		$GLOBALS['cgc_test_options'][ $name ] = $value;
		return true;
	}
}

if ( ! function_exists( 'user_can' ) ) {
	/**
	 * Stub of user_can(): reads $GLOBALS['cgc_test_user_caps'][ user ][ capability ].
	 *
	 * @param mixed  $user       User id or object.
	 * @param string $capability Capability.
	 */
	function user_can( mixed $user, string $capability ): bool {
		$id = is_object( $user ) ? (int) $user->ID : (int) $user;
		return (bool) ( $GLOBALS['cgc_test_user_caps'][ $id ][ $capability ] ?? false );
	}
}

if ( ! function_exists( 'get_user_meta' ) ) {
	/**
	 * Stub of get_user_meta(): reads $GLOBALS['cgc_test_user_meta'][ user ][ key ].
	 *
	 * @param int    $user_id User.
	 * @param string $key     Meta key.
	 * @param bool   $single  Whether one value is wanted.
	 */
	function get_user_meta( int $user_id, string $key = '', bool $single = false ): mixed {
		$value = $GLOBALS['cgc_test_user_meta'][ $user_id ][ $key ] ?? '';
		return $single ? $value : ( '' === $value ? array() : array( $value ) );
	}
}

if ( ! function_exists( 'delete_option' ) ) {
	/**
	 * Stub of delete_option().
	 *
	 * @param string $name Option name.
	 */
	function delete_option( string $name ): bool {
		$had = array_key_exists( $name, $GLOBALS['cgc_test_options'] );
		unset( $GLOBALS['cgc_test_options'][ $name ] );
		return $had;
	}
}

if ( ! function_exists( '__' ) ) {
	/**
	 * Stub of __(): returns the text unchanged.
	 *
	 * @param string $text   Text.
	 * @param string $domain Text domain.
	 */
	function __( string $text, string $domain = 'default' ): string {
		unset( $domain );
		return $text;
	}
}

if ( ! defined( 'ARRAY_A' ) ) {
	define( 'ARRAY_A', 'ARRAY_A' );
}

require_once __DIR__ . '/Support/WpErrorStub.php';

if ( ! function_exists( 'is_wp_error' ) ) {
	/**
	 * Stub of is_wp_error().
	 *
	 * @param mixed $thing Value.
	 */
	function is_wp_error( mixed $thing ): bool {
		return $thing instanceof WP_Error;
	}
}

if ( ! function_exists( 'wp_json_encode' ) ) {
	/**
	 * Stub of wp_json_encode().
	 *
	 * @param mixed $value Value.
	 */
	function wp_json_encode( mixed $value ): string|false {
		return json_encode( $value );
	}
}

if ( ! function_exists( 'sanitize_text_field' ) ) {
	/**
	 * Stub of sanitize_text_field(): strips tags and trims.
	 *
	 * @param string $text Text.
	 */
	function sanitize_text_field( string $text ): string {
		return trim( strip_tags( $text ) );
	}
}

if ( ! function_exists( 'get_current_user_id' ) ) {
	/**
	 * Stub of get_current_user_id().
	 */
	function get_current_user_id(): int {
		return 7;
	}
}

if ( ! function_exists( 'wp_get_environment_type' ) ) {
	/**
	 * Stub of wp_get_environment_type(): the type the test sets, production otherwise.
	 */
	function wp_get_environment_type(): string {
		return (string) ( $GLOBALS['cgc_test_environment'] ?? 'production' );
	}
}

if ( ! function_exists( 'wp_get_current_user' ) ) {
	/**
	 * Stub of wp_get_current_user().
	 */
	function wp_get_current_user(): object {
		return (object) array(
			'display_name' => 'Test Admin',
			'user_login'   => 'admin',
		);
	}
}

if ( ! function_exists( 'wp_cache_delete' ) ) {
	/**
	 * Stub of wp_cache_delete(): there is no cache in unit tests.
	 *
	 * @param string $key   Key.
	 * @param string $group Group.
	 */
	function wp_cache_delete( string $key, string $group = '' ): bool {
		unset( $key, $group );
		return true;
	}
}

if ( ! function_exists( 'maybe_unserialize' ) ) {
	/**
	 * Stub of maybe_unserialize().
	 *
	 * @param mixed $data Value.
	 */
	function maybe_unserialize( mixed $data ): mixed {
		if ( ! is_string( $data ) ) {
			return $data;
		}
		$value = @unserialize( $data ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize, WordPress.PHP.NoSilencedErrors.Discouraged
		return false === $value && 'b:0;' !== $data ? $data : $value;
	}
}

if ( ! function_exists( 'maybe_serialize' ) ) {
	/**
	 * Stub of maybe_serialize().
	 *
	 * @param mixed $data Value.
	 */
	function maybe_serialize( mixed $data ): string {
		return is_scalar( $data ) ? (string) $data : serialize( $data ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize
	}
}

$GLOBALS['cgc_test_transients'] = array();

if ( ! function_exists( 'apply_filters' ) ) {
	/**
	 * Stub of apply_filters(): returns the value unchanged.
	 *
	 * @param string $hook  Hook name.
	 * @param mixed  $value Value.
	 * @param mixed  ...$args Extra arguments.
	 * @return mixed
	 */
	function apply_filters( string $hook, mixed $value, mixed ...$args ): mixed {
		unset( $hook, $args );
		return $value;
	}
}

if ( ! function_exists( 'get_transient' ) ) {
	/**
	 * Stub of get_transient().
	 *
	 * @param string $name Name.
	 * @return mixed
	 */
	function get_transient( string $name ): mixed {
		return $GLOBALS['cgc_test_transients'][ $name ] ?? false;
	}
}

if ( ! function_exists( 'set_transient' ) ) {
	/**
	 * Stub of set_transient().
	 *
	 * @param string $name       Name.
	 * @param mixed  $value      Value.
	 * @param int    $expiration Seconds.
	 */
	function set_transient( string $name, mixed $value, int $expiration = 0 ): bool {
		unset( $expiration );
		$GLOBALS['cgc_test_transients'][ $name ] = $value;
		return true;
	}
}

if ( ! function_exists( '_n' ) ) {
	/**
	 * Stub of _n(): picks the singular or plural text.
	 *
	 * @param string $single Singular.
	 * @param string $plural Plural.
	 * @param int    $number Count.
	 * @param string $domain Text domain.
	 */
	function _n( string $single, string $plural, int $number, string $domain = 'default' ): string {
		unset( $domain );
		return 1 === $number ? $single : $plural;
	}
}

if ( ! function_exists( 'do_action' ) ) {
	/**
	 * Stub of do_action(): nothing listens in unit tests.
	 *
	 * @param string $hook Hook name.
	 * @param mixed  ...$args Arguments.
	 */
	function do_action( string $hook, mixed ...$args ): void {
		unset( $hook, $args );
	}
}

$GLOBALS['cgc_test_actions'] = array();

if ( ! function_exists( 'as_get_scheduled_actions' ) ) {
	/**
	 * Stub of Action Scheduler's as_get_scheduled_actions(): pending actions matching the hook, the arguments and the exact time.
	 *
	 * @param array<string, mixed> $query  Hook, args, date and status.
	 * @param string               $format Ignored: ids are returned.
	 * @return list<int>
	 */
	function as_get_scheduled_actions( array $query, string $format = 'ids' ): array {
		unset( $format );
		$ids = array();
		foreach ( $GLOBALS['cgc_test_actions'] as $id => $action ) {
			if ( $action['hook'] === $query['hook'] && $action['args'] === $query['args'] && $action['when'] === $query['date'] ) {
				$ids[] = $id;
			}
		}
		return $ids;
	}
}

if ( ! function_exists( 'as_schedule_single_action' ) ) {
	/**
	 * Stub of Action Scheduler's as_schedule_single_action(). Like the real one, "unique" compares only the hook and the group.
	 *
	 * @param int               $when   Unix time.
	 * @param string            $hook   Hook.
	 * @param array<int, mixed> $args   Arguments.
	 * @param string            $group  Group.
	 * @param bool              $unique Skip when an action with this hook and group is waiting.
	 */
	function as_schedule_single_action( int $when, string $hook, array $args = array(), string $group = '', bool $unique = false ): int {
		foreach ( $GLOBALS['cgc_test_actions'] as $action ) {
			if ( $unique && $action['hook'] === $hook && $action['group'] === $group ) {
				return 0;
			}
		}
		$GLOBALS['cgc_test_actions'][] = array(
			'when'  => $when,
			'hook'  => $hook,
			'args'  => $args,
			'group' => $group,
		);
		return count( $GLOBALS['cgc_test_actions'] );
	}
}

// Email notifier tests (tests/Unit/NotifierTest.php).
if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', __DIR__ . '/' );
}
if ( ! defined( 'CGC_PLUGIN_FILE' ) ) {
	define( 'CGC_PLUGIN_FILE', dirname( __DIR__ ) . '/cgc-championship.php' );
}
if ( ! function_exists( 'is_email' ) ) {
	/**
	 * Test stand-in.
	 *
	 * @param string $email Address.
	 */
	function is_email( string $email ): bool {
		return str_contains( $email, '@' );
	}
}
if ( ! function_exists( 'locate_template' ) ) {
	/**
	 * Test stand-in: the theme never overrides a template.
	 *
	 * @param string $name Template.
	 */
	function locate_template( string $name ): string {
		unset( $name );
		return '';
	}
}
if ( ! function_exists( 'wp_mail' ) ) {
	/**
	 * Test stand-in: records the message instead of sending it.
	 *
	 * @param string $to      Recipient.
	 * @param string $subject Subject.
	 */
	function wp_mail( string $to, string $subject ): bool {
		$GLOBALS['cgc_test_mail'][] = array( $to, $subject );
		return true;
	}
}

// Settings screen tests (tests/Unit/SettingsAdminTest.php): the person may manage the platform unless a test says not.
if ( ! function_exists( 'current_user_can' ) ) {
	/**
	 * Test stand-in.
	 *
	 * @param string $capability Capability.
	 */
	function current_user_can( string $capability ): bool {
		unset( $capability );
		return $GLOBALS['cgc_test_can'] ?? true;
	}
}
