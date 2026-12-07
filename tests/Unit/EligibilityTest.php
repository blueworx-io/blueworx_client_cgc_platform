<?php
/**
 * Entry eligibility tests.
 *
 * @package CGC\Championship
 */

declare(strict_types=1);

namespace CGC\Championship\Tests\Unit;

use CGC\Championship\Domain\Registration\Eligibility;
use DateTimeImmutable;
use DateTimeZone;
use PHPUnit\Framework\TestCase;

/**
 * Rules 1.1 to 1.4 and 3.1 to 3.3: age, guardians, pros and team size.
 */
final class EligibilityTest extends TestCase {

	private function start(): DateTimeImmutable {
		return new DateTimeImmutable( '2027-04-26', new DateTimeZone( 'UTC' ) );
	}

	/**
	 * A roster member.
	 *
	 * @param int                  $id    Player id.
	 * @param string               $role  Role.
	 * @param string               $dob   Date of birth.
	 * @param array<string, mixed> $extra Overrides.
	 * @return array<string, mixed>
	 */
	private function member( int $id, string $role, string $dob, array $extra = array() ): array {
		return $extra + array(
			'player_id'          => $id,
			'role'               => $role,
			'dob'                => $dob,
			'is_pro'             => 0,
			'guardian_player_id' => 0,
		);
	}

	/**
	 * Issue codes of a roster.
	 *
	 * @param list<array<string, mixed>> $members Members.
	 * @return list<string>
	 */
	private function codes( array $members ): array {
		return array_column( Eligibility::roster_issues( $members, $this->start() ), 'code' );
	}

	public function test_age_counts_whole_years_on_the_start_day(): void {
		$this->assertSame( 16, Eligibility::age_on( '2011-04-26', $this->start() ) );
		$this->assertSame( 15, Eligibility::age_on( '2011-04-27', $this->start() ) );
		$this->assertNull( Eligibility::age_on( 'not a date', $this->start() ) );
		$this->assertNull( Eligibility::age_on( '2031-01-01', $this->start() ) );
		$this->assertNull( Eligibility::age_on( '2000-02-31', $this->start() ) );
	}

	public function test_under_16_is_refused_and_16_is_allowed(): void {
		$this->assertSame( 'under_min_age', Eligibility::player_issues( '2011-04-27', $this->start() )[0]['code'] );
		$this->assertSame( array(), Eligibility::player_issues( '2011-04-26', $this->start() ) );
		$this->assertSame( 'dob_missing', Eligibility::player_issues( '', $this->start() )[0]['code'] );
	}

	public function test_under_18_without_a_guardian_on_the_team_is_blocked(): void {
		$members = array( $this->member( 1, 'captain', '2010-06-01' ) );
		$this->assertContains( 'guardian_missing', $this->codes( $members ) );
	}

	public function test_under_18_with_an_adult_guardian_on_the_team_passes(): void {
		$members = array(
			$this->member( 1, 'captain', '2010-06-01', array( 'guardian_player_id' => 2 ) ),
			$this->member( 2, 'player2', '1975-03-03' ),
		);
		$this->assertSame( array(), $this->codes( $members ) );
	}

	public function test_a_guardian_who_is_on_another_team_or_is_a_minor_does_not_count(): void {
		$other_team = array(
			$this->member( 1, 'captain', '2010-06-01', array( 'guardian_player_id' => 99 ) ),
			$this->member( 2, 'player2', '1990-01-01' ),
		);
		$this->assertContains( 'guardian_missing', $this->codes( $other_team ) );

		$minor_guardian = array(
			$this->member( 1, 'captain', '2010-06-01', array( 'guardian_player_id' => 2 ) ),
			$this->member( 2, 'player2', '2010-07-01', array( 'guardian_player_id' => 1 ) ),
		);
		$this->assertContains( 'guardian_missing', $this->codes( $minor_guardian ) );
	}

	public function test_a_pro_must_be_paired_with_an_amateur(): void {
		$alone = array( $this->member( 1, 'captain', '1985-01-01', array( 'is_pro' => 1 ) ) );
		$this->assertContains( 'pro_needs_amateur', $this->codes( $alone ) );

		$two_pros = array(
			$this->member( 1, 'captain', '1985-01-01', array( 'is_pro' => 1 ) ),
			$this->member( 2, 'player2', '1986-01-01', array( 'is_pro' => 1 ) ),
		);
		$this->assertContains( 'pro_needs_amateur', $this->codes( $two_pros ) );

		$paired = array(
			$this->member( 1, 'captain', '1985-01-01', array( 'is_pro' => 1 ) ),
			$this->member( 2, 'player2', '1986-01-01' ),
		);
		$this->assertSame( array(), $this->codes( $paired ) );
	}

	public function test_a_team_of_amateurs_needs_no_pairing(): void {
		$this->assertSame( array(), $this->codes( array( $this->member( 1, 'captain', '1985-01-01' ) ) ) );
	}

	public function test_a_team_has_one_captain_one_second_player_and_two_reserves(): void {
		$members = array(
			$this->member( 1, 'captain', '1985-01-01' ),
			$this->member( 2, 'player2', '1985-01-01' ),
			$this->member( 3, 'reserve', '1985-01-01' ),
			$this->member( 4, 'reserve', '1985-01-01' ),
		);
		$this->assertSame( array(), $this->codes( $members ) );

		$members[] = $this->member( 5, 'reserve', '1985-01-01' );
		$this->assertContains( 'too_many_players', $this->codes( $members ) );
	}

	public function test_a_team_without_a_captain_is_refused(): void {
		$this->assertContains( 'no_captain', $this->codes( array() ) );
	}
	public function test_a_player_needs_a_whs_handicap_with_three_rounds_to_enter(): void {
		$codes = static fn( ?float $index, int $rounds ): array => array_column( Eligibility::handicap_issues( $index, $rounds ), 'code' );
		$this->assertSame( array( 'no_whs_handicap' ), $codes( null, 20 ) );
		$this->assertSame( array( 'too_few_rounds' ), $codes( 12.4, 2 ), 'Fewer than 3 rounds is not eligible: there is no lower tier.' );
		$this->assertSame( array( 'too_few_rounds' ), $codes( 12.4, 0 ) );
		$this->assertSame( array(), $codes( 12.4, 3 ) );
		$this->assertSame( array(), $codes( -1.2, 15 ), 'A plus handicap is a handicap.' );
		$this->assertSame( array(), $codes( 0.0, 12 ) );
	}

	public function test_an_index_above_28_is_capped_automatically_with_a_note(): void {
		$this->assertSame( 28.0, Eligibility::capped_index( 31.0 ) );
		$this->assertSame( 28.0, Eligibility::capped_index( 28.0 ) );
		$this->assertSame( 12.4, Eligibility::capped_index( 12.4 ) );
		$this->assertSame( -2.0, Eligibility::capped_index( -2.0 ), 'A plus index is never touched by the cap.' );
		$this->assertStringContainsString( '31.0', Eligibility::cap_note( 31.0 ) );
		$this->assertStringContainsString( '28.0', Eligibility::cap_note( 31.0 ) );
		$this->assertSame( '', Eligibility::cap_note( 28.0 ) );
		$this->assertSame( '', Eligibility::cap_note( 12.4 ) );
		$this->assertSame( '', Eligibility::cap_note( null ) );
	}
}
