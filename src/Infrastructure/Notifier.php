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
use CGC\Championship\Settings;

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
	 * Puts the last guard on every email the site sends, including WordPress's own: while demo mode is on, or cannot
	 * be read, nothing leaves the site.
	 */
	public static function register(): void {
		add_filter( 'pre_wp_mail', array( self::class, 'block_while_demo' ), 1 );
	}

	/**
	 * Stops a real email while demo mode is on or unknown. Reads the switch again at the moment of sending.
	 *
	 * @param mixed $pre What an earlier filter said: null to go on.
	 * @return mixed False to stop the email, otherwise what came in.
	 */
	public static function block_while_demo( mixed $pre ): mixed {
		return false === DemoMode::state( true ) ? $pre : false;
	}

	/**
	 * Sends one email.
	 *
	 * @param string               $to       Recipient.
	 * @param string               $template Template name, such as "magic-link".
	 * @param array<string, mixed> $data     Values the template uses.
	 * @param bool                 $was_demo Whether demo mode was on when the email was queued. Such an email stays in
	 *                                       the outbox even if demo mode is switched off before it is delivered.
	 * @return bool Whether the message was sent or logged.
	 */
	public static function send( string $to, string $template, array $data, bool $was_demo = false ): bool {
		global $wpdb;

		if ( ! is_email( $to ) || 1 !== preg_match( '/^[a-z0-9-]+$/', $template ) ) {
			return false;
		}
		$message = self::render( $template, $data );
		if ( null === $message ) {
			return false;
		}

		// Read again, not this request's copy: a switch turned on a moment ago must stop this email. The fresh read
		// can only add demo mode: an email queued in demo mode stays in the outbox, and when the database will not
		// say whether demo mode is on, nothing real is sent.
		$state = DemoMode::state( true );
		// The "log" email mode (Super Admin > Platform) keeps every message in the outbox even outside demo mode.
		$demo   = $was_demo || true === $state || 'log' === Settings::get( 'email_mode', 'wp_mail' );
		$status = 'logged';
		if ( ! $demo ) {
			$status = null === $state ? 'failed' : ( wp_mail( $to, $message['subject'], $message['body'] ) ? 'sent' : 'failed' );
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
	 * Runs the step that makes a sign-in link or invite, and says whether demo mode was on (or unreadable) while it ran.
	 *
	 * The step runs holding the same lock as a change of the demo switch, so the switch cannot change in the middle of
	 * it: the answer is the mode the link was made in, and the email is sent in that mode even if demo mode is switched
	 * off before it goes out. On a database that refuses named locks (or when the lock is busy for too long) the step
	 * still runs, and the switch is read before and after it, so it only misses a switch that flips twice inside it.
	 *
	 * @param callable $make Makes the link and returns whatever the caller needs.
	 * @return array{0: bool, 1: mixed} Whether it was demo, and what $make returned.
	 */
	public static function demo_while_making( callable $make ): array {
		$lock = 'cgc_structure_1';
		$held = Db::lock( $lock );
		try {
			$demo   = false !== DemoMode::state( true );
			$result = $make();
			$demo   = $demo || false !== DemoMode::state( true );
		} finally {
			if ( $held ) {
				Db::unlock( $lock );
			}
		}
		return array( $demo, $result );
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
