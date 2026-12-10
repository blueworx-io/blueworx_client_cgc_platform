<?php
/**
 * Bulk row writer for the demo.
 *
 * @package CGC\Championship
 */

declare(strict_types=1);

namespace CGC\Championship\Demo;

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- Demo-only bulk work on the plugin's own tables: seeding, snapshots and reset must read and write them directly, and nothing here is worth caching.

use CGC\Championship\Infrastructure\Schema;

/**
 * Writes many rows with a few queries, for the seed and for restoring a snapshot. Every value goes through
 * $wpdb->prepare. Demo only.
 */
final class Bulk {

	/**
	 * Rows per query.
	 */
	private const CHUNK = 150;

	/**
	 * Inserts rows into a plain table name (already prefixed).
	 *
	 * @param string                  $table   Full table name.
	 * @param array<int, string>      $columns Column names, the same for every row.
	 * @param list<array<int, mixed>> $rows    Values in the order of $columns. null becomes NULL.
	 */
	public static function insert( string $table, array $columns, array $rows ): void {
		global $wpdb;

		if ( array() === $rows ) {
			return;
		}
		$names = '`' . implode( '`,`', array_map( static fn( string $c ): string => str_replace( '`', '', $c ), $columns ) ) . '`';
		foreach ( array_chunk( $rows, self::CHUNK ) as $chunk ) {
			$tuples = array();
			foreach ( $chunk as $row ) {
				$values = array();
				foreach ( $row as $value ) {
					if ( null === $value ) {
						$values[] = 'NULL';
					} elseif ( is_int( $value ) ) {
						$values[] = (string) $value;
					} elseif ( is_float( $value ) ) {
						$values[] = rtrim( rtrim( number_format( $value, 6, '.', '' ), '0' ), '.' );
					} else {
						$values[] = $wpdb->prepare( '%s', (string) $value ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
					}
				}
				$tuples[] = '(' . implode( ',', $values ) . ')';
			}
			$wpdb->query( "INSERT INTO `{$table}` ({$names}) VALUES " . implode( ',', $tuples ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		}
	}

	/**
	 * Inserts rows into a CGC table by its short name (players, teams, and so on).
	 *
	 * @param string                  $short   Short table name.
	 * @param array<int, string>      $columns Column names.
	 * @param list<array<int, mixed>> $rows    Values.
	 */
	public static function insert_cgc( string $short, array $columns, array $rows ): void {
		self::insert( Schema::table( $short ), $columns, $rows );
	}
}
