<?php
/**
 * Email notifier.
 *
 * @package CGC\Championship
 */

declare(strict_types=1);

namespace CGC\Championship\Infrastructure;

use CGC\Championship\Clock;
use CGC\Championship\DemoMode;

// Table names come from Schema::table(), never from input.
// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared

/**
 * All plugin email goes through here (BUILD_BRIEF section 4, Email). In demo mode nothing is sent:
 * the message is written to cgc_email_log, where the outbox screen shows it. Outside demo mode it is
 * sent with wp_mail and the log keeps only the recipient, subject and result (no body, because a body
 * can hold a sign-in link).
 *
 * Templates are files in templates/emails/ that return a subject and body. A theme can replace one
 * by adding cgc/emails/<name>.php.
 */
final class Notifier {

	/**
	 * Sends one email.
	 *
	 * @param string               $to       Recipient.
	 * @param string               $template Template name, such as "magic-link".
	 * @param array<string, mixed> $data     Values the template uses.
	 * @return bool Whether the message was sent or logged.
	 */
	public static function send( string $to, string $template, array $data ): bool {
		global $wpdb;

		if ( ! is_email( $to ) || 1 !== preg_match( '/^[a-z0-9-]+$/', $template ) ) {
			return false;
		}
		$message = self::render( $template, $data );
		if ( null === $message ) {
			return false;
		}

		// Read again, not this request's copy: a switch turned on a moment ago must stop this email.
		$demo   = DemoMode::enabled( true );
		$status = 'logged';
		if ( ! $demo ) {
			$status = wp_mail( $to, $message['subject'], $message['body'] ) ? 'sent' : 'failed';
		}

		$now = Clock::mysql();
		$wpdb->insert(
			Schema::table( 'email_log' ),
			array(
				'tenant_id'  => 1,
				'created_at' => $now,
				'updated_at' => $now,
				'is_demo'    => $demo ? 1 : 0,
				'to_email'   => $to,
				'subject'    => mb_substr( $message['subject'], 0, 191 ),
				'template'   => $template,
				'body_html'  => $demo ? $message['body'] : '',
				'status'     => $status,
			)
		);
		return 'failed' !== $status;
	}

	/**
	 * Newest log rows first.
	 *
	 * @param int $limit Rows to return.
	 * @return list<array<string, mixed>>
	 */
	public static function recent( int $limit = 50 ): array {
		global $wpdb;

		$table = Schema::table( 'email_log' );
		$rows  = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} ORDER BY id DESC LIMIT %d", $limit ), ARRAY_A );
		return is_array( $rows ) ? array_values( $rows ) : array();
	}

	/**
	 * Builds subject and body from a template file.
	 *
	 * @param string               $template Template name.
	 * @param array<string, mixed> $data     Values for the template.
	 * @return array{subject: string, body: string}|null
	 */
	private static function render( string $template, array $data ): ?array {
		$file = locate_template( 'cgc/emails/' . $template . '.php' );
		if ( '' === $file ) {
			$file = dirname( CGC_PLUGIN_FILE ) . '/templates/emails/' . $template . '.php';
		}
		if ( ! is_readable( $file ) ) {
			return null;
		}
		$result = ( static function ( string $path, array $data ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter -- The template file reads $data.
			return include $path;
		} )( $file, $data );
		if ( ! is_array( $result ) || ! isset( $result['subject'], $result['body'] ) ) {
			return null;
		}
		return array(
			'subject' => (string) $result['subject'],
			'body'    => (string) $result['body'],
		);
	}
}
