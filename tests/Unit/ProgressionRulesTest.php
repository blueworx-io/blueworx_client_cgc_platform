<?php
/**
 * Progression rules: late entry packing, the home rule and the override methods.
 *
 * @package CGC\Championship
 */

declare(strict_types=1);

namespace CGC\Championship\Tests\Unit;

use CGC\Championship\Domain\Bracket\BracketEngine;
use CGC\Championship\Domain\Bracket\HomeRule;
use CGC\Championship\Domain\Bracket\ResultOverride;
use PHPUnit\Framework\TestCase;

/**
 * BUILD_BRIEF sections 2 and 6: the loser of a first played match drops, bye teams that lose in Round 2 need reserved
 * 2nd Chance Round 2 places (late_entry), the earlier finisher is home, and an override names a method and a winner.
 */
final class ProgressionRulesTest extends TestCase {

	/**
	 * Fixtures of a structure keyed by their key.
	 *
	 * @param list<array<string, mixed>> $fixtures Fixtures.
	 * @return array<string, array<string, mixed>>
	 */
	private static function by_key( array $fixtures ): array {
		$out = array();
		foreach ( $fixtures as $fixture ) {
			$out[ $fixture['key'] ] = $fixture;
		}
		return $out;
	}

	/**
	 * Places of one 2nd Chance round that no match feeds.
	 *
	 * @param list<array<string, mixed>> $fixtures Fixtures.
	 * @param int                        $round    2nd Chance round.
	 * @return list<string> Place names such as S-2-3a.
	 */
	private static function unfed_places( array $fixtures, int $round ): array {
		$fed = array();
		foreach ( $fixtures as $fixture ) {
			foreach ( array( 'next', 'loser_next' ) as $link ) {
				if ( null !== $fixture[ $link ] && BracketEngine::SECOND_CHANCE === $fixture[ $link ]['bracket'] && $round === $fixture[ $link ]['round'] ) {
					$fed[] = BracketEngine::key( $fixture[ $link ]['bracket'], $fixture[ $link ]['round'], $fixture[ $link ]['slot'] ) . $fixture[ $link ]['side'];
				}
			}
		}
		$places = array();
		foreach ( $fixtures as $fixture ) {
			if ( BracketEngine::SECOND_CHANCE === $fixture['bracket'] && $round === $fixture['round'] ) {
				foreach ( array( 'a', 'b' ) as $side ) {
					if ( ! in_array( $fixture['key'] . $side, $fed, true ) ) {
						$places[] = $fixture['key'] . $side;
					}
				}
			}
		}
		return $places;
	}

	public function test_default_policy_keeps_the_original_loser_links(): void {
		foreach ( array( 64, 50, 24 ) as $n ) {
			$this->assertSame( BracketEngine::structure( $n ), BracketEngine::structure( $n, BracketEngine::POLICY_EXACT_SIZE ) );
		}
		$this->assertCount( 94, BracketEngine::structure( 64, BracketEngine::POLICY_LATE_ENTRY ) );
	}

	public function test_late_entry_in_a_full_group_changes_nothing(): void {
		$this->assertSame( BracketEngine::structure( 64 ), BracketEngine::structure( 64, BracketEngine::POLICY_LATE_ENTRY ) );
	}

	public function test_a_24_team_group_keeps_four_second_chance_round_two_places_free(): void {
		$fixtures = BracketEngine::structure( 24, BracketEngine::POLICY_LATE_ENTRY );
		// 8 byes, 8 played Round 1 matches, so 8 losers fill 4 matches of 2nd Chance Round 1.
		$sc1 = array_filter( $fixtures, static fn( array $f ): bool => BracketEngine::SECOND_CHANCE === $f['bracket'] && 1 === $f['round'] );
		$this->assertCount( 4, $sc1 );
		$this->assertSame( 4, BracketEngine::late_entry_places( 24 ) );
		$this->assertCount( 4, self::unfed_places( $fixtures, 2 ) );
		// Every played Round 1 match has a loser link and every bye has none.
		foreach ( $fixtures as $fixture ) {
			if ( BracketEngine::MAIN === $fixture['bracket'] && 1 === $fixture['round'] ) {
				$this->assertSame( 'bye' === $fixture['status'], null === $fixture['loser_next'] );
			}
		}
	}

	public function test_reserved_places_are_half_the_byes_for_any_size(): void {
		for ( $n = 5; $n <= 64; $n++ ) {
			$sizes = BracketEngine::sizes( $n );
			if ( $sizes['second_chance_rounds'] < 2 ) {
				continue;
			}
			$fixtures = BracketEngine::structure( $n, BracketEngine::POLICY_LATE_ENTRY );
			$this->assertCount( intdiv( $sizes['byes'], 2 ), self::unfed_places( $fixtures, 2 ), "n=$n" );
			// Nobody is sent to a place that does not exist, and no place gets two feeders.
			$keys = self::by_key( $fixtures );
			$seen = array();
			foreach ( $fixtures as $fixture ) {
				foreach ( array( 'next', 'loser_next' ) as $link ) {
					if ( null === $fixture[ $link ] ) {
						continue;
					}
					$target = BracketEngine::key( $fixture[ $link ]['bracket'], $fixture[ $link ]['round'], $fixture[ $link ]['slot'] );
					$this->assertArrayHasKey( $target, $keys, "n=$n" );
					if ( BracketEngine::SECOND_CHANCE === $fixture[ $link ]['bracket'] ) {
						$place = $target . $fixture[ $link ]['side'];
						$this->assertArrayNotHasKey( $place, $seen, "n=$n place $place fed twice" );
						$seen[ $place ] = true;
					}
				}
			}
		}
	}

	public function test_an_odd_number_of_losers_goes_straight_to_round_two(): void {
		// 7 teams: P=8, 1 bye, 3 played Round 1 matches, so 3 losers.
		$fixtures = BracketEngine::structure( 7, BracketEngine::POLICY_LATE_ENTRY );
		$losers   = array_filter( $fixtures, static fn( array $f ): bool => BracketEngine::MAIN === $f['bracket'] && 1 === $f['round'] && null !== $f['loser_next'] );
		$rounds   = array_map( static fn( array $f ): int => $f['loser_next']['round'], array_values( $losers ) );
		sort( $rounds );
		$this->assertSame( array( 1, 1, 2 ), $rounds );
	}

	public function test_the_earlier_finisher_is_home(): void {
		$this->assertSame(
			array(
				'side'   => 'a',
				'method' => 'earlier',
			),
			HomeRule::decide( '2027-05-10 10:00:00', '2027-05-12 10:00:00' )
		);
		$this->assertSame(
			array(
				'side'   => 'b',
				'method' => 'earlier',
			),
			HomeRule::decide( '2027-05-14 10:00:00', '2027-05-12 10:00:00' )
		);
	}

	public function test_a_tie_or_a_bye_is_a_recorded_random_pick(): void {
		$random = array(
			'side'   => null,
			'method' => 'random',
		);
		$this->assertSame( $random, HomeRule::decide( '2027-05-10 10:00:00', '2027-05-10 10:00:00' ) );
		$this->assertSame( $random, HomeRule::decide( null, '2027-05-10 10:00:00' ) );
		$this->assertSame( $random, HomeRule::decide( '2027-05-10 10:00:00', null ) );
		$this->assertSame( $random, HomeRule::decide( null, null ) );
	}

	public function test_override_methods_and_winners(): void {
		$this->assertSame( array( 'walkover', 'forfeit', 'double_forfeit', 'coin_toss', 'putt_off', 'admin_decision' ), ResultOverride::methods() );
		$this->assertSame( '', ResultOverride::problem( 'walkover', 5, 5, 6 ) );
		$this->assertSame( 'winner_needed', ResultOverride::problem( 'coin_toss', 0, 5, 6 ) );
		$this->assertSame( 'winner_not_allowed', ResultOverride::problem( 'double_forfeit', 5, 5, 6 ) );
		$this->assertSame( '', ResultOverride::problem( 'double_forfeit', 0, 5, 6 ) );
		$this->assertSame( 'winner_not_in_match', ResultOverride::problem( 'admin_decision', 9, 5, 6 ) );
		$this->assertSame( 'bad_method', ResultOverride::problem( 'nonsense', 5, 5, 6 ) );
	}

	public function test_only_played_results_let_the_loser_drop(): void {
		foreach ( array( 'regulation', 'sudden_death', 'putt_off', 'admin_override' ) as $method ) {
			$this->assertTrue( ResultOverride::counts_as_played( $method ), $method );
		}
		foreach ( array( 'walkover', 'forfeit', 'double_forfeit', 'coin_toss', 'bye' ) as $method ) {
			$this->assertFalse( ResultOverride::counts_as_played( $method ), $method );
		}
	}
}
