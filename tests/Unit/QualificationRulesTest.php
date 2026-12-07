<?php
/**
 * Qualification rule tests.
 *
 * @package CGC\Championship
 */

declare(strict_types=1);

namespace CGC\Championship\Tests\Unit;

use CGC\Championship\Domain\Championship\ChampionshipTemplate;
use CGC\Championship\Domain\Finals\QualificationRules;
use PHPUnit\Framework\TestCase;

/**
 * BUILD_BRIEF section 6, "Stage qualification rules".
 */
final class QualificationRulesTest extends TestCase {

	/**
	 * The group stage's rule as the template ships it.
	 *
	 * @return array<string, mixed>
	 */
	private function rule(): array {
		return QualificationRules::for_stage( 'group_ko', null );
	}

	public function test_a_uk_group_sends_exactly_two_teams_to_the_regional_final(): void {
		$out = QualificationRules::group_qualifiers( ChampionshipTemplate::KIND_UK, 11, 22, $this->rule() );

		$this->assertCount( 2, $out );
		$this->assertSame( array( 11, 22 ), array_column( $out, 'team_id' ) );
		$this->assertSame( array( 'main', 'second_chance' ), array_column( $out, 'route' ) );
		$this->assertSame( array( 'regional_final', 'regional_final' ), array_column( $out, 'destination' ) );
	}

	public function test_a_europe_group_sends_exactly_two_teams_to_the_regional_final(): void {
		$out = QualificationRules::group_qualifiers( ChampionshipTemplate::KIND_EUROPE, 5, 6, $this->rule() );

		$this->assertCount( 2, $out );
		$this->assertSame( array( 'regional_final', 'regional_final' ), array_column( $out, 'destination' ) );
	}

	public function test_a_rest_of_world_group_sends_both_winners_to_the_group_final(): void {
		$out = QualificationRules::group_qualifiers( ChampionshipTemplate::KIND_ROW, 5, 6, $this->rule() );

		$this->assertSame( array( 'group_final', 'group_final' ), array_column( $out, 'destination' ) );
	}

	public function test_a_bracket_with_no_winner_sends_nobody(): void {
		$this->assertSame( array(), QualificationRules::group_qualifiers( ChampionshipTemplate::KIND_UK, null, null, $this->rule() ) );
		$this->assertCount( 1, QualificationRules::group_qualifiers( ChampionshipTemplate::KIND_UK, 3, null, $this->rule() ) );
	}

	public function test_a_golden_ticket_route_is_not_a_group_route(): void {
		$this->assertNull( QualificationRules::destination( ChampionshipTemplate::KIND_UK, 'golden_ticket', $this->rule() ) );
	}

	public function test_a_stored_rule_overrides_the_template(): void {
		$rule = QualificationRules::for_stage( 'group_ko', '{"uk_europe":{"second_chance_winner":""}}' );

		$this->assertCount( 1, QualificationRules::group_qualifiers( ChampionshipTemplate::KIND_UK, 3, 4, $rule ) );
	}

	public function test_grand_final_places_are_a_setting_per_region_with_a_default_of_two(): void {
		$rule = QualificationRules::for_stage( 'regional_final', null );

		$this->assertSame( 2, QualificationRules::places( 0, $rule ) );
		$this->assertSame( 3, QualificationRules::places( 3, $rule ) );
		$this->assertSame( 5, QualificationRules::places( 0, array( 'top_n' => 5 ) ) );
	}

	public function test_the_penalty_applies_only_to_a_second_chance_team_at_the_regional_final(): void {
		$this->assertTrue( QualificationRules::penalty_applies( 'second_chance', 'regional_final' ) );
		$this->assertFalse( QualificationRules::penalty_applies( 'second_chance', 'grand_final' ) );
		$this->assertFalse( QualificationRules::penalty_applies( 'main', 'regional_final' ) );
		$this->assertFalse( QualificationRules::penalty_applies( 'golden_ticket', 'regional_final' ) );
	}
}
