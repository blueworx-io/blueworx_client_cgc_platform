// Prepares the disposable test site before the specs run:
// 1. Installs the plugin's Composer packages if they are missing (the check starts the site
//    before any Composer install), then switches the plugin off and on once so its install
//    routine runs with the packages present.
// 2. Writes a test-only mu-plugin into the site's wp-content (never shipped). It lets a test
//    read back what the plugin's install routine created.
const fs = require( 'fs' );
const path = require( 'path' );
const { execFileSync } = require( 'child_process' );
const { chromium } = require( '@playwright/test' );

const ROOT = path.join( __dirname, '..', '..' );
const SLUG = 'cgc-championship';

const MU_PLUGIN = String.raw`<?php
/**
 * Plugin Name: CGC test harness
 * Description: Written by tests/e2e/global-setup.js into the disposable test site only.
 */
use CGC\Championship\Infrastructure\Schema;

// The specs run the match jobs themselves, at a time they choose, so the site must not run them in the background.
add_filter( 'action_scheduler_disable_default_runner', '__return_true' );

add_action( 'init', function () {
	if ( ! isset( $_GET['cgc_test_schema'] ) || ! current_user_can( 'manage_options' ) ) {
		return;
	}
	global $wpdb;
	$out = array( 'active' => class_exists( Schema::class ), 'db_version' => get_option( 'cgc_db_version' ), 'tables' => array(), 'roles' => array() );
	if ( $out['active'] ) {
		foreach ( Schema::table_names() as $short ) {
			$table   = Schema::table( $short );
			$columns = (array) $wpdb->get_col( "SHOW COLUMNS FROM {$table}" );
			$indexes = (array) $wpdb->get_results( "SHOW INDEX FROM {$table}", ARRAY_A );
			$out['tables'][ $short ] = array(
				'columns'         => $columns,
				'indexes'         => array_values( array_unique( array_column( $indexes, 'Key_name' ) ) ),
				'missing_columns' => array_values( array_diff( Schema::expected_columns( $short ), $columns ) ),
				'bad_indexes'     => Schema::index_mismatches( $indexes, $short ),
			);
		}
		foreach ( array( 'cgc_super_admin', 'cgc_tournament_admin', 'cgc_group_manager', 'cgc_player' ) as $role ) {
			$out['roles'][ $role ] = null !== get_role( $role );
		}
		$tenants = Schema::table( 'tenants' );
		$out['tenant_rows'] = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$tenants}" );
	}
	wp_send_json( $out );
} );

// M1: round-trips courses, tees and handicap snapshots through the real repositories.
add_action( 'init', function () {
	if ( ! isset( $_GET['cgc_test_m1'] ) || ! current_user_can( 'manage_options' ) || ! class_exists( \CGC\Championship\Infrastructure\CourseRepository::class ) ) {
		return;
	}
	$repo  = \CGC\Championship\Infrastructure\CourseRepository::class;
	$snaps = \CGC\Championship\Infrastructure\LineupSnapshotRepository::class;
	$pars  = array( 4, 4, 3, 5, 4, 4, 3, 4, 5, 4, 4, 3, 5, 4, 4, 3, 4, 5 );
	$sis   = array( 7, 1, 15, 11, 3, 13, 17, 5, 9, 8, 2, 16, 12, 4, 14, 18, 6, 10 );
	$holes = array();
	foreach ( $pars as $i => $par ) {
		$holes[] = array( 'hole' => $i + 1, 'par' => $par, 'si' => $sis[ $i ], 'yards' => 300 + $i );
	}
	$tee = array( 'name' => 'Yellow', 'gender' => 'male', 'par' => 72, 'course_rating' => 71.2, 'slope' => 125 );
	$err = static function ( $r ) {
		return is_wp_error( $r ) ? array( 'code' => $r->get_error_code(), 'fields' => array_keys( (array) ( $r->get_error_data()['fields'] ?? array() ) ) ) : null;
	};

	$out       = array();
	$course_id = $repo::create_course( array( 'name' => 'Test Links', 'club' => 'Test GC', 'lat' => 51.5, 'lng' => -1.2 ) );
	$out['course_created'] = is_int( $course_id );
	$out['bad_course']     = $err( $repo::create_course( array( 'name' => '' ) ) );
	$out['tag_only_name']  = $err( $repo::create_course( array( 'name' => '<b></b>' ) ) );

	$bad_slope             = $repo::create_tee( $course_id, array_merge( $tee, array( 'slope' => 156 ) ), $holes );
	$out['bad_slope']      = $err( $bad_slope );
	$dup                   = $holes;
	$dup[1]['si']          = $dup[0]['si'];
	$out['bad_si']         = $err( $repo::create_tee( $course_id, $tee, $dup ) );
	$out['bad_par_total']  = $err( $repo::create_tee( $course_id, array_merge( $tee, array( 'par' => 71 ) ), $holes ) );
	$out['tees_after_bad'] = count( $repo::tees_for_course( $course_id ) );

	$tee_id               = $repo::create_tee( $course_id, $tee, $holes );
	$out['tee_created']   = is_int( $tee_id );
	$loaded               = $repo::get_tee( $tee_id );
	$out['tee']           = array( 'slope' => $loaded->slope, 'rating' => $loaded->course_rating, 'par' => $loaded->par, 'holes' => count( $loaded->holes ), 'first_si' => $loaded->holes[0]->si );
	$out['tee_updated']   = true === $repo::update_tee( $tee_id, array_merge( $tee, array( 'slope' => 130 ) ), $holes );
	$out['slope_after']   = $repo::get_tee( $tee_id )->slope;
	$out['hole_rows']     = count( $repo::get_tee( $tee_id )->holes );

	$profile = \CGC\Championship\Domain\Handicap\HandicapProfile::cgc();
	$mk      = static function ( $id, $idx, $rounds, $team ) use ( $loaded ) {
		return new \CGC\Championship\Domain\Handicap\PlayerHandicapInput( $id, $idx, $rounds, $loaded, false, null, null, false, $team, $team === 1 ? 'a' : 'b' );
	};
	$players = array( $mk( 101, 4.2, 14, 1 ), $mk( 102, 12.8, 6, 1 ), $mk( 103, 18.5, 20, 2 ), $mk( 104, 31.0, 8, 2 ) );
	$match   = random_int( 100000, 2000000000 ); // Fresh each run: audit rows are never deleted.

	$first                 = $snaps::snapshot_match( $match, $players, $profile, 'fourball_mp' );
	$out['snapshot_saved'] = is_array( $first ) ? count( $first ) : $err( $first );
	$again                 = $snaps::snapshot_match( $match, $players, $profile, 'fourball_mp' );
	$out['snapshot_again'] = is_wp_error( $again ) ? $again->get_error_code() : 'replaced';
	$stored                = $snaps::get_for_match( $match );
	$out['stored_count']   = count( $stored );
	$out['stored_strokes'] = array_map( static fn( $r ) => $r['snapshot']['strokes'], $stored );
	$out['stored_team']    = array_map( static fn( $r ) => $r['team_id'], $stored );
	$out['stored_hash']    = $stored[0]['snapshot']['settings_hash'] === $profile->hash();
	$with_reason           = $snaps::snapshot_match( $match, $players, $profile, 'fourball_mp', 'Organiser corrected a tee' );
	$out['replaced']       = is_array( $with_reason );
	$out['no_dupes']       = count( $snaps::get_for_match( $match ) );

	global $wpdb;
	$audit               = \CGC\Championship\Infrastructure\Schema::table( 'audit_log' );
	$out['audit_rows']   = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$audit} WHERE action = %s AND entity_id = %d", 'handicap.snapshot_replace', $match ) );

	// A reserve replaces player 104: the old row goes, the removal is audited, three rows stay unchanged in number.
	$reserve_lineup        = array( $players[0], $players[1], $players[2], $mk( 105, 20.0, 9, 2 ) );
	$swap                  = $snaps::snapshot_match( $match, $reserve_lineup, $profile, 'fourball_mp', 'Reserve came in' );
	$out['swap_ok']        = is_array( $swap );
	$out['after_swap']     = array_map( static fn( $r ) => $r['player_id'], $snaps::get_for_match( $match ) );
	$out['removal_audits'] = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$audit} WHERE action = %s AND entity_id = %d", 'handicap.snapshot_remove', $match ) );

	// A second row for the same player is refused by the database itself.
	$lineups_table         = Schema::table( 'match_lineups' );
	$now                   = gmdate( 'Y-m-d H:i:s' );
	$suppress              = $wpdb->suppress_errors( true );
	$dupe                  = $wpdb->insert( $lineups_table, array( 'tenant_id' => 1, 'created_at' => $now, 'updated_at' => $now, 'match_id' => $match, 'team_id' => 1, 'player_id' => 101, 'snapshot_json' => '{}' ) );
	$wpdb->suppress_errors( $suppress );
	$out['duplicate_blocked'] = false === $dupe;
	$lineups             = \CGC\Championship\Infrastructure\Schema::table( 'match_lineups' );
	$wpdb->delete( $lineups, array( 'match_id' => $match ) );

	$out['course_deleted'] = true === $repo::delete_course( $course_id );
	$out['tee_gone']       = null === $repo::get_tee( $tee_id );
	$out['course_gone']    = null === $repo::get_course( $course_id );
	wp_send_json( $out );
} );

// M2: the demo switch is on for the test site, as it is on the real demo site, and rate limits are lifted.
// The demo mode spec turns the wp-config value off (option cgc_test_no_demo_constant) to try the switch on CGC > Settings.
if ( ! defined( 'CGC_DEMO_MODE' ) && ! get_option( 'cgc_test_no_demo_constant' ) ) {
	define( 'CGC_DEMO_MODE', true );
}
// Like a demo site's wp-config.php: the test site allows demo mode (on any host name), unless the spec blocks it.
if ( ! defined( 'CGC_DEMO_ALLOWED' ) ) {
	define( 'CGC_DEMO_ALLOWED', 'blocked' !== get_option( 'cgc_test_no_demo_constant' ) );
}
// Demo mode spec: ?cgc_test_demo=no_constant|blocked|constant sets what wp-config says, and clears the saved switch (&stale=1 leaves it saved as on).
add_action( 'init', function () {
	if ( ! isset( $_GET['cgc_test_demo'] ) || ! current_user_can( 'manage_options' ) ) {
		return;
	}
	$mode = sanitize_key( wp_unslash( $_GET['cgc_test_demo'] ) );
	if ( 'audit' === $mode ) {
		global $wpdb;
		$audit = Schema::table( 'audit_log' );
		wp_send_json( $wpdb->get_results( "SELECT action, actor_user_id, reason FROM {$audit} WHERE action LIKE 'demo_mode.%' ORDER BY id", ARRAY_A ) );
	}
	if ( in_array( $mode, array( 'no_constant', 'blocked' ), true ) ) {
		update_option( 'cgc_test_no_demo_constant', $mode );
	} else {
		delete_option( 'cgc_test_no_demo_constant' );
	}
	if ( class_exists( \CGC\Championship\DemoMode::class ) ) {
		update_option( \CGC\Championship\DemoMode::OPTION, ! empty( $_GET['stale'] ) ? '1' : '0', false );
	}
	wp_send_json( array( 'mode' => $mode ) );
} );
add_filter( 'cgc_rate_limit', static function () {
	return 100000;
} );

// M2: seeds registration funnel data and reads back rows the browser cannot see.
add_action( 'init', function () {
	if ( ! isset( $_GET['cgc_test_m2'] ) || ! current_user_can( 'manage_options' ) || ! class_exists( \CGC\Championship\Infrastructure\TeamRepository::class ) ) {
		return;
	}
	global $wpdb;
	$mode  = sanitize_key( wp_unslash( $_GET['cgc_test_m2'] ) );
	$teams = \CGC\Championship\Infrastructure\TeamRepository::class;
	$out   = array();

	if ( 'seed' === $mode ) {
		$tid     = \CGC\Championship\Infrastructure\TournamentRepository::create( array( 'name' => 'E2E funnel ' . wp_generate_password( 6, false ), 'template_key' => 'e2e_' . wp_generate_password( 8, false ) ) );
		$player  = static function ( $verified ) {
			$uid = random_int( 1000000, 2000000000 );
			return \CGC\Championship\Infrastructure\PlayerRepository::create( $uid, array( 'display_name' => 'Seed ' . $uid, 'gender' => 'male', 'dob' => '1985-01-01', 'verification_status' => $verified ? 'verified' : 'unverified' ) );
		};
		$pay     = static function ( $team_id, $status ) use ( $wpdb ) {
			$now = gmdate( 'Y-m-d H:i:s' );
			$wpdb->insert( $wpdb->prefix . 'cgc_payments', array( 'tenant_id' => 1, 'created_at' => $now, 'updated_at' => $now, 'team_id' => $team_id, 'amount_pence' => 15000, 'currency' => 'GBP', 'provider' => 'mock', 'provider_ref' => 'demo_pi_seed' . $team_id, 'status' => $status ) );
		};
		// stage: 1 started, 2 paid, 3 invited, 4 accepted, 5 verified, 6 approved, 7 grouped, 0 refunded.
		foreach ( array( 1, 2, 3, 4, 5, 6, 7, 0 ) as $stage ) {
			$verified = $stage >= 5;
			$captain  = $player( $verified );
			$team     = $teams::create_team( $tid, $captain, 'Seed stage ' . $stage, 0 );
			if ( $stage >= 2 || 0 === $stage ) {
				$pay( $team, 0 === $stage ? 'refunded' : 'paid' );
				$teams::set_status( $team, 0 === $stage ? 'withdrawn' : 'paid' );
			}
			if ( $stage >= 3 ) {
				$invite = $teams::invite( $team, 'seed-stage-' . $stage . '-' . $tid . '@example.test', 'player2' );
				if ( $stage >= 4 ) {
					$teams::accept( $invite['member_id'], $player( $verified ) );
				}
			}
			if ( $stage >= 6 ) {
				$teams::set_status( $team, 'approved' );
			}
			if ( 7 === $stage ) {
				$wpdb->update( $wpdb->prefix . 'cgc_teams', array( 'group_id' => 1 ), array( 'id' => $team ) );
			}
		}
		$out = array( 'tournament_id' => $tid, 'expected' => array( 'started' => 8, 'paid' => 6, 'partner_invited' => 5, 'partner_accepted' => 4, 'handicap_verified' => 3, 'approved' => 2, 'grouped' => 1 ) );
	} elseif ( 'find' === $mode ) {
		$name  = sanitize_text_field( wp_unslash( $_GET['name'] ?? '' ) );
		$team  = $wpdb->get_row( $wpdb->prepare( "SELECT id, status FROM {$wpdb->prefix}cgc_teams WHERE name = %s ORDER BY id DESC LIMIT 1", $name ), ARRAY_A );
		$pay   = $team ? $wpdb->get_row( $wpdb->prepare( "SELECT id, status, provider, provider_ref, amount_pence, refunded_pence, refund_reason FROM {$wpdb->prefix}cgc_payments WHERE team_id = %d ORDER BY id DESC LIMIT 1", $team['id'] ), ARRAY_A ) : null;
		$count = $team ? (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}cgc_team_members WHERE team_id = %d AND left_at IS NULL AND invite_status = 'accepted'", $team['id'] ) ) : 0;
		$out   = array( 'team' => $team, 'payment' => $pay, 'active_members' => $count );
	} elseif ( 'player' === $mode ) {
		$name = sanitize_text_field( wp_unslash( $_GET['name'] ?? '' ) );
		$out  = $wpdb->get_row( $wpdb->prepare( "SELECT id, guardian_player_id FROM {$wpdb->prefix}cgc_players WHERE display_name = %s ORDER BY id DESC LIMIT 1", $name ), ARRAY_A );
	} elseif ( 'audit' === $mode ) {
		$out = $wpdb->get_results( $wpdb->prepare( "SELECT action, entity_type, entity_id, reason, before_json, after_json FROM {$wpdb->prefix}cgc_audit_log WHERE entity_type = %s AND entity_id = %d ORDER BY id ASC", sanitize_key( wp_unslash( $_GET['entity'] ?? '' ) ), absint( $_GET['id'] ?? 0 ) ), ARRAY_A );
	} elseif ( 'admin_email' === $mode ) {
		$out = array( 'email' => wp_get_current_user()->user_email );
	} elseif ( 'remove_second' === $mode ) {
		$name   = sanitize_text_field( wp_unslash( $_GET['name'] ?? '' ) );
		$team   = $wpdb->get_row( $wpdb->prepare( "SELECT id FROM {$wpdb->prefix}cgc_teams WHERE name = %s ORDER BY id DESC LIMIT 1", $name ), ARRAY_A );
		$member = $team ? (int) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$wpdb->prefix}cgc_team_members WHERE team_id = %d AND role = 'player2' AND left_at IS NULL", $team['id'] ) ) : 0;
		$result = $teams::remove( $member );
		$status = $team ? $wpdb->get_var( $wpdb->prepare( "SELECT status FROM {$wpdb->prefix}cgc_teams WHERE id = %d", $team['id'] ) ) : '';
		$out    = array( 'team_id' => $team ? (int) $team['id'] : 0, 'removed' => true === $result, 'status' => $status );
	} elseif ( 'refund_withdraw_fails' === $mode ) {
		// Makes the statement that frees the team's players fail, then refunds.
		add_filter( 'query', static function ( $sql ) {
			return ( false !== strpos( $sql, 'cgc_team_members' ) && false !== strpos( $sql, 'active_player_id = NULL' ) ) ? 'SELECT * FROM cgc_test_no_such_table' : $sql;
		} );
		$suppress = $wpdb->suppress_errors( true );
		$result   = \CGC\Championship\Infrastructure\PaymentService::refund( absint( $_GET['id'] ?? 0 ), 'Withdraw test' );
		$wpdb->suppress_errors( $suppress );
		$out      = array( 'code' => is_wp_error( $result ) ? $result->get_error_code() : 'refunded' );
	} elseif ( 'refund_nothing_saved' === $mode ) {
		// The save, the audit row and the note of the reference in the claim all fail.
		add_filter( 'query', static function ( $sql ) {
			$bad = ( false !== strpos( $sql, 'cgc_team_members' ) && false !== strpos( $sql, 'active_player_id = NULL' ) )
				|| ( 0 === stripos( ltrim( $sql ), 'INSERT' ) && false !== strpos( $sql, 'cgc_audit_log' ) )
				|| ( 0 === stripos( ltrim( $sql ), 'UPDATE' ) && empty( $_GET['keep_claim'] ) && false !== strpos( $sql, 'cgc_refund_claim_' ) );
			return $bad ? 'SELECT * FROM cgc_test_no_such_table' : $sql;
		} );
		$suppress = $wpdb->suppress_errors( true );
		$result   = \CGC\Championship\Infrastructure\PaymentService::refund( absint( $_GET['id'] ?? 0 ), 'Nothing saved test' );
		$wpdb->suppress_errors( $suppress );
		$out      = array( 'code' => is_wp_error( $result ) ? $result->get_error_code() : 'refunded' );
	} elseif ( 'dup_checkout' === $mode ) {
		// A payment whose team was paid by someone else while the provider took the money. The provider
		// then refuses (refund_fails=1) or accepts the automatic refund.
		$tid     = \CGC\Championship\Infrastructure\TournamentRepository::create( array( 'name' => 'E2E duplicate ' . wp_generate_password( 6, false ), 'template_key' => 'e2e_' . wp_generate_password( 8, false ) ) );
		$player  = static function () {
			$uid = random_int( 1000000, 2000000000 );
			return \CGC\Championship\Infrastructure\PlayerRepository::create( $uid, array( 'display_name' => 'Dup ' . $uid, 'gender' => 'male', 'dob' => '1985-01-01', 'verification_status' => 'verified' ) );
		};
		$captain = $player();
		$team    = $teams::create_team( $tid, $captain, 'Dup checkout ' . $tid, 0 );
		$invite  = $teams::invite( $team, 'dup-' . $tid . '@example.test', 'player2' );
		$teams::accept( $invite['member_id'], $player() );
		$gateway = new class( $team, ! empty( $_GET['refund_fails'] ) ) implements \CGC\Championship\Domain\Payment\PaymentGateway {
			public function __construct( private int $team, private bool $fail ) {}
			public function createCheckout( int $team_id, int $amount_pence, string $currency ): \CGC\Championship\Domain\Payment\GatewayResult {
				\CGC\Championship\Infrastructure\TeamRepository::set_status( $this->team, 'paid' );
				return new \CGC\Championship\Domain\Payment\GatewayResult( \CGC\Championship\Domain\Payment\GatewayResult::PAID, 'demo_pi_dup' . $this->team, '' );
			}
			public function refund( string $provider_ref, int $amount_pence, string $reason ): \CGC\Championship\Domain\Payment\GatewayResult {
				return new \CGC\Championship\Domain\Payment\GatewayResult( $this->fail ? \CGC\Championship\Domain\Payment\GatewayResult::FAILED : \CGC\Championship\Domain\Payment\GatewayResult::REFUNDED, 'demo_re_dup' . $this->team, '' );
			}
			public function handleWebhook( string $raw_body, array $headers ): \CGC\Championship\Domain\Payment\GatewayResult {
				return new \CGC\Championship\Domain\Payment\GatewayResult( \CGC\Championship\Domain\Payment\GatewayResult::FAILED, '', '' );
			}
		};
		$result  = \CGC\Championship\Infrastructure\PaymentService::checkout( $team, $captain, $gateway );
		$pay     = $wpdb->get_row( $wpdb->prepare( "SELECT id, status, refunded_pence FROM {$wpdb->prefix}cgc_payments WHERE team_id = %d ORDER BY id DESC LIMIT 1", $team ), ARRAY_A );
		$out     = array( 'code' => is_wp_error( $result ) ? $result->get_error_code() : 'paid', 'payment' => $pay );
	} elseif ( 'review_r1' === $mode ) {
		// Duplicate payments, a database failure when paying, and approvals that overlap a refund.
		$case     = sanitize_key( wp_unslash( $_GET['case'] ?? '' ) );
		$payments = \CGC\Championship\Infrastructure\PaymentService::class;
		$tid      = \CGC\Championship\Infrastructure\TournamentRepository::create( array( 'name' => 'E2E r1 ' . wp_generate_password( 6, false ), 'template_key' => 'e2e_' . wp_generate_password( 8, false ) ) );
		$player   = static function () {
			$uid = random_int( 1000000, 2000000000 );
			return \CGC\Championship\Infrastructure\PlayerRepository::create( $uid, array( 'display_name' => 'R1 ' . $uid, 'gender' => 'male', 'dob' => '1985-01-01', 'verification_status' => 'verified' ) );
		};
		$captain  = $player();
		$team     = $teams::create_team( $tid, $captain, 'R1 ' . $case . ' ' . $tid, 0 );
		$invite   = $teams::invite( $team, 'r1-' . $tid . '@example.test', 'player2' );
		$teams::accept( $invite['member_id'], $player() );
		$status   = static function () use ( $wpdb, $team ) {
			return $wpdb->get_var( $wpdb->prepare( "SELECT status FROM {$wpdb->prefix}cgc_teams WHERE id = %d", $team ) );
		};
		$active   = static function () use ( $wpdb, $team ) {
			return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}cgc_team_members WHERE team_id = %d AND left_at IS NULL AND invite_status = 'accepted'", $team ) );
		};
		$code     = static function ( $result ) {
			return is_wp_error( $result ) ? $result->get_error_code() : 'ok';
		};
		$withdraw_on = static function ( $needle ) use ( $wpdb, $team ) {
			$done = false;
			add_filter( 'query', static function ( $sql ) use ( &$done, $wpdb, $team, $needle ) {
				if ( ! $done && 0 === stripos( ltrim( $sql ), 'UPDATE' ) && false !== strpos( $sql, 'cgc_teams' ) && false !== strpos( $sql, $needle ) ) {
					$done = true;
					$wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->prefix}cgc_teams SET status = 'withdrawn' WHERE id = %d", $team ) );
				}
				return $sql;
			} );
		};

		// A second request that starts while the first is still being charged: the first payment is pending (as it is
		// when the second request checks the team), and it finishes, paying the team, while the provider is being asked.
		$race_original = 0;
		$start_race    = static function ( int $original_id ) use ( $wpdb, $teams, $team, &$race_original ) {
			$teams::set_status( $team, 'draft' );
			$wpdb->update( $wpdb->prefix . 'cgc_payments', array( 'status' => 'pending' ), array( 'id' => $original_id ) );
			$race_original = $original_id;
		};
		$finish_race   = static function () use ( $wpdb, $teams, $team, &$race_original ) {
			$teams::set_status( $team, 'paid' );
			if ( $race_original ) {
				$wpdb->update( $wpdb->prefix . 'cgc_payments', array( 'status' => 'paid' ), array( 'id' => $race_original ) );
				$race_original = 0;
			}
		};

		// A test provider: charges succeed, refunds succeed or fail, and refund calls are counted.
		$gw = static function ( bool $refund_ok, bool $marks_paid = false ) use ( $team, $finish_race ) {
			return new class( $team, $refund_ok, $marks_paid, $finish_race ) implements \CGC\Championship\Domain\Payment\PaymentGateway {
				public int $refunds = 0;
				public function __construct( private int $team, private bool $ok, private bool $marks_paid, private \Closure $finish_race ) {}
				public function createCheckout( int $team_id, int $amount_pence, string $currency ): \CGC\Championship\Domain\Payment\GatewayResult {
					if ( $this->marks_paid ) {
						( $this->finish_race )();
					}
					return new \CGC\Championship\Domain\Payment\GatewayResult( \CGC\Championship\Domain\Payment\GatewayResult::PAID, 'demo_pi_x' . wp_generate_password( 8, false ), '' );
				}
				public function refund( string $provider_ref, int $amount_pence, string $reason ): \CGC\Championship\Domain\Payment\GatewayResult {
					++$this->refunds;
					return new \CGC\Championship\Domain\Payment\GatewayResult( $this->ok ? \CGC\Championship\Domain\Payment\GatewayResult::REFUNDED : \CGC\Championship\Domain\Payment\GatewayResult::FAILED, 'demo_re_x' . $this->refunds, '' );
				}
				public function handleWebhook( string $raw_body, array $headers ): \CGC\Championship\Domain\Payment\GatewayResult {
					return new \CGC\Championship\Domain\Payment\GatewayResult( \CGC\Championship\Domain\Payment\GatewayResult::FAILED, '', '' );
				}
			};
		};
		$query_fails = static function ( callable $match ) {
			$cb = static function ( $sql ) use ( $match ) {
				return $match( $sql ) ? 'SELECT * FROM cgc_test_no_such_table' : $sql;
			};
			add_filter( 'query', $cb );
			return $cb;
		};

		if ( 'duplicate_refund' === $case || 'auto_refunded' === $case ) {
			$original = $payments::checkout( $team, $captain );
			$start_race( (int) $original['id'] );
			$gateway  = new class( $team, 'duplicate_refund' === $case, $finish_race ) implements \CGC\Championship\Domain\Payment\PaymentGateway {
				public function __construct( private int $team, private bool $fail, private \Closure $finish_race ) {}
				public function createCheckout( int $team_id, int $amount_pence, string $currency ): \CGC\Championship\Domain\Payment\GatewayResult {
					( $this->finish_race )();
					return new \CGC\Championship\Domain\Payment\GatewayResult( \CGC\Championship\Domain\Payment\GatewayResult::PAID, 'demo_pi_dup' . $this->team, '' );
				}
				public function refund( string $provider_ref, int $amount_pence, string $reason ): \CGC\Championship\Domain\Payment\GatewayResult {
					return new \CGC\Championship\Domain\Payment\GatewayResult( $this->fail ? \CGC\Championship\Domain\Payment\GatewayResult::FAILED : \CGC\Championship\Domain\Payment\GatewayResult::REFUNDED, 'demo_re_dup', '' );
				}
				public function handleWebhook( string $raw_body, array $headers ): \CGC\Championship\Domain\Payment\GatewayResult {
					return new \CGC\Championship\Domain\Payment\GatewayResult( \CGC\Championship\Domain\Payment\GatewayResult::FAILED, '', '' );
				}
			};
			$dup      = $payments::checkout( $team, $captain, $gateway );
			$dup_id   = (int) $wpdb->get_var( $wpdb->prepare( "SELECT MAX(id) FROM {$wpdb->prefix}cgc_payments WHERE team_id = %d", $team ) );
			$out      = array( 'original_id' => (int) $original['id'], 'duplicate_id' => $dup_id, 'duplicate_code' => $code( $dup ) );
			if ( 'duplicate_refund' === $case ) {
				$refunded           = $payments::refund( $dup_id, 'Refund the leftover duplicate' );
				$out['refund_code'] = $code( $refunded );
				$out['withdrawn']   = is_array( $refunded ) ? $refunded['team_withdrawn'] : null;
				$audit              = $wpdb->get_var( $wpdb->prepare( "SELECT after_json FROM {$wpdb->prefix}cgc_audit_log WHERE entity_type = 'payment' AND entity_id = %d AND action = 'payment.refund'", $dup_id ) );
				$out['audit_team']  = json_decode( (string) $audit, true )['team']['status'] ?? null;
				$out['duplicate_status'] = $payments::get( $dup_id )['status'];
				$out['original_status']  = $payments::get( (int) $original['id'] )['status'];
			}
			$latest                = $payments::latest_for_team( $team );
			$out['latest_id']      = (int) $latest['id'];
			$out['latest_status']  = $latest['status'];
			$listed                = array_values( array_filter( $teams::list_for_admin( $tid ), static fn ( $row ) => (int) $row['id'] === $team ) );
			$out['listed_payment'] = $listed[0]['payment_status'] ?? null;
			$out['team_status']    = $status();
			$out['active_members'] = $active();
		} elseif ( 'db_fail' === $case ) {
			add_filter( 'query', static function ( $sql ) {
				return ( 0 === stripos( ltrim( $sql ), 'UPDATE' ) && false !== strpos( $sql, 'cgc_teams' ) && false !== strpos( $sql, "'draft'" ) ) ? 'SELECT * FROM cgc_test_no_such_table' : $sql;
			} );
			$suppress = $wpdb->suppress_errors( true );
			$result   = $payments::checkout( $team, $captain );
			$wpdb->suppress_errors( $suppress );
			$pay      = $wpdb->get_row( $wpdb->prepare( "SELECT status FROM {$wpdb->prefix}cgc_payments WHERE team_id = %d ORDER BY id DESC LIMIT 1", $team ), ARRAY_A );
			$out      = array( 'code' => $code( $result ), 'payment_status' => $pay['status'] ?? null, 'team_status' => $status() );
		} elseif ( 'two_payments' === $case ) {
			// Two paid payments on one team. While the first is being refunded, the second is refunded to the end.
			$original = $payments::checkout( $team, $captain );
			$start_race( (int) $original['id'] );
			$payments::checkout( $team, $captain, $gw( false, true ) );
			$dup_id   = (int) $wpdb->get_var( $wpdb->prepare( "SELECT MAX(id) FROM {$wpdb->prefix}cgc_payments WHERE team_id = %d", $team ) );
			$orig_id  = (int) $original['id'];
			$inner    = null;
			$running  = false;
			add_filter( 'query', static function ( $sql ) use ( &$running, &$inner, $orig_id, $dup_id, $payments ) {
				if ( ! $running && false !== strpos( $sql, 'cgc_refund_claim_' . $orig_id ) && 0 === stripos( ltrim( $sql ), 'SELECT' ) ) {
					$running = true;
					$inner   = $payments::refund( $dup_id, 'Refund B' );
				}
				return $sql;
			} );
			$outer = $payments::refund( $orig_id, 'Refund A' );
			$out   = array( 'inner' => $code( $inner ), 'outer' => $code( $outer ), 'team_status' => $status(), 'active_members' => $active() );
		} elseif ( 'stranded' === $case ) {
			// The team update fails after the charge and the provider will not refund: the payment stays paid on a draft team.
			$cb      = $query_fails( static fn ( $sql ) => 0 === stripos( ltrim( $sql ), 'UPDATE' ) && false !== strpos( $sql, 'cgc_teams' ) && false !== strpos( $sql, "'draft'" ) );
			$suppress = $wpdb->suppress_errors( true );
			$result  = $payments::checkout( $team, $captain, $gw( false ) );
			$wpdb->suppress_errors( $suppress );
			remove_filter( 'query', $cb );
			$pay_id  = (int) $wpdb->get_var( $wpdb->prepare( "SELECT MAX(id) FROM {$wpdb->prefix}cgc_payments WHERE team_id = %d", $team ) );
			$out     = array( 'checkout_code' => $code( $result ), 'payment_status' => $payments::get( $pay_id )['status'] );
			$out['refund_code']    = $code( $payments::refund( $pay_id, 'Refund the stranded payment' ) );
			$out['payment_after']  = $payments::get( $pay_id )['status'];
			$out['team_status']    = $status();
			$out['active_members'] = $active();
		} elseif ( 'unmarked' === $case ) {
			// The provider refunds the duplicate but the site cannot mark it. Refunding it later must not ask the provider again.
			$original = $payments::checkout( $team, $captain );
			$start_race( (int) $original['id'] );
			$cb       = $query_fails( static fn ( $sql ) => 0 === stripos( ltrim( $sql ), 'UPDATE' ) && false !== strpos( $sql, 'cgc_payments' ) && false !== strpos( $sql, 'Duplicate payment' ) );
			$suppress = $wpdb->suppress_errors( true );
			$dup      = $payments::checkout( $team, $captain, $gw( true, true ) );
			$wpdb->suppress_errors( $suppress );
			remove_filter( 'query', $cb );
			$dup_id   = (int) $wpdb->get_var( $wpdb->prepare( "SELECT MAX(id) FROM {$wpdb->prefix}cgc_payments WHERE team_id = %d", $team ) );
			$out      = array( 'checkout_code' => $code( $dup ), 'status_before' => $payments::get( $dup_id )['status'] );
			$again    = $gw( true );
			$out['refund_code']      = $code( $payments::refund( $dup_id, 'Finish saving', $again ) );
			$out['provider_refunds'] = $again->refunds;
			$out['status_after']     = $payments::get( $dup_id )['status'];
			$out['team_status']      = $status();
		} elseif ( 'unmarked_retry' === $case ) {
			// The team update fails, the provider gives the charge back, and the site cannot mark that. The captain pays again.
			$cb       = $query_fails( static fn ( $sql ) => 0 === stripos( ltrim( $sql ), 'UPDATE' ) && ( ( false !== strpos( $sql, 'cgc_teams' ) && false !== strpos( $sql, "'draft'" ) ) || ( false !== strpos( $sql, 'cgc_payments' ) && false !== strpos( $sql, 'Duplicate payment' ) ) ) );
			$suppress = $wpdb->suppress_errors( true );
			$first    = $payments::checkout( $team, $captain, $gw( true ) );
			$wpdb->suppress_errors( $suppress );
			remove_filter( 'query', $cb );
			$old_id   = (int) $wpdb->get_var( $wpdb->prepare( "SELECT MAX(id) FROM {$wpdb->prefix}cgc_payments WHERE team_id = %d", $team ) );
			$second   = $payments::checkout( $team, $captain );
			$new_id   = is_array( $second ) ? (int) $second['id'] : 0;
			$out      = array( 'first_code' => $code( $first ), 'old_status' => $payments::get( $old_id )['status'], 'second_code' => $code( $second ), 'team_after_pay' => $status() );
			// The real fee is refunded while the old row is still marked paid: nothing holds money, so the team goes.
			$out['refund_code']    = $code( $payments::refund( $new_id, 'Region cancelled' ) );
			$out['team_status']    = $status();
			$out['active_members'] = $active();
		} elseif ( 'unmarked_original' === $case ) {
			// A real duplicate the provider refunded but the site could not mark; then the real fee is refunded first.
			$original = $payments::checkout( $team, $captain );
			$start_race( (int) $original['id'] );
			$cb       = $query_fails( static fn ( $sql ) => 0 === stripos( ltrim( $sql ), 'UPDATE' ) && false !== strpos( $sql, 'cgc_payments' ) && false !== strpos( $sql, 'Duplicate payment' ) );
			$suppress = $wpdb->suppress_errors( true );
			$dup      = $payments::checkout( $team, $captain, $gw( true, true ) );
			$wpdb->suppress_errors( $suppress );
			remove_filter( 'query', $cb );
			$out      = array( 'checkout_code' => $code( $dup ) );
			$out['refund_code']    = $code( $payments::refund( (int) $original['id'], 'Region cancelled' ) );
			$out['team_status']    = $status();
			$out['active_members'] = $active();
		} elseif ( 'later_status' === $case ) {
			// A team in a later state (grouped and playing) loses its place when its only payment is refunded.
			$paid = $payments::checkout( $team, $captain );
			$teams::set_status( $team, 'active' );
			$out  = array( 'refund_code' => $code( $payments::refund( (int) $paid['id'], 'Region cancelled' ) ), 'team_status' => $status(), 'active_members' => $active() );
		} elseif ( 'unmarked_views' === $case ) {
			// A payment the provider gave back but the site could not mark must not count as paid anywhere.
			$cb       = $query_fails( static fn ( $sql ) => 0 === stripos( ltrim( $sql ), 'UPDATE' ) && ( ( false !== strpos( $sql, 'cgc_teams' ) && false !== strpos( $sql, "'draft'" ) ) || ( false !== strpos( $sql, 'cgc_payments' ) && false !== strpos( $sql, 'Duplicate payment' ) ) ) );
			$suppress = $wpdb->suppress_errors( true );
			$payments::checkout( $team, $captain, $gw( true ) );
			$wpdb->suppress_errors( $suppress );
			remove_filter( 'query', $cb );
			$old_id   = (int) $wpdb->get_var( $wpdb->prepare( "SELECT MAX(id) FROM {$wpdb->prefix}cgc_payments WHERE team_id = %d", $team ) );
			$view     = static function () use ( $payments, $teams, $team, $tid, $wpdb ) {
				$latest = $payments::latest_for_team( $team );
				$listed = array_values( array_filter( $teams::list_for_admin( $tid ), static fn ( $row ) => (int) $row['id'] === $team ) );
				return array( 'latest_id' => (int) $latest['id'], 'latest_status' => $latest['status'], 'listed' => $listed[0]['payment_status'] ?? null, 'funnel_paid' => \CGC\Championship\Infrastructure\FunnelReport::counts( $tid )['paid'] );
			};
			$out      = array( 'old_id' => $old_id, 'only_flagged' => $view() );
			$second   = $payments::checkout( $team, $captain );
			$out['new_id']       = is_array( $second ) ? (int) $second['id'] : 0;
			$out['after_paying'] = $view();
		} elseif ( 'stranded_refund_claim' === $case ) {
			// A payment is left paid on a draft team. An organiser refunds it: the provider gives the money back but the site
			// cannot save that, nor write the audit row, so only the refund claim holds the reference. The captain can pay again.
			$cb      = $query_fails( static fn ( $sql ) => 0 === stripos( ltrim( $sql ), 'UPDATE' ) && false !== strpos( $sql, 'cgc_teams' ) && false !== strpos( $sql, "'draft'" ) );
			$suppress = $wpdb->suppress_errors( true );
			$payments::checkout( $team, $captain, $gw( false ) );
			$wpdb->suppress_errors( $suppress );
			remove_filter( 'query', $cb );
			$pay_id  = (int) $wpdb->get_var( $wpdb->prepare( "SELECT MAX(id) FROM {$wpdb->prefix}cgc_payments WHERE team_id = %d", $team ) );
			$out     = array( 'second_before' => $code( $payments::checkout( $team, $captain ) ) );
			$cb_save = $query_fails( static fn ( $sql ) => ( 0 === stripos( ltrim( $sql ), 'UPDATE' ) && false !== strpos( $sql, 'cgc_payments' ) && false !== strpos( $sql, "'refunded'" ) ) || ( 0 === stripos( ltrim( $sql ), 'INSERT' ) && false !== strpos( $sql, 'cgc_audit_log' ) ) );
			$suppress = $wpdb->suppress_errors( true );
			$out['refund_code'] = $code( $payments::refund( $pay_id, 'Refund the stranded payment', $gw( true ) ) );
			$wpdb->suppress_errors( $suppress );
			remove_filter( 'query', $cb_save );
			$out['payment_status'] = $payments::get( $pay_id )['status'];
			$out['latest_status']  = $payments::latest_for_team( $team )['status'];
			$out['second_after']   = $code( $payments::checkout( $team, $captain ) );
		} elseif ( 'stuck_refund_claim' === $case ) {
			// A stuck charge (taken, not saved, not given back). An organiser refunds it: the provider gives the money back but
			// the site cannot save that, nor write the audit row, so only the refund claim holds the reference.
			$cb_paid  = $query_fails( static fn ( $sql ) => 0 === stripos( ltrim( $sql ), 'UPDATE' ) && false !== strpos( $sql, 'cgc_payments' ) && false !== strpos( $sql, "'paid'" ) );
			$suppress = $wpdb->suppress_errors( true );
			$payments::checkout( $team, $captain, $gw( false ) );
			$wpdb->suppress_errors( $suppress );
			remove_filter( 'query', $cb_paid );
			$pay_id   = (int) $wpdb->get_var( $wpdb->prepare( "SELECT MAX(id) FROM {$wpdb->prefix}cgc_payments WHERE team_id = %d", $team ) );
			$out      = array( 'tid' => $tid, 'pay_id' => $pay_id, 'second_before' => $code( $payments::checkout( $team, $captain ) ) );
			$cb_save  = $query_fails( static fn ( $sql ) => ( 0 === stripos( ltrim( $sql ), 'UPDATE' ) && false !== strpos( $sql, 'cgc_payments' ) && false !== strpos( $sql, "'refunded'" ) ) || ( 0 === stripos( ltrim( $sql ), 'INSERT' ) && false !== strpos( $sql, 'cgc_audit_log' ) ) );
			$suppress = $wpdb->suppress_errors( true );
			$out['refund_code'] = $code( $payments::refund( $pay_id, 'Refund the stuck charge', $gw( true ) ) );
			$wpdb->suppress_errors( $suppress );
			remove_filter( 'query', $cb_save );
			$listed = array_values( array_filter( $payments::list_for_tournament( $tid ), static fn ( $row ) => (int) $row['id'] === $pay_id ) );
			$out['listed_confirmed'] = (int) ( $listed[0]['refund_confirmed'] ?? 0 );
			if ( empty( $_GET['skip_pay'] ) ) {
				$out['second_after'] = $code( $payments::checkout( $team, $captain ) );
			}
		} elseif ( 'charge_half_saved' === $case ) {
			// The paid status saves on the second try but neither the audit row nor the option can be written: the payment
			// is paid on a draft team with no stuck marker, and the team must still be refused a second charge.
			$failed_once = false;
			$cb_paid     = static function ( $sql ) use ( &$failed_once ) {
				if ( ! $failed_once && 0 === stripos( ltrim( $sql ), 'UPDATE' ) && false !== strpos( $sql, 'cgc_payments' ) && false !== strpos( $sql, "'paid'" ) ) {
					$failed_once = true;
					return 'SELECT * FROM cgc_test_no_such_table';
				}
				return $sql;
			};
			add_filter( 'query', $cb_paid );
			$cb_log    = $query_fails( static fn ( $sql ) => 0 === stripos( ltrim( $sql ), 'INSERT' ) && false !== strpos( $sql, 'cgc_audit_log' ) );
			$cb_option = $query_fails( static fn ( $sql ) => 0 === stripos( ltrim( $sql ), 'INSERT' ) && false !== strpos( $sql, 'cgc_stuck_charge_' ) );
			$suppress  = $wpdb->suppress_errors( true );
			$gateway   = $gw( false );
			$result    = $payments::checkout( $team, $captain, $gateway );
			$wpdb->suppress_errors( $suppress );
			remove_filter( 'query', $cb_paid );
			remove_filter( 'query', $cb_log );
			remove_filter( 'query', $cb_option );
			$pay_id    = (int) $wpdb->get_var( $wpdb->prepare( "SELECT MAX(id) FROM {$wpdb->prefix}cgc_payments WHERE team_id = %d", $team ) );
			$out       = array( 'code' => $code( $result ), 'payment_status' => $payments::get( $pay_id )['status'], 'team_status' => $status() );
			$out['second_code']   = $code( $payments::checkout( $team, $captain, $gw( true ) ) );
			$out['payment_count'] = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}cgc_payments WHERE team_id = %d", $team ) );
			$out['holds_money']   = $payments::team_holds_money( $team );
		} elseif ( 'charge_unsaved' === $case || 'charge_unsaved_stuck' === $case || 'charge_unsaved_nolog' === $case ) {
			// The provider takes the money but the site cannot save that the payment is paid.
			$cb       = $query_fails( static fn ( $sql ) => 0 === stripos( ltrim( $sql ), 'UPDATE' ) && false !== strpos( $sql, 'cgc_payments' ) && false !== strpos( $sql, "'paid'" ) );
			$cb_log   = 'charge_unsaved_nolog' === $case ? $query_fails( static fn ( $sql ) => 0 === stripos( ltrim( $sql ), 'INSERT' ) && false !== strpos( $sql, 'cgc_audit_log' ) ) : null;
			$suppress = $wpdb->suppress_errors( true );
			$gateway  = $gw( 'charge_unsaved' === $case );
			$result   = $payments::checkout( $team, $captain, $gateway );
			$wpdb->suppress_errors( $suppress );
			remove_filter( 'query', $cb );
			if ( null !== $cb_log ) {
				remove_filter( 'query', $cb_log );
			}
			$pay_id   = (int) $wpdb->get_var( $wpdb->prepare( "SELECT MAX(id) FROM {$wpdb->prefix}cgc_payments WHERE team_id = %d", $team ) );
			$audit    = $wpdb->get_var( $wpdb->prepare( "SELECT after_json FROM {$wpdb->prefix}cgc_audit_log WHERE entity_type = 'payment' AND entity_id = %d AND action IN ( 'payment.charge_not_saved', 'payment.charge_stuck' )", $pay_id ) );
			$out      = array( 'code' => $code( $result ), 'message' => is_wp_error( $result ) ? $result->get_error_message() : '', 'payment_status' => $payments::get( $pay_id )['status'], 'team_status' => $status(), 'provider_refunds' => $gateway->refunds, 'audit_ref' => json_decode( (string) $audit, true )['payment']['provider_ref'] ?? null );
			if ( 'charge_unsaved_nolog' === $case ) {
				// Only the option holds the reference: every screen must still agree the charge is held.
				$listed_team        = array_values( array_filter( $teams::list_for_admin( $tid ), static fn ( $row ) => (int) $row['id'] === $team ) );
				$latest             = $payments::latest_for_team( $team );
				$listed             = array_values( array_filter( $payments::list_for_tournament( $tid ), static fn ( $row ) => (int) $row['id'] === $pay_id ) );
				$out['views']       = array( 'registrations' => $listed_team[0]['payment_status'] ?? null, 'latest' => $latest['status'] ?? null, 'funnel_paid' => \CGC\Championship\Infrastructure\FunnelReport::counts( $tid )['paid'], 'list' => $listed[0]['status'] ?? null, 'latest_ref' => $latest['provider_ref'] ?? null );
				$out['second_code'] = $code( $payments::checkout( $team, $captain ) );
			}
			if ( 'charge_unsaved_stuck' === $case ) {
				$listed_team        = array_values( array_filter( $teams::list_for_admin( $tid ), static fn ( $row ) => (int) $row['id'] === $team ) );
				$latest             = $payments::latest_for_team( $team );
				$out['views']       = array( 'registrations' => $listed_team[0]['payment_status'] ?? null, 'latest' => $latest['status'] ?? null, 'funnel_paid' => \CGC\Championship\Infrastructure\FunnelReport::counts( $tid )['paid'] );
				$out['second_code'] = $code( $payments::checkout( $team, $captain ) );
				$listed             = array_values( array_filter( $payments::list_for_tournament( $tid ), static fn ( $row ) => (int) $row['id'] === $pay_id ) );
				$out['listed']      = array( 'status' => $listed[0]['status'] ?? null, 'ref' => $listed[0]['provider_ref'] ?? null );
				$refund_gw          = $gw( true );
				$out['refund_code'] = $code( $payments::refund( $pay_id, 'Refund the stuck charge', $refund_gw ) );
				$out['refunds']     = $refund_gw->refunds;
				$out['after']       = $payments::get( $pay_id )['status'];
				$out['third_code']  = $code( $payments::checkout( $team, $captain ) );
			}
		} elseif ( 'approve_race' === $case ) {
			$payments::checkout( $team, $captain );
			$withdraw_on( "'approved'" );
			$result = \CGC\Championship\Infrastructure\Registration::approve_team( $team );
			$out    = array( 'code' => $code( $result ), 'team_status' => $status() );
		} elseif ( 'approve_unmarked' === $case ) {
			// The team's only fee was given back by the provider but the site could not mark it: it must not be approved.
			$paid = $payments::checkout( $team, $captain );
			\CGC\Championship\Infrastructure\AuditLogger::log( 'payment.refund_unsaved', 'payment', (int) $paid['id'], 'Provider refunded, site could not save', array(), array() );
			$result = \CGC\Championship\Infrastructure\Registration::approve_team( $team );
			$out    = array( 'code' => $code( $result ), 'message' => is_wp_error( $result ) ? $result->get_error_message() : '', 'team_status' => $status() );
		} elseif ( 'recheck_race' === $case ) {
			$payments::checkout( $team, $captain );
			$teams::set_status( $team, 'approved' );
			$wpdb->update( $wpdb->prefix . 'cgc_players', array( 'verification_status' => 'unverified' ), array( 'id' => $captain ) );
			$withdraw_on( "'paid'" );
			$changed = $teams::recheck_approval( $team );
			$out     = array( 'changed' => $changed, 'team_status' => $status() );
		}
	} elseif ( 'age_claim' === $mode ) {
		// Makes a claim left behind look old, as if the request that made it died long ago.
		$out = array( 'updated' => $wpdb->update( $wpdb->options, array( 'option_value' => 'pending:' . ( time() - 3600 ) ), array( 'option_name' => 'cgc_refund_claim_' . absint( $_GET['id'] ?? 0 ) ) ) );
	} elseif ( 'refund_race' === $mode ) {
		// Refund B has read the payment as paid and found no claim when refund A runs to the end and lets go
		// of its claim. B must then see the payment is refunded and never ask the provider.
		$tid     = \CGC\Championship\Infrastructure\TournamentRepository::create( array( 'name' => 'E2E race ' . wp_generate_password( 6, false ), 'template_key' => 'e2e_' . wp_generate_password( 8, false ) ) );
		$player  = static function () {
			$uid = random_int( 1000000, 2000000000 );
			return \CGC\Championship\Infrastructure\PlayerRepository::create( $uid, array( 'display_name' => 'Race ' . $uid, 'gender' => 'male', 'dob' => '1985-01-01', 'verification_status' => 'verified' ) );
		};
		$captain = $player();
		$team    = $teams::create_team( $tid, $captain, 'Race refund ' . $tid, 0 );
		$invite  = $teams::invite( $team, 'race-' . $tid . '@example.test', 'player2' );
		$teams::accept( $invite['member_id'], $player() );
		$paid    = \CGC\Championship\Infrastructure\PaymentService::checkout( $team, $captain );
		$id      = is_array( $paid ) ? (int) $paid['id'] : 0;
		$counter = new class() implements \CGC\Championship\Domain\Payment\PaymentGateway {
			public int $refunds = 0;
			public function createCheckout( int $team_id, int $amount_pence, string $currency ): \CGC\Championship\Domain\Payment\GatewayResult {
				return new \CGC\Championship\Domain\Payment\GatewayResult( \CGC\Championship\Domain\Payment\GatewayResult::FAILED, '', '' );
			}
			public function refund( string $provider_ref, int $amount_pence, string $reason ): \CGC\Championship\Domain\Payment\GatewayResult {
				++$this->refunds;
				return new \CGC\Championship\Domain\Payment\GatewayResult( \CGC\Championship\Domain\Payment\GatewayResult::REFUNDED, 'demo_re_race' . $this->refunds, '' );
			}
			public function handleWebhook( string $raw_body, array $headers ): \CGC\Championship\Domain\Payment\GatewayResult {
				return new \CGC\Championship\Domain\Payment\GatewayResult( \CGC\Championship\Domain\Payment\GatewayResult::FAILED, '', '' );
			}
		};
		$first   = null;
		$running = false;
		add_filter( 'query', static function ( $sql ) use ( &$running, &$first, $id, $counter ) {
			// B's first look at the claim comes after it read the payment. Refund A runs to the end here.
			if ( ! $running && false !== strpos( $sql, 'cgc_refund_claim_' . $id ) && 0 === stripos( ltrim( $sql ), 'SELECT' ) ) {
				$running = true;
				$first   = \CGC\Championship\Infrastructure\PaymentService::refund( $id, 'Refund A', $counter );
			}
			return $sql;
		} );
		$second  = \CGC\Championship\Infrastructure\PaymentService::refund( $id, 'Refund B', $counter );
		$out     = array(
			'provider_refunds' => $counter->refunds,
			'first'            => is_wp_error( $first ) ? $first->get_error_code() : 'refunded',
			'second'           => is_wp_error( $second ) ? $second->get_error_code() : 'refunded',
			'claim_left'       => (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->options} WHERE option_name = %s", 'cgc_refund_claim_' . $id ) ),
			'audit_rows'       => (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}cgc_audit_log WHERE entity_type = 'payment' AND entity_id = %d AND action = 'payment.refund'", $id ) ),
		);
	} elseif ( 'clear_claim' === $mode ) {
		$out = array( 'deleted' => $wpdb->delete( $wpdb->options, array( 'option_name' => 'cgc_refund_claim_' . absint( $_GET['id'] ?? 0 ) ) ) );
	} elseif ( 'refund_plain' === $mode ) {
		$result = \CGC\Championship\Infrastructure\PaymentService::refund( absint( $_GET['id'] ?? 0 ), 'Retry after failed save' );
		$out    = array( 'code' => is_wp_error( $result ) ? $result->get_error_code() : 'refunded' );
	} elseif ( 'refund_no_reason' === $mode ) {
		$result = \CGC\Championship\Infrastructure\PaymentService::refund( absint( $_GET['id'] ?? 0 ), '   ' );
		$out    = array( 'code' => is_wp_error( $result ) ? $result->get_error_code() : 'refunded' );
	}
	wp_send_json( $out );
} );

// M3: seeds entered teams for the group builder and reads back groups, fixtures and audit rows.
add_action( 'init', function () {
	if ( ! isset( $_GET['cgc_test_m3'] ) || ! current_user_can( 'manage_options' ) || ! class_exists( \CGC\Championship\Infrastructure\GroupService::class ) ) {
		return;
	}
	global $wpdb;
	$p    = $wpdb->prefix . 'cgc_';
	$mode = sanitize_key( wp_unslash( $_GET['cgc_test_m3'] ) );
	$out  = array();

	if ( 'seed' === $mode ) {
		// Teams from earlier specs leave the championship, so only this run's teams are grouped.
		$tid = \CGC\Championship\Infrastructure\TournamentRepository::default_id();
		$wpdb->query( $wpdb->prepare( "UPDATE {$p}teams SET status = 'withdrawn', group_id = NULL, seed = NULL WHERE tournament_id = %d AND status IN ( 'approved', 'active' )", $tid ) );
		// A site used by an earlier run may hold published draws, which lock the groups: start from none.
		foreach ( array( 'matches', 'rounds', 'groups' ) as $table ) {
			$wpdb->query( $wpdb->prepare( "DELETE FROM {$p}{$table} WHERE stage_id IN ( SELECT id FROM {$p}stages WHERE tournament_id = %d )", $tid ) );
		}
		$now = gmdate( 'Y-m-d H:i:s' );
		foreach ( array( 'United Kingdom' => absint( $_GET['uk'] ?? 64 ), 'Ireland' => absint( $_GET['ireland'] ?? 3 ), 'Australia' => absint( $_GET['australia'] ?? 5 ) ) as $country => $count ) {
			$location = (int) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$p}locations WHERE tournament_id = %d AND country = %s ORDER BY id ASC LIMIT 1", $tid, $country ) );
			// An organiser sets each team's region by hand: UK teams South West, Ireland Europe, Australia Rest of World.
			$region_id = (int) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$p}regions WHERE tournament_id = %d AND name = %s", $tid, array( 'United Kingdom' => 'South West', 'Ireland' => 'Europe', 'Australia' => 'Rest of World' )[ $country ] ) );
			for ( $i = 1; $i <= $count; $i++ ) {
				$wpdb->insert( $p . 'teams', array( 'tenant_id' => 1, 'created_at' => $now, 'updated_at' => $now, 'tournament_id' => $tid, 'name' => sprintf( 'E2E %s %02d', $country, $i ), 'captain_player_id' => 0, 'location_id' => $location, 'region_id' => $region_id, 'status' => 'approved', 'route' => 'main' ) );
				// Publishing checks the entry rules: each team has a verified captain and second player.
				$team_id = (int) $wpdb->insert_id;
				foreach ( array( 'captain', 'player2' ) as $role ) {
					$wpdb->insert( $p . 'players', array( 'tenant_id' => 1, 'created_at' => $now, 'updated_at' => $now, 'user_id' => 9000000 + $team_id * 2 + ( 'captain' === $role ? 0 : 1 ), 'display_name' => 'E2E player ' . $team_id . ' ' . $role, 'dob' => '1990-01-01', 'governing_body' => 'WHS', 'handicap_index' => 10, 'verification_status' => 'verified' ) );
					$player_id = (int) $wpdb->insert_id;
					$wpdb->insert( $p . 'team_members', array( 'tenant_id' => 1, 'created_at' => $now, 'updated_at' => $now, 'tournament_id' => $tid, 'team_id' => $team_id, 'player_id' => $player_id, 'active_player_id' => $player_id, 'role' => $role, 'invite_status' => 'accepted', 'joined_at' => $now ) );
				}
			}
		}
		$out = array( 'tournament_id' => $tid );
	} elseif ( 'structure' === $mode ) {
		$tid    = \CGC\Championship\Infrastructure\TournamentRepository::default_id();
		$out    = array(
			'stages'  => $wpdb->get_results( $wpdb->prepare( "SELECT seq, type, starts_at, ends_at FROM {$p}stages WHERE tournament_id = %d ORDER BY seq ASC", $tid ), ARRAY_A ),
			'regions' => $wpdb->get_results( $wpdb->prepare( "SELECT r.name, r.kind, c.name AS venue, v.event_date FROM {$p}regions r LEFT JOIN {$p}venues v ON v.id = r.regional_final_venue_id LEFT JOIN {$p}courses c ON c.id = v.course_id WHERE r.tournament_id = %d ORDER BY r.id ASC", $tid ), ARRAY_A ),
			'db_version' => get_option( 'cgc_db_version' ),
		);
	} elseif ( 'group' === $mode ) {
		$gid     = absint( $_GET['id'] ?? 0 );
		$group   = $wpdb->get_row( $wpdb->prepare( "SELECT id, name, draw_seed, draw_published_at, seeding_method, bye_policy, bracket_size FROM {$p}groups WHERE id = %d", $gid ), ARRAY_A );
		$counts  = $wpdb->get_results( $wpdb->prepare( "SELECT bracket, COUNT(*) AS n FROM {$p}matches WHERE group_id = %d GROUP BY bracket", $gid ), ARRAY_A );
		$seeds   = $wpdb->get_results( $wpdb->prepare( "SELECT id, seed FROM {$p}teams WHERE group_id = %d AND status IN ( 'approved', 'active' ) ORDER BY seed ASC", $gid ), ARRAY_A );
		$slot_of = static function ( $seed ) use ( $wpdb, $p, $gid, $seeds ) {
			$team = 0;
			foreach ( $seeds as $row ) {
				if ( (int) $row['seed'] === $seed ) {
					$team = (int) $row['id'];
				}
			}
			return (int) $wpdb->get_var( $wpdb->prepare( "SELECT slot FROM {$p}matches WHERE group_id = %d AND bracket = 'main' AND round_no = 1 AND ( team_a_id = %d OR team_b_id = %d )", $gid, $team, $team ) );
		};
		$byes    = $wpdb->get_results( $wpdb->prepare( "SELECT team_a_id, status, winner_team_id FROM {$p}matches WHERE group_id = %d AND status = 'bye'", $gid ), ARRAY_A );
		$bye_seed = array();
		foreach ( $byes as $bye ) {
			foreach ( $seeds as $row ) {
				if ( (int) $row['id'] === (int) $bye['team_a_id'] ) {
					$bye_seed[] = (int) $row['seed'];
				}
			}
		}
		sort( $bye_seed );
		$linked  = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$p}matches WHERE group_id = %d AND next_match_id IS NOT NULL", $gid ) );
		$loser   = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$p}matches WHERE group_id = %d AND loser_next_match_id IS NOT NULL", $gid ) );
		$status  = $wpdb->get_results( $wpdb->prepare( "SELECT status, COUNT(*) AS n FROM {$p}matches WHERE group_id = %d GROUP BY status", $gid ), ARRAY_A );
		$out     = array(
			'group'     => $group,
			'counts'    => array_column( $counts, 'n', 'bracket' ),
			'seeds'     => array_map( 'intval', array_column( $seeds, 'seed' ) ),
			'seed1_slot' => $slot_of( 1 ),
			'seed2_slot' => $slot_of( 2 ),
			'bye_seeds' => $bye_seed,
			'linked'    => $linked,
			'loser_linked' => $loser,
			'statuses'  => array_column( $status, 'n', 'status' ),
			'swaps'     => (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$p}audit_log WHERE action = 'draw.swap' AND entity_type = 'group' AND entity_id = %d", $gid ) ),
			'publishes' => (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$p}audit_log WHERE action = 'draw.publish' AND entity_type = 'group' AND entity_id = %d", $gid ) ),
		);
	} elseif ( 'team_group' === $mode ) {
		$out = $wpdb->get_row( $wpdb->prepare( "SELECT id, group_id FROM {$p}teams WHERE name = %s ORDER BY id DESC LIMIT 1", sanitize_text_field( wp_unslash( $_GET['name'] ?? '' ) ) ), ARRAY_A );
		$out['moves'] = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$p}audit_log WHERE action = 'group.move_team' AND entity_type = 'team' AND entity_id = %d", $out['id'] ?? 0 ) );
	} elseif ( 'add_teams' === $mode ) {
		// Late entries: entered UK teams that are in no group, each with a verified captain and second player.
		$tid      = \CGC\Championship\Infrastructure\TournamentRepository::default_id();
		$now      = gmdate( 'Y-m-d H:i:s' );
		$location = (int) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$p}locations WHERE tournament_id = %d AND country = 'United Kingdom' ORDER BY id ASC LIMIT 1", $tid ) );
		$region_id = (int) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$p}regions WHERE tournament_id = %d AND name = 'South West'", $tid ) );
		$added    = 0;
		for ( $i = 1; $i <= absint( $_GET['count'] ?? 2 ); $i++ ) {
			$wpdb->insert( $p . 'teams', array( 'tenant_id' => 1, 'created_at' => $now, 'updated_at' => $now, 'tournament_id' => $tid, 'name' => sprintf( 'E2E Late %02d', $i ), 'captain_player_id' => 0, 'location_id' => $location, 'region_id' => empty( $_GET['noregion'] ) ? $region_id : null, 'status' => 'approved', 'route' => 'main' ) );
			$team_id = (int) $wpdb->insert_id;
			foreach ( array( 'captain', 'player2' ) as $role ) {
				$wpdb->insert( $p . 'players', array( 'tenant_id' => 1, 'created_at' => $now, 'updated_at' => $now, 'user_id' => 9500000 + $team_id * 2 + ( 'captain' === $role ? 0 : 1 ), 'display_name' => 'E2E late ' . $team_id . ' ' . $role, 'dob' => '1990-01-01', 'governing_body' => 'WHS', 'handicap_index' => 10, 'verification_status' => 'verified' ) );
				$player_id = (int) $wpdb->insert_id;
				$wpdb->insert( $p . 'team_members', array( 'tenant_id' => 1, 'created_at' => $now, 'updated_at' => $now, 'tournament_id' => $tid, 'team_id' => $team_id, 'player_id' => $player_id, 'active_player_id' => $player_id, 'role' => $role, 'invite_status' => 'accepted', 'joined_at' => $now ) );
			}
			++$added;
		}
		$out = array( 'added' => $added );
	} elseif ( 'withdraw_first' === $mode ) {
		// Withdraws team A of the first open Round 1 match of a group, the way a refund does, and reads back what became of the fixtures.
		$gid   = absint( $_GET['id'] ?? 0 );
		$match = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$p}matches WHERE group_id = %d AND bracket = 'main' AND round_no = 1 AND status = %s ORDER BY slot ASC LIMIT 1", $gid, sanitize_key( wp_unslash( $_GET['status'] ?? 'open' ) ) ), ARRAY_A );
		\CGC\Championship\Infrastructure\TeamRepository::withdraw( (int) $match['team_a_id'] );
		$resolved = empty( $_GET['raw'] ) ? \CGC\Championship\Infrastructure\DrawService::resolve_withdrawal( (int) $match['team_a_id'] ) : array();
		$after    = $wpdb->get_row( $wpdb->prepare( "SELECT status, winner_team_id, loser_team_id, result_method FROM {$p}matches WHERE id = %d", $match['id'] ), ARRAY_A );
		$next     = $wpdb->get_row( $wpdb->prepare( "SELECT team_a_id, team_b_id, status FROM {$p}matches WHERE id = %d", $match['next_match_id'] ), ARRAY_A );
		$out      = array(
			'resolved' => is_wp_error( $resolved ) ? $resolved->get_error_code() : $resolved,
			'before'   => array( 'team_a_id' => $match['team_a_id'], 'team_b_id' => $match['team_b_id'] ),
			'after'    => $after,
			'next'     => $next,
			'audit'    => (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$p}audit_log WHERE action = 'draw.withdrawal' AND entity_type = 'team' AND entity_id = %d", $match['team_a_id'] ) ),
		);
	}
	wp_send_json( $out );
} );

// M4: seeds a small published group (matches 1 to 10 plus one with real player accounts) and reads back what the
// scheduling services did. The demo clock (cgc_demo_now) is set by the spec, so every time here is a fixed 2027 date.
add_action( 'init', function () {
	if ( ! isset( $_GET['cgc_test_m4'] ) || ! current_user_can( 'manage_options' ) || ! class_exists( \CGC\Championship\Jobs\MatchJobs::class ) ) {
		return;
	}
	global $wpdb;
	$p    = $wpdb->prefix . 'cgc_';
	$mode = sanitize_key( wp_unslash( $_GET['cgc_test_m4'] ) );
	$out  = array();
	$now  = '2027-04-20 09:00:00';
	$ids  = static function ( $sql ) use ( $wpdb ) {
		return array_map( 'intval', (array) $wpdb->get_col( $sql ) );
	};
	$clean = static function () use ( $wpdb, $p, $ids ) {
		$groups  = $ids( "SELECT id FROM {$p}groups WHERE name = 'M4 group'" );
		$teams   = $ids( "SELECT id FROM {$p}teams WHERE name LIKE 'M4 %'" );
		$matches = $groups ? $ids( "SELECT id FROM {$p}matches WHERE group_id IN (" . implode( ',', $groups ) . ')' ) : array();
		$in      = static function ( $list ) {
			return $list ? implode( ',', $list ) : '0';
		};
		$threads = $matches ? $ids( "SELECT id FROM {$p}threads WHERE context_type = 'match' AND context_id IN (" . $in( $matches ) . ')' ) : array();
		$wpdb->query( "DELETE FROM {$p}messages WHERE thread_id IN (" . $in( $threads ) . ')' );
		$wpdb->query( "DELETE FROM {$p}thread_participants WHERE thread_id IN (" . $in( $threads ) . ')' );
		$wpdb->query( "DELETE FROM {$p}threads WHERE id IN (" . $in( $threads ) . ')' );
		foreach ( array( 'match_events', 'match_proposals' ) as $table ) {
			$wpdb->query( "DELETE FROM {$p}{$table} WHERE match_id IN (" . $in( $matches ) . ')' );
		}
		$wpdb->query( "DELETE FROM {$p}matches WHERE id IN (" . $in( $matches ) . ')' );
		$wpdb->query( "DELETE FROM {$p}rounds WHERE group_id IN (" . $in( $groups ) . ')' );
		$wpdb->query( "DELETE FROM {$p}groups WHERE id IN (" . $in( $groups ) . ')' );
		$players = $ids( "SELECT player_id FROM {$p}team_members WHERE team_id IN (" . $in( $teams ) . ')' );
		$users   = $players ? $ids( "SELECT user_id FROM {$p}players WHERE id IN (" . $in( $players ) . ') AND user_id < 9000000' ) : array();
		$wpdb->query( "DELETE FROM {$p}team_members WHERE team_id IN (" . $in( $teams ) . ')' );
		$wpdb->query( "DELETE FROM {$p}players WHERE id IN (" . $in( $players ) . ')' );
		$wpdb->query( "DELETE FROM {$p}teams WHERE id IN (" . $in( $teams ) . ')' );
		$wpdb->query( "DELETE FROM {$p}notifications WHERE payload_json LIKE '%M4-%'" );
		require_once ABSPATH . 'wp-admin/includes/user.php';
		foreach ( $users as $user_id ) {
			wp_delete_user( $user_id );
		}
	};

	if ( 'clean' === $mode ) {
		$clean();
		delete_option( 'cgc_demo_now' );
		$out = array( 'cleaned' => true );
	} elseif ( 'clock' === $mode ) {
		update_option( 'cgc_demo_now', sanitize_text_field( wp_unslash( $_GET['now'] ?? '' ) ) );
		$out = array( 'now' => \CGC\Championship\Clock::mysql() );
	} elseif ( 'seed' === $mode ) {
		$clean();
		$tid      = \CGC\Championship\Infrastructure\TournamentRepository::default_id();
		$stage    = (int) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$p}stages WHERE tournament_id = %d AND type = 'group_ko' ORDER BY seq ASC LIMIT 1", $tid ) );
		$region   = (int) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$p}regions WHERE tournament_id = %d ORDER BY id ASC LIMIT 1", $tid ) );
		$location = (int) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$p}locations WHERE tournament_id = %d AND country = 'United Kingdom' ORDER BY id ASC LIMIT 1", $tid ) );
		$base     = array( 'tenant_id' => 1, 'created_at' => $now, 'updated_at' => $now );
		$wpdb->insert( $p . 'groups', $base + array( 'stage_id' => $stage, 'region_id' => $region, 'name' => 'M4 group', 'target_size' => 16, 'bracket_size' => 16, 'seeding_method' => 'random', 'bye_policy' => 'exact_size', 'draw_seed' => 'm4', 'draw_published_at' => $now ) );
		$gid = (int) $wpdb->insert_id;
		foreach ( array( 1 => array( '2027-04-26 00:00:00', '2027-05-23 23:59:00' ), 2 => array( '2027-05-24 00:00:00', '2027-06-20 23:59:00' ) ) as $round => $window ) {
			$wpdb->insert( $p . 'rounds', $base + array( 'stage_id' => $stage, 'group_id' => $gid, 'bracket' => 'main', 'round_no' => $round, 'opens_at' => $window[0], 'closes_at' => $window[1] ) );
		}
		$make_team = static function ( $name, $real ) use ( $wpdb, $p, $base, $tid, $gid, $location ) {
			$wpdb->insert( $p . 'teams', $base + array( 'tournament_id' => $tid, 'name' => $name, 'captain_player_id' => 0, 'location_id' => $location, 'group_id' => $gid, 'status' => 'approved', 'route' => 'main' ) );
			$team_id = (int) $wpdb->insert_id;
			$out     = array( 'team' => $team_id, 'users' => array() );
			$roles   = $real ? array( 'captain', 'player2', 'reserve', 'reserve' ) : array( 'captain', 'player2' );
			foreach ( $roles as $i => $role ) {
				$user_id = 9100000 + $team_id * 4 + $i;
				$key     = $role . ( 3 === $i ? '2' : '' );
				if ( $real ) {
					$login   = 'm4_' . $team_id . '_' . $key;
					$user_id = wp_insert_user( array( 'user_login' => $login, 'user_pass' => 'M4pass!12345', 'user_email' => $login . '@example.test', 'role' => 'cgc_player' ) );
					$out['logins'][ $key ] = $login;
				}
				$wpdb->insert( $p . 'players', $base + array( 'user_id' => $user_id, 'display_name' => 'M4 ' . $name . ' ' . $role, 'phone' => '07700 900' . str_pad( (string) $team_id, 3, '0', STR_PAD_LEFT ), 'dob' => '1990-01-01', 'governing_body' => 'WHS', 'handicap_index' => 10, 'verification_status' => 'verified' ) );
				$player_id = (int) $wpdb->insert_id;
				$wpdb->insert( $p . 'team_members', $base + array( 'tournament_id' => $tid, 'team_id' => $team_id, 'player_id' => $player_id, 'active_player_id' => $player_id, 'role' => $role, 'invite_status' => 'accepted', 'joined_at' => $now ) );
				$out['users'][ $key ]   = $user_id;
				$out['players'][ $key ] = $player_id;
			}
			return $out;
		};
		$t = array();
		for ( $i = 1; $i <= 14; $i++ ) {
			$t[ $i ] = $make_team( 'M4 t' . $i, false );
		}
		$ui_a = $make_team( 'M4 UI A', true );
		$ui_b = $make_team( 'M4 UI B', true );
		$add  = static function ( $code, $round, $slot, $a, $b, $status, $deadline, $next = null, $next_slot = null ) use ( $wpdb, $p, $base, $gid, $stage ) {
			$wpdb->insert( $p . 'matches', $base + array( 'stage_id' => $stage, 'group_id' => $gid, 'bracket' => 'main', 'round_no' => $round, 'slot' => $slot, 'code' => $code, 'team_a_id' => $a, 'team_b_id' => $b, 'home_team_id' => $a, 'status' => $status, 'deadline_at' => $deadline, 'next_match_id' => $next, 'next_slot' => $next_slot, 'source' => 'admin' ) );
			return (int) $wpdb->insert_id;
		};
		$r1   = '2027-05-23 23:59:00';
		$r2   = '2027-06-20 23:59:00';
		$m3   = $add( 'M4-M3', 2, 1, null, null, 'pending_opponent', $r2 );
		$m6   = $add( 'M4-M6', 2, 2, null, null, 'pending_opponent', $r2 );
		$m    = array(
			'm1'  => $add( 'M4-M1', 1, 1, $t[1]['team'], $t[2]['team'], 'open', $r1, $m3, 1 ),
			'm2'  => $add( 'M4-M2', 1, 2, $t[3]['team'], $t[4]['team'], 'open', $r1, $m3, 2 ),
			'm3'  => $m3,
			'm4'  => $add( 'M4-M4', 1, 3, $t[5]['team'], $t[6]['team'], 'open', $r1, $m6, 1 ),
			'm5'  => $add( 'M4-M5', 1, 4, $t[7]['team'], $t[8]['team'], 'open', $r1, $m6, 2 ),
			'm6'  => $m6,
			'm7'  => $add( 'M4-M7', 1, 5, $t[9]['team'], $t[10]['team'], 'open', $r1 ),
			'm8'  => $add( 'M4-M8', 1, 6, $ui_a['team'], $ui_b['team'], 'open', $r1 ),
			'm9'  => $add( 'M4-M9', 1, 7, $t[11]['team'], $t[12]['team'], 'open', $r1 ),
			'm10' => $add( 'M4-M10', 1, 8, $t[13]['team'], $t[14]['team'], 'open', $r1 ),
		);
		$wpdb->insert( $p . 'courses', $base + array( 'name' => 'M4 Test Course', 'club' => 'M4 Club' ) );
		$out = array( 'group' => $gid, 'matches' => $m, 'teams' => $t, 'ui_a' => $ui_a, 'ui_b' => $ui_b, 'course' => (int) $wpdb->insert_id );
	} elseif ( 'early' === $mode ) {
		// A round 2 match whose two teams are both known while round 1 is still being played.
		$like = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$p}matches WHERE id = %d", absint( $_GET['like'] ?? 0 ) ), ARRAY_A );
		$wpdb->insert( $p . 'matches', array( 'tenant_id' => 1, 'created_at' => $now, 'updated_at' => $now, 'stage_id' => $like['stage_id'], 'group_id' => $like['group_id'], 'bracket' => 'main', 'round_no' => 2, 'slot' => 3, 'code' => 'M4-M11', 'team_a_id' => $like['team_a_id'], 'team_b_id' => $like['team_b_id'], 'home_team_id' => $like['team_a_id'], 'status' => 'pending_opponent', 'deadline_at' => '2027-06-20 23:59:00', 'source' => 'admin' ) );
		$out = array( 'id' => (int) $wpdb->insert_id );
		\CGC\Championship\Infrastructure\MatchAdvancer::settle( $out['id'], 1 );
	} elseif ( 'sweep' === $mode ) {
		$out = \CGC\Championship\Jobs\MatchJobs::sweep();
	} elseif ( 'state' === $mode ) {
		$id    = absint( $_GET['id'] ?? 0 );
		$match = $wpdb->get_row( $wpdb->prepare( "SELECT id, status, team_a_id, team_b_id, home_team_id, winner_team_id, loser_team_id, result_method, scheduled_at, deadline_at, course_id FROM {$p}matches WHERE id = %d", $id ), ARRAY_A );
		$out   = array(
			'match'     => $match,
			'events'    => array_column( (array) $wpdb->get_results( $wpdb->prepare( "SELECT kind, payload_json FROM {$p}match_events WHERE match_id = %d ORDER BY id ASC", $id ), ARRAY_A ), 'kind' ),
			'event_data' => $wpdb->get_results( $wpdb->prepare( "SELECT kind, payload_json FROM {$p}match_events WHERE match_id = %d ORDER BY id ASC", $id ), ARRAY_A ),
			'proposals' => array_column( (array) $wpdb->get_results( $wpdb->prepare( "SELECT status FROM {$p}match_proposals WHERE match_id = %d ORDER BY id ASC", $id ), ARRAY_A ), 'status' ),
			'audit'     => array_column( (array) $wpdb->get_results( $wpdb->prepare( "SELECT action FROM {$p}audit_log WHERE entity_type = 'match' AND entity_id = %d ORDER BY id ASC", $id ), ARRAY_A ), 'action' ),
			'messages'  => array_map( static function ( $json ) {
				$data = json_decode( $json, true );
				return (string) ( $data['message'] ?? '' );
			}, (array) $wpdb->get_col( "SELECT payload_json FROM {$p}notifications WHERE payload_json LIKE '%\"match_id\":{$id},%' ORDER BY id ASC" ) ),
		);
	} elseif ( 'propose' === $mode ) {
		$result = \CGC\Championship\Infrastructure\ProposalService::propose( absint( $_GET['id'] ?? 0 ), absint( $_GET['user'] ?? 0 ), array_map( 'sanitize_text_field', explode( ',', wp_unslash( $_GET['slots'] ?? '' ) ) ), absint( $_GET['course'] ?? 0 ) );
		$out    = array( 'code' => is_wp_error( $result ) ? $result->get_error_code() : 'ok', 'message' => is_wp_error( $result ) ? $result->get_error_message() : '' );
	} elseif ( 'svc' === $mode ) {
		$id   = absint( $_GET['id'] ?? 0 );
		$user = absint( $_GET['user'] ?? 0 );
		switch ( sanitize_key( wp_unslash( $_GET['call'] ?? '' ) ) ) {
			case 'accept':
				$result = \CGC\Championship\Infrastructure\ProposalService::accept( $id, $user, absint( $_GET['proposal'] ?? 0 ), absint( $_GET['slot'] ?? 0 ), absint( $_GET['course'] ?? 0 ) );
				break;
			case 'suspend':
				$result = \CGC\Championship\Infrastructure\ScheduleService::suspend( $id, $user, absint( $_GET['hole'] ?? 0 ), sanitize_text_field( wp_unslash( $_GET['score'] ?? '' ) ) );
				break;
			default:
				$result = \CGC\Championship\Infrastructure\ScheduleService::resume( $id, $user );
		}
		$out = is_wp_error( $result ) ? array( 'code' => $result->get_error_code() ) : array( 'code' => 'ok', 'result' => $result );
		if ( 'ok' === $out['code'] && 'accept' === ( $_GET['call'] ?? '' ) ) {
			$out['proposal'] = (int) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$p}match_proposals WHERE match_id = %d ORDER BY id DESC LIMIT 1", $id ) );
		}
	} elseif ( 'proposal_id' === $mode ) {
		$out = array( 'id' => (int) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$p}match_proposals WHERE match_id = %d AND status = 'open' ORDER BY id DESC LIMIT 1", absint( $_GET['id'] ?? 0 ) ) ) );
	} elseif ( 'withdraw' === $mode ) {
		// A team that left (a refund) after proposing dates: the deadline must not reward it.
		\CGC\Championship\Infrastructure\TeamRepository::withdraw( absint( $_GET['team'] ?? 0 ) );
		$out = array( 'withdrawn' => true );
	} elseif ( 'escalate' === $mode ) {
		$out = array( 'steps' => \CGC\Championship\Infrastructure\EscalationService::escalate( absint( $_GET['id'] ?? 0 ) ) );
	} elseif ( 'remind' === $mode ) {
		$out = array( 'sent' => \CGC\Championship\Infrastructure\EscalationService::remind( absint( $_GET['id'] ?? 0 ) ) );
	} elseif ( 'toss' === $mode ) {
		$result = \CGC\Championship\Infrastructure\DeadlineService::coin_toss( absint( $_GET['id'] ?? 0 ), sanitize_key( wp_unslash( $_GET['toss_mode'] ?? '' ) ), isset( $_GET['roll'] ) ? absint( $_GET['roll'] ) : null, sanitize_text_field( wp_unslash( $_GET['play_on'] ?? '' ) ) );
		$out    = is_wp_error( $result ) ? array( 'code' => $result->get_error_code() ) : $result;
	} elseif ( 'lineup' === $mode ) {
		$result = \CGC\Championship\Infrastructure\ScheduleService::set_lineup( absint( $_GET['id'] ?? 0 ), absint( $_GET['user'] ?? 0 ), array_map( 'absint', explode( ',', (string) wp_unslash( $_GET['players'] ?? '' ) ) ) );
		$out    = array( 'code' => is_wp_error( $result ) ? $result->get_error_code() : 'ok', 'message' => is_wp_error( $result ) ? $result->get_error_message() : '' );
	} elseif ( 'setting' === $mode ) {
		$out = array( 'saved' => \CGC\Championship\Settings::set( 'coin_toss_mode', sanitize_key( wp_unslash( $_GET['value'] ?? '' ) ) ), 'now' => \CGC\Championship\Settings::get( 'coin_toss_mode' ) );
	} elseif ( 'chat_state' === $mode ) {
		$id  = absint( $_GET['id'] ?? 0 );
		$thr = (int) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$p}threads WHERE context_type = 'match' AND context_id = %d", $id ) );
		$msgs = (array) $wpdb->get_results( $wpdb->prepare( "SELECT id, body, flagged, hidden FROM {$p}messages WHERE thread_id = %d ORDER BY id ASC", $thr ), ARRAY_A );
		$mids = array_map( 'intval', array_column( $msgs, 'id' ) );
		$out  = array( 'messages' => $msgs, 'audit' => $mids ? array_column( (array) $wpdb->get_results( "SELECT action FROM {$p}audit_log WHERE entity_type = 'message' AND entity_id IN (" . implode( ',', $mids ) . ') ORDER BY id ASC', ARRAY_A ), 'action' ) : array() );
	}
	wp_send_json( $out );
} );
`;

// The plugin folder the test site really loads (the site may link or copy it).
function pluginDir( contentDir ) {
	const installed = path.join( contentDir, 'plugins', SLUG );
	return fs.existsSync( installed ) ? fs.realpathSync( installed ) : ROOT;
}

function ensureComposerPackages( dir ) {
	if ( fs.existsSync( path.join( dir, 'vendor', 'autoload.php' ) ) ) {
		return false;
	}
	execFileSync( 'composer', [ 'install', '--no-dev', '--no-interaction', '--no-progress' ], {
		cwd: dir,
		stdio: 'inherit',
		shell: process.platform === 'win32',
	} );
	return true;
}

async function cyclePlugin( baseURL ) {
	const user = process.env.WP_ADMIN_USER || 'admin';
	const pass = process.env.WP_ADMIN_PASS || 'admin';
	const browser = await chromium.launch();
	try {
		const page = await browser.newPage( { baseURL } );
		await page.goto( '/wp-login.php', { timeout: 60000 } );
		await page.fill( '#user_login', user );
		await page.fill( '#user_pass', pass );
		await page.click( '#wp-submit' );
		await page.waitForURL( /wp-admin/, { timeout: 60000 } );
		await page.goto( '/wp-admin/plugins.php' );
		const off = page.locator( `#deactivate-${ SLUG }` );
		if ( await off.count() ) {
			await off.click();
		}
		await page.locator( `#activate-${ SLUG }` ).click();
		await page.locator( `#deactivate-${ SLUG }` ).waitFor( { timeout: 60000 } );
	} finally {
		await browser.close();
	}
}

module.exports = async ( config ) => {
	const baseURL = config.projects[ 0 ].use.baseURL;
	const local = [ '127.0.0.1', 'localhost' ].includes( new URL( baseURL ).hostname );
	if ( ! local && ! process.env.CGC_WP_CONTENT_DIR ) {
		throw new Error( `${ baseURL } is not a local test site. Set CGC_WP_CONTENT_DIR to that site's wp-content folder.` );
	}
	const contentDir = process.env.CGC_WP_CONTENT_DIR || path.join( ROOT, '.wp-test', 'wp', 'wp-content' );
	if ( ! fs.existsSync( contentDir ) ) {
		throw new Error(
			`The test site's wp-content folder was not found at ${ contentDir }. Start the test site first, or set CGC_WP_CONTENT_DIR.`
		);
	}
	const dir = path.join( contentDir, 'mu-plugins' );
	fs.mkdirSync( dir, { recursive: true } );
	fs.writeFileSync( path.join( dir, 'cgc-test-harness.php' ), MU_PLUGIN );
	// M5 probes live in their own file (tests/e2e/m5-probe.php.txt), copied the same way.
	fs.copyFileSync( path.join( __dirname, 'm5-probe.php.txt' ), path.join( dir, 'cgc-test-harness-m5.php' ) );
	// M6 probes (progression, overrides, bye policy) the same way.
	fs.copyFileSync( path.join( __dirname, 'm6-probe.php.txt' ), path.join( dir, 'cgc-test-harness-m6.php' ) );
	// M8 probes (announcements and notifications) the same way.
	fs.copyFileSync( path.join( __dirname, 'm8-probe.php.txt' ), path.join( dir, 'cgc-test-harness-m8.php' ) );

	// M7 probes (finals, Golden Tickets) the same way.
	fs.copyFileSync( path.join( __dirname, 'm7-probe.php.txt' ), path.join( dir, 'cgc-test-harness-m7.php' ) );
	// M10 probes (demo season, reset, personal data) the same way.
	fs.copyFileSync( path.join( __dirname, 'm10-probe.php.txt' ), path.join( dir, 'cgc-test-harness-m10.php' ) );

	if ( ensureComposerPackages( pluginDir( contentDir ) ) ) {
		await cyclePlugin( baseURL );
	}
};
