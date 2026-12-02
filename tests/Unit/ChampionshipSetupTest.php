<?php
/**
 * Championship setup claim tests, against a scripted database.
 *
 * @package CGC\Championship
 */

declare(strict_types=1);

namespace CGC\Championship\Tests\Unit;

use CGC\Championship\Infrastructure\ChampionshipSetup;
use CGC\Championship\Tests\Support\FakeWpdb;
use PHPUnit\Framework\TestCase;

/**
 * A setup that is still running keeps its claim. The real template write runs in tests/e2e/install.spec.js.
 */
final class ChampionshipSetupTest extends TestCase {

	/**
	 * Scripted database.
	 *
	 * @var FakeWpdb
	 */
	private FakeWpdb $db;

	protected function setUp(): void {
		$this->db        = new FakeWpdb();
		$GLOBALS['wpdb'] = $this->db; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
	}

	/**
	 * Updates made to the claim row.
	 *
	 * @return list<array{0: string, 1: array<string, mixed>, 2: array<string, mixed>}>
	 */
	private function claim_updates(): array {
		return array_values( array_filter( $this->db->updates, static fn( array $u ): bool => 'wp_options' === $u[0] ) );
	}

	public function test_a_running_setup_renews_its_claim_so_nobody_takes_it_over(): void {
		ChampionshipSetup::ensure( 1 );

		$renewals = $this->claim_updates();
		$this->assertNotEmpty( $renewals, 'The claim is renewed while the template is written.' );
		$claim = array_values( array_filter( $this->db->inserts, static fn( array $i ): bool => 'wp_options' === $i[0] ) );
		$this->assertCount( 1, $claim );
		$this->assertSame( $claim[0][1]['option_name'], $renewals[0][2]['option_name'] );
		$this->assertSame( $claim[0][1]['option_value'], $renewals[0][2]['option_value'], 'Only the holder of the token can renew it.' );
		// The claim is let go with the token it holds at the end, so a later owner's claim is never removed.
		$release = $this->db->matching( '/^DELETE FROM wp_options/' );
		$this->assertCount( 1, $release );
	}

	public function test_a_setup_whose_claim_was_taken_over_stops_writing(): void {
		$this->db->when( '/^UPDATE wp_options/', 0 );
		$done = ChampionshipSetup::ensure( 1 );

		$this->assertFalse( $done );
		$stages = array_filter( $this->db->inserts, static fn( array $i ): bool => str_ends_with( $i[0], 'cgc_stages' ) );
		$this->assertSame( array(), $stages, 'Nothing is written once the claim is lost.' );
	}
}
