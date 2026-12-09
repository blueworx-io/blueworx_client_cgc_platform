<?php
/**
 * Demo season report.
 *
 * @package CGC\Championship
 */

declare(strict_types=1);

namespace CGC\Championship\Demo;

// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery -- Table names come from Schema::table(); every value goes through prepare().

use CGC\Championship\Infrastructure\Schema;

/**
 * Counts what the season looks like now, for the demo console, the tests and a check that two runs of the same seed
 * gave the same season. Demo only.
 */
final class Report {

	/**
	 * Match and team counts, qualifiers per group, and a fingerprint of every result.
	 *
	 * @return array<string, mixed>
	 */
	public static function summary(): array {
		global $wpdb;

		$m = Schema::table( 'matches' );
		$t = Schema::table( 'teams' );
		$g = Schema::table( 'groups' );
		$f = Schema::table( 'final_entries' );
		$e = Schema::table( 'final_events' );

		$by_status = (array) $wpdb->get_results( "SELECT status, COUNT(*) AS n FROM {$m} GROUP BY status ORDER BY status", ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		$teams     = (array) $wpdb->get_results( "SELECT status, COUNT(*) AS n FROM {$t} GROUP BY status ORDER BY status", ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		// Teams that went to a final from each group (Regional Final or Group Final entries name the group they came from).
		$groups = (array) $wpdb->get_results( "SELECT g.name, ( SELECT COUNT(*) FROM {$f} x WHERE x.source_group_id = g.id AND x.status <> 'withdrawn' ) AS qualifiers FROM {$g} g ORDER BY g.id ASC", ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		$events = (array) $wpdb->get_results( "SELECT e.name, e.kind, e.status, ( SELECT COUNT(*) FROM {$f} x WHERE x.event_id = e.id ) AS entries FROM {$e} e ORDER BY e.id ASC", ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared

		// The fingerprint names teams, not ids, so it also matches across a reset and a second seed.
		$rows  = (array) $wpdb->get_results(
			"SELECT m.code, m.status, m.result_method, m.margin_text, w.name AS winner FROM {$m} m LEFT JOIN {$t} w ON w.id = m.winner_team_id ORDER BY m.code ASC", // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
			ARRAY_N
		);
		$lines = array();
		foreach ( $rows as $row ) {
			$lines[] = implode( '|', array_map( 'strval', $row ) );
		}
		return array(
			'matches_by_status' => $by_status,
			'teams_by_status'   => $teams,
			'groups'            => $groups,
			'events'            => $events,
			'matches'           => count( $rows ),
			'fingerprint'       => md5( implode( "\n", $lines ) ),
		);
	}

	/**
	 * The hero team's season in short lines: each match with its result, and each final it entered.
	 *
	 * @return list<string>
	 */
	public static function hero(): array {
		global $wpdb;

		$seeded = get_option( Seeder::OPTION, array() );
		$team   = is_array( $seeded ) ? (int) ( $seeded['hero']['team'] ?? 0 ) : 0;
		if ( $team <= 0 ) {
			return array();
		}
		$lines   = array();
		$matches = (array) $wpdb->get_results( $wpdb->prepare( 'SELECT bracket, round_no, status, winner_team_id, margin_text FROM ' . Schema::table( 'matches' ) . ' WHERE team_a_id = %d OR team_b_id = %d ORDER BY bracket = \'second_chance\', round_no ASC', $team, $team ), ARRAY_A );
		foreach ( $matches as $match ) {
			$result  = 'bye' === $match['status'] ? 'bye' : ( (int) $match['winner_team_id'] === $team ? 'won' : 'lost' ) . ' ' . $match['margin_text'];
			$lines[] = $match['bracket'] . ' R' . $match['round_no'] . ': ' . $result;
		}
		$entries = (array) $wpdb->get_results( $wpdb->prepare( 'SELECT e.name, f.route, f.penalty, f.status, f.position FROM ' . Schema::table( 'final_entries' ) . ' f JOIN ' . Schema::table( 'final_events' ) . ' e ON e.id = f.event_id WHERE f.team_id = %d ORDER BY e.id ASC', $team ), ARRAY_A );
		foreach ( $entries as $entry ) {
			$lines[] = $entry['name'] . ': route ' . $entry['route'] . ', penalty ' . $entry['penalty'] . ', ' . $entry['status'] . ', place ' . $entry['position'];
		}
		return $lines;
	}

	/**
	 * Counts of rows marked demo, by table (all zero after a reset).
	 *
	 * @return array<string, int>
	 */
	public static function demo_rows(): array {
		global $wpdb;

		$out = array();
		foreach ( Schema::table_names() as $short ) {
			$out[ $short ] = (int) $wpdb->get_var( 'SELECT COUNT(*) FROM `' . Schema::table( $short ) . '` WHERE is_demo = 1' ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		}
		return $out;
	}
}
