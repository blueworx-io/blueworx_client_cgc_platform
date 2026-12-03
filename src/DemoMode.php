<?php
/**
 * Demo mode switch.
 *
 * @package CGC\Championship
 */

declare(strict_types=1);

namespace CGC\Championship;

/**
 * Single place that answers "is demo mode on?".
 *
 * Order of authority:
 * 1. CGC_DEMO_MODE in wp-config.php, set to true or false. It always wins and locks the switch.
 * 2. Otherwise the switch on CGC > Settings (the demo_mode setting). It counts only on a site that is
 *    allowed to run demo mode, so a switch copied to the live site in a database dump does nothing.
 *
 * A site is allowed when CGC_DEMO_ALLOWED is true, or (unless CGC_DEMO_ALLOWED is false) when its address is a
 * local one or is listed in the allow-list option cgc_demo_allowed_hosts. The live site is in neither place,
 * so it is never offered the switch.
 */
final class DemoMode {

	/**
	 * Option that holds the allowed addresses: a list, or one comma-separated string.
	 */
	public const ALLOWED_HOSTS_OPTION = 'cgc_demo_allowed_hosts';

	/**
	 * Whether demo mode is on.
	 */
	public static function enabled(): bool {
		if ( self::locked() ) {
			return true === constant( 'CGC_DEMO_MODE' );
		}
		return true === Settings::get( 'demo_mode', false ) && self::allowed();
	}

	/**
	 * Whether wp-config.php sets CGC_DEMO_MODE to true or false, so the switch cannot change it.
	 */
	public static function locked(): bool {
		return defined( 'CGC_DEMO_MODE' ) && is_bool( constant( 'CGC_DEMO_MODE' ) );
	}

	/**
	 * Whether this site may turn demo mode on with the switch.
	 */
	public static function allowed(): bool {
		if ( defined( 'CGC_DEMO_ALLOWED' ) ) {
			if ( true === constant( 'CGC_DEMO_ALLOWED' ) ) {
				return true;
			}
			if ( false === constant( 'CGC_DEMO_ALLOWED' ) ) {
				return false;
			}
		}
		return self::host_allowed( self::site_host() );
	}

	/**
	 * Whether an address (host name only, no port) is local or in the allow-list.
	 *
	 * @param string $host Host name.
	 */
	public static function host_allowed( string $host ): bool {
		$host = strtolower( trim( $host, " \t\n\r\0\x0B[]." ) );
		if ( '' === $host ) {
			return false;
		}
		if ( in_array( $host, array( 'localhost', '127.0.0.1', '::1' ), true ) ) {
			return true;
		}
		if ( 1 === preg_match( '/\.(local|localhost|test)$/', $host ) ) {
			return true;
		}
		return in_array( $host, self::allowed_hosts(), true );
	}

	/**
	 * The allow-list, lower case.
	 *
	 * @return list<string>
	 */
	public static function allowed_hosts(): array {
		$stored = get_option( self::ALLOWED_HOSTS_OPTION, array() );
		if ( is_string( $stored ) ) {
			$stored = explode( ',', $stored );
		}
		if ( ! is_array( $stored ) ) {
			return array();
		}
		$hosts = array();
		foreach ( $stored as $item ) {
			$item = strtolower( trim( (string) $item, " \t\n\r\0\x0B[]." ) );
			if ( '' !== $item ) {
				$hosts[] = $item;
			}
		}
		return $hosts;
	}

	/**
	 * Host name of this site's address.
	 */
	public static function site_host(): string {
		$host = wp_parse_url( home_url(), PHP_URL_HOST );
		return is_string( $host ) ? $host : '';
	}
}
