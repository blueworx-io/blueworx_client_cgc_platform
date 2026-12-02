<?php
/**
 * Writes the "CGC Championship" template into a tournament.
 *
 * @package CGC\Championship
 */

declare(strict_types=1);

namespace CGC\Championship\Infrastructure;

use CGC\Championship\Clock;
use CGC\Championship\DemoMode;
use CGC\Championship\Domain\Championship\ChampionshipTemplate;

// Table names come from Schema::table(), never from input.
// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared

/**
 * Adds the four stages, the regions, the Regional Final venues and the location-to-region map to a
 * tournament. Every step checks first, so running it again changes nothing.
 */
final class ChampionshipSetup {

	/**
	 * How long a setup claim holds before it counts as left behind by a request that died. Far longer
	 * than any PHP time limit, so a request still writing never loses its claim.
	 */
	private const CLAIM_SECONDS = 900;

	/**
	 * Makes sure a tournament has the whole template.
	 *
	 * @param int $tournament_id Tournament id.
	 * @param int $tenant_id     Tenant.
	 * @return bool Whether everything exists afterwards.
	 */
	public static function ensure( int $tournament_id, int $tenant_id = 1 ): bool {
		// Two requests upgrading at once must not both add the same stage or region: the tables have no unique key for them.
		$name  = 'cgc_lock_' . substr( md5( 'cgc_template_' . $tenant_id . '_' . $tournament_id ), 0, 20 );
		$token = self::claim( $name );
		if ( '' === $token ) {
			return false; // Another request is writing it. The install tries again later.
		}
		try {
			// The claim is renewed before every step, so a setup that is still running never loses it to a takeover.
			return self::write(
				$tournament_id,
				$tenant_id,
				static function () use ( $name, &$token ): bool {
					return self::renew( $name, $token );
				}
			);
		} finally {
			self::release( $name, $token );
		}
	}

	/**
	 * Renews the claim: the time in its value moves on, and the token stays this request's. It fails when
	 * the claim is no longer ours (it was taken over, or the row is gone), and then the setup must stop.
	 *
	 * @param string $name  Option name of the claim.
	 * @param string $token The token claim() gave, replaced here by the renewed one.
	 */
	private static function renew( string $name, string &$token ): bool {
		global $wpdb;

		// Time, owner part, and a count that makes every renewal a different value, even within one second.
		$parts    = explode( ':', $token );
		$fresh    = time() . ':' . ( $parts[1] ?? '' ) . ':' . ( (int) ( $parts[2] ?? 0 ) + 1 );
		$suppress = $wpdb->suppress_errors( true );
		$done     = $wpdb->update(
			$wpdb->options,
			array( 'option_value' => $fresh ),
			array(
				'option_name'  => $name,
				'option_value' => $token,
			)
		);
		$wpdb->suppress_errors( $suppress );
		if ( 1 !== $done ) {
			return false;
		}
		$token = $fresh;
		return true;
	}

	/**
	 * Claims the lock with a plain INSERT on the unique option name, so only one request wins, on
	 * MySQL, on SQLite and on hosts that refuse named locks alike. The value is the time and a token
	 * only this request knows.
	 *
	 * @param string $name Option name of the claim.
	 * @return string The token, or '' when someone else holds the claim.
	 */
	private static function claim( string $name ): string {
		global $wpdb;

		$token    = time() . ':' . bin2hex( random_bytes( 8 ) ) . ':0';
		$suppress = $wpdb->suppress_errors( true );
		$got      = self::insert_claim( $name, $token );
		if ( ! $got ) {
			// A claim older than CLAIM_SECONDS was left by a request that died: take it over.
			$held = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $name ) );
			if ( is_string( $held ) && time() - (int) $held > self::CLAIM_SECONDS ) {
				$wpdb->delete(
					$wpdb->options,
					array(
						'option_name'  => $name,
						'option_value' => $held,
					)
				);
				$got = self::insert_claim( $name, $token );
			}
		}
		$wpdb->suppress_errors( $suppress );
		return $got ? $token : '';
	}

	/**
	 * Inserts the claim row.
	 *
	 * @param string $name  Option name.
	 * @param string $token Claim value.
	 */
	private static function insert_claim( string $name, string $token ): bool {
		global $wpdb;

		return 1 === $wpdb->insert(
			$wpdb->options,
			array(
				'option_name'  => $name,
				'option_value' => $token,
				'autoload'     => 'no',
			)
		);
	}

	/**
	 * Lets go of the claim, but only if it is still ours: a slow request whose claim was taken over
	 * must not remove the new owner's claim.
	 *
	 * @param string $name  Option name of the claim.
	 * @param string $token The token claim() gave.
	 */
	private static function release( string $name, string $token ): void {
		global $wpdb;

		$wpdb->delete(
			$wpdb->options,
			array(
				'option_name'  => $name,
				'option_value' => $token,
			)
		);
	}

	/**
	 * Writes whatever of the template is missing. The caller holds the lock.
	 *
	 * @param int      $tournament_id Tournament id.
	 * @param int      $tenant_id     Tenant.
	 * @param callable $renew         Renews the claim. Returns false when it is lost, and then nothing more is written.
	 */
	private static function write( int $tournament_id, int $tenant_id, callable $renew ): bool {
		$start = substr( (string) self::first_stage_start( $tournament_id, $tenant_id ), 0, 10 );
		$shift = ChampionshipTemplate::shift_days( '' === $start ? TournamentRepository::DEFAULT_START : $start );

		$stage_ids = array();
		foreach ( ChampionshipTemplate::stages() as $stage ) {
			if ( ! $renew() ) {
				return false;
			}
			$id = self::ensure_stage( $tournament_id, $stage, $shift, $tenant_id );
			if ( 0 === $id ) {
				return false;
			}
			$stage_ids[ $stage['type'] ] = $id;
		}

		$region_ids = array();
		foreach ( ChampionshipTemplate::regions() as $region ) {
			if ( ! $renew() ) {
				return false;
			}
			$id = self::ensure_region( $tournament_id, $region, $stage_ids['regional_final'], $shift, $tenant_id );
			if ( 0 === $id ) {
				return false;
			}
			$region_ids[ $region['kind'] . ':' . $region['code'] ] = $id;
		}

		return $renew() && self::map_locations( $tournament_id, $region_ids, $tenant_id );
	}

	/**
	 * Start of the first stage.
	 *
	 * @param int $tournament_id Tournament id.
	 * @param int $tenant_id     Tenant.
	 */
	private static function first_stage_start( int $tournament_id, int $tenant_id ): ?string {
		global $wpdb;

		$table = Schema::table( 'stages' );
		$value = $wpdb->get_var( $wpdb->prepare( "SELECT starts_at FROM {$table} WHERE tournament_id = %d AND tenant_id = %d AND seq = 1", $tournament_id, $tenant_id ) );
		return is_string( $value ) ? $value : null;
	}

	/**
	 * Adds a stage unless its sequence number exists, and fills in blanks on one that does.
	 *
	 * @param int                  $tournament_id Tournament id.
	 * @param array<string, mixed> $stage         Stage from the template.
	 * @param int                  $shift         Days to move the 2026 dates by.
	 * @param int                  $tenant_id     Tenant.
	 * @return int Stage id, or 0.
	 */
	private static function ensure_stage( int $tournament_id, array $stage, int $shift, int $tenant_id ): int {
		global $wpdb;

		$table  = Schema::table( 'stages' );
		$rule   = wp_json_encode( $stage['rule'] );
		$ends   = ChampionshipTemplate::utc( ChampionshipTemplate::shifted( (string) $stage['to'], $shift ), true );
		$starts = ChampionshipTemplate::utc( ChampionshipTemplate::shifted( (string) $stage['from'], $shift ), false );
		$row    = $wpdb->get_row( $wpdb->prepare( "SELECT id, ends_at, qualification_rule_json FROM {$table} WHERE tournament_id = %d AND tenant_id = %d AND seq = %d", $tournament_id, $tenant_id, (int) $stage['seq'] ), ARRAY_A );

		if ( is_array( $row ) ) {
			if ( empty( $row['ends_at'] ) || empty( $row['qualification_rule_json'] ) ) {
				$done = $wpdb->update(
					$table,
					array(
						'ends_at'                 => $ends,
						'qualification_rule_json' => $rule,
						'updated_at'              => Clock::mysql(),
					),
					array(
						'id'        => (int) $row['id'],
						'tenant_id' => $tenant_id,
					)
				);
				if ( false === $done ) {
					return 0; // The template is unfinished: the install tries again.
				}
			}
			return (int) $row['id'];
		}

		$ok = $wpdb->insert(
			$table,
			self::base_row( $tenant_id ) + array(
				'tournament_id'           => $tournament_id,
				'seq'                     => (int) $stage['seq'],
				'type'                    => (string) $stage['type'],
				'format'                  => (string) $stage['format'],
				'team_size'               => 2,
				'qualification_rule_json' => $rule,
				'starts_at'               => $starts,
				'ends_at'                 => $ends,
			)
		);
		return false === $ok ? 0 : (int) $wpdb->insert_id;
	}

	/**
	 * Adds a region, and for a UK region its Regional Final venue.
	 *
	 * @param int                  $tournament_id  Tournament id.
	 * @param array<string, mixed> $region         Region from the template.
	 * @param int                  $final_stage_id The Regional Final stage.
	 * @param int                  $shift          Days to move the 2026 dates by.
	 * @param int                  $tenant_id      Tenant.
	 * @return int Region id, or 0.
	 */
	private static function ensure_region( int $tournament_id, array $region, int $final_stage_id, int $shift, int $tenant_id ): int {
		global $wpdb;

		$table = Schema::table( 'regions' );
		$row   = $wpdb->get_row( $wpdb->prepare( "SELECT id, regional_final_venue_id FROM {$table} WHERE tournament_id = %d AND tenant_id = %d AND name = %s", $tournament_id, $tenant_id, (string) $region['name'] ), ARRAY_A );
		if ( is_array( $row ) ) {
			$id = (int) $row['id'];
		} else {
			$ok = $wpdb->insert(
				$table,
				self::base_row( $tenant_id ) + array(
					'tournament_id'          => $tournament_id,
					'name'                   => (string) $region['name'],
					'kind'                   => (string) $region['kind'],
					'travel_allowance_pence' => (int) $region['travel_pence'],
				)
			);
			if ( false === $ok ) {
				return 0;
			}
			$id = (int) $wpdb->insert_id;
		}

		$has_venue = is_array( $row ) && ! empty( $row['regional_final_venue_id'] );
		if ( '' === $region['venue'] || $has_venue ) {
			return $id;
		}
		// A venue saved by an earlier try whose link to the region failed is used again, not made twice.
		$venue_id = self::saved_id( 'venues', 'stage_id = %d AND region_id = %d AND tenant_id = %d', array( $final_stage_id, $id, $tenant_id ) );
		if ( null === $venue_id ) {
			return 0;
		}
		if ( 0 === $venue_id ) {
			$venue_id = self::create_venue( (string) $region['venue'], ChampionshipTemplate::shifted( (string) $region['final_on'], $shift ), $final_stage_id, $id, $tenant_id );
		}
		if ( 0 === $venue_id ) {
			return 0;
		}
		$updated = $wpdb->update(
			$table,
			array(
				'regional_final_venue_id' => $venue_id,
				'updated_at'              => Clock::mysql(),
			),
			array(
				'id'        => $id,
				'tenant_id' => $tenant_id,
			)
		);
		return false === $updated ? 0 : $id;
	}

	/**
	 * Id of the oldest row of a table that fits a condition, 0 when there is none, null when the read failed.
	 *
	 * @param string            $table Short table name.
	 * @param string            $where Condition with placeholders.
	 * @param array<int, mixed> $args  Values for the placeholders.
	 */
	private static function saved_id( string $table, string $where, array $args ): ?int {
		global $wpdb;

		$name  = Schema::table( $table );
		$found = $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$name} WHERE {$where} ORDER BY id ASC LIMIT 1", $args ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Table name from Schema, condition written in this file.
		return Db::last_query_failed() ? null : (int) $found;
	}

	/**
	 * Adds a course and the venue (course plus Regional Final day) for it.
	 *
	 * @param string $name     Course name.
	 * @param string $on       Event day as Y-m-d.
	 * @param int    $stage_id Regional Final stage.
	 * @param int    $region_id Region.
	 * @param int    $tenant_id Tenant.
	 * @return int Venue id, or 0.
	 */
	private static function create_venue( string $name, string $on, int $stage_id, int $region_id, int $tenant_id ): int {
		global $wpdb;

		// A course saved by an earlier try whose venue failed is used again.
		$course_id = self::saved_id( 'courses', 'name = %s AND tenant_id = %d', array( $name, $tenant_id ) );
		if ( null === $course_id ) {
			return 0;
		}
		if ( 0 === $course_id ) {
			$course_id = CourseRepository::create_course(
				array(
					'name' => $name,
					'club' => $name,
				),
				$tenant_id
			);
			if ( is_wp_error( $course_id ) ) {
				return 0;
			}
		}
		$ok = $wpdb->insert(
			Schema::table( 'venues' ),
			self::base_row( $tenant_id ) + array(
				'course_id'  => $course_id,
				'event_date' => $on,
				'stage_id'   => $stage_id,
				'region_id'  => $region_id,
			)
		);
		return false === $ok ? 0 : (int) $wpdb->insert_id;
	}

	/**
	 * Points each non-UK location at its region. UK locations stay unset: the group builder spreads
	 * UK teams over the four UK regions.
	 *
	 * @param int               $tournament_id Tournament id.
	 * @param array<string,int> $region_ids    Region id by "kind:code".
	 * @param int               $tenant_id     Tenant.
	 */
	private static function map_locations( int $tournament_id, array $region_ids, int $tenant_id ): bool {
		global $wpdb;

		$table = Schema::table( 'locations' );
		$rows  = $wpdb->get_results( $wpdb->prepare( "SELECT id, country FROM {$table} WHERE tournament_id = %d AND tenant_id = %d AND region_id IS NULL", $tournament_id, $tenant_id ), ARRAY_A );
		if ( ! is_array( $rows ) || Db::last_query_failed() ) {
			return false; // Not an empty list: the install tries again.
		}
		foreach ( $rows as $row ) {
			$kind = ChampionshipTemplate::kind_for_country( (string) $row['country'] );
			if ( ChampionshipTemplate::KIND_UK === $kind ) {
				continue;
			}
			$region_id = $region_ids[ $kind . ':' . ( ChampionshipTemplate::KIND_EUROPE === $kind ? 'EU' : 'ROW' ) ] ?? 0;
			if ( 0 === $region_id ) {
				continue;
			}
			$done = $wpdb->update(
				$table,
				array(
					'region_id'  => $region_id,
					'updated_at' => Clock::mysql(),
				),
				array(
					'id'        => (int) $row['id'],
					'tenant_id' => $tenant_id,
				)
			);
			if ( false === $done ) {
				return false;
			}
		}
		return true;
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
