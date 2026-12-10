<?php
/**
 * Demo console screen.
 *
 * @package CGC\Championship
 */

declare(strict_types=1);

namespace CGC\Championship\Demo;

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- Demo-only bulk work on the plugin's own tables: seeding, snapshots and reset must read and write them directly, and nothing here is worth caching.

use CGC\Championship\Clock;
use CGC\Championship\DemoMode;
use CGC\Championship\Http\Admin;
use CGC\Championship\Http\Portal;
use CGC\Championship\Http\RoleSwitcher;
use CGC\Championship\Infrastructure\Notifier;
use CGC\Championship\Infrastructure\Schema;
use WP_Error;

/**
 * CGC > Demo console (BUILD_BRIEF section 7): the date slider, the presets, the snapshots, the outbox and the
 * seed and reset buttons. Every button calls the same code as the `wp cgc` commands. The screen exists only in demo
 * mode, and the buttons need the platform capability and a nonce. Demo only.
 */
final class Console {

	public const PAGE   = 'cgc-demo';
	public const ACTION = 'cgc_demo_console';

	/**
	 * First and last day of the slider.
	 */
	private const FIRST = '2027-01-15';
	private const LAST  = '2027-11-26';

	/**
	 * Hooks the form handler.
	 */
	public static function register(): void {
		add_action( 'admin_post_' . self::ACTION, array( self::class, 'handle' ) );
		add_action( 'admin_enqueue_scripts', array( self::class, 'enqueue' ) );
	}

	/**
	 * Adds the screen under the CGC menu, in demo mode only.
	 *
	 * @param string $menu_slug Slug of the parent menu.
	 */
	public static function add_menu( string $menu_slug ): void {
		if ( ! DemoMode::enabled() ) {
			return;
		}
		Admin::register_screen( (string) add_submenu_page( $menu_slug, __( 'Demo console', 'cgc' ), __( 'Demo console', 'cgc' ), 'cgc_manage_platform', self::PAGE, array( self::class, 'page' ) ) );
	}

	/**
	 * Loads the slider script on this screen.
	 *
	 * @param string $hook Hook suffix.
	 */
	public static function enqueue( string $hook ): void {
		if ( false === strpos( $hook, self::PAGE ) ) {
			return;
		}
		wp_enqueue_script( 'cgc-demo-console', plugins_url( 'assets/cgc-demo-console.js', CGC_PLUGIN_FILE ), array(), CGC_VERSION . '.' . (string) filemtime( dirname( CGC_PLUGIN_FILE ) . '/assets/cgc-demo-console.js' ), true );
	}

	/**
	 * A form with one button that runs one console action.
	 *
	 * @param string                $op     Action name.
	 * @param string                $label  Button text.
	 * @param array<string, string> $fields Extra hidden fields.
	 * @param string                $classes Button classes.
	 * @param string                $confirm Question to ask first ('' for none).
	 */
	private static function button( string $op, string $label, array $fields = array(), string $classes = 'bw-btn bw-btn--secondary bw-btn--sm', string $confirm = '' ): string {
		$html  = '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" data-cgc-demo-form' . ( '' === $confirm ? '' : ' data-cgc-confirm="' . esc_attr( $confirm ) . '"' ) . '>';
		$html .= '<input type="hidden" name="action" value="' . esc_attr( self::ACTION ) . '"><input type="hidden" name="op" value="' . esc_attr( $op ) . '">';
		$html .= wp_nonce_field( self::ACTION, '_cgc_nonce', true, false );
		foreach ( $fields as $name => $value ) {
			$html .= '<input type="hidden" name="' . esc_attr( $name ) . '" value="' . esc_attr( $value ) . '">';
		}
		return $html . '<button type="submit" class="' . esc_attr( $classes ) . '">' . esc_html( $label ) . '</button></form> ';
	}

	/**
	 * The screen.
	 */
	public static function page(): void {
		if ( ! current_user_can( 'cgc_manage_platform' ) || ! DemoMode::enabled() ) {
			wp_die( esc_html__( 'You do not have permission to see this page.', 'cgc' ), '', array( 'response' => 403 ) );
		}
		$seeded   = get_option( Seeder::OPTION, array() );
		$seeded   = is_array( $seeded ) ? $seeded : array();
		$now      = Clock::now();
		$snaps    = Snapshots::all();
		$report   = isset( $seeded['seed'] ) ? Report::summary() : array();
		$first    = new \DateTimeImmutable( self::FIRST, new \DateTimeZone( 'UTC' ) );
		$last     = new \DateTimeImmutable( self::LAST, new \DateTimeZone( 'UTC' ) );
		$days     = (int) $first->diff( $last )->format( '%a' );
		$position = max( 0, min( $days, (int) $first->diff( $now )->format( '%r%a' ) ) );

		Admin::open( __( 'Demo console', 'cgc' ), __( 'Move the season to any date, save and restore it, and watch what the plugin sends. Everything shown is made by the plugin\'s own code.', 'cgc' ) );

		echo '<div class="bw-stats" data-cgc-demo-stats>';
		$tiles = array(
			array( __( 'Demo clock', 'cgc' ), $now->format( 'j M Y H:i' ) ),
			array( __( 'Teams', 'cgc' ), isset( $seeded['teams'] ) ? (string) $seeded['teams'] : '0' ),
			array( __( 'Matches', 'cgc' ), isset( $report['matches'] ) ? (string) $report['matches'] : '0' ),
			array( __( 'Snapshots', 'cgc' ), (string) count( $snaps ) ),
		);
		foreach ( $tiles as $tile ) {
			echo '<div class="bw-stat"><span class="bw-stat__label">' . esc_html( $tile[0] ) . '</span><span class="bw-stat__value">' . esc_html( $tile[1] ) . '</span></div>';
		}
		echo '</div>';

		if ( ! isset( $seeded['seed'] ) ) {
			echo '<section class="bw-card"><div class="bw-card__head"><div class="bw-card__titles"><h2 class="bw-card__title">' . esc_html__( 'Make the season', 'cgc' ) . '</h2></div></div><div class="bw-card__body">';
			echo '<p class="bw-field__help">' . esc_html__( 'There is no demo season yet. Seeding makes about 600 teams in 12 groups and takes under a minute. The same seed always makes the same season.', 'cgc' ) . '</p>';
			echo self::button( 'seed', __( 'Seed the season', 'cgc' ), array( 'scale' => 'demo' ), 'bw-btn bw-btn--primary' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Built and escaped in button().
			echo '</div></section>';
			Admin::close();
			return;
		}

		// The date slider and the presets.
		echo '<section class="bw-card"><div class="bw-card__head"><div class="bw-card__titles"><p class="bw-card__eyebrow">' . esc_html__( 'Time travel', 'cgc' ) . '</p><h2 class="bw-card__title">' . esc_html__( 'Jump to a date', 'cgc' ) . '</h2></div></div><div class="bw-card__body">';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" data-cgc-demo-form>';
		echo '<input type="hidden" name="action" value="' . esc_attr( self::ACTION ) . '"><input type="hidden" name="op" value="jump">';
		wp_nonce_field( self::ACTION, '_cgc_nonce' );
		echo '<div class="bw-field"><label class="bw-field__label" for="cgc-demo-slider">' . esc_html__( 'Date', 'cgc' ) . '</label><div class="bw-range"><input type="range" id="cgc-demo-slider" name="day" min="0" max="' . esc_attr( (string) $days ) . '" value="' . esc_attr( (string) $position ) . '" data-first="' . esc_attr( self::FIRST ) . '" data-cgc-slider><span class="bw-range__value" data-cgc-slider-value>' . esc_html( $first->modify( '+' . $position . ' days' )->format( 'j M Y' ) ) . '</span></div>';
		echo '<p class="bw-field__help">' . esc_html__( 'Going forward plays the season on from now. Going back restores the nearest earlier snapshot and plays forward from it.', 'cgc' ) . '</p></div>';
		echo '<button type="submit" class="bw-btn bw-btn--primary">' . esc_html__( 'Go to this date', 'cgc' ) . '</button></form>';
		echo '<p class="bw-field__help" data-cgc-working hidden>' . esc_html__( 'Working. Playing a stretch of the season can take a few minutes the first time. Leave this page open.', 'cgc' ) . '</p></div></section>';

		echo '<section class="bw-card"><div class="bw-card__head"><div class="bw-card__titles"><p class="bw-card__eyebrow">' . esc_html__( 'Time travel', 'cgc' ) . '</p><h2 class="bw-card__title">' . esc_html__( 'Presets', 'cgc' ) . '</h2></div></div><div class="bw-toolbar" data-cgc-presets>';
		foreach ( Presets::all() as $preset ) {
			$label = $preset['label'] . ' (' . gmdate( 'j M', (int) strtotime( $preset['at'] . ' UTC' ) ) . ')';
			echo self::button( 'preset', $label, array( 'preset' => $preset['key'] ), 'bw-btn bw-btn--secondary bw-btn--sm' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Built and escaped in button().
		}
		echo '</div></section>';

		self::snapshots_card( $snaps );
		self::hero_card( $seeded, $report );
		self::report_card( $report );
		self::outbox_card();

		echo '<section class="bw-card"><div class="bw-card__head"><div class="bw-card__titles"><p class="bw-card__eyebrow">' . esc_html__( 'Start again', 'cgc' ) . '</p><h2 class="bw-card__title">' . esc_html__( 'Reset the demo', 'cgc' ) . '</h2></div></div><div class="bw-card__body">';
		echo '<p class="bw-field__help">' . esc_html__( 'Removes every demo team, player, match and message, the demo users and the scheduled jobs, and resets the clock. Snapshot files are kept. Your real WordPress users are left alone.', 'cgc' ) . '</p>';
		echo self::button( 'reset', __( 'Reset the demo', 'cgc' ), array(), 'bw-btn bw-btn--danger', __( 'Remove all demo data?', 'cgc' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Built and escaped in button().
		echo '</div></section>';
		Admin::close();
	}

	/**
	 * Snapshots: list, restore, delete, save, and build one for each preset.
	 *
	 * @param list<array{name: string, clock: string, saved: string, size: int}> $snaps Snapshots.
	 */
	private static function snapshots_card( array $snaps ): void {
		echo '<section class="bw-card bw-card--flush"><div class="bw-card__head"><div class="bw-card__titles"><p class="bw-card__eyebrow">' . esc_html__( 'Snapshots', 'cgc' ) . '</p><h2 class="bw-card__title">' . esc_html__( 'Saved moments', 'cgc' ) . '</h2></div></div><div class="bw-card__body">';
		if ( array() === $snaps ) {
			Admin::empty_state( __( 'No snapshots yet', 'cgc' ), __( 'Save one here, or build one for every preset so jumps are instant.', 'cgc' ) );
		} else {
			echo '<div class="bw-tablescroll"><table class="bw-table" data-cgc-snapshots><thead><tr><th>' . esc_html__( 'Name', 'cgc' ) . '</th><th>' . esc_html__( 'Demo clock', 'cgc' ) . '</th><th>' . esc_html__( 'Size', 'cgc' ) . '</th><th></th></tr></thead><tbody>';
			foreach ( $snaps as $snap ) {
				echo '<tr><td>' . esc_html( $snap['name'] ) . '</td><td>' . esc_html( Admin::date( $snap['clock'] ) ) . '</td><td>' . esc_html( size_format( $snap['size'] ) ) . '</td><td><div class="bw-rowactions">';
				echo self::button( 'restore', __( 'Restore', 'cgc' ), array( 'name' => $snap['name'] ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Built and escaped in button().
				echo self::button( 'delete_snapshot', __( 'Delete', 'cgc' ), array( 'name' => $snap['name'] ), 'bw-btn bw-btn--ghost bw-btn--sm', __( 'Delete this snapshot?', 'cgc' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Built and escaped in button().
				echo '</div></td></tr>';
			}
			echo '</tbody></table></div>';
		}
		echo '<div class="bw-card__body"><form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="bw-toolbar" data-cgc-demo-form><input type="hidden" name="action" value="' . esc_attr( self::ACTION ) . '"><input type="hidden" name="op" value="save">';
		wp_nonce_field( self::ACTION, '_cgc_nonce' );
		echo '<label class="bw-field__label" for="cgc-snap-name">' . esc_html__( 'Name', 'cgc' ) . '</label> <input type="text" id="cgc-snap-name" name="name" class="bw-input bw-input--sm" required pattern="[a-z0-9-]+" placeholder="before-round-3"> <button type="submit" class="bw-btn bw-btn--secondary bw-btn--sm">' . esc_html__( 'Save a snapshot now', 'cgc' ) . '</button></form> ';
		echo self::button( 'build', __( 'Build a snapshot for every preset still to come', 'cgc' ), array(), 'bw-btn bw-btn--secondary bw-btn--sm', __( 'This plays the whole season from the current date and can take 20 minutes or more. Run wp cgc snapshot build-presets instead if you can. Go on?', 'cgc' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Built and escaped in button().
		echo '</div></div></section>';
	}

	/**
	 * The hero team: where it is, and a sign-in as its captain.
	 *
	 * @param array<string, mixed> $seeded Seed details.
	 * @param array<string, mixed> $report Season report.
	 */
	private static function hero_card( array $seeded, array $report ): void {
		unset( $report );
		global $wpdb;

		$hero = is_array( $seeded['hero'] ?? null ) ? $seeded['hero'] : array();
		if ( empty( $hero['team'] ) ) {
			return;
		}
		$matches = (array) $wpdb->get_results( $wpdb->prepare( 'SELECT bracket, round_no, status, winner_team_id FROM ' . Schema::table( 'matches' ) . ' WHERE team_a_id = %d OR team_b_id = %d ORDER BY bracket = \'second_chance\', round_no ASC', (int) $hero['team'], (int) $hero['team'] ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		$team    = (array) $wpdb->get_row( $wpdb->prepare( 'SELECT name, status, route FROM ' . Schema::table( 'teams' ) . ' WHERE id = %d', (int) $hero['team'] ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		echo '<section class="bw-card"><div class="bw-card__head"><div class="bw-card__titles"><p class="bw-card__eyebrow">' . esc_html__( 'The storyline', 'cgc' ) . '</p><h2 class="bw-card__title">' . esc_html( (string) ( $team['name'] ?? Seeder::HERO_TEAM ) ) . '</h2></div></div><div class="bw-card__body" data-cgc-hero>';
		echo '<p class="bw-field__help">' . esc_html__( 'A round-one bye, a loss in round two, a 2nd Chance win, the Regionals penalty, then Vilamoura.', 'cgc' ) . '</p><ul class="bw-activity">';
		foreach ( $matches as $match ) {
			$won  = (int) $match['winner_team_id'] === (int) $hero['team'];
			$text = ( 'main' === $match['bracket'] ? __( 'Main', 'cgc' ) : __( '2nd Chance', 'cgc' ) ) . ' R' . (int) $match['round_no'] . ': ' . ( 'completed' === $match['status'] ? ( $won ? __( 'won', 'cgc' ) : __( 'lost', 'cgc' ) ) : (string) $match['status'] );
			echo '<li>' . esc_html( $text ) . '</li>';
		}
		echo '</ul><p>' . esc_html__( 'Team status:', 'cgc' ) . ' <span class="bw-badge bw-badge--neutral">' . esc_html( (string) ( $team['status'] ?? '' ) ) . '</span></p>';
		echo self::button( 'hero_login', __( 'Sign in as Jordan (captain)', 'cgc' ), array(), 'bw-btn bw-btn--secondary bw-btn--sm' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Built and escaped in button().
		echo '</div></section>';
	}

	/**
	 * Matches by status and the qualifiers of each group.
	 *
	 * @param array<string, mixed> $report Season report.
	 */
	private static function report_card( array $report ): void {
		if ( array() === $report ) {
			return;
		}
		echo '<section class="bw-card bw-card--flush"><div class="bw-card__head"><div class="bw-card__titles"><p class="bw-card__eyebrow">' . esc_html__( 'Season so far', 'cgc' ) . '</p><h2 class="bw-card__title">' . esc_html__( 'Groups and qualifiers', 'cgc' ) . '</h2></div></div><div class="bw-card__body"><div class="bw-tablescroll"><table class="bw-table" data-cgc-groups><thead><tr><th>' . esc_html__( 'Group', 'cgc' ) . '</th><th>' . esc_html__( 'Qualifiers', 'cgc' ) . '</th></tr></thead><tbody>';
		foreach ( (array) $report['groups'] as $group ) {
			echo '<tr><td>' . esc_html( (string) $group['name'] ) . '</td><td>' . esc_html( (string) $group['qualifiers'] ) . '</td></tr>';
		}
		echo '</tbody></table></div></div></section>';
	}

	/**
	 * The latest emails the demo kept instead of sending.
	 */
	private static function outbox_card(): void {
		$rows = Notifier::recent( 10 );
		echo '<section class="bw-card bw-card--flush"><div class="bw-card__head"><div class="bw-card__titles"><p class="bw-card__eyebrow">' . esc_html__( 'Outbox', 'cgc' ) . '</p><h2 class="bw-card__title">' . esc_html__( 'Latest messages', 'cgc' ) . '</h2></div></div><div class="bw-card__body">';
		if ( array() === $rows ) {
			Admin::empty_state( __( 'No messages yet', 'cgc' ), __( 'Nothing is sent in demo mode. Each message is kept here.', 'cgc' ) );
		} else {
			echo '<div class="bw-tablescroll"><table class="bw-table" data-cgc-outbox><thead><tr><th>' . esc_html__( 'To', 'cgc' ) . '</th><th>' . esc_html__( 'Subject', 'cgc' ) . '</th><th>' . esc_html__( 'Date', 'cgc' ) . '</th></tr></thead><tbody>';
			foreach ( $rows as $row ) {
				echo '<tr><td>' . esc_html( (string) $row['to_email'] ) . '</td><td>' . esc_html( (string) $row['subject'] ) . '</td><td>' . esc_html( Admin::date( (string) $row['created_at'] ) ) . '</td></tr>';
			}
			echo '</tbody></table></div>';
		}
		echo '<p class="bw-field__help"><a href="' . esc_url( admin_url( 'admin.php?page=cgc-emails' ) ) . '">' . esc_html__( 'Open the full Email outbox', 'cgc' ) . '</a></p></div></section>';
	}

	/**
	 * Runs one console action.
	 */
	public static function handle(): void {
		check_admin_referer( self::ACTION, '_cgc_nonce' );
		if ( ! current_user_can( 'cgc_manage_platform' ) || ! DemoMode::enabled() ) {
			wp_die( esc_html__( 'You do not have permission to do that.', 'cgc' ), '', array( 'response' => 403 ) );
		}
		// Playing a stretch of the season can take minutes.
		ignore_user_abort( true );
		// phpcs:ignore Squiz.PHP.DiscouragedFunctions.Discouraged
		set_time_limit( 0 );
		wp_raise_memory_limit( 'admin' );

		// The demo Super Admin has no password to sign in again with, and a reset or restore can replace the account.
		$as_demo = RoleSwitcher::is_demo_account( get_current_user_id() );

		$op     = isset( $_POST['op'] ) ? sanitize_key( wp_unslash( (string) $_POST['op'] ) ) : '';
		$name   = isset( $_POST['name'] ) ? sanitize_key( wp_unslash( (string) $_POST['name'] ) ) : '';
		$result = true;
		$done   = __( 'Done.', 'cgc' );
		switch ( $op ) {
			case 'seed':
				$scale  = isset( $_POST['scale'] ) && Layout::SCALE_FULL === sanitize_key( wp_unslash( (string) $_POST['scale'] ) ) ? Layout::SCALE_FULL : Layout::SCALE_DEMO;
				$made   = Seeder::run( 2027, 42, $scale );
				$result = is_wp_error( $made ) ? $made : true;
				$done   = __( 'The season is seeded. The clock is at 15 January 2027.', 'cgc' );
				break;
			case 'jump':
				// The slider sends its own position (days after the first day), so the date never depends on the page's script.
				$moved  = isset( $_POST['day'] ) ? Presets::jump( ( new \DateTimeImmutable( self::FIRST ) )->modify( '+' . absint( $_POST['day'] ) . ' days' )->format( 'Y-m-d' ) ) : new WP_Error( 'cgc_no_date', __( 'Choose a date first.', 'cgc' ) );
				$result = is_wp_error( $moved ) ? $moved : true;
				$done   = __( 'The clock has moved.', 'cgc' );
				break;
			case 'preset':
				$preset = Presets::get( isset( $_POST['preset'] ) ? sanitize_key( wp_unslash( (string) $_POST['preset'] ) ) : '' );
				$moved  = null === $preset ? new WP_Error( 'cgc_no_preset', __( 'That preset does not exist.', 'cgc' ) ) : Presets::jump( $preset['at'] );
				$result = is_wp_error( $moved ) ? $moved : true;
				$done   = null === $preset ? '' : sprintf( /* translators: %s: preset name. */ __( 'The clock is at "%s".', 'cgc' ), $preset['label'] );
				break;
			case 'save':
				$saved  = Snapshots::save( $name );
				$result = is_wp_error( $saved ) ? $saved : true;
				$done   = __( 'Snapshot saved.', 'cgc' );
				break;
			case 'restore':
				$back   = Snapshots::restore( $name );
				$result = is_wp_error( $back ) ? $back : true;
				$done   = __( 'Snapshot restored.', 'cgc' );
				break;
			case 'delete_snapshot':
				Snapshots::delete( $name );
				$done = __( 'Snapshot deleted.', 'cgc' );
				break;
			case 'build':
				$built  = Presets::build_snapshots();
				$result = is_wp_error( $built ) ? $built : true;
				$done   = __( 'A snapshot was saved for every preset from the current date on.', 'cgc' );
				break;
			case 'reset':
				$reset  = Reset::run();
				$result = is_wp_error( $reset ) ? $reset : true;
				$done   = __( 'The demo data is gone and the clock is reset.', 'cgc' );
				break;
			case 'hero_login':
				$seeded = get_option( Seeder::OPTION, array() );
				$player = is_array( $seeded ) && ! empty( $seeded['hero']['captain'] ) ? \CGC\Championship\Infrastructure\PlayerRepository::get( (int) $seeded['hero']['captain'] ) : null;
				if ( null === $player ) {
					$result = new WP_Error( 'cgc_no_hero', __( 'Seed the season first.', 'cgc' ) );
					break;
				}
				wp_set_current_user( (int) $player['user_id'] );
				wp_set_auth_cookie( (int) $player['user_id'], false );
				wp_safe_redirect( Portal::url() );
				exit;
			default:
				$result = new WP_Error( 'cgc_bad_op', __( 'That button is not known.', 'cgc' ) );
		}
		$super = $as_demo ? RoleSwitcher::seeded_user( 'super' ) : null;
		if ( null !== $super ) {
			wp_set_current_user( $super->ID );
			wp_set_auth_cookie( $super->ID, false );
		}
		Admin::back( self::PAGE, $result, $done );
	}
}
