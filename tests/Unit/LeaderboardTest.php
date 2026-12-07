<?php
/**
 * Regional Final tie-break tests.
 *
 * @package CGC\Championship
 */

declare(strict_types=1);

namespace CGC\Championship\Tests\Unit;

use CGC\Championship\Domain\Finals\Leaderboard;
use PHPUnit\Framework\TestCase;

/**
 * Points, then countback over the last 9, 6, 3 and 1 holes, then the lower combined index, then a recorded random draw.
 */
final class LeaderboardTest extends TestCase {

	/**
	 * A team whose 18 holes score the given points.
	 *
	 * @param int             $id    Team id.
	 * @param array<int, int> $holes Points by hole (missing holes score 2).
	 * @param float|null      $index Combined index.
	 * @return array{team_id: int, points: int, holes: array<int, int>, combined_index: float|null}
	 */
	private function team( int $id, array $holes = array(), ?float $index = 10.0 ): array {
		$all = array();
		for ( $h = 1; $h <= 18; $h++ ) {
			$all[ $h ] = $holes[ $h ] ?? 2;
		}
		return array(
			'team_id'        => $id,
			'points'         => array_sum( $all ),
			'holes'          => $all,
			'combined_index' => $index,
		);
	}

	/**
	 * Team ids in finishing order.
	 *
	 * @param list<array<string, mixed>> $ranked Result of rank().
	 * @return list<int>
	 */
	private function order( array $ranked ): array {
		return array_map( static fn( array $r ): int => $r['team_id'], $ranked );
	}

	public function test_more_points_wins(): void {
		$ranked = Leaderboard::rank( array( $this->team( 1, array( 1 => 0 ) ), $this->team( 2, array( 1 => 3 ) ) ), 's' );

		$this->assertSame( array( 2, 1 ), $this->order( $ranked ) );
		$this->assertSame( '', $ranked[1]['decided_by'] );
		$this->assertFalse( Leaderboard::needs_draw( $ranked ) );
	}

	public function test_countback_uses_the_last_nine_holes_first(): void {
		// Same total: team 1 scores its extra point on hole 12 (last 9), team 2 on hole 2.
		$a = $this->team(
			1,
			array(
				12 => 3,
				3  => 1,
			)
		);
		$b = $this->team(
			2,
			array(
				2  => 3,
				14 => 1,
			)
		);
		$this->assertSame( $a['points'], $b['points'] );

		$ranked = Leaderboard::rank( array( $b, $a ), 's' );

		$this->assertSame( array( 1, 2 ), $this->order( $ranked ) );
		$this->assertSame( 'countback_9', $ranked[1]['decided_by'] );
	}

	public function test_countback_moves_on_to_the_last_six_three_and_one(): void {
		// Equal on the last 9; team 1 is ahead on the last 6.
		$a = $this->team(
			1,
			array(
				15 => 3,
				10 => 1,
			)
		);
		$b = $this->team(
			2,
			array(
				11 => 3,
				17 => 1,
			)
		);
		$this->assertSame( 'countback_6', Leaderboard::rank( array( $b, $a ), 's' )[1]['decided_by'] );

		// Equal on the last 9 and 6; team 1 is ahead on the last 3.
		$c      = $this->team(
			3,
			array(
				17 => 3,
				13 => 1,
			)
		);
		$d      = $this->team(
			4,
			array(
				14 => 3,
				18 => 1,
			)
		);
		$ranked = Leaderboard::rank( array( $d, $c ), 's' );
		$this->assertSame( array( 3, 4 ), $this->order( $ranked ) );
		$this->assertSame( 'countback_3', $ranked[1]['decided_by'] );

		// Equal everywhere but the final hole.
		$e      = $this->team(
			5,
			array(
				18 => 3,
				16 => 1,
			)
		);
		$f      = $this->team(
			6,
			array(
				17 => 3,
				18 => 1,
			)
		);
		$ranked = Leaderboard::rank( array( $f, $e ), 's' );
		$this->assertSame( array( 5, 6 ), $this->order( $ranked ) );
		$this->assertSame( 'countback_1', $ranked[1]['decided_by'] );
	}

	public function test_a_lower_combined_index_wins_when_the_countback_is_level(): void {
		$ranked = Leaderboard::rank( array( $this->team( 1, array(), 14.5 ), $this->team( 2, array(), 9.0 ) ), 's' );

		$this->assertSame( array( 2, 1 ), $this->order( $ranked ) );
		$this->assertSame( 'combined_index', $ranked[1]['decided_by'] );
	}

	public function test_a_recorded_random_draw_splits_a_tie_nothing_else_can_and_repeats_from_its_seed(): void {
		$teams = array( $this->team( 1 ), $this->team( 2 ), $this->team( 3 ) );
		$first = Leaderboard::rank( $teams, 'draw-seed' );
		$again = Leaderboard::rank( array_reverse( $teams ), 'draw-seed' );

		$this->assertSame( $this->order( $first ), $this->order( $again ), 'The draw does not depend on the order the teams arrive in.' );
		$this->assertTrue( Leaderboard::needs_draw( $first ) );
		$this->assertSame( 'random_draw', $first[1]['decided_by'] );
		$orders = array();
		foreach ( range( 1, 12 ) as $n ) {
			$orders[ implode( ',', $this->order( Leaderboard::rank( $teams, 'seed-' . $n ) ) ) ] = true;
		}
		$this->assertGreaterThan( 1, count( $orders ), 'Different seeds give different draws.' );
	}

	public function test_a_missing_index_does_not_stop_the_draw(): void {
		$ranked = Leaderboard::rank( array( $this->team( 1, array(), null ), $this->team( 2, array(), 9.0 ) ), 's' );

		$this->assertTrue( Leaderboard::needs_draw( $ranked ) );
	}
}
