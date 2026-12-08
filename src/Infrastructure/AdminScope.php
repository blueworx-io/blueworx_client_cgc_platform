<?php
/**
 * What an admin looks after: the whole platform, one tournament or one region.
 *
 * @package CGC\Championship
 */

declare(strict_types=1);

namespace CGC\Championship\Infrastructure;

// Table names come from Schema::table(), never from input.
// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery

/**
 * The scope chosen when an admin is invited (Super Admin > Admins and users) is saved as user meta "cgc_scope":
 * "platform" (or nothing), "tournament:<id>" or "region:<id>". The region-specific actions (approve a team, refund,
 * set a team's region, reserves, captains, groups and the draw) ask for a meta capability below with the object they
 * change, and map_meta_cap() turns it into the plain capability inside the scope and "do_not_allow" outside it. A user
 * with cgc_manage_platform is never limited.
 */
final class AdminScope {

	public const META = 'cgc_scope';

	/**
	 * Meta capabilities: name => what the first argument is.
	 */
	private const CAPS = array(
		'cgc_act_on_team'       => 'team',
		'cgc_act_on_member'     => 'member',
		'cgc_act_on_payment'    => 'payment',
		'cgc_act_on_group'      => 'group',
		'cgc_act_on_region'     => 'region',
		'cgc_act_on_tournament' => 'tournament',
	);

	/**
	 * Hooks the capability check.
	 */
	public static function register(): void {
		add_filter( 'map_meta_cap', array( self::class, 'map_meta_cap' ), 10, 4 );
	}

	/**
	 * Whether a scope covers a place in the championship.
	 *
	 * @param string $scope              Saved scope.
	 * @param int    $default_tournament The default tournament (what the old "tournament" scope means).
	 * @param int    $tournament_id      Tournament of the thing being changed.
	 * @param int    $region_id          Its region, 0 for none or for the whole tournament.
	 */
	public static function covers( string $scope, int $default_tournament, int $tournament_id, int $region_id ): bool {
		if ( '' === $scope || 'platform' === $scope ) {
			return true;
		}
		if ( 'tournament' === $scope ) {
			return $tournament_id === $default_tournament;
		}
		if ( 1 === preg_match( '/^tournament:(\d+)$/', $scope, $found ) ) {
			return $tournament_id === (int) $found[1];
		}
		if ( 1 === preg_match( '/^region:(\d+)$/', $scope, $found ) ) {
			return $region_id > 0 && $region_id === (int) $found[1];
		}
		return false;
	}

	/**
	 * Turns a meta capability into the plain one inside the user's scope, or "do_not_allow" outside it.
	 *
	 * @param array<int, string> $caps    Capabilities WordPress would check.
	 * @param string             $cap     Capability asked for.
	 * @param int                $user_id User.
	 * @param array<int, mixed>  $args    The object's id, then the plain capability.
	 * @return array<int, string>
	 */
	public static function map_meta_cap( array $caps, string $cap, int $user_id, array $args ): array {
		if ( ! isset( self::CAPS[ $cap ] ) ) {
			return $caps;
		}
		$plain = isset( $args[1] ) && is_string( $args[1] ) && '' !== $args[1] ? $args[1] : 'cgc_manage_tournament';
		if ( user_can( $user_id, 'cgc_manage_platform' ) ) {
			return array( $plain );
		}
		$where = self::where( self::CAPS[ $cap ], (int) ( $args[0] ?? 0 ) );
		if ( null === $where ) {
			return array( $plain ); // Not found: the action itself says so.
		}
		$scope = (string) get_user_meta( $user_id, self::META, true );
		return self::covers( $scope, TournamentRepository::default_id(), $where[0], $where[1] ) ? array( $plain ) : array( 'do_not_allow' );
	}

	/**
	 * The scope choices for an invite: key => label.
	 *
	 * @param int                $tournament_id Tournament the regions come from.
	 * @param array<string, int> $regions       Region name => id.
	 * @return array<string, string>
	 */
	public static function choices( int $tournament_id, array $regions ): array {
		$out = array(
			'platform'                     => __( 'Whole platform', 'cgc' ),
			'tournament:' . $tournament_id => __( 'This tournament', 'cgc' ),
		);
		foreach ( $regions as $name => $id ) {
			/* translators: %s: region name. */
			$out[ 'region:' . $id ] = sprintf( __( 'Region: %s', 'cgc' ), $name );
		}
		return $out;
	}

	/**
	 * Tournament and region of the thing being changed.
	 *
	 * @param string $kind team, member, payment, group, region or tournament.
	 * @param int    $id   Its id.
	 * @return array{0: int, 1: int}|null Tournament id and region id (0 for none), or null when it is not found.
	 */
	private static function where( string $kind, int $id ): ?array {
		global $wpdb;

		if ( 'tournament' === $kind ) {
			return array( $id, 0 );
		}
		$teams = Schema::table( 'teams' );
		$sql   = match ( $kind ) {
			'team'    => "SELECT tournament_id, region_id FROM {$teams} WHERE id = %d AND tenant_id = 1",
			'member'  => 'SELECT t.tournament_id, t.region_id FROM ' . Schema::table( 'team_members' ) . " m JOIN {$teams} t ON t.id = m.team_id WHERE m.id = %d AND m.tenant_id = 1",
			'payment' => 'SELECT t.tournament_id, t.region_id FROM ' . Schema::table( 'payments' ) . " p JOIN {$teams} t ON t.id = p.team_id WHERE p.id = %d AND p.tenant_id = 1",
			'group'   => 'SELECT s.tournament_id, g.region_id FROM ' . Schema::table( 'groups' ) . ' g JOIN ' . Schema::table( 'stages' ) . ' s ON s.id = g.stage_id WHERE g.id = %d AND g.tenant_id = 1',
			default   => 'SELECT tournament_id, id AS region_id FROM ' . Schema::table( 'regions' ) . ' WHERE id = %d AND tenant_id = 1',
		};
		$row = $wpdb->get_row( $wpdb->prepare( $sql, $id ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Built from fixed text and Schema table names above.
		if ( ! is_array( $row ) ) {
			return null;
		}
		return array( (int) $row['tournament_id'], (int) ( $row['region_id'] ?? 0 ) );
	}
}
