<?php
/**
 * Email notifier tests: which mode an email is delivered in.
 *
 * @package CGC\Championship
 */

declare(strict_types=1);

namespace CGC\Championship\Tests\Unit;

use CGC\Championship\DemoMode;
use CGC\Championship\Domain\Notification\NotificationTypes;
use CGC\Championship\Infrastructure\Notifier;
use CGC\Championship\Tests\Support\FakeWpdb;
use PHPUnit\Framework\TestCase;

/**
 * Real email goes out only when demo mode is known to be off. An email queued in demo mode stays in the outbox,
 * and when the database will not say whether demo mode is on, nothing real is sent.
 */
final class NotifierTest extends TestCase {

	/**
	 * Fake database.
	 *
	 * @var FakeWpdb
	 */
	private FakeWpdb $db;

	protected function setUp(): void {
		$GLOBALS['cgc_test_options']     = array();
		$GLOBALS['cgc_test_environment'] = 'local';
		$GLOBALS['cgc_test_mail']        = array();
	}

	/**
	 * Sets what the options table holds for the switch, or makes reading it fail.
	 *
	 * @param string|null $value The stored value, or null for no row.
	 * @param bool        $fail  Make the read fail.
	 */
	private function switch_is( ?string $value, bool $fail = false ): void {
		$this->db = new FakeWpdb();
		$this->db->when( '/cgc_demo_mode/', FakeWpdb::demo_switch( $value ), $fail );
		$GLOBALS['wpdb'] = $this->db; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		DemoMode::forget();
	}

	/**
	 * The email_log row written by the last send.
	 *
	 * @return array<string, mixed>
	 */
	private function logged(): array {
		$this->assertCount( 1, $this->db->inserts );
		return $this->db->inserts[0][1];
	}

	private function send( bool $was_demo = false ): bool {
		return Notifier::send( 'player@example.com', 'match-notice', array( 'message' => 'Hello' ), $was_demo );
	}

	public function test_any_email_the_site_sends_is_stopped_while_demo_mode_is_on(): void {
		$this->switch_is( '1' );
		$this->assertFalse( Notifier::block_while_demo( null ) );
	}

	public function test_any_email_the_site_sends_is_stopped_while_demo_mode_cannot_be_read(): void {
		$this->switch_is( null, true );
		$this->assertFalse( Notifier::block_while_demo( null ) );
	}

	public function test_any_email_the_site_sends_goes_on_when_demo_mode_is_off(): void {
		$this->switch_is( '0' );
		$this->assertNull( Notifier::block_while_demo( null ) );
	}

	public function test_with_demo_mode_off_the_email_is_sent(): void {
		$this->switch_is( '0' );
		$this->assertTrue( $this->send() );
		$this->assertCount( 1, $GLOBALS['cgc_test_mail'] );
		$this->assertSame( 'sent', $this->logged()['status'] );
		$this->assertSame( 0, $this->logged()['is_demo'] );
	}

	public function test_with_demo_mode_on_the_email_stays_in_the_outbox(): void {
		$this->switch_is( '1' );
		$this->assertTrue( $this->send() );
		$this->assertSame( array(), $GLOBALS['cgc_test_mail'] );
		$this->assertSame( 'logged', $this->logged()['status'] );
		$this->assertSame( 1, $this->logged()['is_demo'] );
		$this->assertNotSame( '', $this->logged()['body_html'] );
	}

	public function test_an_email_queued_in_demo_mode_stays_in_the_outbox_after_demo_mode_is_switched_off(): void {
		$this->switch_is( '0' ); // Switched off while the simulated result was being saved.
		$this->assertTrue( $this->send( true ) );
		$this->assertSame( array(), $GLOBALS['cgc_test_mail'], 'It was a demo email when it was queued.' );
		$this->assertSame( 'logged', $this->logged()['status'] );
		$this->assertSame( 1, $this->logged()['is_demo'] );
	}

	public function test_an_email_queued_outside_demo_mode_is_still_stopped_if_demo_mode_is_switched_on(): void {
		$this->switch_is( '1' );
		$this->assertTrue( $this->send( false ) );
		$this->assertSame( array(), $GLOBALS['cgc_test_mail'] );
		$this->assertSame( 1, $this->logged()['is_demo'] );
	}

	public function test_nothing_real_is_sent_when_the_switch_cannot_be_read(): void {
		$this->switch_is( null, true );
		$this->assertFalse( $this->send(), 'Not sent, and the caller is told.' );
		$this->assertSame( array(), $GLOBALS['cgc_test_mail'], 'An unknown state is not off.' );
		$this->assertSame( 'failed', $this->logged()['status'] );
		$this->assertSame( '', $this->logged()['body_html'], 'No body is kept for a real email.' );
	}

	public function test_a_demo_email_is_still_kept_when_the_switch_cannot_be_read(): void {
		$this->switch_is( null, true );
		$this->assertTrue( $this->send( true ) );
		$this->assertSame( array(), $GLOBALS['cgc_test_mail'] );
		$this->assertSame( 'logged', $this->logged()['status'] );
	}

	public function test_a_link_started_in_demo_mode_is_a_demo_link_even_if_the_switch_reads_off_by_the_end(): void {
		$reads    = 0;
		$this->db = new FakeWpdb();
		// On when the step starts, off when it ends (the lock makes this impossible on a real database; this checks
		// that the answer does not depend on only the last reading).
		$this->db->when(
			'/cgc_demo_mode/',
			static function () use ( &$reads ): array {
				return FakeWpdb::demo_switch( 0 === $reads++ ? '1' : '0' );
			}
		);
		$GLOBALS['wpdb'] = $this->db; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		DemoMode::forget();
		$this->assertSame( array( true, 'token' ), Notifier::demo_while_making( static fn(): string => 'token' ) );
	}

	public function test_a_link_is_made_under_the_match_lock_and_the_lock_is_let_go(): void {
		$this->switch_is( '0' );
		$made = Notifier::demo_while_making( static fn(): string => 'token' );
		$this->assertSame( array( false, 'token' ), $made );
		$lock    = $this->db->position( '/GET_LOCK/' );
		$release = $this->db->position( '/RELEASE_LOCK/' );
		$this->assertNotNull( $lock );
		$this->assertNotNull( $release );
		$this->assertLessThan( $release, $lock );
	}

	public function test_a_link_is_still_made_when_the_database_refuses_named_locks(): void {
		$this->switch_is( '0' );
		$this->db->when( '/GET_LOCK/', null, true );
		$made = Notifier::demo_while_making( static fn(): string => 'token' );
		$this->assertSame( array( false, 'token' ), $made );
		$this->assertNull( $this->db->position( '/RELEASE_LOCK/' ), 'No lock was held, so none is released.' );
	}

	public function test_in_demo_mode_no_notification_template_sends_a_real_email(): void {
		foreach ( NotificationTypes::templates() as $template ) {
			$this->switch_is( '1' );
			$GLOBALS['cgc_test_mail'] = array();
			$this->assertTrue(
				Notifier::send(
					'player@example.com',
					$template,
					array(
						'subject' => 'S',
						'message' => 'M',
						'link'    => 'https://example.com/',
					)
				),
				$template
			);
			$this->assertSame( array(), $GLOBALS['cgc_test_mail'], $template . ' sent a real email in demo mode.' );
			$this->assertSame( 'logged', $this->logged()['status'], $template );
			$this->assertSame( $template, $this->logged()['template'] );
			$this->assertNotSame( '', $this->logged()['body_html'], 'The outbox shows the message.' );
		}
	}
}
