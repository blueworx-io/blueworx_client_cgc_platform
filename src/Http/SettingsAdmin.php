<?php
/**
 * CGC > Settings screen: the demo mode switch.
 *
 * @package CGC\Championship
 */

declare(strict_types=1);

namespace CGC\Championship\Http;

use Blueworx\PageEditor\v1\Editor;
use CGC\Championship\DemoMode;
use CGC\Championship\Infrastructure\AuditLogger;
use CGC\Championship\Infrastructure\Db;
use WP_Error;

/**
 * The CGC > Settings screen is built by the shared BlueWorx page editor (blueworx-page-editor/), which draws the
 * switch, the save bar and the save feedback. This class declares the screen and keeps the audited save behind
 * the editor's write callback.
 *
 * The switch only works where the site allows it, and wp-config.php (CGC_DEMO_MODE) always wins.
 * Every change is audited with the person who made it.
 */
final class SettingsAdmin {

	public const PAGE = 'cgc-settings';

	/**
	 * Why the last save failed, in words for the person who pressed Save. The editor only knows "did not save", so
	 * say_why() puts this in its place on the reply.
	 *
	 * @var string|null
	 */
	private static ?string $failure = null;

	/**
	 * Set by read() when the database would not say whether demo mode is on, so the screen can say so instead of
	 * showing a switch that looks like a confirmed "off".
	 *
	 * @var bool
	 */
	private static bool $unreadable = false;

	/**
	 * Set by read() when this site does not allow demo mode and nothing is saved as on: there is nothing to turn
	 * off and nothing that can be turned on, so the switch is drawn disabled.
	 *
	 * @var bool
	 */
	private static bool $frozen = false;

	/**
	 * The switch value exactly as the browser sent it: true or false, or null when it was missing or not a real
	 * on or off. The editor turns a blank or null value into "off" before write() is called, and that must never
	 * resume real email, so write() trusts only this.
	 *
	 * @var bool|null
	 */
	private static ?bool $asked = null;

	/**
	 * The value this request has just saved and committed, or null. If the read-back after a save fails, this is
	 * what the reply shows: the change is known to be made, so the switch is not left looking "off" (or "on") by
	 * guesswork, and Discard cannot bring back the old value.
	 *
	 * @var bool|null
	 */
	private static ?bool $written = null;

	/**
	 * Declares the Settings screen to the page editor. Runs on plugins_loaded, after the editor library has loaded.
	 *
	 * @param string $menu_slug Slug of the CGC menu the screen is added under.
	 */
	public static function register( string $menu_slug = Admin::SLUG ): void {
		add_filter( 'rest_request_before_callbacks', array( self::class, 'note_request' ), 10, 3 );
		add_filter( 'rest_post_dispatch', array( self::class, 'adjust_reply' ), 10, 3 );
		if ( ! class_exists( Editor::class ) ) {
			return;
		}
		$locked  = DemoMode::locked();
		$allowed = DemoMode::allowed();
		$help    = __( 'Emails are kept in an outbox instead of being sent, the clock can be moved, and a Wedge result can be simulated. The banner and the menu change when the page is next loaded.', 'cgc' );
		if ( $locked ) {
			$help = true === constant( 'CGC_DEMO_MODE' )
				? __( 'Demo mode is set to on in wp-config.php (CGC_DEMO_MODE), so it cannot be changed here.', 'cgc' )
				: __( 'Demo mode is set to off in wp-config.php (CGC_DEMO_MODE), so it cannot be changed here.', 'cgc' );
		} elseif ( ! $allowed ) {
			$help = __( 'This site is not set up for demo mode, so it cannot be turned on here; a saved "on" left over from another site can be turned off. A developer can allow it in wp-config.php (CGC_DEMO_ALLOWED) or by setting WP_ENVIRONMENT_TYPE to local or development.', 'cgc' );
		}
		Editor::register(
			array(
				'slug'       => self::PAGE,
				'parent'     => $menu_slug,
				'title'      => __( 'Settings', 'cgc' ),
				'eyebrow'    => __( 'CGC', 'cgc' ),
				'lede'       => __( 'Platform switches for this site. Nothing changes until you save.', 'cgc' ),
				'store'      => 'option',
				'capability' => 'cgc_manage_platform',
				'read'       => array( self::class, 'read' ),
				'write'      => array( self::class, 'write' ),
				'tabs'       => array(
					array(
						'id'     => 'general',
						'label'  => __( 'Settings', 'cgc' ),
						'panels' => array(
							array(
								'id'      => 'demo',
								'eyebrow' => __( 'Demo', 'cgc' ),
								'title'   => __( 'Demo mode', 'cgc' ),
								'note'    => __( 'For demos and testing only. Never on the live site.', 'cgc' ),
								'fields'  => array(
									array(
										'id'       => 'demo_mode',
										'kind'     => 'toggle',
										'label'    => __( 'Demo mode', 'cgc' ),
										'help'     => $help,
										'readonly' => $locked,
									),
								),
							),
						),
					),
				),
			)
		);
	}

	/**
	 * The editor's read callback: the switch as the screen shows it.
	 *
	 * On a site that is not allowed it shows a saved "on" left over from another site (which has no effect here),
	 * so it can be turned off and does not come back later.
	 *
	 * @param int $id Not used (a settings screen has no record).
	 * @return array{demo_mode: bool}
	 */
	public static function read( int $id = 0 ): array {
		unset( $id );
		self::$unreadable = false;
		self::$frozen     = false;
		if ( ! current_user_can( 'cgc_manage_platform' ) ) {
			return array( 'demo_mode' => false );
		}
		$on = DemoMode::locked() || DemoMode::allowed() ? DemoMode::state() : DemoMode::saved();
		if ( null === $on && null !== self::$written ) {
			$on = self::$written;
		}
		if ( null === $on ) {
			self::$unreadable = true;
			return array( 'demo_mode' => false );
		}
		self::$frozen = ! $on && ! DemoMode::locked() && ! DemoMode::allowed();
		return array( 'demo_mode' => $on );
	}

	/**
	 * The editor's write callback: turns demo mode on or off, audited. True only when the switch is now as asked.
	 * The value used is the one the browser sent (see note_request()), not the cleaned one.
	 *
	 * @param array<string, mixed> $values The cleaned values (not used).
	 * @param int                  $id     Not used (a settings screen has no record).
	 */
	public static function write( array $values, int $id = 0 ): bool {
		unset( $id, $values );
		self::$failure = null;
		self::$written = null;
		if ( ! current_user_can( 'cgc_manage_platform' ) ) {
			self::$failure = __( 'You do not have permission to do that.', 'cgc' );
			return false;
		}
		// Anyone can be the demo Super Admin: turning demo mode off from there would leave them a Super Admin of a real site.
		if ( RoleSwitcher::is_demo_account( get_current_user_id() ) ) {
			self::$asked   = null;
			self::$failure = __( 'A demo account cannot change demo mode. Sign in with your own account.', 'cgc' );
			return false;
		}
		$asked       = self::$asked;
		self::$asked = null;
		if ( null === $asked ) {
			// Never read a missing, blank or null value as "off": that could resume real email without anyone asking.
			self::$failure = __( 'No on or off value was sent for the demo mode switch, so nothing was changed. Reload the page and try again.', 'cgc' );
			return false;
		}
		$result = self::set_demo_mode( $asked );
		if ( is_wp_error( $result ) ) {
			self::$failure = $result->get_error_message();
			return false;
		}
		self::$written = $asked;
		return true;
	}

	/**
	 * Keeps the switch value as the browser sent it, before the editor cleans it.
	 *
	 * @param mixed            $response The response so far (passed on untouched).
	 * @param mixed            $handler  Route handler (not used).
	 * @param \WP_REST_Request $request  The request.
	 * @return mixed
	 */
	public static function note_request( $response, $handler, $request ) {
		unset( $handler );
		self::$asked = null;
		if ( $request instanceof \WP_REST_Request && 'POST' === $request->get_method() && self::is_route( $request->get_route() ) ) {
			self::accept_value( $request->get_param( 'values' ) );
		}
		return $response;
	}

	/**
	 * Whether a REST route is this screen's. WordPress matches routes without regard to capital letters (and with
	 * or without a closing slash), so this does too.
	 *
	 * @param string $route The route, such as /blueworx-page-editor/v1/cgc-settings.
	 */
	public static function is_route( string $route ): bool {
		return 0 === strcasecmp( rtrim( $route, '/' ), '/blueworx-page-editor/v1/' . self::PAGE );
	}

	/**
	 * Accepts the sent values only when they carry a real true or false for the switch.
	 *
	 * @param mixed $values The values as sent.
	 */
	public static function accept_value( mixed $values ): void {
		self::$asked = is_array( $values ) && array_key_exists( 'demo_mode', $values ) && is_bool( $values['demo_mode'] ) ? $values['demo_mode'] : null;
	}

	/**
	 * Adjusts the page editor's replies for this screen.
	 *
	 * On a save that failed it puts the real reason in place of the editor's general "may not have saved" message.
	 * On loading the screen it says so when the database would not say whether demo mode is on (instead of showing
	 * a switch that looks like a confirmed "off"), and draws the switch disabled on a site that does not allow demo
	 * mode and has nothing saved as on.
	 *
	 * @param mixed            $response The REST response.
	 * @param \WP_REST_Server  $server   Server (not used).
	 * @param \WP_REST_Request $request  The request.
	 * @return mixed
	 */
	public static function adjust_reply( $response, $server, $request ) {
		unset( $server );
		if ( ! $response instanceof \WP_REST_Response || ! $request instanceof \WP_REST_Request || ! self::is_route( $request->get_route() ) ) {
			return $response;
		}
		$data = $response->get_data();
		if ( ! is_array( $data ) ) {
			return $response;
		}
		if ( 'GET' === $request->get_method() ) {
			if ( self::$unreadable ) {
				$response->set_data(
					array(
						'schema'  => null,
						'values'  => array(),
						'problem' => __( 'The database would not say whether demo mode is on, so the switch is not shown. Reload the page to try again.', 'cgc' ),
					)
				);
			} elseif ( self::$frozen && isset( $data['schema']['tabs'] ) && is_array( $data['schema']['tabs'] ) ) {
				foreach ( $data['schema']['tabs'] as $t => $tab ) {
					foreach ( $tab['panels'] ?? array() as $p => $panel ) {
						foreach ( $panel['fields'] ?? array() as $f => $field ) {
							if ( 'demo_mode' === ( $field['id'] ?? '' ) ) {
								$data['schema']['tabs'][ $t ]['panels'][ $p ]['fields'][ $f ]['readonly'] = true;
							}
						}
					}
				}
				$response->set_data( $data );
			}
		} elseif ( null !== self::$failure && isset( $data['errors']['_screen'] ) ) {
			$data['errors']['_screen'] = self::$failure;
			$response->set_data( $data );
		}
		return $response;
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
		$was = DemoMode::saved( true );
		if ( null === $was ) {
			// The database would not say what is saved. Not the same as "off": nothing is changed or called saved.
			return new WP_Error( 'cgc_demo_read', __( 'The database would not say whether demo mode is on, so nothing was changed. Try again.', 'cgc' ) );
		}
		if ( $was === $want ) {
			return true;
		}
		// The setting and its audit row are saved in one transaction: another request never sees the new value
		// before it is recorded, and a failure leaves neither behind.
		// The same lock the deadline and result jobs hold while they work: the switch cannot change in the middle of a
		// job, so the clock it reads at the start is the clock it uses to the end. The jobs read the switch again once
		// they hold the lock; this save waits for them, and they wait for it.
		// A database that refuses named locks (a Galera or Percona cluster, say) cannot give it: the save goes ahead
		// without it, as it still saves the switch and its audit row in one transaction. Only a lock that is held
		// by a running job (the database answered, and said no) makes this save wait and then ask to try again.
		$lock = 'cgc_structure_1';
		$held = Db::lock( $lock );
		if ( ! $held && '' === Db::lock_failure() ) {
			return new WP_Error( 'cgc_demo_busy', __( 'Matches are being updated right now, so nothing was changed. Try again in a moment.', 'cgc' ) );
		}
		try {
			return self::save_locked( $want, $was );
		} finally {
			if ( $held ) {
				Db::unlock( $lock );
			}
		}
	}

	/**
	 * The locked part of set_demo_mode(): checks the options table, then saves the switch and its audit row together.
	 *
	 * @param bool $want The new state.
	 * @param bool $was  The state read before the lock was taken.
	 * @return true|WP_Error
	 */
	private static function save_locked( bool $want, bool $was ): bool|WP_Error {
		// Read again now that the lock is held: another admin may have changed it while this one waited.
		$now = DemoMode::saved( true );
		if ( null === $now ) {
			return new WP_Error( 'cgc_demo_read', __( 'The database would not say whether demo mode is on, so nothing was changed. Try again.', 'cgc' ) );
		}
		if ( $now === $want ) {
			return true;
		}
		$was    = $now;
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
		if ( ! DemoMode::save( $want ) ) {
			Db::rollback();
			DemoMode::forget();
			return new WP_Error( 'cgc_demo_save', __( 'The setting could not be saved (the database failed, or someone else changed it at the same moment), so nothing was changed. Try again.', 'cgc' ) );
		}
		$committed = Db::commit();
		// Every request reads the switch from the database (never a shared cache), so from the commit on they all
		// see the new value; Notifier reads it again before each email.
		DemoMode::forget();
		if ( ! $committed ) {
			return new WP_Error( 'cgc_demo_db', __( 'The database could not save that, so nothing was changed. Try again.', 'cgc' ) );
		}
		return true;
	}
}
