<?php
/**
 * Signs and checks Wedge webhook requests.
 *
 * @package CGC\Championship
 */

declare(strict_types=1);

namespace CGC\Championship\Domain\Wedge;

/**
 * BUILD_BRIEF section 5, "Wedge webhook endpoint": X-CGC-Signature is "sha256=" plus the hex HMAC-SHA256 of the
 * timestamp, a full stop and the raw body, made with the shared secret. X-CGC-Timestamp (Unix seconds) must be
 * within 300 seconds of now, in either direction. The comparison uses hash_equals. Pure functions: the caller
 * passes the current time (from CGC\Clock) in.
 */
final class WedgeSignature {

	public const WINDOW_SECONDS = 300;

	/**
	 * The signature header value for a timestamp and raw body.
	 *
	 * @param string $secret    Shared secret.
	 * @param int    $timestamp Unix seconds.
	 * @param string $raw_body  The exact request body.
	 */
	public static function sign( string $secret, int $timestamp, string $raw_body ): string {
		return 'sha256=' . hash_hmac( 'sha256', $timestamp . '.' . $raw_body, $secret );
	}

	/**
	 * Whether a request is genuine and fresh.
	 *
	 * @param string $secret           Shared secret. An empty secret never verifies.
	 * @param string $timestamp_header X-CGC-Timestamp value.
	 * @param string $signature_header X-CGC-Signature value.
	 * @param string $raw_body         The exact request body.
	 * @param int    $now              Current Unix time.
	 */
	public static function verify( string $secret, string $timestamp_header, string $signature_header, string $raw_body, int $now ): bool {
		if ( '' === $secret || 1 !== preg_match( '/^[0-9]{1,12}$/', $timestamp_header ) ) {
			return false;
		}
		$timestamp = (int) $timestamp_header;
		if ( abs( $now - $timestamp ) > self::WINDOW_SECONDS ) {
			return false;
		}
		return hash_equals( self::sign( $secret, $timestamp, $raw_body ), trim( $signature_header ) );
	}
}
