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
 *    allowed to run demo mode.
 *
 * "Allowed" is decided only by deployment settings in wp-config.php or the server, never by anything stored in
 * the database (the saved switch, the site address and any option are all copied when a database is restored
 * from one site to another). A site is allowed when CGC_DEMO_ALLOWED is true, or, with no CGC_DEMO_ALLOWED,
 * when WordPress's environment type (WP_ENVIRONMENT_TYPE) is "local" or "development". CGC_DEMO_ALLOWED set to
 * false blocks it everywhere. The live site is "production" and defines neither, so a demo database restored
 * onto it stays in normal mode.
 */
final class DemoMode {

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
		if ( defined( 'CGC_DEMO_ALLOWED' ) && is_bool( constant( 'CGC_DEMO_ALLOWED' ) ) ) {
			return true === constant( 'CGC_DEMO_ALLOWED' );
		}
		return in_array( wp_get_environment_type(), array( 'local', 'development' ), true );
	}
}
