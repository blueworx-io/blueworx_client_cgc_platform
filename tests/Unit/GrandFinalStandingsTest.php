<?php
/**
 * Grand Final leaderboard tests.
 *
 * @package CGC\Championship
 */

declare(strict_types=1);

namespace CGC\Championship\Tests\Unit;

use CGC\Championship\Domain\Finals\GrandFinalStandings;
use PHPUnit\Framework\TestCase;

/**
 * Three configurable rounds feeding one leaderboard.
 */
final class GrandFinalStandingsTest extends TestCase {

	/**
	 * A Stableford round.
	 *
	 * @param array<int, int> $points Points by team id.
	 * @return array{format: string, scores: list<array{team_id: int, points: int, holes: array<int, int>}>, winner_team_id: null}
	 */
	private function round( array $points ): array {
		$scores = array();
		foreach ( $points as $team => $total ) {
			$scores[] = array(
				'team_id' => $team,
				'points'  => $total,
				'holes'   => array( 18 => 2 ),
			);
		}
		return array(
			'format'         => GrandFinalStandings::STABLEFORD,
			'scores'         => $scores,
			'winner_team_id' => null,
		);
	}

	public function test_every_round_is_better_ball_stableford_by_default(): void {
		$this->assertSame( array( 'fourball_stableford', 'fourball_stableford', 'fourball_stableford' ), GrandFinalStandings::default_formats( 3 ) );
	}

	public function test_rounds_add_up_into_one_leaderboard(): void {
		$rounds = array(
			$this->round(
				array(
					1 => 40,
					2 => 36,
					3 => 30,
				)
			),
			$this->round(
				array(
					1 => 30,
					2 => 38,
					3 => 31,
				)
			),
			$this->round(
				array(
					1 => 31,
					2 => 30,
					3 => 40,
				)
			),
		);

		$ranked = GrandFinalStandings::standings( $rounds, array(), array( 1, 2, 3 ), 's' );

		$this->assertSame( array( 2, 1, 3 ), array_column( $ranked, 'team_id' ) );
		$this->assertSame( array( 104, 101, 101 ), array_column( $ranked, 'points' ) );
	}

	public function test_a_matchplay_final_puts_its_winner_first_even_with_fewer_points(): void {
		$rounds   = array(
			$this->round(
				array(
					1 => 40,
					2 => 38,
					3 => 20,
				)
			),
			$this->round(
				array(
					1 => 40,
					2 => 36,
					3 => 20,
				)
			),
		);
		$rounds[] = array(
			'format'         => GrandFinalStandings::MATCHPLAY,
			'scores'         => array(),
			'winner_team_id' => 2,
		);

		$ranked = GrandFinalStandings::standings( $rounds, array(), array( 1, 2, 3 ), 's' );

		$this->assertSame( array( 2, 1, 3 ), array_column( $ranked, 'team_id' ) );
		$this->assertSame( array( 'won', 'lost', '' ), array_column( $ranked, 'matchplay' ) );
		$this->assertSame( array( 1, 2, 3 ), array_column( $ranked, 'rank' ) );
	}

	public function test_the_matchplay_finalists_are_the_top_two_of_the_earlier_rounds(): void {
		$earlier = array(
			$this->round(
				array(
					1 => 40,
					2 => 38,
					3 => 39,
				)
			),
		);

		$this->assertSame( array( 1, 3 ), GrandFinalStandings::finalists( $earlier, array(), array( 1, 2, 3 ), 's' ) );
	}

	public function test_a_matchplay_winner_who_was_not_a_finalist_is_ignored(): void {
		$rounds   = array(
			$this->round(
				array(
					1 => 40,
					2 => 38,
					3 => 20,
				)
			),
		);
		$rounds[] = array(
			'format'         => GrandFinalStandings::MATCHPLAY,
			'scores'         => array(),
			'winner_team_id' => 3,
		);

		$this->assertSame( array( 1, 2, 3 ), array_column( GrandFinalStandings::standings( $rounds, array(), array( 1, 2, 3 ), 's' ), 'team_id' ) );
	}
}
