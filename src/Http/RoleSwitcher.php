<?php
/**
 * Demo-only role switcher: a bar at the bottom of every page that logs in as a seeded user.
 *
 * It exists only while demo mode is on (see DemoMode: demo mode can only be on at sites that are allowed to run it).
 * Outside demo mode nothing is drawn and the handler refuses.
 *
 * @package CGC\Championship
 */

declare(strict_types=1);

namespace CGC\Championship\Http;

use CGC\Championship\DemoMode;
use CGC\Championship\Infrastructure\PlayerRepository;
use CGC\Championship\Infrastructure\Roles;
use CGC\Championship\Infrastructure\TeamRepository;
use CGC\Championship\Infrastructure\TournamentRepository;
use WP_User;

/**
 * Super Admin, Tournament Admin, Player and Public.
 */
final class RoleSwitcher {

	private const ACTION      = 'cgc_demo_switch';
	private const SEEDED_META = 'cgc_demo_seeded';

	/**
	 * Whether a full-screen page has already shown the bar at its top, so the footer does not print a second one.
	 *
	 * @var bool
	 */
	private static bool $shown = false;

	/**
	 * Hooks the bar and the handler.
	 */
	public static function register(): void {
		add_action( 'wp_footer', array( self::class, 'render' ) );
		add_action( 'admin_footer', array( self::class, 'render' ) );
		add_action( 'wp_enqueue_scripts', array( self::class, 'enqueue' ) );
		add_action( 'admin_enqueue_scripts', array( self::class, 'enqueue' ) );
		add_filter( 'body_class', array( self::class, 'body_class' ) );
		add_action( 'admin_post_' . self::ACTION, array( self::class, 'handle' ) );
		add_action( 'admin_post_nopriv_' . self::ACTION, array( self::class, 'handle' ) );
	}

	/**
	 * The four roles: key => label, role slug (null for a visitor), login.
	 *
	 * @return array<string, array{label: string, role: string|null, login: string, name: string}>
	 */
	public static function roles(): array {
		return array(
			'super'  => array(
				'label' => __( 'Super Admin', 'cgc' ),
				'role'  => Roles::SUPER_ADMIN,
				'login' => 'cgc-demo-super',
				'name'  => 'Demo Super Admin',
			),
			'admin'  => array(
				'label' => __( 'Tournament Admin', 'cgc' ),
				'role'  => Roles::TOURNAMENT_ADMIN,
				'login' => 'cgc-demo-admin',
				'name'  => 'Demo Tournament Admin',
			),
			'player' => array(
				'label' => __( 'Player', 'cgc' ),
				'role'  => Roles::PLAYER,
				'login' => 'cgc-demo-player',
				'name'  => 'Demo Captain',
			),
			'public' => array(
				'label' => __( 'Public site', 'cgc' ),
				'role'  => null,
				'login' => '',
				'name'  => '',
			),
		);
	}

	/**
	 * Which role the signed-in person is acting as.
	 */
	public static function current(): string {
		if ( ! is_user_logged_in() ) {
			return 'public';
		}
		if ( current_user_can( 'cgc_manage_platform' ) ) {
			return 'super';
		}
		if ( current_user_can( 'cgc_manage_tournament' ) ) {
			return 'admin';
		}
		return current_user_can( 'cgc_play' ) ? 'player' : 'public';
	}

	/**
	 * Loads the bar's styles.
	 */
	public static function enqueue(): void {
		if ( DemoMode::enabled() ) {
			FrontViews::enqueue();
			// The bar shows on every wp-admin screen, so it brings the design system with it (its rules only touch bw- classes).
			if ( is_admin() && function_exists( 'blueworx_admin_design_enqueue' ) ) {
				blueworx_admin_design_enqueue();
			}
		}
	}

	/**
	 * Leaves room for the bar at the bottom of a public page.
	 *
	 * @param string[] $classes Body classes.
	 * @return string[]
	 */
	public static function body_class( array $classes ): array {
		if ( DemoMode::enabled() ) {
			$classes[] = 'cgc-has-switcher';
		}
		return $classes;
	}

	/**
	 * The bar for the top of a full-screen page. Returns safe HTML, or nothing outside demo mode.
	 */
	public static function in_page(): string {
		if ( ! DemoMode::enabled() || self::$shown ) {
			return '';
		}
		ob_start();
		self::render();
		self::$shown = true;
		return (string) ob_get_clean();
	}

	/**
	 * Prints the bar.
	 */
	public static function render(): void {
		if ( ! DemoMode::enabled() || self::$shown ) {
			return;
		}
		$current = self::current();
		echo '<nav class="cgc-switcher' . ( is_admin() ? ' cgc-switcher--admin' : '' ) . '" aria-label="' . esc_attr__( 'Demo role switcher', 'cgc' ) . '" data-cgc-switcher><span>' . esc_html__( 'Viewing as', 'cgc' ) . '</span>';
		foreach ( self::roles() as $key => $role ) {
			echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="' . esc_attr( self::ACTION ) . '"><input type="hidden" name="as" value="' . esc_attr( $key ) . '">';
			wp_nonce_field( self::ACTION, '_cgc_nonce', false );
			// In wp-admin the buttons are the design system's small buttons; the public site styles them in cgc-front.css.
			$class = is_admin() ? ' class="bw-btn bw-btn--sm ' . ( $current === $key ? 'bw-btn--primary' : 'bw-btn--secondary' ) . '"' : '';
			echo '<button type="submit"' . $class . ' data-as="' . esc_attr( $key ) . '" aria-pressed="' . ( $current === $key ? 'true' : 'false' ) . '">' . esc_html( $role['label'] ) . '</button></form>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- $class is a fixed string.
		}
		echo '</nav>';
	}

	/**
	 * Signs in as the chosen seeded user and sends them to their home screen.
	 */
	public static function handle(): void {
		check_admin_referer( self::ACTION, '_cgc_nonce' );
		if ( ! DemoMode::enabled() ) {
			wp_die( esc_html__( 'The role switcher only works in demo mode.', 'cgc' ), '', array( 'response' => 403 ) );
		}
		$as    = isset( $_POST['as'] ) ? sanitize_key( wp_unslash( (string) $_POST['as'] ) ) : '';
		$roles = self::roles();
		if ( ! isset( $roles[ $as ] ) ) {
			wp_die( esc_html__( 'Unknown role.', 'cgc' ), '', array( 'response' => 400 ) );
		}
		if ( 'public' === $as ) {
			wp_logout();
			wp_safe_redirect( PublicSite::url( 'landing' ) );
			exit;
		}
		$user = self::seeded_user( $as );
		if ( null === $user ) {
			wp_die( esc_html__( 'The demo user could not be made.', 'cgc' ), '', array( 'response' => 500 ) );
		}
		wp_set_current_user( $user->ID );
		wp_set_auth_cookie( $user->ID, false );
		$to = array(
			'super'  => admin_url( 'admin.php?page=' . PlatformAdmin::TOURNAMENTS ),
			'admin'  => admin_url( 'admin.php?page=' . ControlRoom::OVERVIEW ),
			'player' => Portal::url(),
		);
		wp_safe_redirect( $to[ $as ] );
		exit;
	}

	/**
	 * Whether an account is one of the demo accounts the switcher made. Anyone can sign in to those while demo mode is
	 * on, so they must not make lasting account changes (see PlatformAdmin::invite_refusal()).
	 *
	 * @param int $user_id User.
	 */
	public static function is_demo_account( int $user_id ): bool {
		return $user_id > 0 && '1' === (string) get_user_meta( $user_id, self::SEEDED_META, true );
	}

	/**
	 * The seeded user of a role, made the first time it is needed.
	 *
	 * @param string $key super, admin or player.
	 */
	public static function seeded_user( string $key ): ?WP_User {
		$role = self::roles()[ $key ] ?? null;
		if ( null === $role || null === $role['role'] ) {
			return null;
		}
		$user = get_user_by( 'login', $role['login'] );
		if ( ! $user instanceof WP_User ) {
			$id = wp_insert_user(
				array(
					'user_login'   => $role['login'],
					'user_email'   => $role['login'] . '@example.com',
					'display_name' => $role['name'],
					'user_pass'    => wp_generate_password( 40 ),
					'role'         => $role['role'],
				)
			);
			if ( is_wp_error( $id ) ) {
				return null;
			}
			update_user_meta( $id, self::SEEDED_META, '1' );
			$user = get_user_by( 'id', $id );
		}
		if ( ! $user instanceof WP_User ) {
			return null;
		}
		// An account that merely has the same login (not made here) is never signed in to.
		if ( '1' !== (string) get_user_meta( $user->ID, self::SEEDED_META, true ) ) {
			return null;
		}
		// The seeded account keeps exactly its own role, whatever it was given since.
		if ( array( $role['role'] ) !== array_values( $user->roles ) ) {
			$user->set_role( $role['role'] );
		}
		if ( 'player' === $key ) {
			self::seed_player( $user );
		}
		return $user;
	}

	/**
	 * Gives the demo captain a player profile and a draft team.
	 *
	 * @param WP_User $user The demo player's account.
	 */
	private static function seed_player( WP_User $user ): void {
		$player = PlayerRepository::get_by_user( $user->ID );
		if ( null === $player ) {
			$id     = PlayerRepository::create(
				$user->ID,
				array(
					'display_name'   => $user->display_name,
					'gender'         => 'male',
					'dob'            => '1988-05-17',
					'governing_body' => 'england_golf',
					'handicap_index' => 12.4,
					'rounds_12m'     => 24,
				)
			);
			$player = PlayerRepository::get( $id );
		}
		$tournament = TournamentRepository::default_id();
		if ( null === $player || 0 === $tournament || null !== TeamRepository::for_player( (int) $player['id'], $tournament ) ) {
			return;
		}
		$locations = TournamentRepository::locations( $tournament );
		if ( array() !== $locations ) {
			TeamRepository::create_team( $tournament, (int) $player['id'], 'Demo Birdies', (int) $locations[0]['id'] );
		}
	}
}
