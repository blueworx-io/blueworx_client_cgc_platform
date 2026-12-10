<?php
/**
 * Constants PHPStan cannot see because the main plugin file defines them at runtime.
 *
 * @package CGC\Championship
 */

declare(strict_types=1);

define( 'CGC_VERSION', '0.1.0' );
define( 'CGC_DB_VERSION', '5' );

// The SQLite drop-in's database class exists only on the SQLite test site. The test stub is the one
// definition of it, so load that file here instead of declaring the class a second time.
require_once __DIR__ . '/Support/SqliteDbStub.php';

// WP-CLI is not installed for the static analysis: the few calls the demo commands make.
if ( ! class_exists( 'WP_CLI' ) ) {
	// phpcs:ignore Generic.Files.OneObjectStructurePerFile.MultipleFound
	/**
	 * Stand-in for WP-CLI's own class (static analysis only).
	 */
	class WP_CLI {
		public static function add_command( string $name, mixed $handler ): void {}
		public static function error( string $message ): never {
			unset( $message );
			exit( 1 );
		}
		public static function success( string $message ): void {}
		public static function log( string $message ): void {}
		public static function line( string $message = '' ): void {}
		public static function warning( string $message ): void {}
	}
}
