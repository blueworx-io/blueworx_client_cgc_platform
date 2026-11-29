<?php
/**
 * Simple rate limiter.
 *
 * @package CGC\Championship
 */

declare(strict_types=1);

namespace CGC\Championship\Infrastructure;

/**
 * Counts attempts per key in a transient. Good enough to slow guessing and mail flooding in the demo;
 * the production team should put a real limiter in front of the sign-in routes.
 */
final class RateLimiter {

	/**
	 * Records one attempt and says whether it is allowed.
	 *
	 * @param string $bucket         What is being limited, such as "magic:" . email.
	 * @param int    $limit          Attempts allowed in the window.
	 * @param int    $window_seconds Window length in seconds.
	 * @return bool False when the limit is already used up.
	 */
	public static function allow( string $bucket, int $limit, int $window_seconds ): bool {
		// Tests raise the limit so a run of sign-ups does not lock itself out.
		$limit = (int) apply_filters( 'cgc_rate_limit', $limit, $bucket );
		$key   = 'cgc_rl_' . md5( $bucket );
		$count = (int) get_transient( $key );
		if ( $count >= $limit ) {
			return false;
		}
		// Each attempt renews the window, so a steady stream of tries stays blocked.
		set_transient( $key, $count + 1, $window_seconds );
		return true;
	}

	/**
	 * Client address for rate limiting.
	 */
	public static function client_ip(): string {
		return isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( (string) $_SERVER['REMOTE_ADDR'] ) ) : '';
	}
}
