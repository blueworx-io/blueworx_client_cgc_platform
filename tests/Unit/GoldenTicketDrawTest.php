<?php
/**
 * Golden Ticket draw tests.
 *
 * @package CGC\Championship
 */

declare(strict_types=1);

namespace CGC\Championship\Tests\Unit;

use CGC\Championship\Domain\Finals\GoldenTicketDraw;
use PHPUnit\Framework\TestCase;

/**
 * Only eligible teams are drawn, and the same seed gives the same draw.
 */
final class GoldenTicketDrawTest extends TestCase {

	private const CUTOFF = '2027-04-08 22:59:59';

	/**
	 * A team row.
	 *
	 * @param int         $id      Team id.
	 * @param string      $country Country of the playing location.
	 * @param string|null $paid    Paid at (UTC).
	 * @param string      $status  Team status.
	 * @return array{id: int, status: string, paid_at: string|null, country: string}
	 */
	private function team( int $id, string $country = 'United Kingdom', ?string $paid = '2027-03-01 10:00:00', string $status = 'approved' ): array {
		return array(
			'id'      => $id,
			'status'  => $status,
			'paid_at' => $paid,
			'country' => $country,
		);
	}

	public function test_only_uk_ireland_and_europe_teams_that_paid_by_the_cutoff_are_eligible(): void {
		$teams = array(
			$this->team( 1 ),
			$this->team( 2, 'Ireland' ),
			$this->team( 3, 'Belgium' ),
			$this->team( 4, 'Netherlands' ),
			$this->team( 5, 'Canada' ),
			$this->team( 6, 'United Kingdom', '2027-04-08 22:59:59' ),
			$this->team( 7, 'United Kingdom', '2027-04-08 23:00:00' ),
			$this->team( 8, 'United Kingdom', null, 'draft' ),
			$this->team( 9, 'United Kingdom', '2027-03-01 10:00:00', 'withdrawn' ),
			$this->team( 10, 'United Kingdom', null ),
			$this->team( 11, 'Australia' ),
			$this->team( 12, 'United Kingdom', '2027-03-01 10:00:00', 'dq' ),
		);

		$this->assertSame( array( 1, 2, 3, 4, 6 ), GoldenTicketDraw::eligible( $teams, self::CUTOFF ) );
	}

	public function test_the_region_an_organiser_set_by_hand_wins_over_the_country(): void {
		$teams = array(
			array(
				'id'          => 1,
				'status'      => 'approved',
				'paid_at'     => '2027-03-01 10:00:00',
				'country'     => 'Canada',
				'region_kind' => 'uk_region',
			),
			array(
				'id'          => 2,
				'status'      => 'approved',
				'paid_at'     => '2027-03-01 10:00:00',
				'country'     => 'United Kingdom',
				'region_kind' => 'row',
			),
			array(
				'id'          => 3,
				'status'      => 'approved',
				'paid_at'     => '2027-03-01 10:00:00',
				'country'     => 'Ireland',
				'region_kind' => '',
			),
		);

		$this->assertSame( array( 1, 3 ), GoldenTicketDraw::eligible( $teams, self::CUTOFF ) );
	}

	public function test_the_draw_picks_four_eligible_teams_and_only_those(): void {
		$eligible = range( 100, 140 );

		$winners = GoldenTicketDraw::pick( $eligible, 'seed-1' );

		$this->assertCount( 4, $winners );
		$this->assertSame( $winners, array_values( array_unique( $winners ) ) );
		$this->assertSame( array(), array_diff( $winners, $eligible ) );
	}

	public function test_the_same_seed_repeats_exactly_whatever_the_order_of_the_list(): void {
		$eligible = range( 100, 140 );

		$first = GoldenTicketDraw::pick( $eligible, 'abc123' );

		$this->assertSame( $first, GoldenTicketDraw::pick( $eligible, 'abc123' ) );
		$this->assertSame( $first, GoldenTicketDraw::pick( array_reverse( $eligible ), 'abc123' ) );
	}

	public function test_a_different_seed_gives_a_different_draw(): void {
		$eligible = range( 100, 140 );
		$draws    = array();
		foreach ( range( 1, 10 ) as $n ) {
			$draws[ implode( ',', GoldenTicketDraw::pick( $eligible, 'seed-' . $n ) ) ] = true;
		}

		$this->assertGreaterThan( 1, count( $draws ) );
	}

	public function test_fewer_eligible_teams_than_tickets_draws_them_all(): void {
		$this->assertCount( 2, GoldenTicketDraw::pick( array( 5, 9 ), 'x' ) );
		$this->assertSame( array(), GoldenTicketDraw::pick( array(), 'x' ) );
	}

	public function test_the_full_order_starts_with_the_winners_so_a_reassigned_ticket_goes_to_the_next_team(): void {
		$eligible = range( 1, 12 );
		$order    = GoldenTicketDraw::order( $eligible, 'seed' );

		$this->assertCount( 12, $order );
		$this->assertSame( GoldenTicketDraw::pick( $eligible, 'seed' ), array_slice( $order, 0, 4 ) );
	}
}
