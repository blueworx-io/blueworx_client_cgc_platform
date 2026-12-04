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
 * 2. Otherwise the switch on CGC > Settings (the cgc_demo_mode option, see OPTION). It counts only on a site
 *    that is allowed to run demo mode.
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
	 * Name of the options row that holds the switch ("1" on, "0" off).
	 *
	 * Its own row, not part of cgc_settings, and not autoloaded: a save of any other setting rewrites the whole
	 * cgc_settings row and could put back an old value, and WordPress's shared object cache (Redis, Memcached) can
	 * hold an old copy after a save. So the switch is always read straight from the database.
	 */
	public const OPTION = 'cgc_demo_mode';

	/**
	 * The saved switch as read in this request, or null when it has not been read yet (or the last read failed).
	 *
	 * @var bool|null
	 */
	private static ?bool $saved = null;

	/**
	 * Whether demo mode is on. An unknown state (see state()) counts as off here; code that must not act in the
	 * wrong mode, such as sending a real email, asks state() and stops on null.
	 *
	 * @param bool $fresh Read the switch from the database again instead of using this request's copy.
	 */
	public static function enabled( bool $fresh = false ): bool {
		return true === self::state( $fresh );
	}

	/**
	 * Whether demo mode is on (true), off (false), or unknown (null: the database would not say).
	 *
	 * Unknown is not off. A read that fails must never look like "off", or a real email could go out while the
	 * saved switch is still on.
	 *
	 * @param bool $fresh Read the switch from the database again instead of using this request's copy. Use it right
	 *                    before something that must not happen in the wrong mode.
	 */
	public static function state( bool $fresh = false ): ?bool {
		if ( self::locked() ) {
			return true === constant( 'CGC_DEMO_MODE' );
		}
		// Allowed first: a site that is not allowed never needs to read the switch.
		if ( ! self::allowed() ) {
			return false;
		}
		return self::saved( $fresh );
	}

	/**
	 * Whether the switch on CGC > Settings is saved as on (true), off (false), or unknown (null: the read failed).
	 * It is saved whether or not it counts on this site.
	 *
	 * Read straight from the options table, never from WordPress's object cache, once per request unless $fresh.
	 * A failed read is never kept: the next call tries the database again.
	 *
	 * @param bool $fresh Read it again from the database.
	 */
	public static function saved( bool $fresh = false ): ?bool {
		if ( null !== self::$saved && ! $fresh ) {
			return self::$saved;
		}
		$stored      = self::read();
		self::$saved = false === $stored ? null : '1' === $stored;
		return self::$saved;
	}

	/**
	 * Saves the switch straight to the options table, without WordPress's object cache, so it can be part of a
	 * database transaction. Call forget() after the commit or rollback.
	 *
	 * @param bool $want The new state.
	 * @return bool True only when this call changed the stored value. False when the database could not save it,
	 *              or when the value was already (or just became, by another request) the same.
	 */
	public static function save( bool $want ): bool {
		global $wpdb;
		$stored = self::read();
		if ( false === $stored || ( '1' === $stored ) === $want ) {
			return false; // The database failed, or it is already that value: this call changed nothing.
		}
		$value = $want ? '1' : '0';
		// Direct queries on purpose: update_option() would publish the value to a shared cache before the commit.
		// phpcs:disable WordPress.DB.DirectDatabaseQuery
		// A write that loses to another request (the unique option name, say) must not print its database error into the
		// reply: the caller says what happened. The earlier error-display setting is put back afterwards.
		$quiet = $wpdb->suppress_errors( true );
		if ( null === $stored ) {
			// No row yet. If another request creates it first, this insert fails on the unique option name.
			$changed = false !== $wpdb->insert(
				$wpdb->options,
				array(
					'option_name'  => self::OPTION,
					'option_value' => $value,
					'autoload'     => 'no',
				)
			);
		} else {
			// Change it only if it is still the value just read (which may be empty). One row changed means this
			// request made the change; zero means another request got there first.
			$changed = 1 === $wpdb->update(
				$wpdb->options,
				array( 'option_value' => $value ),
				array(
					'option_name'  => self::OPTION,
					'option_value' => $stored,
				)
			);
		}
		$wpdb->suppress_errors( $quiet );
		// phpcs:enable WordPress.DB.DirectDatabaseQuery
		return $changed;
	}

	/**
	 * Drops this request's copy of the switch, so the next check reads the database.
	 */
	public static function forget(): void {
		self::$saved = null;
	}

	/**
	 * The stored switch: its value (which may be empty), null when there is no row, false when the query failed.
	 *
	 * The query always answers with one row (a count and the value), so a missing row is a count of 0 and a failed
	 * query is the only way to get no row at all. WordPress can fail a query without filling in last_error (when the
	 * connection is not ready, say), and then get_row() and get_var() go on to hand back whatever the previous
	 * query left behind. So the query is run with query(), which says false when it failed, and the earlier result
	 * is cleared first, so a stale answer (the same query's, from before the switch changed) can never be read as
	 * this one. An empty value is a value, not a missing row.
	 */
	private static function read(): string|null|false {
		global $wpdb;
		$wpdb->flush(); // Whatever an earlier query left behind must not look like this answer.
		// Never the object cache (see OPTION), and the table name is core's own.
		// A failed query must not print its error into the page (WordPress shows database errors when WP_DEBUG is on):
		// that would sit in front of the Settings reply. The failure is still seen through false and last_error.
		$quiet = $wpdb->suppress_errors( true );
		$ran   = $wpdb->query( $wpdb->prepare( "SELECT COUNT(*) AS found, MAX(option_value) AS option_value FROM {$wpdb->options} WHERE option_name = %s", self::OPTION ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$wpdb->suppress_errors( $quiet );
		if ( false === $ran || '' !== (string) $wpdb->last_error || ! is_array( $wpdb->last_result ) ) {
			return false; // The query failed, with or without an error message.
		}
		$row = $wpdb->last_result[0] ?? null;
		if ( ! is_object( $row ) || ! isset( $row->found ) ) {
			return false;
		}
		return 0 === (int) $row->found ? null : (string) ( $row->option_value ?? '' );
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
