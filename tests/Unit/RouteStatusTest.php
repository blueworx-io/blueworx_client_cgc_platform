<?php
/**
 * Route status tests, against a scripted database.
 *
 * @package CGC\Championship
 */

declare(strict_types=1);

namespace CGC\Championship\Tests\Unit;

use CGC\Championship\Infrastructure\RouteStatus;
use CGC\Championship\Tests\Support\FakeWpdb;
use PHPUnit\Framework\TestCase;

/**
 * The CSV export reads the route of every team: it must do that in a few queries, not several per team.
 */
final class RouteStatusTest extends TestCase {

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
	 * Five teams, one of each kind.
	 *
	 * @return list<array<string, mixed>>
	 */
	private function teams(): array {
		return array(
			array(
				'id'       => 1,
				'status'   => 'withdrawn',
				'group_id' => 10,
			),
			array(
				'id'       => 2,
				'status'   => 'qualified',
				'group_id' => 10,
			),
			array(
				'id'       => 3,
				'status'   => 'active',
				'group_id' => 10,
			),
			array(
				'id'       => 4,
				'status'   => 'draft',
				'group_id' => null,
			),
			array(
				'id'       => 5,
				'status'   => 'approved',
				'group_id' => 11,
			),
			array(
				'id'       => 6,
				'status'   => 'active',
				'group_id' => 10,
			),
		);
	}

	public function test_the_routes_of_many_teams_take_three_queries(): void {
		$this->db
			->when(
				'/cgc_final_entries/',
				array(
					array(
						'team_id'      => '2',
						'entry_status' => 'qualified',
						'event_name'   => 'South West Regional Final',
						'event_date'   => null,
						'kind'         => 'regional_final',
						'venue_name'   => 'Burnham',
					),
				)
			)
			->when(
				'/cgc_groups/',
				array(
					array(
						'id'                => '10',
						'draw_published_at' => '2027-05-01 09:00:00',
					),
					array(
						'id'                => '11',
						'draw_published_at' => null,
					),
				)
			)
			->when(
				'/cgc_matches/',
				array(
					// Newest first, like the query asks.
					array(
						'group_id'            => '10',
						'team_a_id'           => '3',
						'team_b_id'           => '9',
						'bracket'             => 'main',
						'round_no'            => '2',
						'status'              => 'scheduled',
						'winner_team_id'      => null,
						'loser_next_match_id' => null,
						'next_match_id'       => '40',
					),
					array(
						'group_id'            => '10',
						'team_a_id'           => '3',
						'team_b_id'           => '6',
						'bracket'             => 'main',
						'round_no'            => '1',
						'status'              => 'completed',
						'winner_team_id'      => '3',
						'loser_next_match_id' => '30',
						'next_match_id'       => '35',
					),
				)
			);

		$routes = RouteStatus::for_teams( $this->teams() );

		$this->assertSame( 'Withdrawn', $routes[1]['label'] );
		$this->assertSame( 'Qualified: South West Regional Final, Burnham', $routes[2]['label'] );
		$this->assertSame( 'In Main R2', $routes[3]['label'] );
		$this->assertSame( 'Entry not finished', $routes[4]['label'] );
		$this->assertSame( 'Waiting for the draw', $routes[5]['label'] );
		$this->assertSame( 'Dropped to the 2nd Chance bracket', $routes[6]['label'] );
		$this->assertSame( 'second', $routes[6]['tone'] );
		$this->assertCount( 3, $this->db->log, 'One query each for final entries, groups and matches.' );
	}

	public function test_no_teams_need_no_query(): void {
		$this->assertSame( array(), RouteStatus::for_teams( array() ) );
		$this->assertSame( array(), $this->db->log );
	}
}
