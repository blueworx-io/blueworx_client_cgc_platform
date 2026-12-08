<?php
/**
 * Super Admin screens: Tournaments, Admins and users, Billing (a mock) and Platform settings with the mode switches.
 *
 * @package CGC\Championship
 */

declare(strict_types=1);

namespace CGC\Championship\Http;

// Table names come from Schema::table(), never from input.
// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery

use CGC\Championship\Clock;
use CGC\Championship\DemoMode;
use CGC\Championship\Domain\Payment\Money;
use CGC\Championship\Domain\Presentation\Display;
use CGC\Championship\Infrastructure\AdminScope;
use CGC\Championship\Infrastructure\AuditLogger;
use CGC\Championship\Infrastructure\FinalsService;
use CGC\Championship\Infrastructure\GroupService;
use CGC\Championship\Infrastructure\Notifier;
use CGC\Championship\Infrastructure\PaymentService;
use CGC\Championship\Infrastructure\Roles;
use CGC\Championship\Infrastructure\Schema;
use CGC\Championship\Infrastructure\TournamentRepository;
use CGC\Championship\Settings;
use WP_Error;
use WP_User;
use WP_User_Query;

/**
 * Four screens for the platform owner. All need the cgc_manage_platform capability; every change is audited.
 */
final class PlatformAdmin {

	public const TOURNAMENTS = 'cgc-tournaments';
	public const USERS       = 'cgc-users';
	public const BILLING     = 'cgc-billing';
	public const PLATFORM    = 'cgc-platform';

	private const CAP = 'cgc_manage_platform';

	/**
	 * Hooks the form handlers.
	 */
	public static function register(): void {
		add_action( 'admin_post_cgc_tournament_new', array( self::class, 'handle_new_tournament' ) );
		add_action( 'admin_post_cgc_tournament_status', array( self::class, 'handle_tournament_status' ) );
		add_action( 'admin_post_cgc_admin_invite', array( self::class, 'handle_invite' ) );
		add_action( 'admin_post_cgc_platform_save', array( self::class, 'handle_platform' ) );
	}

	/**
	 * Adds the four screens under the CGC menu.
	 *
	 * @param string $menu_slug Parent menu slug.
	 */
	public static function add_menu( string $menu_slug ): void {
		$screens = array(
			self::TOURNAMENTS => array( __( 'Tournaments', 'cgc' ), 'page_tournaments' ),
			self::USERS       => array( __( 'Admins and users', 'cgc' ), 'page_users' ),
			self::BILLING     => array( __( 'Billing', 'cgc' ), 'page_billing' ),
			self::PLATFORM    => array( __( 'Platform settings', 'cgc' ), 'page_platform' ),
		);
		foreach ( $screens as $slug => $screen ) {
			Admin::register_screen( (string) add_submenu_page( $menu_slug, $screen[0], $screen[0], self::CAP, $slug, array( self::class, $screen[1] ) ) );
		}
	}

	/**
	 * Stops anybody without the platform capability.
	 */
	private static function check(): void {
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( esc_html__( 'You do not have permission to see this page.', 'cgc' ), '', array( 'response' => 403 ) );
		}
	}

	/**
	 * Opens a form that posts to a handler here.
	 *
	 * @param string $action Handler name (also the nonce action).
	 */
	private static function form_open( string $action ): void {
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="' . esc_attr( $action ) . '">';
		wp_nonce_field( $action, '_cgc_nonce' );
	}

	/**
	 * Tournaments: every event on the platform, with the numbers.
	 */
	public static function page_tournaments(): void {
		global $wpdb;

		self::check();
		$all     = TournamentRepository::all();
		$teams   = Schema::table( 'teams' );
		$players = Schema::table( 'players' );
		$pay     = Schema::table( 'payments' );
		$window  = Display::page_window( count( $all ), isset( $_GET['paged'] ) ? absint( $_GET['paged'] ) : 1, 20 ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only paging.
		$holds   = PaymentService::holds_money_sql( 'p' );
		$gmv     = (int) $wpdb->get_var( "SELECT COALESCE( SUM( p.amount_pence ), 0 ) FROM {$pay} p WHERE {$holds}" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name and SQL fragment from the plugin, no input.
		$n_pl    = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$players}" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name from Schema, no input.
		$by      = static fn( string $status ): int => count( array_filter( $all, static fn( array $t ): bool => $status === (string) $t['status'] ) );

		Admin::open( __( 'Tournaments', 'cgc' ), __( 'Every event on the platform, who is in it and how it is doing.', 'cgc' ) );
		echo '<div class="bw-summary" data-cgc-kpis>';
		foreach ( array(
			'live'        => array( __( 'Live', 'cgc' ), (string) $by( 'live' ) ),
			'registering' => array( __( 'Registering', 'cgc' ), (string) $by( 'registering' ) ),
			'players'     => array( __( 'Players', 'cgc' ), number_format_i18n( $n_pl ) ),
			'gmv'         => array( __( 'Entry fees taken', 'cgc' ), Money::format( $gmv ) ),
		) as $key => $cell ) {
			echo '<div class="bw-summary__cell"><span class="bw-summary__label">' . esc_html( $cell[0] ) . '</span><span class="bw-summary__value" data-kpi="' . esc_attr( $key ) . '">' . esc_html( $cell[1] ) . '</span></div>';
		}
		echo '</div>';

		echo '<section class="bw-card bw-card--flush"><div class="bw-card__head"><div class="bw-card__titles"><h2 class="bw-card__title">' . esc_html__( 'Tournaments', 'cgc' ) . '</h2></div></div><div class="bw-card__body"><div class="bw-tablescroll"><table class="bw-table" data-cgc-tournaments><thead><tr><th>' . esc_html__( 'Tournament', 'cgc' ) . '</th><th>' . esc_html__( 'Format', 'cgc' ) . '</th><th>' . esc_html__( 'Entrants', 'cgc' ) . '</th><th>' . esc_html__( 'Status', 'cgc' ) . '</th><th></th></tr></thead><tbody>';
		foreach ( array_slice( $all, $window['offset'], $window['per_page'] ) as $row ) {
			$count     = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$teams} WHERE tournament_id = %d AND status NOT IN ( 'draft', 'withdrawn' )", (int) $row['id'] ) );
			$suspended = 'suspended' === (string) $row['status'];
			echo '<tr data-tournament="' . esc_attr( (string) $row['id'] ) . '"><td><span class="bw-table__primary">' . esc_html( (string) $row['name'] ) . '</span><span class="bw-table__sub">' . esc_html( __( 'Organiser', 'cgc' ) . ': Creator Golf Club' ) . '</span></td><td>' . esc_html__( 'Knockout, regionals and a Grand Final', 'cgc' ) . '</td><td class="bw-table__num">' . esc_html( (string) $count ) . '</td><td><span class="bw-badge ' . ( $suspended ? 'bw-badge--warning' : 'bw-badge--success' ) . '">' . esc_html( ucfirst( (string) $row['status'] ) ) . '</span></td><td class="bw-table__actions">';
			self::form_open( 'cgc_tournament_status' );
			echo '<input type="hidden" name="tournament" value="' . esc_attr( (string) $row['id'] ) . '"><input type="hidden" name="status" value="' . ( $suspended ? 'open' : 'suspended' ) . '"><button type="submit" class="bw-btn bw-btn--secondary bw-btn--sm">' . esc_html( $suspended ? __( 'Open', 'cgc' ) : __( 'Suspend', 'cgc' ) ) . '</button></form></td></tr>';
		}
		echo '</tbody></table></div>';
		ControlRoom::pager( $window, array( 'page' => self::TOURNAMENTS ) );
		echo '</div></section>';

		echo '<section class="bw-card"><div class="bw-card__head"><div class="bw-card__titles"><h2 class="bw-card__title">' . esc_html__( 'New tournament from template', 'cgc' ) . '</h2></div></div><div class="bw-card__body">';
		self::form_open( 'cgc_tournament_new' );
		echo '<div class="bw-fields"><div class="bw-field"><label class="bw-field__label" for="cgc-tn">' . esc_html__( 'Name', 'cgc' ) . '</label><input id="cgc-tn" class="bw-input" type="text" name="name" required maxlength="120" value="CGC Championship 2028"></div>';
		echo '<div class="bw-field"><label class="bw-field__label" for="cgc-ty">' . esc_html__( 'Season', 'cgc' ) . '</label><input id="cgc-ty" class="bw-input" type="number" name="year" required min="2027" max="2100" value="2028"></div>';
		echo '<div class="bw-field"><button type="submit" class="bw-btn bw-btn--primary">' . esc_html__( 'Create from the CGC Championship template', 'cgc' ) . '</button></div></div></form></div></section>';
		Admin::close();
	}

	/**
	 * Makes a tournament from the template.
	 */
	public static function handle_new_tournament(): void {
		check_admin_referer( 'cgc_tournament_new', '_cgc_nonce' );
		self::check();
		$name = isset( $_POST['name'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['name'] ) ) : '';
		$year = isset( $_POST['year'] ) ? absint( $_POST['year'] ) : 0;
		if ( '' === $name || $year < 2027 || $year > 2100 ) {
			Admin::back( self::TOURNAMENTS, new WP_Error( 'cgc_t', __( 'Give the tournament a name and a season from 2027.', 'cgc' ) ), '' );
		}
		$id = TournamentRepository::create_from_template( $name, $year );
		if ( 0 === $id ) {
			Admin::back( self::TOURNAMENTS, new WP_Error( 'cgc_t', __( 'The tournament could not be made. Try again in a minute.', 'cgc' ) ), '' );
		}
		AuditLogger::log( 'tournament.created', 'tournament', $id, $name, null, array( 'template' => TournamentRepository::DEFAULT_TEMPLATE ) );
		Admin::back( self::TOURNAMENTS, true, __( 'Tournament made from the template.', 'cgc' ) );
	}

	/**
	 * Suspends a tournament, or opens it again with the status it had before.
	 */
	public static function handle_tournament_status(): void {
		check_admin_referer( 'cgc_tournament_status', '_cgc_nonce' );
		self::check();
		$id     = isset( $_POST['tournament'] ) ? absint( $_POST['tournament'] ) : 0;
		$want   = isset( $_POST['status'] ) ? sanitize_key( wp_unslash( (string) $_POST['status'] ) ) : '';
		$before = TournamentRepository::get( $id );
		$after  = false;
		if ( null !== $before && TournamentRepository::SUSPENDED === $want ) {
			$after = TournamentRepository::suspend( $id ) ? TournamentRepository::SUSPENDED : false;
		} elseif ( null !== $before && 'open' === $want ) {
			$after = TournamentRepository::reopen( $id );
		}
		if ( null === $before || false === $after ) {
			Admin::back( self::TOURNAMENTS, new WP_Error( 'cgc_t', __( 'That tournament could not be changed. Reload the page: it may have been changed already.', 'cgc' ) ), '' );
		}
		AuditLogger::log( 'tournament.status', 'tournament', $id, TournamentRepository::SUSPENDED === $after ? __( 'Suspended', 'cgc' ) : __( 'Opened', 'cgc' ), array( 'status' => $before['status'] ), array( 'status' => $after ) );
		Admin::back( self::TOURNAMENTS, true, TournamentRepository::SUSPENDED === $after ? __( 'Tournament suspended. Registrations, payments and match changes are refused until it is opened.', 'cgc' ) : __( 'Tournament opened again.', 'cgc' ) );
	}

	/**
	 * Scope choices for an admin: key => label. The scope is enforced on the region-specific actions (AdminScope).
	 *
	 * @return array<string, string>
	 */
	private static function scopes(): array {
		$tournament = TournamentRepository::default_id();
		return AdminScope::choices( $tournament, GroupService::region_ids( $tournament ) );
	}

	/**
	 * Admins and users: who runs the platform and what each can reach.
	 */
	public static function page_users(): void {
		self::check();
		$paged  = isset( $_GET['paged'] ) ? max( 1, absint( $_GET['paged'] ) ) : 1; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only paging.
		$query  = new WP_User_Query(
			array(
				'role__in'    => array( Roles::SUPER_ADMIN, Roles::TOURNAMENT_ADMIN, Roles::GROUP_MANAGER ),
				'orderby'     => 'display_name',
				'number'      => 25,
				'paged'       => $paged,
				'count_total' => true,
			)
		);
		$total  = (int) $query->get_total();
		$window = Display::page_window( $total, $paged, 25 );
		$names  = array(
			Roles::SUPER_ADMIN      => __( 'Super Admin', 'cgc' ),
			Roles::TOURNAMENT_ADMIN => __( 'Tournament Admin', 'cgc' ),
			Roles::GROUP_MANAGER    => __( 'Group manager', 'cgc' ),
		);
		$scopes = self::scopes();

		Admin::open( __( 'Admins and users', 'cgc' ), __( 'Who can run the platform, a tournament, a region or a group.', 'cgc' ) );
		echo '<section class="bw-card bw-card--flush"><div class="bw-card__head"><div class="bw-card__titles"><h2 class="bw-card__title">' . esc_html__( 'Admins', 'cgc' ) . '</h2></div></div><div class="bw-card__body">';
		if ( array() === $query->get_results() ) {
			Admin::empty_state( __( 'No admins yet', 'cgc' ), __( 'Invite one below.', 'cgc' ) );
		} else {
			echo '<div class="bw-tablescroll"><table class="bw-table" data-cgc-users><thead><tr><th>' . esc_html__( 'Name', 'cgc' ) . '</th><th>' . esc_html__( 'Email', 'cgc' ) . '</th><th>' . esc_html__( 'Role', 'cgc' ) . '</th><th>' . esc_html__( 'Scope', 'cgc' ) . '</th></tr></thead><tbody>';
			foreach ( $query->get_results() as $user ) {
				if ( ! $user instanceof WP_User ) {
					continue;
				}
				$role  = (string) ( array_values( array_intersect( array_keys( $names ), $user->roles ) )[0] ?? '' );
				$scope = (string) get_user_meta( $user->ID, AdminScope::META, true );
				echo '<tr><td>' . ControlRoom::avatar( $user->display_name ) . ' <span class="bw-table__primary">' . esc_html( $user->display_name ) . '</span></td><td>' . esc_html( $user->user_email ) . '</td><td>' . esc_html( $names[ $role ] ?? $role ) . '</td><td>' . esc_html( $scopes[ $scope ] ?? ( '' === $scope ? __( 'Whole platform', 'cgc' ) : ( 'tournament' === $scope ? __( 'This tournament', 'cgc' ) : $scope ) ) ) . '</td></tr>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in avatar().
			}
			echo '</tbody></table></div>';
			ControlRoom::pager( $window, array( 'page' => self::USERS ) );
		}
		echo '</div></section>';

		echo '<section class="bw-card" data-cgc-invite><div class="bw-card__head"><div class="bw-card__titles"><h2 class="bw-card__title">' . esc_html__( 'Invite an admin', 'cgc' ) . '</h2></div></div><div class="bw-card__body">';
		$refusal = self::invite_refusal();
		if ( null !== $refusal ) {
			echo '<div class="bw-notice bw-notice--info" role="status"><i class="bw-icon bw-notice__icon" data-lucide="info"></i><div class="bw-notice__body"><p class="bw-notice__text">' . esc_html( $refusal ) . '</p></div></div>';
		}
		self::form_open( 'cgc_admin_invite' );
		echo '<div class="bw-fields"><div class="bw-field"><label class="bw-field__label" for="cgc-iu-n">' . esc_html__( 'Name', 'cgc' ) . '</label><input id="cgc-iu-n" class="bw-input" type="text" name="name" required maxlength="100"></div>';
		echo '<div class="bw-field"><label class="bw-field__label" for="cgc-iu-e">' . esc_html__( 'Email', 'cgc' ) . '</label><input id="cgc-iu-e" class="bw-input" type="email" name="email" required maxlength="150"></div>';
		echo '<div class="bw-field"><label class="bw-field__label" for="cgc-iu-r">' . esc_html__( 'Role', 'cgc' ) . '</label><span class="bw-select"><select id="cgc-iu-r" class="bw-select__el" name="role">';
		foreach ( $names as $slug => $label ) {
			echo '<option value="' . esc_attr( $slug ) . '"' . selected( Roles::TOURNAMENT_ADMIN, $slug, false ) . '>' . esc_html( $label ) . '</option>';
		}
		echo '</select></span></div><div class="bw-field"><label class="bw-field__label" for="cgc-iu-s">' . esc_html__( 'Scope', 'cgc' ) . '</label><span class="bw-select"><select id="cgc-iu-s" class="bw-select__el" name="scope">';
		foreach ( $scopes as $key => $label ) {
			echo '<option value="' . esc_attr( $key ) . '">' . esc_html( $label ) . '</option>';
		}
		echo '</select></span></div><div class="bw-field"><button type="submit" class="bw-btn bw-btn--primary"' . disabled( null !== $refusal, true, false ) . '>' . esc_html__( 'Send invite', 'cgc' ) . '</button></div></div></form></div></section>';
		Admin::close();
	}

	/**
	 * Why an admin cannot be invited now, or null when one can.
	 *
	 * The rule: no admin invites while demo mode is on, and never from a demo account. On a demo site anyone can
	 * become the demo Super Admin with the role switcher and open the Email outbox, where the invite's set-password
	 * link is kept, so an invite there would hand a real admin account to whoever looks.
	 */
	private static function invite_refusal(): ?string {
		if ( DemoMode::enabled() ) {
			return __( 'Admins cannot be invited while demo mode is on: anyone can switch to the demo Super Admin and read the invite link in the Email outbox. Invite admins on the live site.', 'cgc' );
		}
		if ( RoleSwitcher::is_demo_account( get_current_user_id() ) ) {
			return __( 'A demo account cannot invite admins. Sign in with your own account.', 'cgc' );
		}
		return null;
	}

	/**
	 * Invites an admin: makes the account and emails a link to set a password.
	 */
	public static function handle_invite(): void {
		check_admin_referer( 'cgc_admin_invite', '_cgc_nonce' );
		self::check();
		$refusal = self::invite_refusal();
		if ( null !== $refusal ) {
			Admin::back( self::USERS, new WP_Error( 'cgc_u_demo', $refusal ), '' );
		}
		$name  = isset( $_POST['name'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['name'] ) ) : '';
		$email = isset( $_POST['email'] ) ? sanitize_email( wp_unslash( (string) $_POST['email'] ) ) : '';
		$role  = isset( $_POST['role'] ) ? sanitize_key( wp_unslash( (string) $_POST['role'] ) ) : '';
		$scope = isset( $_POST['scope'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['scope'] ) ) : '';
		if ( '' === $name || ! is_email( $email ) || ! in_array( $role, array( Roles::SUPER_ADMIN, Roles::TOURNAMENT_ADMIN, Roles::GROUP_MANAGER ), true ) || ! isset( self::scopes()[ $scope ] ) ) {
			Admin::back( self::USERS, new WP_Error( 'cgc_u', __( 'Enter a name, a real email address, a role and a scope.', 'cgc' ) ), '' );
		}
		if ( false !== email_exists( $email ) ) {
			Admin::back( self::USERS, new WP_Error( 'cgc_u', __( 'That email address already has an account.', 'cgc' ) ), '' );
		}
		$login = sanitize_user( strstr( $email, '@', true ) . '-' . wp_generate_password( 4, false ), true );
		$id    = wp_insert_user(
			array(
				'user_login'   => $login,
				'user_email'   => $email,
				'display_name' => $name,
				'user_pass'    => wp_generate_password( 32 ),
				'role'         => $role,
			)
		);
		if ( is_wp_error( $id ) ) {
			Admin::back( self::USERS, $id, '' );
		}
		update_user_meta( $id, AdminScope::META, $scope );
		$user = get_userdata( $id );
		$key  = $user instanceof WP_User ? get_password_reset_key( $user ) : new WP_Error( 'cgc_u', 'No user' );
		if ( $user instanceof WP_User && is_string( $key ) ) {
			Notifier::send(
				$email,
				'magic-link',
				array(
					'link'    => network_site_url( 'wp-login.php?action=rp&key=' . rawurlencode( $key ) . '&login=' . rawurlencode( $user->user_login ), 'login' ),
					'minutes' => 1440,
				)
			);
		}
		AuditLogger::log(
			'admin.invited',
			'user',
			(int) $id,
			$role,
			null,
			array(
				'role'  => $role,
				'scope' => $scope,
			)
		);
		Admin::back( self::USERS, true, __( 'Invite sent.', 'cgc' ) );
	}

	/**
	 * Billing: a mock of what the platform would show. No money moves.
	 */
	public static function page_billing(): void {
		global $wpdb;

		self::check();
		$pay   = Schema::table( 'payments' );
		$now   = Clock::now();
		$from  = $now->modify( '-30 days' )->format( 'Y-m-d H:i:s' );
		$holds = PaymentService::holds_money_sql( 'p' );
		$total = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COALESCE( SUM( p.amount_pence ), 0 ) FROM {$pay} p WHERE {$holds} AND p.created_at >= %s", $from ) );
		$fee   = (int) round( $total * 0.05 );

		Admin::open( __( 'Billing', 'cgc' ), __( 'A mock of the platform billing screen. The figures come from the demo payments; no money moves and nothing is invoiced.', 'cgc' ) );
		echo '<div class="bw-notice bw-notice--info" role="status"><i class="bw-icon bw-notice__icon" data-lucide="info"></i><div class="bw-notice__body"><p class="bw-notice__text">' . esc_html__( 'Mock screen. The platform fee is a flat 5% and payouts are shown as if paid weekly.', 'cgc' ) . '</p></div></div>';
		echo '<div class="bw-summary" data-cgc-billing><div class="bw-summary__cell"><span class="bw-summary__label">' . esc_html__( 'Processed, last 30 days', 'cgc' ) . '</span><span class="bw-summary__value" data-kpi="processed">' . esc_html( Money::format( $total ) ) . '</span></div>';
		echo '<div class="bw-summary__cell"><span class="bw-summary__label">' . esc_html__( 'Platform fee (5%)', 'cgc' ) . '</span><span class="bw-summary__value" data-kpi="fee">' . esc_html( Money::format( $fee ) ) . '</span></div>';
		echo '<div class="bw-summary__cell"><span class="bw-summary__label">' . esc_html__( 'Paid out to the organiser', 'cgc' ) . '</span><span class="bw-summary__value" data-kpi="net">' . esc_html( Money::format( $total - $fee ) ) . '</span></div></div>';
		echo '<section class="bw-card bw-card--flush"><div class="bw-card__head"><div class="bw-card__titles"><h2 class="bw-card__title">' . esc_html__( 'Payouts', 'cgc' ) . '</h2></div></div><div class="bw-card__body"><div class="bw-tablescroll"><table class="bw-table" data-cgc-payouts><thead><tr><th>' . esc_html__( 'Week ending', 'cgc' ) . '</th><th>' . esc_html__( 'Processed', 'cgc' ) . '</th><th>' . esc_html__( 'Fee', 'cgc' ) . '</th><th>' . esc_html__( 'Paid out', 'cgc' ) . '</th></tr></thead><tbody>';
		for ( $week = 0; $week < 4; $week++ ) {
			$end   = $now->modify( '-' . ( 7 * $week ) . ' days' );
			$begin = $end->modify( '-7 days' );
			$sum   = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COALESCE( SUM( p.amount_pence ), 0 ) FROM {$pay} p WHERE {$holds} AND p.created_at > %s AND p.created_at <= %s", $begin->format( 'Y-m-d H:i:s' ), $end->format( 'Y-m-d H:i:s' ) ) );
			$cut   = (int) round( $sum * 0.05 );
			echo '<tr><td>' . esc_html( wp_date( 'j M Y', $end->getTimestamp() ) ) . '</td><td class="bw-table__num">' . esc_html( Money::format( $sum ) ) . '</td><td class="bw-table__num">' . esc_html( Money::format( $cut ) ) . '</td><td class="bw-table__num">' . esc_html( Money::format( $sum - $cut ) ) . '</td></tr>';
		}
		echo '</tbody></table></div></div></section>';
		Admin::close();
	}

	/**
	 * Platform settings: the numbers Seb can change, and the four mode switches.
	 */
	public static function page_platform(): void {
		global $wpdb;

		self::check();
		$tournament = TournamentRepository::default_id();
		$all        = Settings::all();
		Admin::open( __( 'Platform settings', 'cgc' ), __( 'The entry fee and championship rules, and which integrations are real or mocked.', 'cgc' ) );
		self::form_open( 'cgc_platform_save' );
		echo '<section class="bw-card"><div class="bw-card__head"><div class="bw-card__titles"><p class="bw-card__eyebrow">' . esc_html__( 'Championship', 'cgc' ) . '</p><h2 class="bw-card__title">' . esc_html__( 'Rules and fee', 'cgc' ) . '</h2></div></div><div class="bw-card__body"><div class="bw-fields">';
		echo '<div class="bw-field"><label class="bw-field__label" for="cgc-ps-fee">' . esc_html__( 'Entry fee per team (pounds)', 'cgc' ) . '</label><input id="cgc-ps-fee" class="bw-input" type="number" name="entry_fee" min="0" max="10000" step="0.01" value="' . esc_attr( number_format( (int) $all['entry_fee_pence'] / 100, 2, '.', '' ) ) . '"><p class="bw-field__help">' . esc_html__( 'Shown on the public landing page and charged when a captain pays.', 'cgc' ) . '</p></div>';
		echo '<div class="bw-field"><label class="bw-field__label" for="cgc-ps-pro">' . esc_html__( 'Pro playing handicap', 'cgc' ) . '</label><input id="cgc-ps-pro" class="bw-input" type="text" name="pro_handicap" maxlength="3" value="' . esc_attr( Settings::format_handicap( (int) $all['pro_playing_handicap'] ) ) . '"><p class="bw-field__help">' . esc_html__( 'Write a plus handicap with a plus, such as +2.', 'cgc' ) . '</p></div>';
		echo '<div class="bw-field"><label class="bw-field__label" for="cgc-ps-pen">' . esc_html__( '2nd Chance penalty (strokes)', 'cgc' ) . '</label><input id="cgc-ps-pen" class="bw-input" type="number" name="penalty" min="0" max="5" value="' . esc_attr( (string) $all['second_chance_penalty'] ) . '"><p class="bw-field__help">' . esc_html__( 'Strokes taken off a 2nd Chance team at the Regional Final.', 'cgc' ) . '</p></div>';
		echo '<div class="bw-field"><label class="bw-switch bw-switch--bare"><input type="checkbox" name="auto_advance" value="1"' . checked( true, (bool) $all['auto_advance'], false ) . '> <span class="bw-switch__label">' . esc_html__( 'Move winners on automatically', 'cgc' ) . '</span></label><p class="bw-field__help">' . esc_html__( 'Off means an organiser approves each advance on the Progression screen.', 'cgc' ) . '</p></div>';
		echo '</div></div></section>';

		echo '<section class="bw-card"><div class="bw-card__head"><div class="bw-card__titles"><p class="bw-card__eyebrow">' . esc_html__( 'Grand Final', 'cgc' ) . '</p><h2 class="bw-card__title">' . esc_html__( 'Qualifiers per region', 'cgc' ) . '</h2></div></div><div class="bw-card__body"><div class="bw-fields">';
		// Every region that plays a Regional Final (UK and Europe), whether or not its event exists yet.
		$table   = Schema::table( 'regions' );
		$regions = $wpdb->get_results( $wpdb->prepare( "SELECT id, name FROM {$table} WHERE tournament_id = %d AND tenant_id = 1 AND kind IN ( 'uk_region', 'europe' ) ORDER BY id ASC", $tournament ), ARRAY_A );
		foreach ( is_array( $regions ) ? $regions : array() as $region ) {
			$places = FinalsService::places(
				array(
					'region_id'     => (int) $region['id'],
					'tournament_id' => $tournament,
				)
			);
			echo '<div class="bw-field"><label class="bw-field__label" for="cgc-ps-p' . esc_attr( (string) $region['id'] ) . '">' . esc_html( (string) $region['name'] ) . '</label><input id="cgc-ps-p' . esc_attr( (string) $region['id'] ) . '" class="bw-input" type="number" name="places[' . esc_attr( (string) $region['id'] ) . ']" min="1" max="16" value="' . esc_attr( (string) $places ) . '"></div>';
		}
		echo '</div></div></section>';

		$switches = array(
			'payments_mode'     => array(
				__( 'Payments', 'cgc' ),
				array(
					'mock'   => array( __( 'Mock (demo payments)', 'cgc' ), false ),
					'stripe' => array( __( 'Stripe (switched off)', 'cgc' ), true ),
				),
			),
			'handicap_provider' => array(
				__( 'Handicap', 'cgc' ),
				array(
					'manual' => array( __( 'Manual (screenshot and organiser)', 'cgc' ), false ),
					'lookup' => array( __( 'Mock lookup (not built yet)', 'cgc' ), true ),
				),
			),
			'email_mode'        => array(
				__( 'Email', 'cgc' ),
				array(
					'log'     => array( __( 'Log only (outbox)', 'cgc' ), false ),
					'wp_mail' => array( __( 'Send with wp_mail (never in demo mode)', 'cgc' ), false ),
				),
			),
			'wedge_mode'        => array(
				__( 'Wedge', 'cgc' ),
				array(
					'simulator' => array( __( 'Simulator (demo button)', 'cgc' ), false ),
					'webhook'   => array( __( 'Webhook (real route only)', 'cgc' ), false ),
				),
			),
		);
		echo '<section class="bw-card"><div class="bw-card__head"><div class="bw-card__titles"><p class="bw-card__eyebrow">' . esc_html__( 'Integrations', 'cgc' ) . '</p><h2 class="bw-card__title">' . esc_html__( 'Mode switches', 'cgc' ) . '</h2></div></div><div class="bw-card__body"><div class="bw-fields">';
		foreach ( $switches as $key => $switch ) {
			echo '<fieldset class="bw-field"><legend class="bw-field__label">' . esc_html( $switch[0] ) . '</legend><div class="bw-radiogroup">';
			foreach ( $switch[1] as $value => $option ) {
				echo '<label><input type="radio" name="' . esc_attr( $key ) . '" value="' . esc_attr( $value ) . '"' . checked( $value, (string) $all[ $key ], false ) . disabled( $option[1], true, false ) . '> ' . esc_html( $option[0] ) . '</label> ';
			}
			echo '</div></fieldset>';
		}
		echo '</div></div></section><div class="bw-field"><button type="submit" class="bw-btn bw-btn--primary">' . esc_html__( 'Save settings', 'cgc' ) . '</button></div></form>';
		Admin::close();
	}

	/**
	 * Saves the platform settings.
	 */
	public static function handle_platform(): void {
		check_admin_referer( 'cgc_platform_save', '_cgc_nonce' );
		self::check();
		$before = Settings::all();
		$fee    = isset( $_POST['entry_fee'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['entry_fee'] ) ) : '';
		$pro    = Settings::parse_handicap( isset( $_POST['pro_handicap'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['pro_handicap'] ) ) : '' );
		if ( 1 !== preg_match( '/^\d{1,5}(\.\d{1,2})?$/', $fee ) || null === $pro ) {
			Admin::back( self::PLATFORM, new WP_Error( 'cgc_ps', __( 'Enter the entry fee in pounds (such as 150 or 149.50) and the pro handicap as a whole number (such as +2).', 'cgc' ) ), '' );
		}
		$values = array(
			'entry_fee_pence'       => (int) round( (float) $fee * 100 ),
			'pro_playing_handicap'  => $pro,
			'second_chance_penalty' => isset( $_POST['penalty'] ) ? absint( $_POST['penalty'] ) : -1,
			'auto_advance'          => ! empty( $_POST['auto_advance'] ),
		);
		foreach ( array( 'payments_mode', 'handicap_provider', 'email_mode', 'wedge_mode' ) as $key ) {
			$values[ $key ] = isset( $_POST[ $key ] ) ? sanitize_key( wp_unslash( (string) $_POST[ $key ] ) ) : (string) $before[ $key ];
		}
		$places = isset( $_POST['places'] ) && is_array( $_POST['places'] ) ? array_map( 'absint', wp_unslash( $_POST['places'] ) ) : array();

		// Check every value first, then save: a refused value leaves everything as it was.
		foreach ( $values as $key => $value ) {
			if ( ! Settings::valid( $key, $value ) ) {
				Admin::back( self::PLATFORM, new WP_Error( 'cgc_ps', __( 'One of the values is not allowed, so nothing was saved. Check the penalty (0 to 5) and the switches.', 'cgc' ) ), '' );
			}
		}
		$places_before = array();
		foreach ( $places as $region_id => $count ) {
			$region = FinalsService::check_places( (int) $region_id, $count );
			if ( is_wp_error( $region ) ) {
				/* translators: %s: why the Grand Final places were refused. */
				Admin::back( self::PLATFORM, new WP_Error( 'cgc_ps', sprintf( __( '%s Nothing was saved.', 'cgc' ), $region->get_error_message() ) ), '' );
			}
			$places_before[ (int) $region_id ] = (int) $region['grand_final_places'];
		}

		foreach ( $values as $key => $value ) {
			if ( ! Settings::set( $key, $value ) ) {
				self::restore_settings( $before, $values );
				Admin::back( self::PLATFORM, new WP_Error( 'cgc_ps', __( 'The settings could not be saved, so nothing was changed. Try again.', 'cgc' ) ), '' );
			}
		}
		foreach ( $places as $region_id => $count ) {
			if ( $places_before[ (int) $region_id ] === $count ) {
				continue; // Unchanged: no save and no audit row.
			}
			$done = FinalsService::set_places( (int) $region_id, $count, get_current_user_id() );
			if ( is_wp_error( $done ) ) {
				self::restore_settings( $before, $values );
				Admin::back( self::PLATFORM, $done, '' );
			}
		}
		AuditLogger::log(
			'settings.updated',
			'settings',
			0,
			__( 'Platform settings saved', 'cgc' ),
			array_intersect_key( $before, $values ) + array( 'grand_final_places' => $places_before ),
			$values + array( 'grand_final_places' => $places )
		);
		Admin::back( self::PLATFORM, true, __( 'Settings saved.', 'cgc' ) );
	}

	/**
	 * Puts back the settings this form had saved, so a failed save does not leave the screen half-saved.
	 *
	 * @param array<string, mixed> $before Every setting before the save.
	 * @param array<string, mixed> $values The keys the form saves.
	 */
	private static function restore_settings( array $before, array $values ): void {
		foreach ( array_intersect_key( $before, $values ) as $key => $value ) {
			Settings::set( $key, $value );
		}
	}
}
