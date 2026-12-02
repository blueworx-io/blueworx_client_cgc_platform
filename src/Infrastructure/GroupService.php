<?php
/**
 * Groups: build them from entered teams, and move teams between them.
 *
 * @package CGC\Championship
 */

declare(strict_types=1);

namespace CGC\Championship\Infrastructure;

use CGC\Championship\Clock;
use CGC\Championship\DemoMode;
use CGC\Championship\Domain\Bracket\BracketEngine;
use CGC\Championship\Domain\Championship\ChampionshipTemplate;
use WP_Error;

// Table names come from Schema::table(), never from input.
// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared

/**
 * Data layer for cgc_groups (called cohorts in the brief). Teams are grouped by location: UK teams
 * spread over the four UK regions, Ireland, Belgium and the Netherlands form Europe, and every
 * other country is its own Rest of World pool. A pool is cut into groups of at most 64 teams.
 * Nothing here changes a group whose draw is published.
 */
final class GroupService {

	public const TARGET_SIZE = 64;

	/**
	 * A Rest of World city with at least this many teams (the smallest group that can be published)
	 * gets groups of its own. Smaller cities share their country's groups.
	 */
	public const MIN_LOCAL_POOL = 16;

	/**
	 * Team statuses that are in the championship and so go into a group.
	 *
	 * @var list<string>
	 */
	private const ENTERED = array( 'approved', 'active' );

	/**
	 * Id of the group knockout stage of a tournament, or 0.
	 *
	 * @param int $tournament_id Tournament id.
	 * @param int $tenant_id     Tenant.
	 */
	public static function stage_id( int $tournament_id, int $tenant_id = 1 ): int {
		global $wpdb;

		$table = Schema::table( 'stages' );
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$table} WHERE tournament_id = %d AND tenant_id = %d AND type = %s ORDER BY seq ASC LIMIT 1", $tournament_id, $tenant_id, 'group_ko' ) );
	}

	/**
	 * One group, or null.
	 *
	 * @param int $id        Group id.
	 * @param int $tenant_id Tenant.
	 * @return array<string, mixed>|null
	 */
	public static function get( int $id, int $tenant_id = 1 ): ?array {
		global $wpdb;

		$groups  = Schema::table( 'groups' );
		$regions = Schema::table( 'regions' );
		$row     = $wpdb->get_row(
			$wpdb->prepare( "SELECT g.*, r.name AS region_name, r.kind AS region_kind FROM {$groups} g LEFT JOIN {$regions} r ON r.id = g.region_id WHERE g.id = %d AND g.tenant_id = %d", $id, $tenant_id ),
			ARRAY_A
		);
		return is_array( $row ) ? $row : null;
	}

	/**
	 * Every group of a tournament with its team count, in region then creation order.
	 *
	 * @param int $tournament_id Tournament id.
	 * @param int $tenant_id     Tenant.
	 * @return list<array<string, mixed>> Group rows plus region_name, team_count and published (bool).
	 */
	public static function all( int $tournament_id, int $tenant_id = 1 ): array {
		global $wpdb;

		$stage_id = self::stage_id( $tournament_id, $tenant_id );
		$groups   = Schema::table( 'groups' );
		$regions  = Schema::table( 'regions' );
		$teams    = Schema::table( 'teams' );
		$venues   = Schema::table( 'venues' );
		$courses  = Schema::table( 'courses' );
		$statuses = "'" . implode( "','", self::ENTERED ) . "'";
		$rows     = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT g.*, r.name AS region_name, r.kind AS region_kind, c.name AS venue_name, v.event_date AS venue_date,
					( SELECT COUNT(*) FROM {$teams} t WHERE t.group_id = g.id AND t.tenant_id = g.tenant_id AND t.status IN ({$statuses}) ) AS team_count
				FROM {$groups} g LEFT JOIN {$regions} r ON r.id = g.region_id
					LEFT JOIN {$venues} v ON v.id = r.regional_final_venue_id LEFT JOIN {$courses} c ON c.id = v.course_id
				WHERE g.stage_id = %d AND g.tenant_id = %d ORDER BY g.id ASC",
				$stage_id,
				$tenant_id
			),
			ARRAY_A
		);
		$out      = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$row['team_count'] = (int) $row['team_count'];
			$row['published']  = ! empty( $row['draw_published_at'] );
			$out[]             = $row;
		}
		return $out;
	}

	/**
	 * Teams of a group in seed order (unseeded teams last), with the combined handicap index.
	 *
	 * @param int  $group_id  Group id.
	 * @param int  $tenant_id Tenant.
	 * @param bool $lock      Lock the team rows until the open transaction ends, so a team cannot be refunded or withdrawn meanwhile.
	 * @return list<array<string, mixed>> Rows with id, name, seed, status, location and combined_index (float or null).
	 */
	public static function teams( int $group_id, int $tenant_id = 1, bool $lock = false ): array {
		return self::team_rows( 't.group_id = %d', $group_id, $tenant_id, $lock );
	}

	/**
	 * Ids of a group's entered teams, read with a locking read that has no subquery, so nothing else is read
	 * (and no transaction snapshot is started) before the caller locks the rest of what it needs.
	 *
	 * @param int $group_id  Group id.
	 * @param int $tenant_id Tenant.
	 * @return array<int, int>|null Team ids, or null when the read failed.
	 */
	public static function locked_team_ids( int $group_id, int $tenant_id = 1 ): ?array {
		global $wpdb;

		$table    = Schema::table( 'teams' );
		$statuses = "'" . implode( "','", self::ENTERED ) . "'";
		$rows     = $wpdb->get_results( $wpdb->prepare( "SELECT id FROM {$table} WHERE group_id = %d AND tenant_id = %d AND status IN ({$statuses}) ORDER BY id ASC FOR UPDATE", $group_id, $tenant_id ), ARRAY_A );
		if ( ! is_array( $rows ) || Db::last_query_failed() ) {
			return null;
		}
		return array_map( static fn( array $row ): int => (int) $row['id'], $rows );
	}

	/**
	 * Entered teams that are in no group.
	 *
	 * @param int $tournament_id Tournament id.
	 * @param int $tenant_id     Tenant.
	 * @return list<array<string, mixed>>
	 */
	public static function unassigned( int $tournament_id, int $tenant_id = 1 ): array {
		return self::team_rows( 't.tournament_id = %d AND ( t.group_id IS NULL OR t.group_id = 0 )', $tournament_id, $tenant_id );
	}

	/**
	 * Builds the groups again from every entered team. Nothing is built once any draw is published.
	 *
	 * @param int $tournament_id Tournament id.
	 * @param int $tenant_id     Tenant.
	 * @return array{groups: int, teams: int}|WP_Error
	 */
	public static function build( int $tournament_id, int $tenant_id = 1 ): array|WP_Error {
		$stage_id = self::stage_id( $tournament_id, $tenant_id );
		if ( 0 === $stage_id ) {
			return new WP_Error( 'cgc_no_stage', __( 'This tournament has no group stage yet.', 'cgc' ) );
		}

		return StructureTransaction::run(
			$tenant_id,
			static function () use ( $tournament_id, $stage_id, $tenant_id ): array|WP_Error {
				global $wpdb;

				$groups = Schema::table( 'groups' );
				$locked = $wpdb->get_results( $wpdb->prepare( "SELECT id, name, draw_published_at FROM {$groups} WHERE stage_id = %d AND tenant_id = %d FOR UPDATE", $stage_id, $tenant_id ), ARRAY_A );
				if ( ! is_array( $locked ) || Db::last_query_failed() ) {
					return StructureTransaction::db_error();
				}
				foreach ( $locked as $row ) {
					if ( ! empty( $row['draw_published_at'] ) ) {
						return new WP_Error( 'cgc_groups_locked', __( 'A draw is already published, so the groups can no longer be built again. Move teams between groups, or let the teams that are not in a group form a new group.', 'cgc' ) );
					}
				}

				$old_ids = array_map( static fn( array $row ): int => (int) $row['id'], $locked );
				if ( ! self::clear_groups( $tournament_id, $old_ids, $tenant_id ) ) {
					return StructureTransaction::db_error();
				}

				$plan = self::plan( $tournament_id, $tenant_id );
				if ( is_wp_error( $plan ) ) {
					return $plan;
				}
				$made = self::create_groups( $plan, $stage_id, array(), $tenant_id );
				if ( null === $made ) {
					return StructureTransaction::db_error();
				}
				$teams_placed = $made['teams'];
				$group_count  = $made['groups'];

				$logged = AuditLogger::log(
					'groups.build',
					'tournament',
					$tournament_id,
					sprintf( 'Built %d groups from %d teams.', $group_count, $teams_placed ),
					array( 'groups' => count( $old_ids ) ),
					array(
						'groups' => $group_count,
						'teams'  => $teams_placed,
					),
					$tenant_id
				);
				if ( false === $logged ) {
					return StructureTransaction::db_error();
				}
				return array(
					'groups' => $group_count,
					'teams'  => $teams_placed,
				);
			}
		);
	}

	/**
	 * Forms new groups from the teams that are in no group, and leaves every existing group, published or
	 * not, exactly as it is. This is how late entries and a single team left over get a group once a draw is
	 * published (the whole build is closed then). Needs at least two such teams.
	 *
	 * @param int $tournament_id Tournament id.
	 * @param int $tenant_id     Tenant.
	 * @return array{groups: int, teams: int}|WP_Error
	 */
	public static function build_unassigned( int $tournament_id, int $tenant_id = 1 ): array|WP_Error {
		$stage_id = self::stage_id( $tournament_id, $tenant_id );
		if ( 0 === $stage_id ) {
			return new WP_Error( 'cgc_no_stage', __( 'This tournament has no group stage yet.', 'cgc' ) );
		}

		return StructureTransaction::run(
			$tenant_id,
			static function () use ( $tournament_id, $stage_id, $tenant_id ): array|WP_Error {
				global $wpdb;

				$groups = Schema::table( 'groups' );
				$locked = $wpdb->get_results( $wpdb->prepare( "SELECT id, name, draw_published_at FROM {$groups} WHERE stage_id = %d AND tenant_id = %d FOR UPDATE", $stage_id, $tenant_id ), ARRAY_A );
				if ( ! is_array( $locked ) || Db::last_query_failed() ) {
					return StructureTransaction::db_error();
				}
				$plan = self::plan( $tournament_id, $tenant_id, true );
				if ( is_wp_error( $plan ) ) {
					return $plan;
				}
				if ( array() === $plan ) {
					return new WP_Error( 'cgc_nothing_to_group', __( 'At least two teams that are not in a group are needed to form a new group.', 'cgc' ) );
				}
				$made = self::create_groups( $plan, $stage_id, array_map( static fn( array $row ): string => (string) $row['name'], $locked ), $tenant_id );
				if ( null === $made ) {
					return StructureTransaction::db_error();
				}
				$logged = AuditLogger::log(
					'groups.build_unassigned',
					'tournament',
					$tournament_id,
					sprintf( 'Formed %d new groups from %d teams that were not in a group.', $made['groups'], $made['teams'] ),
					array( 'groups' => count( $locked ) ),
					$made,
					$tenant_id
				);
				return false === $logged ? StructureTransaction::db_error() : $made;
			}
		);
	}

	/**
	 * Moves a team to another group (or into one, when it has none). Both groups must be unpublished.
	 * Any draft draw in the two groups is cleared, because the teams in them changed.
	 *
	 * @param int    $team_id  Team id.
	 * @param int    $to_group Group id to move to.
	 * @param string $reason   Why. Defaults to a plain sentence naming both groups.
	 * @param int    $tenant_id Tenant.
	 * @return array{from: int, to: int}|WP_Error
	 */
	public static function move_team( int $team_id, int $to_group, string $reason = '', int $tenant_id = 1 ): array|WP_Error {
		return StructureTransaction::run(
			$tenant_id,
			static function () use ( $team_id, $to_group, $reason, $tenant_id ): array|WP_Error {
				global $wpdb;

				$teams = Schema::table( 'teams' );
				$team  = $wpdb->get_row( $wpdb->prepare( "SELECT id, name, group_id, status, tournament_id FROM {$teams} WHERE id = %d AND tenant_id = %d FOR UPDATE", $team_id, $tenant_id ), ARRAY_A );
				if ( ! is_array( $team ) || ! in_array( (string) $team['status'], self::ENTERED, true ) ) {
					return new WP_Error( 'cgc_team_not_found', __( 'That team is not entered in the championship, so it cannot be moved.', 'cgc' ) );
				}
				$from_id = (int) $team['group_id'];
				$target  = self::get_locked( $to_group, $tenant_id );
				$source  = $from_id > 0 ? self::get_locked( $from_id, $tenant_id ) : null;
				if ( null === $target ) {
					return new WP_Error( 'cgc_group_not_found', __( 'That group does not exist.', 'cgc' ) );
				}
				if ( $from_id === $to_group ) {
					return new WP_Error( 'cgc_same_group', __( 'The team is already in that group.', 'cgc' ) );
				}
				foreach ( array_filter( array( $source, $target ) ) as $group ) {
					if ( ! empty( $group['draw_published_at'] ) ) {
						return new WP_Error( 'cgc_draw_published', __( 'A published draw cannot take or lose teams. Swap two teams in the draw instead.', 'cgc' ) );
					}
				}
				if ( self::tournament_of_stage( (int) $target['stage_id'], $tenant_id ) !== (int) $team['tournament_id'] ) {
					return new WP_Error( 'cgc_group_not_found', __( 'That group belongs to another tournament.', 'cgc' ) );
				}
				if ( null !== $source && (int) $source['stage_id'] !== (int) $target['stage_id'] ) {
					return new WP_Error( 'cgc_group_not_found', __( 'Both groups must be in the same stage.', 'cgc' ) );
				}

				$affected = array_values( array_filter( array( $from_id, $to_group ) ) );
				if ( ! self::reset_drafts( $affected, $tenant_id ) ) {
					return StructureTransaction::db_error();
				}
				$moved = $wpdb->update(
					$teams,
					array(
						'group_id'   => $to_group,
						'seed'       => null,
						'updated_at' => Clock::mysql(),
					),
					array(
						'id'        => $team_id,
						'tenant_id' => $tenant_id,
					)
				);
				if ( false === $moved ) {
					return StructureTransaction::db_error();
				}
				foreach ( $affected as $group_id ) {
					if ( ! self::refresh_bracket_size( $group_id, $tenant_id ) ) {
						return StructureTransaction::db_error();
					}
				}

				$from_name = null === $source ? __( 'no group', 'cgc' ) : (string) $source['name'];
				$text      = '' !== trim( $reason ) ? trim( $reason ) : sprintf( 'Moved %s from %s to %s.', (string) $team['name'], $from_name, (string) $target['name'] );
				$logged    = AuditLogger::log(
					'group.move_team',
					'team',
					$team_id,
					$text,
					array( 'group_id' => $from_id ),
					array( 'group_id' => $to_group ),
					$tenant_id
				);
				if ( false === $logged ) {
					return StructureTransaction::db_error();
				}
				return array(
					'from' => $from_id,
					'to'   => $to_group,
				);
			}
		);
	}

	/**
	 * Saves a group's bye policy. Only an unpublished group can change it.
	 *
	 * @param int    $group_id  Group id.
	 * @param string $policy    exact_size, late_entry or r1_losers_only.
	 * @param int    $tenant_id Tenant.
	 */
	public static function set_bye_policy( int $group_id, string $policy, int $tenant_id = 1 ): bool|WP_Error {
		global $wpdb;

		if ( ! in_array( $policy, array( BracketEngine::POLICY_EXACT_SIZE, BracketEngine::POLICY_LATE_ENTRY, BracketEngine::POLICY_R1_ONLY ), true ) ) {
			return new WP_Error( 'cgc_bad_policy', __( 'Choose one of the three bye policies.', 'cgc' ) );
		}
		$table = Schema::table( 'groups' );
		$done  = $wpdb->query(
			$wpdb->prepare( "UPDATE {$table} SET bye_policy = %s, updated_at = %s WHERE id = %d AND tenant_id = %d AND draw_published_at IS NULL", $policy, Clock::mysql(), $group_id, $tenant_id )
		);
		return false === $done ? StructureTransaction::db_error() : true;
	}

	/**
	 * Sets a group's bracket size from its team count.
	 *
	 * @param int $group_id  Group id.
	 * @param int $tenant_id Tenant.
	 */
	public static function refresh_bracket_size( int $group_id, int $tenant_id ): bool {
		global $wpdb;

		$count = count( self::teams( $group_id, $tenant_id ) );
		$done  = $wpdb->update(
			Schema::table( 'groups' ),
			array(
				'bracket_size' => BracketEngine::next_pow2( max( 2, $count ) ),
				'updated_at'   => Clock::mysql(),
			),
			array(
				'id'        => $group_id,
				'tenant_id' => $tenant_id,
			)
		);
		return false !== $done;
	}

	/**
	 * Region name => id for a tournament.
	 *
	 * @param int $tournament_id Tournament id.
	 * @param int $tenant_id     Tenant.
	 * @return array<string, int>
	 */
	public static function region_ids( int $tournament_id, int $tenant_id = 1 ): array {
		global $wpdb;

		$table = Schema::table( 'regions' );
		$rows  = $wpdb->get_results( $wpdb->prepare( "SELECT id, name FROM {$table} WHERE tournament_id = %d AND tenant_id = %d", $tournament_id, $tenant_id ), ARRAY_A );
		$out   = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$out[ (string) $row['name'] ] = (int) $row['id'];
		}
		return $out;
	}

	/**
	 * Works out the groups: pools by location, cut into groups of 64, then 32 and 16, with any rest in a group of its own.
	 *
	 * @param int  $tournament_id   Tournament id.
	 * @param int  $tenant_id       Tenant.
	 * @param bool $only_unassigned Plan only for the teams that are in no group.
	 * @return list<array{name: string, region_id: int, team_ids: list<int>}>|WP_Error
	 */
	private static function plan( int $tournament_id, int $tenant_id, bool $only_unassigned = false ): array|WP_Error {
		global $wpdb;

		$free = $only_unassigned ? ' AND ( t.group_id IS NULL OR t.group_id = 0 )' : '';

		$teams = Schema::table( 'teams' );
		$loc   = Schema::table( 'locations' );
		$rows  = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT t.id, l.country, l.city FROM {$teams} t LEFT JOIN {$loc} l ON l.id = t.location_id
				WHERE t.tournament_id = %d AND t.tenant_id = %d AND t.status IN ('approved','active'){$free} ORDER BY t.id ASC",
				$tournament_id,
				$tenant_id
			),
			ARRAY_A
		);
		if ( ! is_array( $rows ) || Db::last_query_failed() ) {
			return StructureTransaction::db_error(); // Checked before any other query clears the error.
		}
		$regions = self::region_ids( $tournament_id, $tenant_id );
		if ( Db::last_query_failed() ) {
			return StructureTransaction::db_error();
		}
		if ( ! isset( $regions['Rest of World'], $regions['Europe'] ) ) {
			return new WP_Error( 'cgc_no_regions', __( 'This tournament has no regions yet.', 'cgc' ) );
		}

		$cities = array();
		foreach ( $rows as $row ) {
			$key            = (string) $row['country'] . '|' . (string) $row['city'];
			$cities[ $key ] = ( $cities[ $key ] ?? 0 ) + 1;
		}
		$pools = array();
		foreach ( $rows as $row ) {
			$country = (string) $row['country'];
			$kind    = ChampionshipTemplate::kind_for_country( $country );
			$key     = $kind;
			if ( ChampionshipTemplate::KIND_ROW === $kind ) {
				$local = '' !== (string) $row['city'] && $cities[ $country . '|' . $row['city'] ] >= self::MIN_LOCAL_POOL;
				$key   = 'row:' . $country . ( $local ? ' - ' . $row['city'] : '' );
			}
			$pools[ $key ][] = (int) $row['id'];
		}
		ksort( $pools );

		$uk_regions = array();
		foreach ( ChampionshipTemplate::regions() as $region ) {
			if ( ChampionshipTemplate::KIND_UK === $region['kind'] && isset( $regions[ $region['name'] ] ) ) {
				$uk_regions[] = $region['name'];
			}
		}
		$counter = array();
		$plan    = array();
		foreach ( $pools as $key => $ids ) {
			$next = 0;
			foreach ( BracketEngine::group_sizes( count( $ids ) ) as $g => $size ) {
				if ( ChampionshipTemplate::KIND_UK === $key ) {
					$region_name = $uk_regions[ $g % count( $uk_regions ) ]; // Until CGC gives a postcode map, UK groups take the regions in turn.
					$label       = $region_name;
				} elseif ( ChampionshipTemplate::KIND_EUROPE === $key ) {
					$region_name = 'Europe';
					$label       = 'Europe';
				} else {
					$region_name = 'Rest of World';
					$label       = substr( $key, 4 );
				}
				$counter[ $label ] = ( $counter[ $label ] ?? 0 ) + 1;
				$plan[]            = array(
					'name'      => $label . ' ' . $counter[ $label ],
					'region_id' => $regions[ $region_name ],
					'team_ids'  => array_slice( $ids, $next, $size ),
				);
				$next             += $size;
			}
		}
		return $plan;
	}

	/**
	 * Saves planned groups and puts their teams in them.
	 *
	 * @param list<array{name: string, region_id: int, team_ids: list<int>}> $plan           From plan().
	 * @param int                                                            $stage_id       Group knockout stage.
	 * @param array<int, string>                                             $existing_names Names of the groups that already exist, so the numbering carries on.
	 * @param int                                                            $tenant_id      Tenant.
	 * @return array{groups: int, teams: int}|null Null when the database failed.
	 */
	private static function create_groups( array $plan, int $stage_id, array $existing_names, int $tenant_id ): ?array {
		global $wpdb;

		$groups = Schema::table( 'groups' );
		$taken  = array();
		foreach ( $existing_names as $existing ) {
			if ( 1 === preg_match( '/^(.*) (\d+)$/', $existing, $found ) ) {
				$taken[ $found[1] ] = max( $taken[ $found[1] ] ?? 0, (int) $found[2] );
			}
		}
		$teams_placed = 0;
		$group_count  = 0;
		foreach ( $plan as $group ) {
			$label           = (string) preg_replace( '/ \d+$/', '', $group['name'] );
			$taken[ $label ] = ( $taken[ $label ] ?? 0 ) + 1;
			$ok              = $wpdb->insert(
				$groups,
				self::base_row( $tenant_id ) + array(
					'stage_id'       => $stage_id,
					'region_id'      => $group['region_id'],
					'name'           => $label . ' ' . $taken[ $label ],
					'target_size'    => self::TARGET_SIZE,
					'bracket_size'   => BracketEngine::next_pow2( max( 2, count( $group['team_ids'] ) ) ),
					'seeding_method' => BracketEngine::SEED_RANDOM,
					'bye_policy'     => BracketEngine::POLICY_EXACT_SIZE,
				)
			);
			if ( false === $ok ) {
				return null;
			}
			$group_id = (int) $wpdb->insert_id;
			foreach ( $group['team_ids'] as $team_id ) {
				$done = $wpdb->update(
					Schema::table( 'teams' ),
					array(
						'group_id'   => $group_id,
						'updated_at' => Clock::mysql(),
					),
					array(
						'id'        => $team_id,
						'tenant_id' => $tenant_id,
					)
				);
				if ( false === $done ) {
					return null;
				}
				++$teams_placed;
			}
			++$group_count;
		}
		return array(
			'groups' => $group_count,
			'teams'  => $teams_placed,
		);
	}

	/**
	 * Deletes unpublished groups with their fixtures and rounds, and frees their teams.
	 *
	 * @param int             $tournament_id Tournament id.
	 * @param array<int, int> $group_ids     Groups to delete.
	 * @param int             $tenant_id     Tenant.
	 */
	private static function clear_groups( int $tournament_id, array $group_ids, int $tenant_id ): bool {
		global $wpdb;

		if ( array() === $group_ids ) {
			return true;
		}
		if ( ! self::reset_drafts( $group_ids, $tenant_id ) ) {
			return false;
		}
		$teams = Schema::table( 'teams' );
		$freed = $wpdb->query(
			$wpdb->prepare( "UPDATE {$teams} SET group_id = NULL, seed = NULL, updated_at = %s WHERE tournament_id = %d AND tenant_id = %d AND group_id IS NOT NULL", Clock::mysql(), $tournament_id, $tenant_id )
		);
		if ( false === $freed ) {
			return false;
		}
		foreach ( $group_ids as $id ) {
			if ( false === $wpdb->delete(
				Schema::table( 'groups' ),
				array(
					'id'        => $id,
					'tenant_id' => $tenant_id,
				)
			) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Removes the draft draw of some groups: fixtures, rounds and team seeds.
	 *
	 * @param array<int, int> $group_ids Groups, all unpublished.
	 * @param int             $tenant_id Tenant.
	 */
	public static function reset_drafts( array $group_ids, int $tenant_id ): bool {
		global $wpdb;

		$groups_table = Schema::table( 'groups' );
		foreach ( $group_ids as $id ) {
			foreach ( array( 'matches', 'rounds' ) as $short ) {
				$deleted = $wpdb->delete(
					Schema::table( $short ),
					array(
						'group_id'  => $id,
						'tenant_id' => $tenant_id,
					)
				);
				if ( false === $deleted ) {
					return false;
				}
			}
			$seeds = $wpdb->update(
				Schema::table( 'teams' ),
				array( 'seed' => null ),
				array(
					'group_id'  => $id,
					'tenant_id' => $tenant_id,
				)
			);
			if ( false === $seeds ) {
				return false;
			}
			$cleared = $wpdb->query(
				$wpdb->prepare( "UPDATE {$groups_table} SET draw_seed = NULL, updated_at = %s WHERE id = %d AND tenant_id = %d", Clock::mysql(), $id, $tenant_id )
			);
			if ( false === $cleared ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Tournament a stage belongs to, or 0.
	 *
	 * @param int $stage_id  Stage id.
	 * @param int $tenant_id Tenant.
	 */
	public static function tournament_of_stage( int $stage_id, int $tenant_id = 1 ): int {
		global $wpdb;

		$table = Schema::table( 'stages' );
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT tournament_id FROM {$table} WHERE id = %d AND tenant_id = %d", $stage_id, $tenant_id ) );
	}

	/**
	 * Reads a group and locks its row until the transaction ends.
	 *
	 * @param int $id        Group id.
	 * @param int $tenant_id Tenant.
	 * @return array<string, mixed>|null
	 */
	public static function get_locked( int $id, int $tenant_id ): ?array {
		global $wpdb;

		$table = Schema::table( 'groups' );
		$row   = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d AND tenant_id = %d FOR UPDATE", $id, $tenant_id ), ARRAY_A );
		return is_array( $row ) ? $row : null;
	}

	/**
	 * Team rows with the combined index.
	 *
	 * @param string $where     Condition with one %d placeholder.
	 * @param int    $value     Value for it.
	 * @param int    $tenant_id Tenant.
	 * @param bool   $lock      Lock the rows.
	 * @return list<array<string, mixed>>
	 */
	private static function team_rows( string $where, int $value, int $tenant_id, bool $lock = false ): array {
		global $wpdb;

		$teams   = Schema::table( 'teams' );
		$members = Schema::table( 'team_members' );
		$players = Schema::table( 'players' );
		$loc     = Schema::table( 'locations' );
		$suffix  = $lock ? 'FOR UPDATE' : '';
		$rows    = $wpdb->get_results(
			$wpdb->prepare( // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- The condition passed in holds one placeholder.
				"SELECT t.id, t.name, t.seed, t.status, t.group_id, l.country, l.city,
					( SELECT SUM( pl.handicap_index ) FROM {$members} m INNER JOIN {$players} pl ON pl.id = m.player_id
						WHERE m.team_id = t.id AND m.role IN ( 'captain', 'player2' ) AND m.invite_status = 'accepted' AND m.left_at IS NULL AND pl.handicap_index IS NOT NULL ) AS combined_index
				FROM {$teams} t LEFT JOIN {$loc} l ON l.id = t.location_id
				WHERE {$where} AND t.tenant_id = %d AND t.status IN ( 'approved', 'active' )
				ORDER BY CASE WHEN t.seed IS NULL THEN 1 ELSE 0 END, t.seed ASC, t.id ASC {$suffix}",
				$value,
				$tenant_id
			),
			ARRAY_A
		);
		$out     = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$row['id']             = (int) $row['id'];
			$row['seed']           = null === $row['seed'] ? null : (int) $row['seed'];
			$row['combined_index'] = null === $row['combined_index'] ? null : (float) $row['combined_index'];
			$out[]                 = $row;
		}
		return $out;
	}

	/**
	 * Columns every row shares.
	 *
	 * @param int $tenant_id Tenant.
	 * @return array<string, mixed>
	 */
	private static function base_row( int $tenant_id ): array {
		$now = Clock::mysql();
		return array(
			'tenant_id'  => $tenant_id,
			'created_at' => $now,
			'updated_at' => $now,
			'is_demo'    => DemoMode::enabled() ? 1 : 0,
		);
	}
}
