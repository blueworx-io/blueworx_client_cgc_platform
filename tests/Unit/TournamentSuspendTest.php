<?php
/**
 * Suspending and opening a tournament, against a scripted database.
 *
 * @package CGC\Championship
 */

declare(strict_types=1);

namespace CGC\Championship\Tests\Unit;

use CGC\Championship\Infrastructure\TournamentRepository;
use CGC\Championship\Tests\Support\FakeWpdb;
use PHPUnit\Framework\TestCase;

/**
 * A suspended tournament takes no registrations, payments or match changes, and opening it puts back the status it had.
 */
final class TournamentSuspendTest extends TestCase {

	/**
	 * Scripted database.
	 *
	 * @var FakeWpdb
	 */
	private FakeWpdb $db;

	protected function setUp(): void {
		$GLOBALS['cgc_test_options'] = array();
		$this->db                    = new FakeWpdb();
		$GLOBALS['wpdb']             = $this->db; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
	}

	/**
	 * The tournament row the database answers with.
	 *
	 * @param string $status Its status.
	 */
	private function tournament( string $status ): void {
		$this->db->when(
			'/FROM wp_cgc_tournaments WHERE id = 5/',
			array(
				'id'     => '5',
				'status' => $status,
			)
		);
	}

	/**
	 * The status written by the last update of the tournaments table.
	 */
	private function written(): ?string {
		$last = null;
		foreach ( $this->db->updates as $update ) {
			if ( 'wp_cgc_tournaments' === $update[0] ) {
				$last = (string) $update[1]['status'];
			}
		}
		return $last;
	}

	public function test_opening_puts_back_the_status_it_had_before_suspending(): void {
		$this->tournament( 'live' );
		$this->assertTrue( TournamentRepository::suspend( 5 ) );
		$this->assertSame( 'suspended', $this->written() );

		$this->db        = new FakeWpdb();
		$GLOBALS['wpdb'] = $this->db; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		$this->tournament( 'suspended' );
		$this->assertSame( 'live', TournamentRepository::reopen( 5 ) );
		$this->assertSame( 'live', $this->written() );
		$this->assertArrayNotHasKey( 'cgc_tournament_resume_5', $GLOBALS['cgc_test_options'] );
	}

	public function test_a_tournament_suspended_before_the_status_was_kept_opens_to_registering(): void {
		$this->tournament( 'suspended' );
		$this->assertSame( 'registering', TournamentRepository::reopen( 5 ) );
		$this->assertSame( 'registering', $this->written() );
	}

	public function test_suspending_twice_keeps_the_first_status(): void {
		$this->tournament( 'suspended' );
		$GLOBALS['cgc_test_options']['cgc_tournament_resume_5'] = 'live';
		$this->assertFalse( TournamentRepository::suspend( 5 ) );
		$this->assertSame( 'live', $GLOBALS['cgc_test_options']['cgc_tournament_resume_5'] );
		$this->assertNull( $this->written() );
	}

	public function test_an_open_tournament_cannot_be_opened_again(): void {
		$this->tournament( 'registering' );
		$this->assertFalse( TournamentRepository::reopen( 5 ) );
		$this->assertNull( $this->written() );
	}

	public function test_a_suspended_tournament_refuses_changes_and_an_open_one_allows_them(): void {
		$this->tournament( 'suspended' );
		$refused = TournamentRepository::refuse_if_suspended( 5 );
		$this->assertInstanceOf( \WP_Error::class, $refused );
		$this->assertSame( 'cgc_tournament_suspended', $refused->get_error_code() );

		$this->db        = new FakeWpdb();
		$GLOBALS['wpdb'] = $this->db; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		$this->tournament( 'live' );
		$this->assertNull( TournamentRepository::refuse_if_suspended( 5 ) );
	}

	public function test_a_team_or_a_match_of_a_suspended_tournament_is_refused(): void {
		$this->db->when( '/FROM wp_cgc_teams tm JOIN wp_cgc_tournaments/', 'suspended' )
			->when( '/FROM wp_cgc_matches m JOIN wp_cgc_stages/', 'suspended' );
		$this->assertSame( 'cgc_tournament_suspended', TournamentRepository::refuse_if_suspended_team( 7 )?->get_error_code() );
		$this->assertSame( 'cgc_tournament_suspended', TournamentRepository::refuse_if_suspended_match( 9 )?->get_error_code() );

		$this->db        = new FakeWpdb();
		$GLOBALS['wpdb'] = $this->db; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		$this->db->when( '/FROM wp_cgc_teams tm JOIN wp_cgc_tournaments/', 'registering' );
		$this->assertNull( TournamentRepository::refuse_if_suspended_team( 7 ) );
		$this->assertNull( TournamentRepository::refuse_if_suspended_match( 9 ), 'A match that cannot be found is left to the match rules.' );
	}
}
