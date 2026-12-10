<?php
/**
 * Admin screens: registrations, payments, handicap queue and email outbox.
 *
 * @package CGC\Championship
 */

declare(strict_types=1);

namespace CGC\Championship\Http;

use CGC\Championship\DemoMode;
use CGC\Championship\Domain\Payment\Money;
use CGC\Championship\Domain\Presentation\Display;
use CGC\Championship\Domain\Registration\Eligibility;
use CGC\Championship\Domain\Registration\TierBadge;
use CGC\Championship\Infrastructure\FunnelReport;
use CGC\Championship\Infrastructure\HandicapService;
use CGC\Championship\Infrastructure\Notifier;
use CGC\Championship\Infrastructure\PaymentService;
use CGC\Championship\Infrastructure\Registration;
use CGC\Championship\Infrastructure\TeamRepository;
use CGC\Championship\Infrastructure\TournamentRepository;
use CGC\Championship\Settings;
use WP_Error;

/**
 * The organiser's screens, built from the shared blueworx-admin-design system. Every action posts to
 * admin-post.php with a nonce and a capability check, and every change is audited by the service it calls.
 */
final class Admin {

	public const SLUG = 'cgc-registrations';

	/**
	 * Hook suffixes of this plugin's screens, filled in by add_menu().
	 *
	 * @var list<string>
	 */
	private static array $screens = array();

	/**
	 * Hooks the admin screens.
	 */
	public static function register(): void {
		// Before the page editor adds the Settings screen (priority 10) under this menu.
		add_action( 'admin_menu', array( self::class, 'add_menu' ), 9 );
		add_action( 'admin_enqueue_scripts', array( self::class, 'enqueue' ) );
		add_action( 'admin_enqueue_scripts', array( self::class, 'enqueue_banner' ) );
		add_action( 'admin_notices', array( self::class, 'banner_elsewhere' ) );
		add_filter( 'admin_body_class', array( self::class, 'body_class' ) );
		add_action( 'admin_post_cgc_admin_decide', array( self::class, 'handle_decide' ) );
		add_action( 'admin_post_cgc_admin_refund', array( self::class, 'handle_refund' ) );
		add_action( 'admin_post_cgc_admin_approve', array( self::class, 'handle_approve' ) );
		add_action( 'admin_post_cgc_admin_captain', array( self::class, 'handle_captain' ) );
		ControlRoom::register();
		EntrantsAdmin::register();
		PlatformAdmin::register();
	}

	/**
	 * Lets another screen class get the design system and the full-width layout.
	 *
	 * @param string $hook Hook suffix returned by add_submenu_page().
	 */
	public static function register_screen( string $hook ): void {
		self::$screens[] = $hook;
	}

	/**
	 * Adds the menu and its screens.
	 */
	public static function add_menu(): void {
		self::$screens[] = (string) add_menu_page( __( 'CGC Championship', 'cgc' ), __( 'CGC', 'cgc' ), 'cgc_manage_tournament', self::SLUG, array( self::class, 'page_registrations' ), 'dashicons-awards', 56 );
		self::$screens[] = (string) add_submenu_page( self::SLUG, __( 'Entrants and teams', 'cgc' ), __( 'Entrants and teams', 'cgc' ), 'cgc_manage_tournament', self::SLUG, array( self::class, 'page_registrations' ) );
		self::$screens[] = (string) add_submenu_page( self::SLUG, __( 'Payments', 'cgc' ), __( 'Payments', 'cgc' ), 'cgc_manage_payments', 'cgc-payments', array( self::class, 'page_payments' ) );
		self::$screens[] = (string) add_submenu_page( self::SLUG, __( 'Handicap queue', 'cgc' ), __( 'Handicap queue', 'cgc' ), 'cgc_approve_handicaps', 'cgc-handicaps', array( self::class, 'page_handicaps' ) );
		ControlRoom::add_menu( self::SLUG );
		DrawAdmin::add_menu( self::SLUG );
		MatchAdmin::add_menu( self::SLUG );
		ResultsAdmin::add_menu( self::SLUG );
		ProgressionAdmin::add_menu( self::SLUG );
		FinalsAdmin::add_menu( self::SLUG );
		PlatformAdmin::add_menu( self::SLUG );
		\CGC\Championship\Demo\Console::add_menu( self::SLUG );
		AnnouncementsAdmin::add_menu( self::SLUG );
		if ( self::outbox_on() ) {
			self::$screens[] = (string) add_submenu_page( self::SLUG, __( 'Email outbox', 'cgc' ), __( 'Email outbox', 'cgc' ), 'cgc_manage_platform', 'cgc-emails', array( self::class, 'page_emails' ) );
		}
	}

	/**
	 * Whether emails are being kept in the outbox instead of sent: in demo mode, and whenever Platform settings has
	 * Email set to "Log only". Then the Email outbox screen is shown, so a kept email can always be read.
	 */
	public static function outbox_on(): bool {
		return DemoMode::enabled() || 'log' === Settings::get( 'email_mode', 'wp_mail' );
	}

	/**
	 * Loads the design system on every admin screen while demo mode is on, so the banner is styled.
	 *
	 * @param string $hook Hook suffix of the screen being shown.
	 */
	public static function enqueue_banner( string $hook ): void {
		if ( ! DemoMode::enabled() || in_array( $hook, self::$screens, true ) ) {
			return;
		}
		blueworx_admin_design_enqueue();
		blueworx_admin_design_enqueue_icons();
	}

	/**
	 * The demo mode banner on admin screens that are not this plugin's own (those show it in open()).
	 */
	public static function banner_elsewhere(): void {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! DemoMode::enabled() || ( null !== $screen && in_array( $screen->id, self::$screens, true ) ) ) {
			return;
		}
		echo '<div class="bw-admin">';
		self::demo_banner();
		echo '</div>';
	}

	/**
	 * The banner shown while demo mode is on.
	 */
	public static function demo_banner(): void {
		if ( ! DemoMode::enabled() ) {
			return;
		}
		echo '<div class="bw-notice bw-notice--info" role="status" data-cgc-demo-banner><i class="bw-icon bw-notice__icon" data-lucide="info"></i><div class="bw-notice__body"><p class="bw-notice__text">' . esc_html__( 'Demo mode: emails are not sent and the clock can be moved.', 'cgc' ) . '</p></div></div>';
	}

	/**
	 * Loads the design system on this plugin's screens only.
	 *
	 * @param string $hook Hook suffix of the screen being shown.
	 */
	public static function enqueue( string $hook ): void {
		if ( ! in_array( $hook, self::$screens, true ) ) {
			return;
		}
		ProgressionAdmin::enqueue( $hook );
		blueworx_admin_design_enqueue();
		blueworx_admin_design_enqueue_icons();
		wp_enqueue_style( 'cgc-admin', plugins_url( 'assets/cgc-admin.css', CGC_PLUGIN_FILE ), array(), CGC_VERSION );
	}

	/**
	 * Adds a class to the page body on this plugin's screens, so the full-width overrides apply.
	 *
	 * @param string $classes Existing classes.
	 */
	public static function body_class( string $classes ): string {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( null !== $screen && in_array( $screen->id, self::$screens, true ) ) {
			$classes .= ' cgc-admin';
		}
		return $classes;
	}

	/**
	 * Entrants and teams: the funnel, every team, region pickers and the reserves waiting for approval.
	 */
	public static function page_registrations(): void {
		EntrantsAdmin::page();
	}

	/**
	 * Payments and refunds.
	 */
	public static function page_payments(): void {
		if ( ! current_user_can( 'cgc_manage_payments' ) ) {
			wp_die( esc_html__( 'You do not have permission to see this page.', 'cgc' ), '', array( 'response' => 403 ) );
		}
		$tournament_id = self::tournament_id();
		$payments      = PaymentService::list_for_tournament( $tournament_id );

		self::open( __( 'Payments', 'cgc' ), __( 'Entry fees for each team. Payments are simulated: no card is charged and no money moves.', 'cgc' ) );
		self::tournament_picker( 'cgc-payments', $tournament_id );
		ControlRoom::funnel( $tournament_id );
		echo '<div class="bw-notice bw-notice--warning" role="status"><i class="bw-icon bw-notice__icon" data-lucide="triangle-alert"></i><div class="bw-notice__body"><p class="bw-notice__text">' . esc_html__( 'Entry fees are non-refundable except when a region is cancelled for low numbers. Refunding a team\'s entry fee withdraws the team and frees its players to enter another team. A refund does not withdraw a team that still has another paid payment, or a team that is still a draft (a payment left behind by a failure).', 'cgc' ) . '</p></div></div>';

		echo '<section class="bw-card bw-card--flush"><div class="bw-card__head"><div class="bw-card__titles"><h2 class="bw-card__title">' . esc_html__( 'Payments', 'cgc' ) . '</h2></div></div><div class="bw-card__body">';
		if ( array() === $payments ) {
			self::empty_state( __( 'No payments yet', 'cgc' ), __( 'A payment appears here when a captain pays the entry fee.', 'cgc' ) );
		} else {
			echo '<div class="bw-tablescroll"><table class="bw-table"><thead><tr>';
			foreach ( array( __( 'Team', 'cgc' ), __( 'Reference', 'cgc' ), __( 'Amount', 'cgc' ), __( 'Status', 'cgc' ), __( 'Date', 'cgc' ), __( 'Refund', 'cgc' ) ) as $heading ) {
				echo '<th>' . esc_html( $heading ) . '</th>';
			}
			echo '</tr></thead><tbody>';
			$window = Display::page_window( count( $payments ), isset( $_GET['paged'] ) ? absint( $_GET['paged'] ) : 1, 50 ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only paging.
			foreach ( array_slice( $payments, $window['offset'], $window['per_page'] ) as $payment ) {
				echo '<tr data-payment="' . esc_attr( (string) $payment['id'] ) . '"><td><span class="bw-table__primary">' . esc_html( (string) $payment['team_name'] ) . '</span></td>';
				echo '<td><code>' . esc_html( (string) $payment['provider_ref'] ) . '</code></td>';
				echo '<td class="bw-table__num">' . esc_html( Money::format( (int) $payment['amount_pence'], (string) $payment['currency'] ) ) . '</td>';
				echo '<td>' . wp_kses_post( self::payment_badge( $payment ) ) . '</td><td>' . esc_html( self::date( (string) $payment['created_at'] ) ) . '</td><td>';
				if ( 'paid' === $payment['status'] ) {
					if ( 1 === (int) ( $payment['refund_confirmed'] ?? 0 ) ) {
						echo '<span class="bw-table__sub" data-refund-unsaved>' . esc_html__( 'The provider has already refunded this. Press Refund to finish saving it; the money will not be refunded twice.', 'cgc' ) . '</span>';
					}
					echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="cgc_admin_refund"><input type="hidden" name="payment_id" value="' . esc_attr( (string) $payment['id'] ) . '"><input type="hidden" name="tournament" value="' . esc_attr( (string) $tournament_id ) . '">';
					wp_nonce_field( 'cgc_admin_refund', '_cgc_nonce' );
					echo '<input type="text" class="bw-input bw-input--sm" name="reason" required maxlength="500" placeholder="' . esc_attr__( 'Reason for the refund', 'cgc' ) . '" aria-label="' . esc_attr__( 'Reason for the refund', 'cgc' ) . '"> ';
					echo '<button type="submit" class="bw-btn bw-btn--danger bw-btn--sm">' . esc_html__( 'Refund (mock)', 'cgc' ) . '</button></form>';
				} elseif ( 'refunded' === $payment['status'] ) {
					echo '<span class="bw-table__sub">' . esc_html( (string) $payment['refund_reason'] ) . '</span>';
				}
				echo '</td></tr>';
			}
			echo '</tbody></table></div>';
			ControlRoom::pager(
				$window,
				array(
					'page'       => 'cgc-payments',
					'tournament' => (string) $tournament_id,
				)
			);
		}
		echo '</div></section>';
		self::close();
	}

	/**
	 * The handicap verification queue.
	 */
	public static function page_handicaps(): void {
		if ( ! current_user_can( 'cgc_approve_handicaps' ) ) {
			wp_die( esc_html__( 'You do not have permission to see this page.', 'cgc' ), '', array( 'response' => 403 ) );
		}
		$queue = HandicapService::queue();

		self::open( __( 'Handicap queue', 'cgc' ), __( 'Check each screenshot against the index and rounds the player entered, then approve, adjust or reject.', 'cgc' ) );
		echo '<section class="bw-card bw-card--flush"><div class="bw-card__head"><div class="bw-card__titles"><h2 class="bw-card__title">' . esc_html__( 'Waiting for a decision', 'cgc' ) . '</h2></div></div><div class="bw-card__body">';
		if ( array() === $queue ) {
			self::empty_state( __( 'The queue is empty', 'cgc' ), __( 'Screenshots appear here when a player sends one.', 'cgc' ) );
		} else {
			echo '<div class="bw-tablescroll"><table class="bw-table"><thead><tr>';
			foreach ( array( __( 'Player', 'cgc' ), __( 'Claim', 'cgc' ), __( 'Evidence', 'cgc' ), __( 'Decision', 'cgc' ) ) as $heading ) {
				echo '<th>' . esc_html( $heading ) . '</th>';
			}
			echo '</tr></thead><tbody>';
			$window = Display::page_window( count( $queue ), isset( $_GET['paged'] ) ? absint( $_GET['paged'] ) : 1, 100 ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only paging.
			foreach ( array_slice( $queue, $window['offset'], $window['per_page'] ) as $row ) {
				$bodies = HandicapService::governing_bodies();
				$body   = $bodies[ (string) $row['governing_body'] ] ?? (string) $row['governing_body'];
				echo '<tr data-verification="' . esc_attr( (string) $row['id'] ) . '"><td><span class="bw-table__primary">' . esc_html( (string) $row['display_name'] ) . '</span><span class="bw-table__sub">' . esc_html( (string) $row['user_email'] ) . '</span></td>';
				echo '<td>' . esc_html(
					/* translators: 1: handicap index, 2: rounds in the last 12 months. */
					sprintf( __( 'Index %1$s, %2$d rounds', 'cgc' ), (string) $row['claimed_index'], (int) $row['claimed_rounds'] )
				) . ' <span class="bw-badge bw-badge--accent">' . esc_html( TierBadge::label( (int) $row['claimed_rounds'] ) ) . '</span>';
				echo '<span class="bw-table__sub">' . esc_html( $body . ( '' === (string) $row['whs_id'] ? '' : ', ' . $row['whs_id'] ) ) . '</span></td><td>';
				if ( '' !== $row['evidence_url'] ) {
					echo '<a class="bw-btn bw-btn--link" href="' . esc_url( (string) $row['evidence_url'] ) . '" target="_blank" rel="noopener noreferrer">' . esc_html__( 'View screenshot', 'cgc' ) . '</a>';
				} else {
					echo esc_html__( 'None', 'cgc' );
				}
				echo '</td><td><form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="cgc_admin_decide"><input type="hidden" name="verification_id" value="' . esc_attr( (string) $row['id'] ) . '">';
				wp_nonce_field( 'cgc_admin_decide', '_cgc_nonce' );
				echo '<input type="text" class="bw-input bw-input--sm" name="index" value="' . esc_attr( (string) $row['claimed_index'] ) . '" size="5" aria-label="' . esc_attr__( 'Index', 'cgc' ) . '"> ';
				echo '<input type="number" class="bw-input bw-input--sm" name="rounds" value="' . esc_attr( (string) $row['claimed_rounds'] ) . '" min="0" max="999" aria-label="' . esc_attr__( 'Rounds', 'cgc' ) . '"> ';
				echo '<input type="text" class="bw-input bw-input--sm" name="reason" maxlength="500" placeholder="' . esc_attr__( 'Reason (needed to reject or adjust)', 'cgc' ) . '" aria-label="' . esc_attr__( 'Reason', 'cgc' ) . '"> ';
				echo '<button type="submit" name="decision" value="approve" class="bw-btn bw-btn--primary bw-btn--sm">' . esc_html__( 'Approve', 'cgc' ) . '</button> ';
				echo '<button type="submit" name="decision" value="adjust" class="bw-btn bw-btn--secondary bw-btn--sm">' . esc_html__( 'Adjust', 'cgc' ) . '</button> ';
				echo '<button type="submit" name="decision" value="reject" class="bw-btn bw-btn--danger bw-btn--sm">' . esc_html__( 'Reject', 'cgc' ) . '</button></form></td></tr>';
			}
			echo '</tbody></table></div>';
			ControlRoom::pager( $window, array( 'page' => 'cgc-handicaps' ) );
		}
		echo '</div></section>';
		self::close();
	}

	/**
	 * Demo email outbox: every message the plugin "sent".
	 */
	public static function page_emails(): void {
		if ( ! current_user_can( 'cgc_manage_platform' ) || ! self::outbox_on() ) {
			wp_die( esc_html__( 'You do not have permission to see this page.', 'cgc' ), '', array( 'response' => 403 ) );
		}
		$rows = Notifier::recent( 50 );
		self::open( __( 'Email outbox', 'cgc' ), __( 'In demo mode, or with Email set to "Log only" on Platform settings, no email is sent. Each message is kept here instead.', 'cgc' ) );
		echo '<section class="bw-card bw-card--flush"><div class="bw-card__head"><div class="bw-card__titles"><h2 class="bw-card__title">' . esc_html__( 'Latest messages', 'cgc' ) . '</h2></div></div><div class="bw-card__body">';
		if ( array() === $rows ) {
			self::empty_state( __( 'No messages yet', 'cgc' ), __( 'Sign-in links, team invites, match notices and announcements appear here.', 'cgc' ) );
		} else {
			echo '<div class="bw-tablescroll"><table class="bw-table"><thead><tr>';
			foreach ( array( __( 'To', 'cgc' ), __( 'Subject', 'cgc' ), __( 'Template', 'cgc' ), __( 'Message', 'cgc' ), __( 'Date', 'cgc' ) ) as $heading ) {
				echo '<th>' . esc_html( $heading ) . '</th>';
			}
			echo '</tr></thead><tbody>';
			foreach ( $rows as $row ) {
				echo '<tr><td>' . esc_html( (string) $row['to_email'] ) . '</td><td>' . esc_html( (string) $row['subject'] ) . '</td><td><span class="bw-badge bw-badge--neutral" data-email-template>' . esc_html( (string) $row['template'] ) . '</span></td><td><pre class="bw-input--mono" data-email-body>' . esc_html( (string) $row['body_html'] ) . '</pre></td><td>' . esc_html( self::date( (string) $row['created_at'] ) ) . '</td></tr>';
			}
			echo '</tbody></table></div>';
		}
		echo '</div></section>';
		self::close();
	}

	/**
	 * Saves a handicap decision.
	 */
	public static function handle_decide(): void {
		check_admin_referer( 'cgc_admin_decide', '_cgc_nonce' );
		if ( ! current_user_can( 'cgc_approve_handicaps' ) ) {
			wp_die( esc_html__( 'You do not have permission to do that.', 'cgc' ), '', array( 'response' => 403 ) );
		}
		$index  = isset( $_POST['index'] ) ? str_replace( ',', '.', sanitize_text_field( wp_unslash( (string) $_POST['index'] ) ) ) : '';
		$rounds = isset( $_POST['rounds'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['rounds'] ) ) : '';
		$done   = HandicapService::decide(
			isset( $_POST['verification_id'] ) ? absint( $_POST['verification_id'] ) : 0,
			isset( $_POST['decision'] ) ? sanitize_key( wp_unslash( (string) $_POST['decision'] ) ) : '',
			isset( $_POST['reason'] ) ? sanitize_textarea_field( wp_unslash( (string) $_POST['reason'] ) ) : '',
			is_numeric( $index ) ? (float) $index : null,
			ctype_digit( $rounds ) ? (int) $rounds : null
		);
		self::back( 'cgc-handicaps', $done, __( 'Decision saved.', 'cgc' ) );
	}

	/**
	 * Refunds a payment (mock).
	 */
	public static function handle_refund(): void {
		check_admin_referer( 'cgc_admin_refund', '_cgc_nonce' );
		if ( ! current_user_can( 'cgc_manage_payments' ) ) {
			wp_die( esc_html__( 'You do not have permission to do that.', 'cgc' ), '', array( 'response' => 403 ) );
		}
		self::scoped( 'cgc_act_on_payment', isset( $_POST['payment_id'] ) ? absint( $_POST['payment_id'] ) : 0, 'cgc_manage_payments' );
		$done    = PaymentService::refund(
			isset( $_POST['payment_id'] ) ? absint( $_POST['payment_id'] ) : 0,
			isset( $_POST['reason'] ) ? sanitize_textarea_field( wp_unslash( (string) $_POST['reason'] ) ) : ''
		);
		$message = is_array( $done ) && ! empty( $done['team_withdrawn'] )
			? __( 'Refund made (demo). The team is withdrawn.', 'cgc' )
			: __( 'Refund made (demo). The team was not withdrawn: it has another paid fee, has not entered yet, or is already out.', 'cgc' );
		if ( is_array( $done ) && ! empty( $done['team_withdrawn'] ) && isset( $done['fixtures_resolved'] ) && ! $done['fixtures_resolved'] ) {
			$message .= ' ' . __( 'Its draw could not be updated: open the Draw screen and press Update the draw.', 'cgc' );
		}
		self::back( 'cgc-payments', is_wp_error( $done ) ? $done : true, $message );
	}

	/**
	 * The form that makes another member of a team its captain. Shown when the team has someone else who has joined.
	 *
	 * @param int $team_id       Team.
	 * @param int $tournament_id Tournament shown on the screen.
	 */
	public static function captain_form( int $team_id, int $tournament_id ): void {
		$others = array_filter( TeamRepository::members( $team_id, true ), static fn( array $member ): bool => Eligibility::ROLE_CAPTAIN !== $member['role'] );
		$team   = TeamRepository::get( $team_id );
		if ( array() === $others || null === $team || in_array( $team['status'], array( TeamRepository::WITHDRAWN, 'dq' ), true ) ) {
			return;
		}
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" data-cgc-captain-form="' . esc_attr( (string) $team_id ) . '"><input type="hidden" name="action" value="cgc_admin_captain"><input type="hidden" name="team_id" value="' . esc_attr( (string) $team_id ) . '"><input type="hidden" name="tournament" value="' . esc_attr( (string) $tournament_id ) . '">';
		wp_nonce_field( 'cgc_admin_captain', '_cgc_nonce' );
		echo '<span class="bw-select"><select class="bw-select__el" name="member_id" aria-label="' . esc_attr__( 'New captain', 'cgc' ) . '">';
		foreach ( $others as $member ) {
			echo '<option value="' . esc_attr( (string) $member['id'] ) . '">' . esc_html( (string) $member['display_name'] ) . '</option>';
		}
		echo '</select></span> <button type="submit" class="bw-btn bw-btn--secondary bw-btn--sm">' . esc_html__( 'Make captain', 'cgc' ) . '</button></form>';
	}

	/**
	 * Makes another team member the captain. The change is audited.
	 */
	public static function handle_captain(): void {
		check_admin_referer( 'cgc_admin_captain', '_cgc_nonce' );
		if ( ! current_user_can( 'cgc_manage_tournament' ) ) {
			wp_die( esc_html__( 'You do not have permission to do that.', 'cgc' ), '', array( 'response' => 403 ) );
		}
		self::scoped( 'cgc_act_on_team', isset( $_POST['team_id'] ) ? absint( $_POST['team_id'] ) : 0, 'cgc_manage_tournament' );
		$done = TeamRepository::change_captain( isset( $_POST['team_id'] ) ? absint( $_POST['team_id'] ) : 0, isset( $_POST['member_id'] ) ? absint( $_POST['member_id'] ) : 0, __( 'an organiser', 'cgc' ) );
		self::back( self::SLUG, $done, __( 'The captain was changed.', 'cgc' ) );
	}

	/**
	 * Approves a paid team whose players are verified.
	 */
	public static function handle_approve(): void {
		check_admin_referer( 'cgc_admin_approve', '_cgc_nonce' );
		if ( ! current_user_can( 'cgc_manage_tournament' ) ) {
			wp_die( esc_html__( 'You do not have permission to do that.', 'cgc' ), '', array( 'response' => 403 ) );
		}
		self::scoped( 'cgc_act_on_team', isset( $_POST['team_id'] ) ? absint( $_POST['team_id'] ) : 0, 'cgc_manage_tournament' );
		$done = Registration::approve_team( isset( $_POST['team_id'] ) ? absint( $_POST['team_id'] ) : 0 );
		self::back( self::SLUG, $done, __( 'Team approved.', 'cgc' ) );
	}

	/**
	 * Stops an action on something outside the region or tournament the admin looks after (AdminScope).
	 *
	 * @param string $meta_cap A meta capability of AdminScope, such as cgc_act_on_team.
	 * @param int    $id       The team, member, payment, group, region or tournament being changed.
	 * @param string $cap      The plain capability the action needs.
	 */
	public static function scoped( string $meta_cap, int $id, string $cap ): void {
		if ( ! current_user_can( $meta_cap, $id, $cap ) ) {
			wp_die( esc_html__( 'That is outside the region or tournament you look after, so you cannot change it.', 'cgc' ), '', array( 'response' => 403 ) );
		}
	}

	/**
	 * Stops a change of a team's region unless the admin looks after both the team and the new region ("no region"
	 * needs the whole tournament).
	 *
	 * @param int    $team_id   Team.
	 * @param int    $region_id New region, 0 for none.
	 * @param string $cap       The plain capability the action needs.
	 */
	public static function scoped_region_change( int $team_id, int $region_id, string $cap ): void {
		self::scoped( 'cgc_act_on_team', $team_id, $cap );
		$team = TeamRepository::get( $team_id );
		if ( $region_id > 0 ) {
			self::scoped( 'cgc_act_on_region', $region_id, $cap );
		} elseif ( null !== $team ) {
			self::scoped( 'cgc_act_on_tournament', (int) $team['tournament_id'], $cap );
		}
	}

	/**
	 * Leaves a message and goes back to a screen. Never returns.
	 *
	 * @param string        $page    Screen slug.
	 * @param bool|WP_Error $result  Outcome.
	 * @param string        $success Message on success.
	 */
	public static function back( string $page, bool|WP_Error $result, string $success ): never {
		$flash = is_wp_error( $result ) ? Portal::flash( 'error', $result->get_error_message() ) : Portal::flash( 'success', $success );
		$args  = array(
			'page'  => $page,
			'cgc_f' => $flash,
		);
		// Nonce checked by the caller.
		if ( isset( $_POST['tournament'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing
			$args['tournament'] = absint( $_POST['tournament'] ); // phpcs:ignore WordPress.Security.NonceVerification.Missing
		}
		if ( isset( $_POST['group'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing
			$args['group'] = absint( $_POST['group'] ); // phpcs:ignore WordPress.Security.NonceVerification.Missing
		}
		wp_safe_redirect( add_query_arg( $args, admin_url( 'admin.php' ) ) );
		exit;
	}

	/**
	 * Opens a screen: page header and the one-time message.
	 *
	 * @param string $title Screen title.
	 * @param string $lede  One sentence under the title.
	 */
	public static function open( string $title, string $lede ): void {
		echo '<div class="wrap bw-wrap"><div class="bw-admin bw-page">';
		echo '<header class="bw-pagehead"><div class="bw-pagehead__titles"><p class="bw-pagehead__eyebrow">' . esc_html__( 'CGC Championship', 'cgc' ) . '</p><h1 class="bw-pagehead__h1">' . esc_html( $title ) . '</h1><p class="bw-pagehead__lede">' . esc_html( $lede ) . '</p></div></header>';
		self::demo_banner();
		$flash = isset( $_GET['cgc_f'] ) ? Portal::take_flash( sanitize_key( wp_unslash( (string) $_GET['cgc_f'] ) ) ) : null; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Reads a one-time message id only.
		if ( null !== $flash ) {
			$ok = 'success' === $flash['tone'];
			echo '<div class="bw-notice ' . ( $ok ? 'bw-notice--success' : 'bw-notice--danger' ) . '" role="' . ( $ok ? 'status' : 'alert' ) . '"><i class="bw-icon bw-notice__icon" data-lucide="' . ( $ok ? 'circle-check' : 'circle-alert' ) . '"></i><div class="bw-notice__body"><p class="bw-notice__text">' . esc_html( $flash['message'] ) . '</p></div></div>';
		}
	}

	/**
	 * Closes a screen.
	 */
	public static function close(): void {
		echo '</div></div>';
	}

	/**
	 * A tournament drop-down when there is more than one.
	 *
	 * @param string $page          Screen slug.
	 * @param int    $tournament_id Selected tournament.
	 */
	public static function tournament_picker( string $page, int $tournament_id ): void {
		$all = TournamentRepository::all();
		if ( count( $all ) < 2 ) {
			return;
		}
		echo '<form method="get" class="bw-toolbar"><input type="hidden" name="page" value="' . esc_attr( $page ) . '"><label for="cgc-tournament" class="bw-field__label">' . esc_html__( 'Tournament', 'cgc' ) . '</label> <span class="bw-select"><select id="cgc-tournament" class="bw-select__el" name="tournament">';
		foreach ( $all as $tournament ) {
			echo '<option value="' . esc_attr( (string) $tournament['id'] ) . '"' . selected( (int) $tournament['id'], $tournament_id, false ) . '>' . esc_html( (string) $tournament['name'] ) . '</option>';
		}
		echo '</select></span> <button type="submit" class="bw-btn bw-btn--secondary bw-btn--sm">' . esc_html__( 'Show', 'cgc' ) . '</button></form>';
	}

	/**
	 * Tournament chosen in the address, or the default one.
	 */
	public static function tournament_id(): int {
		$id = isset( $_GET['tournament'] ) ? absint( $_GET['tournament'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only screen filter.
		return null !== TournamentRepository::get( $id ) ? $id : TournamentRepository::default_id();
	}

	/**
	 * Status badge for a payment.
	 *
	 * @param array<string, mixed> $payment Payment row.
	 */
	public static function payment_badge( array $payment ): string {
		$classes = array(
			'paid'     => 'bw-badge bw-badge--success',
			'pending'  => 'bw-badge bw-badge--warning',
			'refunded' => 'bw-badge bw-badge--neutral',
			'failed'   => 'bw-badge bw-badge--danger',
		);
		$class   = $classes[ (string) $payment['status'] ] ?? 'bw-badge bw-badge--neutral';
		if ( 'paid' === $payment['status'] && 1 === (int) ( $payment['refund_confirmed'] ?? 0 ) ) {
			// The provider gave the money back but the site could not mark it: say so, and keep the Refund button to finish saving.
			return '<span class="bw-badge bw-badge--warning">' . esc_html__( 'Refunded, not saved yet', 'cgc' ) . '</span>';
		}
		return '<span class="' . esc_attr( $class ) . '">' . esc_html( PaymentService::status_label( $payment ) ) . '</span>';
	}

	/**
	 * An empty state panel.
	 *
	 * @param string $title Title.
	 * @param string $text  One sentence.
	 */
	public static function empty_state( string $title, string $text ): void {
		echo '<div class="bw-empty"><i class="bw-icon bw-icon--28 bw-empty__icon" data-lucide="archive"></i><h3 class="bw-empty__title">' . esc_html( $title ) . '</h3><p class="bw-empty__text">' . esc_html( $text ) . '</p></div>';
	}

	/**
	 * Shows a UTC database time in the site's time zone, with the zone's name, such as "5 May 2027 14:00 BST".
	 *
	 * @param string $mysql Time as Y-m-d H:i:s in UTC.
	 */
	public static function date_long( string $mysql ): string {
		$stamp = strtotime( $mysql . ' UTC' );
		return false === $stamp ? $mysql : str_replace( 'GMT+0000', 'GMT', (string) wp_date( 'j M Y H:i T', $stamp ) );
	}

	/**
	 * Shows a UTC database time in the site's timezone.
	 *
	 * @param string $mysql Time as Y-m-d H:i:s in UTC.
	 */
	public static function date( string $mysql ): string {
		$stamp = strtotime( $mysql . ' UTC' );
		return false === $stamp ? $mysql : wp_date( 'j M Y H:i', $stamp );
	}
}
