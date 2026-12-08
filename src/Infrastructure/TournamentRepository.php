<?php
/**
 * Tournaments and playing locations.
 *
 * @package CGC\Championship
 */

declare(strict_types=1);

namespace CGC\Championship\Infrastructure;

use CGC\Championship\Clock;
use CGC\Championship\DemoMode;
use CGC\Championship\Settings;
use DateTimeImmutable;
use DateTimeZone;
use WP_Error;

// Table names come from Schema::table(), never from input.
// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared

/**
 * Data layer for cgc_tournaments, the first stage's start date and cgc_locations.
 */
final class TournamentRepository {

	public const DEFAULT_TEMPLATE = 'cgc_championship_2027';

	public const SUSPENDED = 'suspended';

	/**
	 * Start of the 2027 season: the 2026 grid moved on a year, keeping a Monday start. A placeholder
	 * until CGC publishes the 2027 calendar (BUILD_BRIEF section 2).
	 */
	public const DEFAULT_START = '2027-04-26';

	/**
	 * Playing locations entrants can pick (Entry details page): country => cities.
	 *
	 * @return array<string, list<string>>
	 */
	public static function default_locations(): array {
		return array(
			'United Kingdom' => array( '' ),
			'Australia'      => array( 'Brisbane', 'Melbourne', 'Sydney' ),
			'Belgium'        => array( '' ),
			'Canada'         => array( 'Toronto' ),
			'Ireland'        => array( '' ),
			'Netherlands'    => array( '' ),
			'UAE'            => array( 'Abu Dhabi', 'Dubai' ),
			'USA'            => array( 'New York City' ),
		);
	}

	/**
	 * The entry fee per team, in pence: the "entry_fee_pence" setting (CGC: £150). The setting is what teams are charged
	 * and shown; the fee_pence column of a tournament is only the fee it was made with.
	 */
	public static function entry_fee_pence(): int {
		$fee = Settings::get( 'entry_fee_pence', 15000 );
		return is_int( $fee ) && $fee >= 0 ? $fee : 15000;
	}

	/**
	 * Makes sure the default tournament, its first stage and its locations exist.
	 *
	 * @param int $tenant_id Tenant.
	 * @return int Tournament id, or 0 when it could not be saved.
	 */
	public static function ensure_default( int $tenant_id = 1 ): int {
		$id = self::default_id( $tenant_id );
		if ( 0 === $id ) {
			$id = self::create(
				array(
					'name'         => 'CGC Championship 2027',
					'season_year'  => 2027,
					'status'       => 'registering',
					'fee_pence'    => self::entry_fee_pence(),
					'template_key' => self::DEFAULT_TEMPLATE,
				),
				$tenant_id
			);
		}
		if ( 0 === $id ) {
			return 0;
		}
		foreach ( self::default_locations() as $country => $cities ) {
			foreach ( $cities as $city ) {
				if ( ! self::ensure_location( $id, $country, $city, $tenant_id ) ) {
					return 0;
				}
			}
		}
		// The four stages, the regions and the Regional Final venues of the "CGC Championship" template.
		if ( ! ChampionshipSetup::ensure( $id, $tenant_id ) ) {
			return 0;
		}
		return $id;
	}

	/**
	 * Adds a tournament and its first stage.
	 *
	 * @param array<string, mixed> $data      name, season_year, status, fee_pence, template_key, start (Y-m-d).
	 * @param int                  $tenant_id Tenant.
	 * @return int New id, or 0 on failure.
	 */
	public static function create( array $data, int $tenant_id = 1 ): int {
		global $wpdb;

		$start = (string) ( $data['start'] ?? self::DEFAULT_START );
		$ok    = $wpdb->insert(
			Schema::table( 'tournaments' ),
			self::base_row( $tenant_id ) + array(
				'name'              => (string) ( $data['name'] ?? 'Tournament' ),
				'season_year'       => (int) ( $data['season_year'] ?? 2027 ),
				'status'            => (string) ( $data['status'] ?? 'registering' ),
				'registration_mode' => 'open',
				'fee_mode'          => 'team',
				'fee_pence'         => (int) ( $data['fee_pence'] ?? self::entry_fee_pence() ),
				'currency'          => 'GBP',
				'team_size'         => 2,
				'timezone'          => 'Europe/London',
				'template_key'      => (string) ( $data['template_key'] ?? '' ),
			)
		);
		if ( false === $ok ) {
			return 0;
		}
		$id = (int) $wpdb->insert_id;

		$wpdb->insert(
			Schema::table( 'stages' ),
			self::base_row( $tenant_id ) + array(
				'tournament_id' => $id,
				'seq'           => 1,
				'type'          => 'group_ko',
				'format'        => 'knockout_mp',
				'team_size'     => 2,
				'starts_at'     => $start . ' 00:00:00',
			)
		);
		return $id;
	}

	/**
	 * Makes a tournament from the "CGC Championship" template: its stage, locations, the four stages, regions and venues.
	 *
	 * @param string $name      Name.
	 * @param int    $year      Season year.
	 * @param int    $tenant_id Tenant.
	 * @return int Tournament id, or 0 when it could not be saved.
	 */
	public static function create_from_template( string $name, int $year, int $tenant_id = 1 ): int {
		$id = self::create(
			array(
				'name'         => $name,
				'season_year'  => $year,
				'status'       => 'registering',
				'fee_pence'    => self::entry_fee_pence(),
				'template_key' => self::DEFAULT_TEMPLATE,
				'start'        => $year . substr( self::DEFAULT_START, 4 ),
			),
			$tenant_id
		);
		if ( 0 === $id ) {
			return 0;
		}
		foreach ( self::default_locations() as $country => $cities ) {
			foreach ( $cities as $city ) {
				if ( ! self::ensure_location( $id, $country, $city, $tenant_id ) ) {
					return 0;
				}
			}
		}
		return ChampionshipSetup::ensure( $id, $tenant_id ) ? $id : 0;
	}

	/**
	 * Suspends a tournament: registrations, payments and match changes are refused until it is opened again. The
	 * status it had is kept (option cgc_tournament_resume_<id>), so opening puts that back.
	 *
	 * @param int $id        Tournament.
	 * @param int $tenant_id Tenant.
	 * @return bool False when it is missing, already suspended or could not be saved.
	 */
	public static function suspend( int $id, int $tenant_id = 1 ): bool {
		$tournament = self::get( $id, $tenant_id );
		if ( null === $tournament || self::SUSPENDED === (string) $tournament['status'] ) {
			return false;
		}
		$before = (string) $tournament['status'];
		// Kept first: a status saved as suspended can always be opened to what it was.
		update_option( self::resume_option( $id ), $before, false );
		if ( ! self::change_status( $id, $before, self::SUSPENDED, $tenant_id ) ) {
			delete_option( self::resume_option( $id ) );
			return false;
		}
		return true;
	}

	/**
	 * Opens a suspended tournament again, with the status it had before (registering when that was not kept).
	 *
	 * @param int $id        Tournament.
	 * @param int $tenant_id Tenant.
	 * @return string|false The status it has now, or false when it was not suspended or could not be saved.
	 */
	public static function reopen( int $id, int $tenant_id = 1 ): string|false {
		$tournament = self::get( $id, $tenant_id );
		if ( null === $tournament || self::SUSPENDED !== (string) $tournament['status'] ) {
			return false;
		}
		$kept   = get_option( self::resume_option( $id ), '' );
		$status = is_string( $kept ) && '' !== $kept && self::SUSPENDED !== $kept ? $kept : 'registering';
		if ( ! self::change_status( $id, self::SUSPENDED, $status, $tenant_id ) ) {
			return false;
		}
		delete_option( self::resume_option( $id ) );
		return $status;
	}

	/**
	 * Refuses a change while the tournament is suspended.
	 *
	 * @param int $id        Tournament.
	 * @param int $tenant_id Tenant.
	 * @return WP_Error|null The refusal, or null when the tournament is not suspended.
	 */
	public static function refuse_if_suspended( int $id, int $tenant_id = 1 ): ?WP_Error {
		$tournament = self::get( $id, $tenant_id );
		return null !== $tournament && self::SUSPENDED === (string) $tournament['status'] ? self::suspended_error() : null;
	}

	/**
	 * Refuses a change to a team while its tournament is suspended.
	 *
	 * @param int $team_id   Team.
	 * @param int $tenant_id Tenant.
	 * @return WP_Error|null The refusal, or null.
	 */
	public static function refuse_if_suspended_team( int $team_id, int $tenant_id = 1 ): ?WP_Error {
		global $wpdb;

		$teams  = Schema::table( 'teams' );
		$table  = Schema::table( 'tournaments' );
		$status = $wpdb->get_var( $wpdb->prepare( "SELECT t.status FROM {$teams} tm JOIN {$table} t ON t.id = tm.tournament_id WHERE tm.id = %d AND tm.tenant_id = %d", $team_id, $tenant_id ) );
		return self::SUSPENDED === $status ? self::suspended_error() : null;
	}

	/**
	 * Refuses a change to a match while its tournament is suspended.
	 *
	 * @param int $match_id  Match.
	 * @param int $tenant_id Tenant.
	 * @return WP_Error|null The refusal, or null.
	 */
	public static function refuse_if_suspended_match( int $match_id, int $tenant_id = 1 ): ?WP_Error {
		global $wpdb;

		$matches = Schema::table( 'matches' );
		$stages  = Schema::table( 'stages' );
		$table   = Schema::table( 'tournaments' );
		$status  = $wpdb->get_var( $wpdb->prepare( "SELECT t.status FROM {$matches} m JOIN {$stages} s ON s.id = m.stage_id JOIN {$table} t ON t.id = s.tournament_id WHERE m.id = %d AND m.tenant_id = %d", $match_id, $tenant_id ) );
		return self::SUSPENDED === $status ? self::suspended_error() : null;
	}

	/**
	 * The "tournament is suspended" error.
	 */
	private static function suspended_error(): WP_Error {
		return new WP_Error( 'cgc_tournament_suspended', __( 'This tournament is suspended by the organisers, so nothing can be changed for now. Try again when it opens.', 'cgc' ) );
	}

	/**
	 * Name of the option that keeps a suspended tournament's earlier status.
	 *
	 * @param int $id Tournament.
	 */
	private static function resume_option( int $id ): string {
		return 'cgc_tournament_resume_' . $id;
	}

	/**
	 * Changes the status only if it is still the one read.
	 *
	 * @param int    $id        Tournament.
	 * @param string $from      Status it must have.
	 * @param string $to        New status.
	 * @param int    $tenant_id Tenant.
	 */
	private static function change_status( int $id, string $from, string $to, int $tenant_id ): bool {
		global $wpdb;

		return 1 === $wpdb->update(
			Schema::table( 'tournaments' ),
			array(
				'status'     => $to,
				'updated_at' => Clock::mysql(),
			),
			array(
				'id'        => $id,
				'tenant_id' => $tenant_id,
				'status'    => $from,
			)
		);
	}

	/**
	 * Id of the default tournament, or 0.
	 *
	 * @param int $tenant_id Tenant.
	 */
	public static function default_id( int $tenant_id = 1 ): int {
		global $wpdb;

		$table = Schema::table( 'tournaments' );
		return (int) $wpdb->get_var(
			$wpdb->prepare( "SELECT id FROM {$table} WHERE tenant_id = %d AND template_key = %s ORDER BY id ASC LIMIT 1", $tenant_id, self::DEFAULT_TEMPLATE )
		);
	}

	/**
	 * One tournament as a row, or null.
	 *
	 * @param int $id        Tournament id.
	 * @param int $tenant_id Tenant.
	 * @return array<string, mixed>|null
	 */
	public static function get( int $id, int $tenant_id = 1 ): ?array {
		global $wpdb;

		$table = Schema::table( 'tournaments' );
		$row   = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d AND tenant_id = %d", $id, $tenant_id ), ARRAY_A );
		return is_array( $row ) ? $row : null;
	}

	/**
	 * Every tournament, newest first.
	 *
	 * @param int $tenant_id Tenant.
	 * @return list<array<string, mixed>>
	 */
	public static function all( int $tenant_id = 1 ): array {
		global $wpdb;

		$table = Schema::table( 'tournaments' );
		$rows  = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} WHERE tenant_id = %d ORDER BY id DESC", $tenant_id ), ARRAY_A );
		return is_array( $rows ) ? array_values( $rows ) : array();
	}

	/**
	 * The day the tournament starts (first stage), used for the age rules.
	 *
	 * @param int $tournament_id Tournament id.
	 * @param int $tenant_id     Tenant.
	 */
	public static function start_date( int $tournament_id, int $tenant_id = 1 ): DateTimeImmutable {
		global $wpdb;

		$table = Schema::table( 'stages' );
		$value = $wpdb->get_var(
			$wpdb->prepare( "SELECT starts_at FROM {$table} WHERE tournament_id = %d AND tenant_id = %d ORDER BY seq ASC LIMIT 1", $tournament_id, $tenant_id )
		);
		$utc   = new DateTimeZone( 'UTC' );
		$day   = is_string( $value ) && '' !== $value ? substr( $value, 0, 10 ) : self::DEFAULT_START;
		$date  = DateTimeImmutable::createFromFormat( '!Y-m-d', $day, $utc );
		return false === $date ? new DateTimeImmutable( self::DEFAULT_START, $utc ) : $date;
	}

	/**
	 * Locations of a tournament.
	 *
	 * @param int $tournament_id Tournament id.
	 * @param int $tenant_id     Tenant.
	 * @return list<array{id: int, country: string, city: string, label: string}>
	 */
	public static function locations( int $tournament_id, int $tenant_id = 1 ): array {
		global $wpdb;

		$table = Schema::table( 'locations' );
		$rows  = $wpdb->get_results(
			$wpdb->prepare( "SELECT id, country, city FROM {$table} WHERE tournament_id = %d AND tenant_id = %d ORDER BY id ASC", $tournament_id, $tenant_id ),
			ARRAY_A
		);
		$out   = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$out[] = array(
				'id'      => (int) $row['id'],
				'country' => (string) $row['country'],
				'city'    => (string) $row['city'],
				'label'   => '' === $row['city'] ? (string) $row['country'] : $row['country'] . ' - ' . $row['city'],
			);
		}
		return $out;
	}

	/**
	 * Label for one location id, or an empty string.
	 *
	 * @param int $location_id Location id.
	 * @param int $tenant_id   Tenant.
	 */
	public static function location_label( int $location_id, int $tenant_id = 1 ): string {
		global $wpdb;

		$table = Schema::table( 'locations' );
		$row   = $wpdb->get_row( $wpdb->prepare( "SELECT country, city FROM {$table} WHERE id = %d AND tenant_id = %d", $location_id, $tenant_id ), ARRAY_A );
		if ( ! is_array( $row ) ) {
			return '';
		}
		return '' === $row['city'] ? (string) $row['country'] : $row['country'] . ' - ' . $row['city'];
	}

	/**
	 * Whether a location belongs to a tournament.
	 *
	 * @param int $location_id   Location id.
	 * @param int $tournament_id Tournament id.
	 * @param int $tenant_id     Tenant.
	 */
	public static function location_belongs( int $location_id, int $tournament_id, int $tenant_id = 1 ): bool {
		global $wpdb;

		$table = Schema::table( 'locations' );
		return null !== $wpdb->get_var(
			$wpdb->prepare( "SELECT id FROM {$table} WHERE id = %d AND tournament_id = %d AND tenant_id = %d", $location_id, $tournament_id, $tenant_id )
		);
	}

	/**
	 * Adds a location unless it exists.
	 *
	 * @param int    $tournament_id Tournament id.
	 * @param string $country       Country.
	 * @param string $city          City, or empty.
	 * @param int    $tenant_id     Tenant.
	 */
	private static function ensure_location( int $tournament_id, string $country, string $city, int $tenant_id ): bool {
		global $wpdb;

		$table  = Schema::table( 'locations' );
		$exists = $wpdb->get_var(
			$wpdb->prepare( "SELECT id FROM {$table} WHERE tournament_id = %d AND country = %s AND city = %s AND tenant_id = %d", $tournament_id, $country, $city, $tenant_id )
		);
		if ( null !== $exists ) {
			return true;
		}
		return false !== $wpdb->insert(
			$table,
			self::base_row( $tenant_id ) + array(
				'tournament_id' => $tournament_id,
				'country'       => $country,
				'city'          => $city,
			)
		);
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
