<?php
/**
 * 2nd Chance penalty tests.
 *
 * @package CGC\Championship
 */

declare(strict_types=1);

namespace CGC\Championship\Tests\Unit;

use CGC\Championship\Domain\Finals\FinalsHandicaps;
use CGC\Championship\Domain\Finals\QualificationRules;
use CGC\Championship\Domain\Handicap\HandicapProfile;
use CGC\Championship\Domain\Handicap\PlayerHandicapInput;
use CGC\Championship\Tests\Support\Fixtures;
use PHPUnit\Framework\TestCase;

/**
 * A 2nd Chance team plays one stroke fewer at the Regional Final and is back to normal at the Grand Final.
 */
final class FinalsHandicapsTest extends TestCase {

	/**
	 * A team's two players with the penalty flag the entry would carry.
	 *
	 * @param string $route      The team's route.
	 * @param string $event_kind regional_final or grand_final.
	 * @return list<PlayerHandicapInput>
	 */
	private function team( string $route, string $event_kind ): array {
		$flag = QualificationRules::penalty_applies( $route, $event_kind );
		return array(
			new PlayerHandicapInput( 1, 8.4, 20, Fixtures::tee(), false, null, null, $flag, 7, 'a' ),
			new PlayerHandicapInput( 2, 17.2, 20, Fixtures::tee(), false, null, null, $flag, 7, 'a' ),
		);
	}

	/**
	 * Strokes of each player.
	 *
	 * @param array<int, PlayerHandicapInput> $players Players.
	 * @param string                          $scope   per_player or per_team.
	 * @return list<int>
	 */
	private function strokes( array $players, string $scope = 'per_player' ): array {
		$profile = FinalsHandicaps::profile( HandicapProfile::cgc(), 1, $scope );
		return array_map( static fn( $r ): int => $r->strokes, FinalsHandicaps::calculate( $players, $profile ) );
	}

	public function test_a_second_chance_team_gets_one_stroke_fewer_at_the_regional_final(): void {
		$normal    = $this->strokes( $this->team( 'main', 'regional_final' ) );
		$penalised = $this->strokes( $this->team( 'second_chance', 'regional_final' ) );

		$this->assertSame( array( $normal[0] - 1, $normal[1] - 1 ), $penalised );
	}

	public function test_the_penalty_is_removed_at_the_grand_final(): void {
		$normal = $this->strokes( $this->team( 'main', 'grand_final' ) );

		$this->assertSame( $normal, $this->strokes( $this->team( 'second_chance', 'grand_final' ) ) );
	}

	public function test_per_team_takes_the_stroke_once_from_the_highest_handicap(): void {
		$normal    = $this->strokes( $this->team( 'main', 'regional_final' ), 'per_team' );
		$penalised = $this->strokes( $this->team( 'second_chance', 'regional_final' ), 'per_team' );

		$this->assertSame( $normal[0], $penalised[0] );
		$this->assertSame( $normal[1] - 1, $penalised[1] );
	}

	public function test_a_main_winner_is_never_penalised_at_the_regional_final(): void {
		$this->assertSame( $this->strokes( $this->team( 'main', 'regional_final' ) ), $this->strokes( $this->team( 'golden_ticket', 'regional_final' ) ) );
	}
}
