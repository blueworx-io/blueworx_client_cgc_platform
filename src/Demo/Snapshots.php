<?php
/**
 * Demo snapshots.
 *
 * @package CGC\Championship
 */

declare(strict_types=1);

namespace CGC\Championship\Demo;

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- Demo-only bulk work on the plugin's own tables: seeding, snapshots and reset must read and write them directly, and nothing here is worth caching.

use CGC\Championship\Clock;
use CGC\Championship\Infrastructure\Schema;
use WP_Error;

/**
 * `wp cgc snapshot save|restore`: a copy of every cgc_* table, the demo users and the demo clock, kept in a
 * compressed file under uploads/cgc-snapshots (closed to the web). Restoring puts the whole demo back exactly as it
 * was saved, which is how the demo console jumps in time quickly and goes backwards. Demo only.
 */
final class Snapshots {

	/**
	 * Rows per line of the file.
	 */
	private const LINE_ROWS = 400;

	/**
	 * User meta keys that mark a demo account.
	 *
	 * @var list<string>
	 */
	public const USER_METAS = array( Seeder::USER_META, 'cgc_demo_seeded' );

	/**
	 * Options that belong to the demo state.
	 *
	 * @var list<string>
	 */
	private const OPTIONS = array( Clock::DEMO_NOW_OPTION, Seeder::OPTION );

	/**
	 * Folder of the snapshot files, made on first use.
	 */
	public static function directory(): string {
		$uploads = wp_upload_dir( null, false );
		$dir     = trailingslashit( (string) $uploads['basedir'] ) . 'cgc-snapshots';
		if ( ! is_dir( $dir ) ) {
			wp_mkdir_p( $dir );
			file_put_contents( $dir . '/index.php', "<?php\n// Silence is golden.\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
			file_put_contents( $dir . '/.htaccess', "Require all denied\nDeny from all\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		}
		return $dir;
	}

	/**
	 * Path of a snapshot. The file name ends in a code made from the site's secret keys, because an Nginx server ignores
	 * the .htaccess above and would hand the file to anyone who guessed its name.
	 *
	 * @param string $name Snapshot name.
	 */
	public static function path( string $name ): string {
		return self::directory() . '/' . sanitize_file_name( $name ) . '-' . substr( wp_hash( 'cgc-snapshot-' . $name ), 0, 20 ) . '.json.gz';
	}

	/**
	 * Saves a snapshot (replacing one of the same name).
	 *
	 * @param string $name Name, such as "main-r1-mid".
	 * @return array<string, mixed>|WP_Error Name, clock and row count.
	 */
	public static function save( string $name ): array|WP_Error {
		global $wpdb;

		$name = sanitize_key( $name );
		if ( '' === $name ) {
			return new WP_Error( 'cgc_bad_name', __( 'Give the snapshot a name (letters, numbers and dashes).', 'cgc' ) );
		}
		$path = self::path( $name );
		$file = gzopen( $path, 'wb6' );
		if ( false === $file ) {
			return new WP_Error( 'cgc_snapshot_write', __( 'The snapshot file could not be written.', 'cgc' ) );
		}
		$rows = 0;
		$meta = array(
			'meta' => array(
				'name'    => $name,
				'clock'   => Clock::now()->format( 'Y-m-d H:i:s' ),
				'saved'   => gmdate( 'Y-m-d H:i:s' ),
				'version' => defined( 'CGC_VERSION' ) ? CGC_VERSION : '',
			),
		);
		gzwrite( $file, wp_json_encode( $meta ) . "\n" );
		$ids = self::demo_user_ids();
		foreach ( Schema::table_names() as $short ) {
			$rows += self::dump( $file, Schema::table( $short ), '' );
		}
		$in      = '' === implode( ',', $ids ) ? '0' : implode( ',', $ids );
		$rows   += self::dump( $file, $wpdb->users, "WHERE ID IN ({$in})" );
		$rows   += self::dump( $file, $wpdb->usermeta, "WHERE user_id IN ({$in}) AND meta_key <> 'session_tokens'" );
		$options = array();
		foreach ( self::OPTIONS as $option ) {
			$options[ $option ] = get_option( $option, null );
		}
		gzwrite( $file, wp_json_encode( array( 'options' => $options ) ) . "\n" );
		gzclose( $file );
		return $meta['meta'] + array( 'rows' => $rows );
	}

	/**
	 * Writes the rows of one table.
	 *
	 * @param resource $file  Open gz file.
	 * @param string   $table Full table name.
	 * @param string   $where WHERE clause (already safe: built from integers) or ''.
	 * @return int Rows written.
	 */
	private static function dump( $file, string $table, string $where ): int {
		global $wpdb;

		$after = 0;
		$total = 0;
		$key   = $table === $wpdb->users ? 'ID' : ( $table === $wpdb->usermeta ? 'umeta_id' : 'id' );
		while ( true ) {
			$glue  = '' === $where ? 'WHERE' : $where . ' AND';
			$batch = $wpdb->get_results( "SELECT * FROM `{$table}` {$glue} `{$key}` > {$after} ORDER BY `{$key}` ASC LIMIT " . self::LINE_ROWS, ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			if ( ! is_array( $batch ) || array() === $batch ) {
				break;
			}
			$cols = array_keys( $batch[0] );
			gzwrite(
				$file,
				wp_json_encode(
					array(
						'table' => $table,
						'cols'  => $cols,
						'rows'  => array_map( 'array_values', $batch ),
					)
				) . "\n"
			);
			$total += count( $batch );
			$last   = end( $batch );
			$after  = (int) $last[ $key ];
			if ( count( $batch ) < self::LINE_ROWS ) {
				break;
			}
		}
		return $total;
	}

	/**
	 * Puts a snapshot back: every cgc_* table is emptied and refilled, and the demo users are replaced.
	 *
	 * @param string $name Snapshot name.
	 * @return array<string, mixed>|WP_Error Snapshot details and row count.
	 */
	public static function restore( string $name ): array|WP_Error {
		global $wpdb;

		$path = self::path( sanitize_key( $name ) );
		if ( ! is_file( $path ) ) {
			return new WP_Error( 'cgc_no_snapshot', __( 'There is no snapshot with that name.', 'cgc' ) );
		}
		$file = gzopen( $path, 'rb' );
		if ( false === $file ) {
			return new WP_Error( 'cgc_snapshot_read', __( 'The snapshot file could not be read.', 'cgc' ) );
		}
		$sessions = self::sessions();
		// Emptied first: the snapshot holds the whole of every table.
		foreach ( Schema::table_names() as $short ) {
			$wpdb->query( 'DELETE FROM `' . Schema::table( $short ) . '`' ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		}
		Reset::delete_demo_users();
		$meta = array();
		$rows = 0;
		while ( ! gzeof( $file ) ) {
			$line = gzgets( $file, 33554432 );
			if ( false === $line || '' === trim( $line ) ) {
				continue;
			}
			$data = json_decode( $line, true );
			if ( ! is_array( $data ) ) {
				continue;
			}
			if ( isset( $data['meta'] ) ) {
				$meta = $data['meta'];
			} elseif ( isset( $data['table'] ) ) {
				Bulk::insert( (string) $data['table'], $data['cols'], $data['rows'] );
				$rows += count( $data['rows'] );
			} elseif ( isset( $data['options'] ) ) {
				foreach ( (array) $data['options'] as $option => $value ) {
					if ( in_array( $option, self::OPTIONS, true ) ) {
						null === $value ? delete_option( $option ) : update_option( $option, $value, false );
					}
				}
			}
		}
		gzclose( $file );
		Reset::cancel_jobs();
		wp_cache_flush();
		foreach ( $sessions as $login => $tokens ) {
			$user = get_user_by( 'login', (string) $login );
			if ( $user instanceof \WP_User ) {
				update_user_meta( $user->ID, 'session_tokens', $tokens );
			}
		}
		return $meta + array( 'rows' => $rows );
	}

	/**
	 * Who is signed in to a demo account, by login. A restore replaces the demo accounts, and without this everyone
	 * using one would be signed out by a jump in time.
	 *
	 * @return array<string, mixed>
	 */
	private static function sessions(): array {
		global $wpdb;

		$ids  = self::demo_user_ids();
		$in   = array() === $ids ? '0' : implode( ',', $ids );
		$rows = (array) $wpdb->get_results( "SELECT u.user_login, m.meta_value FROM {$wpdb->usermeta} m JOIN {$wpdb->users} u ON u.ID = m.user_id WHERE m.meta_key = 'session_tokens' AND m.user_id IN ({$in})", ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Integers only.
		return array_map( 'maybe_unserialize', array_column( $rows, 'meta_value', 'user_login' ) );
	}

	/**
	 * The snapshots there are, oldest clock first.
	 *
	 * @return list<array{name: string, clock: string, saved: string, size: int}>
	 */
	public static function all(): array {
		$out = array();
		foreach ( (array) glob( self::directory() . '/*.json.gz' ) as $path ) {
			$file = gzopen( $path, 'rb' );
			if ( false === $file ) {
				continue;
			}
			$line = gzgets( $file, 4096 );
			gzclose( $file );
			$data = false === $line ? null : json_decode( $line, true );
			if ( is_array( $data ) && isset( $data['meta']['name'] ) ) {
				$out[] = array(
					'name'  => (string) $data['meta']['name'],
					'clock' => (string) ( $data['meta']['clock'] ?? '' ),
					'saved' => (string) ( $data['meta']['saved'] ?? '' ),
					'size'  => (int) filesize( $path ),
				);
			}
		}
		usort( $out, static fn( array $a, array $b ): int => strcmp( $a['clock'], $b['clock'] ) );
		return $out;
	}

	/**
	 * Deletes a snapshot file.
	 *
	 * @param string $name Snapshot name.
	 */
	public static function delete( string $name ): bool {
		$path = self::path( sanitize_key( $name ) );
		if ( ! is_file( $path ) ) {
			return false;
		}
		wp_delete_file( $path );
		return true;
	}

	/**
	 * Ids of the demo accounts.
	 *
	 * @return list<int>
	 */
	public static function demo_user_ids(): array {
		global $wpdb;

		$marks = implode( ',', array_fill( 0, count( self::USER_METAS ), '%s' ) );
		return array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT user_id FROM {$wpdb->usermeta} WHERE meta_key IN ({$marks})", self::USER_METAS ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- One %s per meta key, built above.
	}
}
