<?php
/**
 * Magic-link sign-in.
 *
 * @package CGC\Championship
 */

declare(strict_types=1);

namespace CGC\Championship\Infrastructure;

use CGC\Championship\Clock;
use CGC\Championship\DemoMode;
use CGC\Championship\Http\Portal;
use WP_Error;
use WP_User;

// Table names come from Schema::table(), never from input.
// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared

/**
 * One-time sign-in links for players who rarely visit (BUILD_BRIEF section 5, Roles).
 *
 * The token is 32 random bytes. Only its SHA-256 hash is stored, it works once, expires after ten
 * minutes and is compared with hash_equals. Requests are rate limited, and the answer to a request
 * never says whether the email has an account.
 */
final class MagicLink {

	public const MINUTES = 10;

	/**
	 * Emails a sign-in link to an existing account. Does nothing visible for an unknown email.
	 *
	 * @param string $email      Address typed by the visitor.
	 * @return bool False only when the visitor asked too often.
	 */
	public static function request( string $email ): bool {
		$email = sanitize_email( $email );
		if ( ! RateLimiter::allow( 'magic-ip:' . RateLimiter::client_ip(), 20, HOUR_IN_SECONDS )
			|| ! RateLimiter::allow( 'magic-mail:' . strtolower( $email ), 5, HOUR_IN_SECONDS ) ) {
			return false;
		}
		// The account lookup, the link and the email all happen after the answer has gone back, so how long the answer
		// takes is the same for every email: it can never show which emails belong to players.
		self::after_answer( fn() => self::send_link( $email ) );
		return true;
	}

	/**
	 * Makes and emails the sign-in link for an email address, when it belongs to a plain player account.
	 *
	 * @param string $email Address typed by the visitor, already cleaned.
	 */
	private static function send_link( string $email ): void {
		$user = is_email( $email ) ? get_user_by( 'email', $email ) : false;
		if ( false === $user || ! self::allowed( $user ) ) {
			return;
		}
		// Whether demo mode is on (or cannot be read) while the link is made: it stays in the outbox even if demo mode
		// is switched off before the email goes out, because a demo link must never be sent for real.
		list( $was_demo, $token ) = Notifier::demo_while_making( fn() => self::issue( (int) $user->ID ) );
		if ( '' === $token ) {
			return;
		}
		Notifier::send(
			(string) $user->user_email,
			'magic-link',
			array(
				'link'    => Portal::url( array( 'cgc_magic' => $token ) ),
				'minutes' => self::MINUTES,
			),
			$was_demo
		);
	}

	/**
	 * Runs a step once the answer to the visitor has been sent. Where the server cannot send the answer early, the step
	 * runs when the request ends, so it still never changes what the answer says.
	 *
	 * @param callable $step The work to do.
	 */
	private static function after_answer( callable $step ): void {
		add_action(
			'shutdown',
			static function () use ( $step ): void {
				if ( function_exists( 'fastcgi_finish_request' ) ) {
					fastcgi_finish_request();
				}
				$step();
			},
			1
		);
	}

	/**
	 * Whether a user may sign in with a link: a plain player account only. Administrators and organisers
	 * sign in through the normal WordPress login, with its password and any two-step checks.
	 *
	 * @param WP_User $user Account.
	 */
	public static function allowed( WP_User $user ): bool {
		return array( Roles::PLAYER ) === array_values( $user->roles ) && ! user_can( $user, 'manage_options' ) && ! user_can( $user, 'cgc_manage_platform' ) && ! user_can( $user, 'cgc_manage_tournament' );
	}

	/**
	 * Creates a token for a user and stores its hash.
	 *
	 * @param int $user_id WordPress user.
	 * @return string The token, or an empty string when it could not be saved.
	 */
	public static function issue( int $user_id ): string {
		global $wpdb;

		$token   = bin2hex( random_bytes( 32 ) );
		$now     = Clock::now();
		$expires = $now->modify( '+' . self::MINUTES . ' minutes' )->format( 'Y-m-d H:i:s' );
		$ok      = $wpdb->insert(
			Schema::table( 'magic_tokens' ),
			array(
				'tenant_id'  => 1,
				'created_at' => $now->format( 'Y-m-d H:i:s' ),
				'updated_at' => $now->format( 'Y-m-d H:i:s' ),
				'is_demo'    => DemoMode::enabled() ? 1 : 0,
				'user_id'    => $user_id,
				'token_hash' => hash( 'sha256', $token ),
				'expires_at' => $expires,
			)
		);
		return false === $ok ? '' : $token;
	}

	/**
	 * Uses a token once.
	 *
	 * @param string $token Token from the link.
	 * @return int|WP_Error The user id to sign in.
	 */
	public static function consume( string $token ): int|WP_Error {
		global $wpdb;

		$fail = new WP_Error( 'cgc_bad_link', __( 'That sign-in link has expired or was already used. Ask for a new one.', 'cgc' ) );
		if ( 1 !== preg_match( '/^[a-f0-9]{64}$/', $token ) || ! RateLimiter::allow( 'magic-use:' . RateLimiter::client_ip(), 30, HOUR_IN_SECONDS ) ) {
			return $fail;
		}
		$hash  = hash( 'sha256', $token );
		$table = Schema::table( 'magic_tokens' );
		$row   = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE token_hash = %s", $hash ), ARRAY_A );
		if ( ! is_array( $row ) || ! hash_equals( (string) $row['token_hash'], $hash ) || null !== $row['used_at'] ) {
			return $fail;
		}
		$owner = get_userdata( (int) $row['user_id'] );
		if ( false === $owner || ! self::allowed( $owner ) ) {
			return $fail;
		}
		$now = Clock::now();
		if ( (string) $row['expires_at'] < $now->format( 'Y-m-d H:i:s' ) ) {
			return $fail;
		}
		// Mark it used first. If another request got there first, no row changes and this one fails.
		$used = $wpdb->query(
			$wpdb->prepare( "UPDATE {$table} SET used_at = %s, updated_at = %s WHERE id = %d AND used_at IS NULL", $now->format( 'Y-m-d H:i:s' ), $now->format( 'Y-m-d H:i:s' ), (int) $row['id'] )
		);
		return 1 === $used ? (int) $row['user_id'] : $fail;
	}
}
