<?php
/**
 * CGC > Settings screen: the demo mode switch.
 *
 * @package CGC\Championship
 */

declare(strict_types=1);

namespace CGC\Championship\Http;

use CGC\Championship\DemoMode;
use CGC\Championship\Infrastructure\AuditLogger;
use CGC\Championship\Infrastructure\Db;
use CGC\Championship\Settings;
use WP_Error;

/**
 * The switch only works where the site allows it, and wp-config.php (CGC_DEMO_MODE) always wins.
 * Every change is audited with the person who made it.
 */
final class SettingsAdmin {

	public const PAGE = 'cgc-settings';

	/**
	 * Hooks the save action.
	 */
	public static function register(): void {
		add_action( 'admin_post_cgc_demo_mode', array( self::class, 'handle_demo_mode' ) );
	}

	/**
	 * Adds the Settings screen to the CGC menu.
	 *
	 * @param string $menu_slug Parent menu slug.
	 */
	public static function add_menu( string $menu_slug ): void {
		Admin::register_screen( (string) add_submenu_page( $menu_slug, __( 'Settings', 'cgc' ), __( 'Settings', 'cgc' ), 'cgc_manage_platform', self::PAGE, array( self::class, 'page_settings' ) ) );
	}

	/**
	 * The Settings screen.
	 */
	public static function page_settings(): void {
		if ( ! current_user_can( 'cgc_manage_platform' ) ) {
			wp_die( esc_html__( 'You do not have permission to see this page.', 'cgc' ), '', array( 'response' => 403 ) );
		}
		$locked  = DemoMode::locked();
		$allowed = DemoMode::allowed();
		$on      = DemoMode::enabled();
		// On a site that is not allowed the switch cannot be turned on, but a saved "on" can be cleared: it would
		// otherwise come back to life the day the site is allowed.
		$stale    = ! $locked && ! $allowed && true === Settings::get( 'demo_mode', false );
		$disabled = $locked || ! $allowed;

		Admin::open( __( 'Settings', 'cgc' ), __( 'Platform switches for this site.', 'cgc' ) );

		echo '<section class="bw-card"><div class="bw-card__head"><div class="bw-card__titles"><h2 class="bw-card__title">' . esc_html__( 'Demo mode', 'cgc' ) . '</h2></div></div><div class="bw-card__body">';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" data-cgc-demo-form><input type="hidden" name="action" value="cgc_demo_mode">';
		wp_nonce_field( 'cgc_demo_mode', '_cgc_nonce' );
		echo '<div class="bw-fncard__row"><div><label class="bw-fncard__name" for="cgc-demo-mode">' . esc_html__( 'Demo mode', 'cgc' ) . '</label>';
		echo '<p class="bw-fncard__desc">' . esc_html__( 'Emails are kept in an outbox instead of being sent, the clock can be moved, and a Wedge result can be simulated.', 'cgc' ) . '</p></div>';
		echo '<label class="bw-switch bw-switch--bare"><input type="checkbox" role="switch" id="cgc-demo-mode" name="demo_mode" value="1"' . checked( $on, true, false ) . disabled( $disabled, true, false ) . '>';
		echo '<span class="bw-switch__track"><span class="bw-switch__thumb"></span></span></label></div>';

		if ( $locked ) {
			echo '<p class="bw-field__help" data-cgc-demo-note="locked">' . esc_html(
				true === $on
					? __( 'Demo mode is set to on in wp-config.php (CGC_DEMO_MODE), so it cannot be changed here.', 'cgc' )
					: __( 'Demo mode is set to off in wp-config.php (CGC_DEMO_MODE), so it cannot be changed here.', 'cgc' )
			) . '</p>';
		} elseif ( ! $allowed ) {
			echo '<p class="bw-field__help" data-cgc-demo-note="not-allowed">' . esc_html__( 'This site is not set up for demo mode, so the switch is off. A developer can allow it in wp-config.php (CGC_DEMO_ALLOWED) or by setting WP_ENVIRONMENT_TYPE to local or development.', 'cgc' ) . '</p>';
		}
		if ( $stale ) {
			echo '<p class="bw-field__help" data-cgc-demo-note="stale">' . esc_html__( 'The saved setting is still on, but it has no effect here. Clear it so it does not come back if this site is allowed later.', 'cgc' ) . '</p>';
			echo '<p><button type="submit" class="bw-btn bw-btn--secondary" data-cgc-demo-clear>' . esc_html__( 'Clear the saved setting', 'cgc' ) . '</button></p>';
		} elseif ( ! $disabled ) {
			echo '<p><button type="submit" class="bw-btn bw-btn--primary">' . esc_html__( 'Save', 'cgc' ) . '</button></p>';
		}
		echo '</form></div></section>';
		Admin::close();
	}

	/**
	 * Turns demo mode on or off.
	 */
	public static function handle_demo_mode(): void {
		check_admin_referer( 'cgc_demo_mode', '_cgc_nonce' );
		if ( ! current_user_can( 'cgc_manage_platform' ) ) {
			wp_die( esc_html__( 'You do not have permission to do that.', 'cgc' ), '', array( 'response' => 403 ) );
		}
		$want = isset( $_POST['demo_mode'] ) && '1' === sanitize_text_field( wp_unslash( (string) $_POST['demo_mode'] ) );
		Admin::back( self::PAGE, self::set_demo_mode( $want ), __( 'Saved.', 'cgc' ) );
	}

	/**
	 * Saves the switch and records who did it.
	 *
	 * @param bool $want The new state.
	 * @return true|WP_Error
	 */
	public static function set_demo_mode( bool $want ): bool|WP_Error {
		if ( DemoMode::locked() ) {
			return new WP_Error( 'cgc_demo_locked', __( 'Demo mode is set in wp-config.php, so it cannot be changed here.', 'cgc' ) );
		}
		if ( $want && ! DemoMode::allowed() ) {
			return new WP_Error( 'cgc_demo_not_allowed', __( 'This site is not set up for demo mode, so it cannot be turned on here.', 'cgc' ) );
		}
		$was = true === Settings::get( 'demo_mode', false );
		if ( $was === $want ) {
			return true;
		}
		// The setting and its audit row are saved in one transaction: another request never sees the new value
		// before it is recorded, and a failure leaves neither behind.
		$engine = Db::options_roll_back_status();
		if ( 'no' === $engine ) {
			return new WP_Error( 'cgc_demo_myisam', __( 'The WordPress options table does not use the InnoDB storage engine, so this switch cannot be saved safely. Ask your host to convert it to InnoDB. Trying again will not help until then.', 'cgc' ) );
		}
		if ( 'unknown' === $engine ) {
			return new WP_Error( 'cgc_demo_db', __( 'The database would not say how the options table is stored, so nothing was changed. Try again.', 'cgc' ) );
		}
		if ( ! Db::begin( array( 'audit_log' ) ) ) {
			return new WP_Error( 'cgc_demo_db', __( 'The database cannot save that safely, so nothing was changed. Try again.', 'cgc' ) );
		}
		$user   = wp_get_current_user();
		$name   = '' !== (string) $user->display_name ? (string) $user->display_name : (string) $user->user_login;
		$logged = AuditLogger::log(
			$want ? 'demo_mode.on' : 'demo_mode.off',
			'settings',
			0,
			/* translators: 1: on or off, 2: user name. */
			sprintf( __( 'Demo mode switched %1$s by %2$s', 'cgc' ), $want ? 'on' : 'off', $name ),
			array( 'demo_mode' => $was ),
			array( 'demo_mode' => $want ),
			1,
			// The real time, not the demo clock: it is when real emails stop or resume.
			gmdate( 'Y-m-d H:i:s' )
		);
		if ( false === $logged ) {
			Db::rollback();
			return new WP_Error( 'cgc_demo_audit', __( 'The change could not be recorded, so it was not made.', 'cgc' ) );
		}
		if ( ! Settings::save_without_cache( 'demo_mode', $want ) ) {
			Db::rollback();
			Settings::forget_cache();
			return new WP_Error( 'cgc_demo_save', __( 'The setting could not be saved (the database failed, or someone else changed the settings at the same moment), so nothing was changed. Try again.', 'cgc' ) );
		}
		$committed = Db::commit();
		// Other requests keep reading the old value until now; from here they read the saved one.
		Settings::forget_cache();
		if ( ! $committed ) {
			return new WP_Error( 'cgc_demo_db', __( 'The database could not save that, so nothing was changed. Try again.', 'cgc' ) );
		}
		return true;
	}
}
