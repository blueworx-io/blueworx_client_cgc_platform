<?php
/**
 * Scorecard engine tests: a result is worked out from gross scores, never typed.
 *
 * @package CGC\Championship
 */

declare(strict_types=1);

namespace CGC\Championship\Tests\Unit;

use CGC\Championship\Domain\Scoring\ScorecardEngine;
use CGC\Championship\Tests\Support\Fixtures;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

/**
 * BUILD_BRIEF section 2: "Result submission" and "Tie after 18".
 */
final class ScorecardEngineTest extends TestCase {

	/**
	 * Gross scores for a one-on-one match: each player's score on each hole is par plus an offset.
	 *
	 * @param array<int, int> $offsets_a Offset from par for player 1 by hole (missing holes are par).
	 * @param array<int, int> $offsets_b Offset from par for player 2 by hole.
	 * @param int             $holes     How many holes were played.
	 * @return array<int, array<int, int|null>>
	 */
	private function gross( array $offsets_a, array $offsets_b, int $holes = 18 ): array {
		$out = array();
		for ( $hole = 1; $hole <= $holes; $hole++ ) {
			$par             = Fixtures::PARS[ ( $hole - 1 ) % 18 ];
			$out[1][ $hole ] = $par + ( $offsets_a[ $hole ] ?? 0 );
			$out[2][ $hole ] = $par + ( $offsets_b[ $hole ] ?? 0 );
		}
		return $out;
	}

	/**
	 * One player a side.
	 *
	 * @param int $strokes_a Strokes of player 1.
	 * @param int $strokes_b Strokes of player 2.
	 * @return array{0: list<array{player_id: int, strokes: int}>, 1: list<array{player_id: int, strokes: int}>}
	 */
	private function sides( int $strokes_a = 0, int $strokes_b = 0 ): array {
		return array(
			array(
				array(
					'player_id' => 1,
					'strokes'   => $strokes_a,
				),
			),
			array(
				array(
					'player_id' => 2,
					'strokes'   => $strokes_b,
				),
			),
		);
	}

	public function test_the_margin_is_worked_out_from_the_scores(): void {
		list( $a, $b ) = $this->sides();
		// B drops a shot on holes 1 to 3, then every hole is halved: 3 up after 3, still 3 up with 2 to play after 16.
		$out = ScorecardEngine::compute(
			Fixtures::tee(),
			$a,
			$b,
			$this->gross(
				array(),
				array(
					1 => 1,
					2 => 1,
					3 => 1,
				)
			)
		);

		$this->assertSame( ScorecardEngine::FINAL, $out['state'] );
		$this->assertSame( 'a', $out['winner'] );
		$this->assertSame( '3&2', $out['margin_text'] );
		$this->assertSame( 16, $out['holes_played'] );
		$this->assertSame( ScorecardEngine::REGULATION, $out['method'] );
		$this->assertSame( 2, $out['ignored_holes'] );
	}

	public function test_strokes_turn_a_gross_loss_into_a_halved_hole(): void {
		list( $a, $b ) = $this->sides( 0, 1 );
		// Hole 2 has stroke index 1, so B's extra shot there is given back.
		$out = ScorecardEngine::compute( Fixtures::tee(), $a, $b, $this->gross( array(), array( 2 => 1 ), 2 ) );

		$this->assertSame( 'halved', $out['holes'][1]['result'] );
		$this->assertSame( ScorecardEngine::INCOMPLETE, $out['state'] );
		$this->assertNull( $out['winner'] );
	}

	public function test_strokes_per_hole_follow_the_stroke_index(): void {
		$by_hole = ScorecardEngine::strokes_by_hole( Fixtures::tee(), 20 );

		// 20 strokes: one on every hole and a second on stroke indexes 1 and 2 (holes 2 and 11).
		$this->assertSame( 2, $by_hole[2] );
		$this->assertSame( 2, $by_hole[11] );
		$this->assertSame( 1, $by_hole[1] );
		$this->assertCount( 18, $by_hole );
	}

	public function test_level_after_18_is_tied_until_sudden_death_or_a_putt_off(): void {
		list( $a, $b ) = $this->sides();
		$out           = ScorecardEngine::compute( Fixtures::tee(), $a, $b, $this->gross( array(), array() ) );

		$this->assertSame( ScorecardEngine::TIED, $out['state'] );
		$this->assertNull( $out['winner'] );
		$this->assertNull( $out['method'] );
	}

	public function test_an_extra_hole_decides_a_level_match_as_sudden_death(): void {
		list( $a, $b ) = $this->sides();
		$out           = ScorecardEngine::compute( Fixtures::tee(), $a, $b, $this->gross( array(), array( 19 => 1 ), 19 ) );

		$this->assertSame( ScorecardEngine::FINAL, $out['state'] );
		$this->assertSame( ScorecardEngine::SUDDEN_DEATH, $out['method'] );
		$this->assertSame( 'a', $out['winner'] );
		$this->assertSame( '19th hole', $out['margin_text'] );
		$this->assertSame( 19, $out['holes_played'] );
	}

	public function test_a_putt_off_settles_a_level_match_and_keeps_its_detail(): void {
		list( $a, $b ) = $this->sides();
		$out           = ScorecardEngine::compute(
			Fixtures::tee(),
			$a,
			$b,
			$this->gross( array(), array() ),
			array(
				'winner' => 'b',
				'detail' => '  7 ft: 2 holed against 1  ',
			)
		);

		$this->assertSame( ScorecardEngine::FINAL, $out['state'] );
		$this->assertSame( ScorecardEngine::PUTT_OFF, $out['method'] );
		$this->assertSame( 'b', $out['winner'] );
		$this->assertSame( 'putt_off', $out['tiebreak']['method'] );
		$this->assertSame( '7 ft: 2 holed against 1', $out['tiebreak']['detail'] );
	}

	public function test_a_putt_off_needs_a_description(): void {
		list( $a, $b ) = $this->sides();
		$gross         = $this->gross( array(), array() );

		$this->expectException( InvalidArgumentException::class );
		ScorecardEngine::compute(
			Fixtures::tee(),
			$a,
			$b,
			$gross,
			array(
				'winner' => 'a',
				'detail' => ' ',
			)
		);
	}

	public function test_a_putt_off_is_refused_when_the_match_was_already_decided(): void {
		list( $a, $b ) = $this->sides();

		$this->expectException( InvalidArgumentException::class );
		ScorecardEngine::compute(
			Fixtures::tee(),
			$a,
			$b,
			$this->gross(
				array(),
				array(
					1 => 1,
					2 => 1,
					3 => 1,
				)
			),
			array(
				'winner' => 'a',
				'detail' => '7 ft',
			)
		);
	}

	public function test_a_score_that_is_not_a_number_of_shots_is_refused(): void {
		list( $a, $b ) = $this->sides();
		$gross         = $this->gross( array(), array() );
		$gross[1][4]   = 0;

		$this->expectException( InvalidArgumentException::class );
		ScorecardEngine::compute( Fixtures::tee(), $a, $b, $gross );
	}

	public function test_an_unfinished_scorecard_is_incomplete(): void {
		list( $a, $b ) = $this->sides();
		$out           = ScorecardEngine::compute( Fixtures::tee(), $a, $b, $this->gross( array(), array( 5 => 1 ), 9 ) );

		$this->assertSame( ScorecardEngine::INCOMPLETE, $out['state'] );
		$this->assertSame( 9, $out['holes_played'] );
		$this->assertSame( '1 UP thru 9', $out['state_text'] );
	}

	public function test_a_blank_score_is_refused_but_an_explicit_pick_up_is_scored(): void {
		list( $a, $b ) = $this->sides();
		$gross         = $this->gross(
			array(),
			array(
				1 => 1,
				2 => 1,
				3 => 1,
			)
		);
		unset( $gross[2][5] );

		try {
			ScorecardEngine::compute( Fixtures::tee(), $a, $b, $gross );
			$this->fail( 'A blank score on a hole that counts must be refused.' );
		} catch ( InvalidArgumentException $e ) {
			$this->assertStringContainsString( 'hole 5', $e->getMessage() );
		}

		$gross[2][5] = null;
		$out         = ScorecardEngine::compute( Fixtures::tee(), $a, $b, $gross );
		// Hole 5: the pick-up cannot win it, so side A takes it as well and the match ends sooner.
		$this->assertSame( 'a', $out['holes'][4]['result'] );
		$this->assertSame( ScorecardEngine::FINAL, $out['state'] );
	}

	public function test_blank_scores_on_holes_after_the_match_was_decided_are_ignored(): void {
		list( $a, $b ) = $this->sides();
		$gross         = $this->gross(
			array(),
			array(
				1 => 1,
				2 => 1,
				3 => 1,
			)
		);
		unset( $gross[1][17], $gross[2][17], $gross[1][18], $gross[2][18] );

		$out = ScorecardEngine::compute( Fixtures::tee(), $a, $b, $gross );

		$this->assertSame( '3&2', $out['margin_text'] );
	}
}
