<?php
/**
 * Demo season seed.
 *
 * @package CGC\Championship
 */

declare(strict_types=1);

namespace CGC\Championship\Demo;

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- Demo-only bulk work on the plugin's own tables: seeding, snapshots and reset must read and write them directly, and nothing here is worth caching.

use CGC\Championship\Clock;
use CGC\Championship\DemoMode;
use CGC\Championship\Domain\Bracket\BracketEngine;
use CGC\Championship\Domain\Registration\TierBadge;
use CGC\Championship\Infrastructure\CourseRepository;
use CGC\Championship\Infrastructure\GoldenTicketService;
use CGC\Championship\Infrastructure\GroupService;
use CGC\Championship\Infrastructure\Schema;
use CGC\Championship\Infrastructure\TournamentRepository;
use WP_Error;

/**
 * `wp cgc seed`: fills the default tournament with a whole season of entries (BUILD_BRIEF section 7). It writes
 * rows directly in bulk, because making 600 to 2,500 teams through the sign-up forms would take hours; the rules
 * that matter later (entry rules, the draw, matches, results) all run through the real services. Every row it
 * writes has is_demo = 1, so `wp cgc reset` can remove it. The same season and seed always give the same data.
 *
 * Shortcuts, also in HANDOVER.md: every entry exists from the first day (paid_at is spread over 15 January to
 * 8 April), user passwords are not set (players use sign-in links), and groups are made here by name instead of
 * by the group builder.
 */
final class Seeder {

	public const OPTION    = 'cgc_demo_seed';
	public const USER_META = 'cgc_demo_user';
	public const HERO_TEAM = 'Jordan & Riley';

	/**
	 * Words for team names.
	 *
	 * @var list<string>
	 */
	private const WORDS_A = array( 'Birdie', 'Eagle', 'Fairway', 'Bunker', 'Links', 'Divot', 'Mulligan', 'Albatross', 'Par', 'Gimme', 'Wedge', 'Fescue', 'Gorse', 'Heather', 'Dogleg', 'Stymie', 'Caddie', 'Tee Box', 'Green', 'Rough' );

	/**
	 * Words for team names.
	 *
	 * @var list<string>
	 */
	private const WORDS_B = array( 'Hunters', 'Bandits', 'Brothers', 'Legends', 'Rebels', 'Chasers', 'Wanderers', 'Pirates', 'Kings', 'Hackers', 'Dreamers', 'Collective', 'Syndicate', 'Merchants', 'Rangers', 'Outlaws', 'Society', 'Vikings', 'Wizards', 'United' );

	/**
	 * Governing bodies by country.
	 *
	 * @var array<string, string>
	 */
	private const BODIES = array(
		'United Kingdom' => 'england_golf',
		'Ireland'        => 'golf_ireland',
		'Belgium'        => 'golf_belgium',
		'Netherlands'    => 'nl_golf',
		'Australia'      => 'golf_australia',
		'USA'            => 'usga',
		'UAE'            => 'uae_golf',
		'Canada'         => 'golf_canada',
	);

	/**
	 * Runs the seed.
	 *
	 * @param int    $season Season year (the default tournament's year).
	 * @param int    $seed   Seed: the same seed gives the same season.
	 * @param string $scale  demo (about 600 teams) or full (about 2,500).
	 * @return array<string, mixed>|WP_Error Counts, or an error.
	 */
	public static function run( int $season, int $seed, string $scale = Layout::SCALE_DEMO ): array|WP_Error {
		global $wpdb;

		if ( ! DemoMode::enabled() ) {
			return new WP_Error( 'cgc_not_demo', __( 'Demo data can only be made in demo mode.', 'cgc' ) );
		}
		if ( ! in_array( $scale, array( Layout::SCALE_DEMO, Layout::SCALE_FULL ), true ) ) {
			return new WP_Error( 'cgc_bad_scale', __( 'The scale is demo or full.', 'cgc' ) );
		}
		$tid = TournamentRepository::ensure_default();
		$row = 0 === $tid ? null : TournamentRepository::get( $tid );
		if ( null === $row ) {
			return new WP_Error( 'cgc_no_tournament', __( 'The default tournament could not be made.', 'cgc' ) );
		}
		if ( (int) $row['season_year'] !== $season ) {
			/* translators: %d: season year. */
			return new WP_Error( 'cgc_bad_season', sprintf( __( 'The demo seed makes the %d season (the default tournament).', 'cgc' ), (int) $row['season_year'] ) );
		}
		$teams_table = Schema::table( 'teams' );
		if ( (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$teams_table} WHERE tournament_id = %d", $tid ) ) > 0 ) { // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			return new WP_Error( 'cgc_already_seeded', __( 'The tournament already has teams. Run wp cgc reset --yes first.', 'cgc' ) );
		}

		$rng   = new Rng( $seed );
		$start = microtime( true );
		$now   = $season . '-01-15 09:00:00';
		update_option( Clock::DEMO_NOW_OPTION, str_replace( ' ', 'T', $now ), false );

		$regions   = GroupService::region_ids( $tid );
		$stage_id  = GroupService::stage_id( $tid );
		$locations = self::location_ids( $tid );
		$courses   = self::courses( $rng );
		if ( is_wp_error( $courses ) ) {
			return $courses;
		}
		GoldenTicketService::set_cutoff( $tid, $season . '-04-08' );

		$faker = \Faker\Factory::create( 'en_GB' );
		$faker->seed( $seed );

		$base = array( 1, $now, $now, 1 ); // tenant_id, created_at, updated_at, is_demo.
		$ids  = array(
			'user'   => (int) $wpdb->get_var( "SELECT COALESCE(MAX(ID),0) FROM {$wpdb->users}" ) + 1, // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			'player' => (int) $wpdb->get_var( 'SELECT COALESCE(MAX(id),0) FROM ' . Schema::table( 'players' ) ) + 1, // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
			'team'   => (int) $wpdb->get_var( 'SELECT COALESCE(MAX(id),0) FROM ' . Schema::table( 'teams' ) ) + 1, // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		);
		$rows = array(
			'users'    => array(),
			'meta'     => array(),
			'players'  => array(),
			'teams'    => array(),
			'members'  => array(),
			'payments' => array(),
			'verifs'   => array(),
		);
		$hash = wp_hash_password( wp_generate_password( 32 ) );

		$make_player = static function ( string $first, string $last, array $p ) use ( &$ids, &$rows, $base, $hash, $now ): int {
			$user_id           = $ids['user']++;
			$player_id         = $ids['player']++;
			$login             = 'cgc-demo-' . $user_id;
			$display           = $first . ' ' . $last;
			$rows['users'][]   = array( $user_id, $login, $hash, $login, $login . '@example.com', '', $now, '', 0, $display );
			$caps              = serialize( array( 'cgc_player' => true ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize
			$rows['meta'][]    = array( $user_id, $GLOBALS['wpdb']->prefix . 'capabilities', $caps );
			$rows['meta'][]    = array( $user_id, $GLOBALS['wpdb']->prefix . 'user_level', '0' );
			$rows['meta'][]    = array( $user_id, self::USER_META, '1' );
			$rows['meta'][]    = array( $user_id, 'nickname', $display );
			$tier              = TierBadge::tier_for_rounds( (int) $p['rounds'] );
			$rows['players'][] = array_merge(
				$base,
				array(
					$player_id,
					$user_id,
					$display,
					$p['gender'],
					$p['dob'],
					(int) $p['pro'],
					$p['guardian'],
					self::BODIES[ $p['country'] ] ?? 'england_golf',
					(string) ( 100000000 + $user_id * 7 ),
					$p['index'],
					$now,
					(int) $p['rounds'],
					null === $tier ? '' : (string) $tier,
					$p['verification'],
				)
			);
			if ( 'verified' === $p['verification'] || 'pending' === $p['verification'] ) {
				$rows['verifs'][] = array_merge(
					$base,
					array(
						$player_id,
						$p['index'],
						(int) $p['rounds'],
						'manual',
						'verified' === $p['verification'] ? 'approved' : 'pending',
						'verified' === $p['verification'] ? 1 : null,
						'verified' === $p['verification'] ? $now : null,
					)
				);
			}
			return $player_id;
		};

		$team_count = 0;
		$used_names = array();
		$group_rows = array();
		$hero_ids   = array();
		foreach ( Layout::groups( $scale ) as $g_index => $group ) {
			$region_id = (int) ( $regions[ $group['region'] ] ?? 0 );
			if ( 0 === $region_id ) {
				return new WP_Error( 'cgc_no_region', sprintf( 'Region %s is missing.', $group['region'] ) );
			}
			$wpdb->insert(
				Schema::table( 'groups' ),
				array(
					'tenant_id'      => 1,
					'created_at'     => $now,
					'updated_at'     => $now,
					'is_demo'        => 1,
					'stage_id'       => $stage_id,
					'region_id'      => $region_id,
					'name'           => $group['name'],
					'target_size'    => 64,
					'bracket_size'   => BracketEngine::next_pow2( $group['size'] ),
					'seeding_method' => BracketEngine::SEED_RANDOM,
					'bye_policy'     => $group['policy'],
					'draw_seed'      => null,
				)
			);
			$group_id      = (int) $wpdb->insert_id;
			$group_rows[]  = array(
				'id'   => $group_id,
				'name' => $group['name'],
			);
			$is_hero_group = Layout::hero_group() === $group['name'];

			for ( $n = 0; $n < $group['size']; $n++ ) {
				$key     = $group['name'] . ':' . $n;
				$hero    = $is_hero_group && 0 === $n;
				$country = 'Europe' === $group['region'] ? $rng->pick( $key . ':country', Layout::europe_countries() ) : $group['country'];
				$loc_id  = $locations[ $country . '|' . ( 'Europe' === $group['region'] ? '' : $group['city'] ) ] ?? ( $locations[ $country . '|' ] ?? null );
				$name    = $hero ? self::HERO_TEAM : self::team_name( $rng, $key, $used_names );
				$team_id = $ids['team']++;

				$players = array();
				foreach ( array( 'captain', 'player2' ) as $i => $role ) {
					$pk       = $key . ':' . $role;
					$under_18 = 'player2' === $role && ! $hero && $rng->chance( $pk . ':minor', 0.02 );
					$is_pro   = 'captain' === $role && ! $hero && $rng->chance( $pk . ':pro', 0.02 );
					$plus     = ! $is_pro && ! $hero && $rng->chance( $pk . ':plus', 0.03 );
					$index    = $plus ? -round( 0.1 + $rng->unit( $pk . ':plusidx' ) * 3.0, 1 ) : max( 0.0, min( 28.0, round( 15.0 + 7.5 * $rng->normal( $pk . ':idx' ), 1 ) ) );
					$first    = $faker->firstName();
					$last     = $faker->lastName();
					$gender   = $rng->chance( $pk . ':female', 0.2 ) ? 'female' : 'male';
					$dob      = $under_18 ? ( $season - 17 ) . '-06-15' : ( $season - $rng->int( $pk . ':age', 19, 66 ) ) . '-' . sprintf( '%02d-%02d', $rng->int( $pk . ':m', 1, 12 ), $rng->int( $pk . ':d', 1, 28 ) );
					if ( $hero ) {
						$first  = 'captain' === $role ? 'Jordan' : 'Riley';
						$last   = 'captain' === $role ? 'Hale' : 'Quinn';
						$index  = 'captain' === $role ? 9.4 : 14.2;
						$gender = 'captain' === $role ? 'male' : 'female';
						$dob    = 'captain' === $role ? '1991-03-09' : '1993-11-21';
					}
					$players[ $role ] = array(
						'first'    => $first,
						'last'     => $last,
						'gender'   => $gender,
						'dob'      => $dob,
						'pro'      => $is_pro,
						'index'    => (float) $index,
						'rounds'   => $rng->int( $pk . ':rounds', 4, 40 ),
						'country'  => $country,
						'minor'    => $under_18,
						'guardian' => null,
					);
				}
				$captain_id = $make_player( $players['captain']['first'], $players['captain']['last'], $players['captain'] + array( 'verification' => 'verified' ) );
				if ( $players['player2']['minor'] ) {
					$players['player2']['guardian'] = $captain_id;
				}
				$player2_id = $make_player( $players['player2']['first'], $players['player2']['last'], $players['player2'] + array( 'verification' => 'verified' ) );
				$members    = array(
					array( $captain_id, 'captain' ),
					array( $player2_id, 'player2' ),
				);
				if ( ! $hero && $rng->chance( $key . ':reserve', 0.4 ) ) {
					$rk        = $key . ':reserve';
					$r         = array(
						'gender'   => 'male',
						'dob'      => ( $season - $rng->int( $rk . ':age', 20, 60 ) ) . '-05-05',
						'pro'      => false,
						'guardian' => null,
						'index'    => max( 0.0, min( 28.0, round( 16.0 + 7.5 * $rng->normal( $rk . ':idx' ), 1 ) ) ),
						'rounds'   => $rng->int( $rk . ':rounds', 4, 30 ),
						'country'  => $country,
					);
					$members[] = array( $make_player( $faker->firstName(), $faker->lastName(), $r + array( 'verification' => 'verified' ) ), 'reserve' );
				}
				$paid_at         = gmdate( 'Y-m-d H:i:s', strtotime( $season . '-01-15 10:00:00 UTC' ) + $rng->int( $key . ':paid', 0, 82 * 24 ) * 3600 );
				$rows['teams'][] = array_merge(
					$base,
					array( $team_id, $tid, $name, $captain_id, $loc_id, $region_id, $group_id, null, 'approved', 'main', null, $paid_at )
				);
				foreach ( $members as $m ) {
					$rows['members'][] = array_merge(
						$base,
						array( $tid, $team_id, $m[0], $m[0], $m[1], 'accepted', $paid_at, 'reserve' === $m[1] ? $paid_at : null )
					);
				}
				$rows['payments'][] = array_merge( $base, array( $team_id, $captain_id, (int) TournamentRepository::entry_fee_pence(), 'GBP', 'mock', 'demo_pi_' . substr( md5( $seed . $key ), 0, 14 ), 'paid', 0 ) );
				if ( $hero ) {
					$hero_ids = array(
						'team'    => $team_id,
						'captain' => $captain_id,
						'player2' => $player2_id,
						'group'   => $group_id,
					);
				}
				++$team_count;
			}
		}

		// Teams outside the groups, so the registration funnel and the payment screen show every state.
		$extra = array(
			array( 'draft', 'pending', null, 4 ),
			array( 'paid', 'paid', 'pending', 4 ),
			array( 'withdrawn', 'refunded', 'verified', 4 ),
		);
		foreach ( $extra as $e_index => $e ) {
			for ( $n = 0; $n < $e[3]; $n++ ) {
				$key     = 'extra:' . $e_index . ':' . $n;
				$team_id = $ids['team']++;
				$country = 'United Kingdom';
				$pair    = array();
				foreach ( array( 'captain', 'player2' ) as $role ) {
					$pk     = $key . ':' . $role;
					$pair[] = $make_player(
						$faker->firstName(),
						$faker->lastName(),
						array(
							'gender'       => 'male',
							'dob'          => ( $season - $rng->int( $pk . ':age', 20, 60 ) ) . '-04-04',
							'pro'          => false,
							'guardian'     => null,
							'index'        => max( 0.0, min( 28.0, round( 15.0 + 7.5 * $rng->normal( $pk . ':idx' ), 1 ) ) ),
							'rounds'       => $rng->int( $pk . ':rounds', 4, 30 ),
							'country'      => $country,
							'verification' => null === $e[2] ? 'unverified' : $e[2],
						)
					);
				}
				$paid_at            = 'draft' === $e[0] ? null : $season . '-02-' . sprintf( '%02d', 1 + $n ) . ' 12:00:00';
				$rows['teams'][]    = array_merge( $base, array( $team_id, $tid, self::team_name( $rng, $key, $used_names ), $pair[0], $locations['United Kingdom|'] ?? null, null, null, null, $e[0], 'main', null, $paid_at ) );
				$rows['members'][]  = array_merge( $base, array( $tid, $team_id, $pair[0], $pair[0], 'captain', 'accepted', $now, null ) );
				$rows['members'][]  = array_merge( $base, array( $tid, $team_id, $pair[1], $pair[1], 'player2', 'accepted', $now, null ) );
				$rows['payments'][] = array_merge( $base, array( $team_id, $pair[0], (int) TournamentRepository::entry_fee_pence(), 'GBP', 'mock', 'demo_pi_x' . substr( md5( $key ), 0, 13 ), $e[1], 'refunded' === $e[1] ? (int) TournamentRepository::entry_fee_pence() : 0 ) );
			}
		}

		self::write( $rows );
		// A bulk insert bypasses the object cache, so anything cached for users is stale.
		wp_cache_flush();

		$summary = array(
			'season'  => $season,
			'seed'    => $seed,
			'scale'   => $scale,
			'groups'  => count( $group_rows ),
			'teams'   => $team_count + 12,
			'players' => count( $rows['players'] ),
			'courses' => count( $courses ),
			'hero'    => $hero_ids,
			'seconds' => round( microtime( true ) - $start, 1 ),
		);
		update_option( self::OPTION, $summary, false );
		return $summary;
	}

	/**
	 * Writes the collected rows.
	 *
	 * @param array<string, list<array<int, mixed>>> $rows Rows by kind.
	 */
	private static function write( array $rows ): void {
		global $wpdb;

		Bulk::insert( $wpdb->users, array( 'ID', 'user_login', 'user_pass', 'user_nicename', 'user_email', 'user_url', 'user_registered', 'user_activation_key', 'user_status', 'display_name' ), $rows['users'] );
		Bulk::insert( $wpdb->usermeta, array( 'user_id', 'meta_key', 'meta_value' ), $rows['meta'] );
		$base = array( 'tenant_id', 'created_at', 'updated_at', 'is_demo' );
		Bulk::insert_cgc( 'players', array_merge( $base, array( 'id', 'user_id', 'display_name', 'gender', 'dob', 'is_pro', 'guardian_player_id', 'governing_body', 'whs_id', 'handicap_index', 'index_as_at', 'rounds_12m', 'tier', 'verification_status' ) ), $rows['players'] );
		Bulk::insert_cgc( 'handicap_verifications', array_merge( $base, array( 'player_id', 'claimed_index', 'claimed_rounds', 'provider', 'status', 'reviewed_by', 'reviewed_at' ) ), $rows['verifs'] );
		Bulk::insert_cgc( 'teams', array_merge( $base, array( 'id', 'tournament_id', 'name', 'captain_player_id', 'location_id', 'region_id', 'group_id', 'seed', 'status', 'route', 'golden_ticket_id', 'paid_at' ) ), $rows['teams'] );
		Bulk::insert_cgc( 'team_members', array_merge( $base, array( 'tournament_id', 'team_id', 'player_id', 'active_player_id', 'role', 'invite_status', 'joined_at', 'reserve_approved_at' ) ), $rows['members'] );
		Bulk::insert_cgc( 'payments', array_merge( $base, array( 'team_id', 'player_id', 'amount_pence', 'currency', 'provider', 'provider_ref', 'status', 'refunded_pence' ) ), $rows['payments'] );
	}

	/**
	 * Location ids by "Country|City".
	 *
	 * @param int $tournament_id Tournament.
	 * @return array<string, int>
	 */
	private static function location_ids( int $tournament_id ): array {
		$out = array();
		foreach ( TournamentRepository::locations( $tournament_id ) as $location ) {
			$out[ $location['country'] . '|' . $location['city'] ] = (int) $location['id'];
		}
		return $out;
	}

	/**
	 * A team name nobody has used yet.
	 *
	 * @param Rng                 $rng  Random numbers.
	 * @param string              $key  Key of the team.
	 * @param array<string, bool> $used Names taken, updated here.
	 */
	private static function team_name( Rng $rng, string $key, array &$used ): string {
		$name = $rng->pick( $key . ':na', self::WORDS_A ) . ' ' . $rng->pick( $key . ':nb', self::WORDS_B );
		$try  = 1;
		while ( isset( $used[ $name ] ) || 'Jordan & Riley' === $name ) {
			++$try;
			$name = $rng->pick( $key . ':na', self::WORDS_A ) . ' ' . $rng->pick( $key . ':nb', self::WORDS_B ) . ' ' . $try;
		}
		$used[ $name ] = true;
		return $name;
	}

	/**
	 * Makes about 15 demo courses, and gives the venue courses of the template (and the Vilamoura courses) their tees.
	 *
	 * @param Rng $rng Random numbers.
	 * @return list<int>|WP_Error Ids of every course with tees.
	 */
	private static function courses( Rng $rng ): array|WP_Error {
		global $wpdb;

		$names = array( 'Brackenridge Links', 'Hollow Pines', 'Saltmarsh Down', 'Kingsford Park', 'Redcliffe Heath', 'Longmoor Vale', 'Thornbury Hall', 'Coldharbour', 'Stonebridge', 'Westacre Moor', 'Ashgrove', 'Marlow Chase', 'Ravenscar Cliffs', 'Dunmere Castle', 'Oakhurst Manor' );
		$ids   = array();
		foreach ( $names as $name ) {
			$course = CourseRepository::create_course(
				array(
					'name' => $name,
					'club' => $name,
				)
			);
			if ( is_wp_error( $course ) ) {
				return $course;
			}
			$ids[] = $course;
		}
		// The venue courses the template made (no tees yet), and the three Vilamoura courses of the Grand Final.
		foreach ( array( 'Vilamoura Victoria', 'Vilamoura Pinhal', 'Vilamoura Laguna' ) as $name ) {
			$exists = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM ' . Schema::table( 'courses' ) . ' WHERE name = %s LIMIT 1', $name ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
			if ( 0 === $exists ) {
				$made = CourseRepository::create_course(
					array(
						'name' => $name,
						'club' => 'Vilamoura',
					)
				);
				if ( is_wp_error( $made ) ) {
					return $made;
				}
			}
		}
		$all = array_map( 'intval', (array) $wpdb->get_col( 'SELECT id FROM ' . Schema::table( 'courses' ) . ' ORDER BY id ASC' ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		foreach ( $all as $course_id ) {
			if ( array() !== CourseRepository::tees_for_course( $course_id ) ) {
				continue;
			}
			$pars  = array( 4, 4, 3, 5, 4, 4, 3, 5, 4, 4, 5, 3, 4, 4, 3, 5, 4, 4 );
			$sis   = $rng->shuffle( 'course:' . $course_id . ':si', range( 1, 18 ) );
			$holes = array();
			foreach ( $pars as $i => $par ) {
				$holes[] = array(
					'hole'  => $i + 1,
					'par'   => $par,
					'si'    => (int) $sis[ $i ],
					'yards' => 120 + $par * 70 + $rng->int( 'course:' . $course_id . ':y:' . $i, 0, 60 ),
				);
			}
			foreach ( array(
				array( 'Yellow', 'male', 71.0 + $rng->int( 'course:' . $course_id . ':cr', 0, 20 ) / 10, 118 + $rng->int( 'course:' . $course_id . ':sl', 0, 16 ) ),
				array( 'Red', 'female', 72.0 + $rng->int( 'course:' . $course_id . ':crf', 0, 20 ) / 10, 120 + $rng->int( 'course:' . $course_id . ':slf', 0, 14 ) ),
			) as $tee ) {
				$made = CourseRepository::create_tee(
					$course_id,
					array(
						'name'          => $tee[0],
						'gender'        => $tee[1],
						'par'           => 72,
						'course_rating' => $tee[2],
						'slope'         => $tee[3],
					),
					$holes
				);
				if ( is_wp_error( $made ) ) {
					return $made;
				}
			}
		}
		return $all;
	}
}
