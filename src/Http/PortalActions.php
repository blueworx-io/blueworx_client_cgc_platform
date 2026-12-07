<?php
/**
 * Player portal form handlers.
 *
 * @package CGC\Championship
 */

declare(strict_types=1);

namespace CGC\Championship\Http;

use CGC\Championship\Domain\Registration\Eligibility;
use CGC\Championship\Infrastructure\HandicapService;
use CGC\Championship\Infrastructure\MagicLink;
use CGC\Championship\Infrastructure\PlayerRepository;
use CGC\Championship\Infrastructure\RateLimiter;
use CGC\Championship\Infrastructure\Registration;
use WP_Error;

/**
 * Handles the portal's forms (admin-post.php). Every handler checks its nonce first. Handlers for
 * visitors who are not signed in (sign up, sign in, sign-in link) are also registered for them; the
 * rest need a signed-in user with the cgc_play capability. The rules live in the Infrastructure
 * services these call; a REST route would call the same ones.
 */
final class PortalActions {

	private const PUBLIC_ACTIONS = array( 'cgc_signup', 'cgc_login', 'cgc_magic_request', 'cgc_magic_login' );

	private const PLAYER_ACTIONS = array(
		'cgc_team_create',
		'cgc_team_pay',
		'cgc_invite_send',
		'cgc_invite_respond',
		'cgc_guardian_claim',
		'cgc_member_remove',
		'cgc_captain_change',
		'cgc_profile_save',
		'cgc_handicap_upload',
	);

	/**
	 * Hooks the handlers.
	 */
	public static function register(): void {
		foreach ( self::PUBLIC_ACTIONS as $action ) {
			add_action( 'admin_post_nopriv_' . $action, array( self::class, 'dispatch' ) );
			add_action( 'admin_post_' . $action, array( self::class, 'dispatch' ) );
		}
		foreach ( self::PLAYER_ACTIONS as $action ) {
			add_action( 'admin_post_' . $action, array( self::class, 'dispatch' ) );
			// A visitor who is not signed in gets a plain "sign in first" message.
			add_action( 'admin_post_nopriv_' . $action, array( self::class, 'dispatch' ) );
		}
	}

	/**
	 * Runs the handler named by the current admin-post action.
	 */
	public static function dispatch(): void {
		$action = isset( $_POST['action'] ) ? sanitize_key( wp_unslash( (string) $_POST['action'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Checked next, once the action is known.
		if ( ! in_array( $action, array_merge( self::PUBLIC_ACTIONS, self::PLAYER_ACTIONS ), true ) ) {
			wp_die( esc_html__( 'Unknown action.', 'cgc' ), '', array( 'response' => 400 ) );
		}
		check_admin_referer( $action, '_cgc_nonce' );

		if ( in_array( $action, self::PLAYER_ACTIONS, true ) && ( ! is_user_logged_in() || ! current_user_can( 'cgc_play' ) ) ) {
			self::finish( new WP_Error( 'cgc_signed_out', __( 'Sign in to a player account first.', 'cgc' ) ) );
		}

		$method = substr( $action, 4 );
		self::$method();
	}

	/**
	 * Creates an account and signs the player in (or emails a sign-in link).
	 */
	private static function signup(): void {
		$input = self::post();
		$made  = Registration::sign_up( $input );
		if ( is_wp_error( $made ) ) {
			self::finish( $made );
		}
		if ( ! empty( $input['passwordless'] ) ) {
			$user = get_userdata( (int) $made );
			if ( false !== $user ) {
				MagicLink::request( (string) $user->user_email );
			}
			self::finish( null, __( 'Account created. Check your email for a sign-in link. It works once and lasts 10 minutes.', 'cgc' ) );
		}
		self::sign_in( (int) $made );
		self::finish( null, __( 'Account created. You are signed in.', 'cgc' ) );
	}

	/**
	 * Signs in with email and password.
	 */
	private static function login(): void {
		$input = self::post();
		$email = sanitize_email( (string) ( $input['email'] ?? '' ) );
		if ( ! RateLimiter::allow( 'login-ip:' . RateLimiter::client_ip(), 20, 15 * MINUTE_IN_SECONDS )
			|| ! RateLimiter::allow( 'login-mail:' . strtolower( $email ), 8, 15 * MINUTE_IN_SECONDS ) ) {
			self::finish( new WP_Error( 'cgc_rate_limited', __( 'Too many sign-in attempts. Try again in 15 minutes.', 'cgc' ) ) );
		}
		$user = wp_signon(
			array(
				'user_login'    => $email,
				'user_password' => (string) ( $input['password'] ?? '' ),
				'remember'      => true,
			),
			is_ssl()
		);
		if ( is_wp_error( $user ) ) {
			self::finish( new WP_Error( 'cgc_bad_login', __( 'That email and password do not match. You can ask for a sign-in link instead.', 'cgc' ) ) );
		}
		wp_set_current_user( (int) $user->ID );
		self::finish( null, __( 'You are signed in.', 'cgc' ) );
	}

	/**
	 * Emails a sign-in link. The answer is the same whether or not the email has an account.
	 */
	private static function magic_request(): void {
		$input = self::post();
		$ok    = MagicLink::request( (string) ( $input['email'] ?? '' ) );
		if ( ! $ok ) {
			self::finish( new WP_Error( 'cgc_rate_limited', __( 'Too many requests. Try again in an hour.', 'cgc' ) ) );
		}
		self::finish( null, __( 'If that email has an account, a sign-in link is on its way. It works once and lasts 10 minutes.', 'cgc' ) );
	}

	/**
	 * Uses a sign-in link (posted from the confirmation button, so mail scanners cannot use it up).
	 */
	private static function magic_login(): void {
		$input = self::post();
		$user  = MagicLink::consume( (string) ( $input['token'] ?? '' ) );
		if ( is_wp_error( $user ) ) {
			self::finish( $user );
		}
		self::sign_in( $user );
		self::finish( null, __( 'You are signed in.', 'cgc' ) );
	}

	/**
	 * Creates the captain's draft team.
	 */
	private static function team_create(): void {
		$input = self::post();
		$made  = Registration::create_team( get_current_user_id(), (string) ( $input['team_name'] ?? '' ), (int) ( $input['location_id'] ?? 0 ) );
		self::finish( is_wp_error( $made ) ? $made : null, __( 'Team created. Invite your partner, then pay the entry fee.', 'cgc' ) );
	}

	/**
	 * Pays the entry fee through the mock gateway.
	 */
	private static function team_pay(): void {
		$input = self::post();
		$paid  = Registration::pay( get_current_user_id(), (int) ( $input['team_id'] ?? 0 ) );
		self::finish( is_wp_error( $paid ) ? $paid : null, __( 'Payment received (demo). Your team is entered.', 'cgc' ) );
	}

	/**
	 * Invites a player by email.
	 */
	private static function invite_send(): void {
		$input = self::post();
		$sent  = Registration::invite(
			get_current_user_id(),
			(int) ( $input['team_id'] ?? 0 ),
			(string) ( $input['email'] ?? '' ),
			(string) ( $input['role'] ?? '' ),
			(int) ( $input['guardian_of'] ?? 0 ),
			(int) ( $input['guardian_is'] ?? 0 )
		);
		if ( is_wp_error( $sent ) ) {
			self::finish( $sent );
		}
		self::finish(
			null,
			/* translators: %s: email address. */
			sprintf( __( 'Invite sent to %s. You can also share this link yourself.', 'cgc' ), $sent['email'] ),
			array( 'invite_link' => $sent['link'] )
		);
	}

	/**
	 * Accepts or declines an invite.
	 */
	private static function invite_respond(): void {
		$input  = self::post();
		$accept = 'accept' === ( $input['choice'] ?? '' );
		$done   = Registration::respond( get_current_user_id(), (string) ( $input['token'] ?? '' ), $accept );
		if ( is_wp_error( $done ) ) {
			self::finish( $done );
		}
		self::finish( null, $accept ? __( 'You have joined the team.', 'cgc' ) : __( 'Invite declined.', 'cgc' ), array(), Portal::url() );
	}

	/**
	 * The captain says they are the parent or guardian of an under-18 player.
	 */
	private static function guardian_claim(): void {
		$input = self::post();
		$done  = Registration::claim_guardian( get_current_user_id(), (int) ( $input['team_id'] ?? 0 ), (int) ( $input['minor_player'] ?? 0 ) );
		self::finish( is_wp_error( $done ) ? $done : null, __( 'You are now the parent or guardian on this team.', 'cgc' ) );
	}

	/**
	 * Removes a member or cancels an invite.
	 */
	private static function member_remove(): void {
		$input = self::post();
		$done  = Registration::remove_member( get_current_user_id(), (int) ( $input['member_id'] ?? 0 ) );
		self::finish( is_wp_error( $done ) ? $done : null, __( 'Removed from the team.', 'cgc' ) );
	}

	/**
	 * The captain hands the captaincy to another member of the team.
	 */
	private static function captain_change(): void {
		$input = self::post();
		$done  = Registration::change_captain( get_current_user_id(), (int) ( $input['member_id'] ?? 0 ) );
		self::finish( is_wp_error( $done ) ? $done : null, __( 'The captain was changed.', 'cgc' ) );
	}

	/**
	 * Saves the player's profile and handicap details.
	 */
	private static function profile_save(): void {
		$player = PlayerRepository::get_by_user( get_current_user_id() );
		if ( null === $player ) {
			self::finish( new WP_Error( 'cgc_no_player', __( 'Your player profile could not be found.', 'cgc' ) ) );
		}
		$saved   = HandicapService::save_profile( (int) $player['id'], self::post() );
		$message = __( 'Profile saved.', 'cgc' );
		if ( ! is_wp_error( $saved ) ) {
			// An index above 28 is capped automatically. Say so, so the player knows what CGC will use.
			$note     = Eligibility::cap_note( null === $saved['handicap_index'] ? null : (float) $saved['handicap_index'] );
			$message .= '' === $note ? '' : ' ' . $note;
		}
		self::finish( is_wp_error( $saved ) ? $saved : null, $message );
	}

	/**
	 * Takes a handicap screenshot.
	 */
	private static function handicap_upload(): void {
		$player = PlayerRepository::get_by_user( get_current_user_id() );
		if ( null === $player ) {
			self::finish( new WP_Error( 'cgc_no_player', __( 'Your player profile could not be found.', 'cgc' ) ) );
		}
		$file = isset( $_FILES['screenshot'] ) && is_array( $_FILES['screenshot'] ) ? $_FILES['screenshot'] : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized,WordPress.Security.NonceVerification.Missing -- Nonce checked in dispatch(); wp_handle_upload() validates the file.
		$made = HandicapService::submit_evidence( (int) $player['id'], $file );
		self::finish( is_wp_error( $made ) ? $made : null, __( 'Screenshot received. An organiser will check your handicap.', 'cgc' ) );
	}

	/**
	 * Signs a user in for this request and the browser.
	 *
	 * @param int $user_id WordPress user.
	 */
	private static function sign_in( int $user_id ): void {
		wp_set_current_user( $user_id );
		wp_set_auth_cookie( $user_id, true, is_ssl() );
	}

	/**
	 * The posted values, unslashed. Each service sanitises what it uses.
	 *
	 * @return array<string, mixed>
	 */
	private static function post(): array {
		return wp_unslash( $_POST ); // phpcs:ignore WordPress.Security.NonceVerification.Missing,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Nonce checked in dispatch(); services validate each field.
	}

	/**
	 * Where to send the person next: the page the form was on, kept on this site.
	 *
	 * @param bool $keep_invite Keep a waiting invite token in the address.
	 */
	private static function return_url( bool $keep_invite = true ): string {
		$posted = isset( $_POST['cgc_return'] ) ? esc_url_raw( wp_unslash( (string) $_POST['cgc_return'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Nonce checked in dispatch().
		$url    = wp_validate_redirect( $posted, Portal::url() );
		return $keep_invite ? $url : remove_query_arg( array( 'cgc_invite', 'cgc_magic', 'cgc_f' ), $url );
	}

	/**
	 * Leaves a message and sends the person back. Never returns.
	 *
	 * @param WP_Error|null         $error   An error to show, or null for success.
	 * @param string                $success Message when there is no error.
	 * @param array<string, string> $extra   Extra values for the view.
	 * @param string                $to      Address to go to. Defaults to the page the form was on.
	 */
	private static function finish( ?WP_Error $error, string $success = '', array $extra = array(), string $to = '' ): never {
		$flash = null === $error
			? Portal::flash( 'success', $success, $extra )
			: Portal::flash( 'error', $error->get_error_message() );
		$url   = '' === $to ? self::return_url() : $to;
		wp_safe_redirect( add_query_arg( 'cgc_f', $flash, remove_query_arg( 'cgc_f', $url ) ) );
		exit;
	}
}
