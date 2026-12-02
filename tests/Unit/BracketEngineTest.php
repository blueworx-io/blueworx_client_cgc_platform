<?php
/**
 * Bracket engine tests.
 *
 * @package CGC\Championship
 */

declare(strict_types=1);

namespace CGC\Championship\Tests\Unit;

use CGC\Championship\Domain\Bracket\BracketEngine;
use CGC\Championship\Domain\Bracket\SeededRandom;
use PHPUnit\Framework\TestCase;

/**
 * Checks BUILD_BRIEF section 6: standard seeding, byes on the top seeds, and the pre-linked Main
 * and 2nd Chance brackets.
 */
final class BracketEngineTest extends TestCase {

	/**
	 * Team ids 101..(100+n): seed s is team 100+s.
	 *
	 * @param int $n Number of teams.
	 * @return list<int>
	 */
	private static function teams( int $n ): array {
		return range( 101, 100 + $n );
	}

	/**
	 * Fixtures of one bracket round.
	 *
	 * @param list<array<string, mixed>> $fixtures Fixtures.
	 * @param string                     $bracket  Bracket.
	 * @param int                        $round    Round.
	 * @return list<array<string, mixed>>
	 */
	private static function round( array $fixtures, string $bracket, int $round ): array {
		return array_values( array_filter( $fixtures, static fn( array $f ): bool => $f['bracket'] === $bracket && $f['round'] === $round ) );
	}

	public function test_seed_order_follows_the_brief(): void {
		$this->assertSame( array( 1, 16, 8, 9, 4, 13, 5, 12, 2, 15, 7, 10, 3, 14, 6, 11 ), BracketEngine::seed_order( 16 ) );
		$this->assertSame( array( 1, 2 ), BracketEngine::seed_order( 2 ) );
	}

	public function test_a_64_team_draw_makes_63_main_and_31_second_chance_fixtures(): void {
		$fixtures = BracketEngine::build( self::teams( 64 ), 'seed' );

		$main   = array_filter( $fixtures, static fn( array $f ): bool => 'main' === $f['bracket'] );
		$second = array_filter( $fixtures, static fn( array $f ): bool => 'second_chance' === $f['bracket'] );
		$this->assertCount( 63, $main );
		$this->assertCount( 31, $second );
		$this->assertCount( 94, $fixtures );

		$this->assertSame( array( 32, 16, 8, 4, 2, 1 ), array_map( fn( int $r ): int => count( self::round( $fixtures, 'main', $r ) ), range( 1, 6 ) ) );
		$this->assertSame( array( 16, 8, 4, 2, 1 ), array_map( fn( int $r ): int => count( self::round( $fixtures, 'second_chance', $r ) ), range( 1, 5 ) ) );
	}

	public function test_seed_1_and_seed_2_land_in_opposite_halves(): void {
		foreach ( array( 64, 50, 32, 17 ) as $n ) {
			$fixtures = BracketEngine::structure( $n );
			$half     = BracketEngine::sizes( $n )['bracket_size'] / 4; // Round 1 has P/2 matches, so half of them is P/4.
			$slot_of  = static function ( int $seed ) use ( $fixtures ): int {
				foreach ( $fixtures as $f ) {
					if ( 'main' === $f['bracket'] && 1 === $f['round'] && ( $f['seed_a'] === $seed || $f['seed_b'] === $seed ) ) {
						return $f['slot'];
					}
				}
				return 0;
			};
			$this->assertLessThanOrEqual( $half, $slot_of( 1 ), "n=$n: seed 1 in the top half" );
			$this->assertGreaterThan( $half, $slot_of( 2 ), "n=$n: seed 2 in the bottom half" );
		}
	}

	public function test_seeds_1_and_2_can_only_meet_in_the_final(): void {
		$fixtures = BracketEngine::build( self::teams( 64 ), 'seed' );
		// Follow seed 1 and seed 2 up the winner links: they join only at the Main final.
		$path   = static function ( int $seed ) use ( $fixtures ): array {
			$by_key = array();
			foreach ( $fixtures as $f ) {
				$by_key[ $f['key'] ] = $f;
			}
			$slot = 0;
			foreach ( $fixtures as $f ) {
				if ( 1 === $f['round'] && 'main' === $f['bracket'] && ( $f['seed_a'] === $seed || $f['seed_b'] === $seed ) ) {
					$slot = $f['slot'];
				}
			}
			$keys = array( 'M-1-' . $slot );
			$f    = $by_key[ $keys[0] ];
			while ( null !== $f['next'] ) {
				$keys[] = BracketEngine::key( $f['next']['bracket'], $f['next']['round'], $f['next']['slot'] );
				$f      = $by_key[ end( $keys ) ];
			}
			return $keys;
		};
		$shared = array_intersect( $path( 1 ), $path( 2 ) );
		$this->assertSame( array( 'M-6-1' ), array_values( $shared ) );
	}

	public function test_byes_go_to_seeds_1_to_b_and_the_bye_team_is_already_in_round_2(): void {
		foreach ( array( 63, 62, 57, 50, 40, 33, 31, 17, 9, 5, 3 ) as $n ) {
			$byes     = BracketEngine::sizes( $n )['byes'];
			$fixtures = BracketEngine::build( self::teams( $n ), 'seed' );
			$bye_for  = array();
			foreach ( self::round( $fixtures, 'main', 1 ) as $f ) {
				$this->assertFalse( null === $f['seed_a'], "n=$n: a bye match always has a team" );
				if ( 'bye' === $f['status'] ) {
					$bye_for[] = $f['seed_a'];
					$this->assertNull( $f['team_b'] );
					$this->assertNull( $f['home_team'] );
					// The team is in its Round 2 slot already.
					$target = $f['next'];
					$next   = self::round( $fixtures, 'main', 2 )[ $target['slot'] - 1 ];
					$this->assertSame( $f['team_a'], $next[ 'a' === $target['side'] ? 'team_a' : 'team_b' ] );
				} else {
					$this->assertNotNull( $f['team_b'], "n=$n: no bye against a bye" );
				}
			}
			sort( $bye_for );
			$this->assertSame( $byes > 0 ? range( 1, $byes ) : array(), $bye_for, "n=$n: byes go to seeds 1 to $byes" );
			$this->assertSame( $bye_for, BracketEngine::bye_seeds( $n ) );
		}
	}

	public function test_every_team_plays_in_round_1_or_is_already_in_round_2(): void {
		$fixtures = BracketEngine::build( self::teams( 50 ), 'seed' );
		$placed   = array();
		foreach ( self::round( $fixtures, 'main', 1 ) as $f ) {
			$placed[] = $f['team_a'];
			if ( null !== $f['team_b'] ) {
				$placed[] = $f['team_b'];
			}
		}
		sort( $placed );
		$this->assertSame( self::teams( 50 ), $placed );
	}

	public function test_fixtures_are_pre_linked(): void {
		$fixtures = BracketEngine::structure( 64 );
		$by_key   = array();
		foreach ( $fixtures as $f ) {
			$by_key[ $f['key'] ] = $f;
		}

		// Main round 1 match i drops its loser into 2nd Chance round 1 match ceil(i/2), side a for odd i.
		foreach ( self::round( $fixtures, 'main', 1 ) as $f ) {
			$this->assertSame(
				array(
					'bracket' => 'second_chance',
					'round'   => 1,
					'slot'    => (int) ceil( $f['slot'] / 2 ),
					'side'    => 1 === $f['slot'] % 2 ? 'a' : 'b',
				),
				$f['loser_next']
			);
		}
		// Main round 2 and later losers are out.
		foreach ( $fixtures as $f ) {
			if ( 'main' === $f['bracket'] && $f['round'] > 1 ) {
				$this->assertNull( $f['loser_next'], $f['key'] );
			}
			if ( 'second_chance' === $f['bracket'] ) {
				$this->assertNull( $f['loser_next'], $f['key'] );
			}
		}
		// Winners move on to the next round, and the finals go nowhere.
		$this->assertSame( 'M-2-3', BracketEngine::key( $by_key['M-1-5']['next']['bracket'], $by_key['M-1-5']['next']['round'], $by_key['M-1-5']['next']['slot'] ) );
		$this->assertSame( 'b', $by_key['M-1-6']['next']['side'] );
		$this->assertNull( $by_key['M-6-1']['next'] );
		$this->assertNull( $by_key['S-5-1']['next'] );
		$this->assertSame( 'S-5-1', BracketEngine::key( $by_key['S-4-2']['next']['bracket'], $by_key['S-4-2']['next']['round'], $by_key['S-4-2']['next']['slot'] ) );
	}

	public function test_round_1_home_team_is_random_but_repeatable_from_the_seed(): void {
		$teams = self::teams( 64 );
		$a     = BracketEngine::build( $teams, 'abc' );
		$b     = BracketEngine::build( $teams, 'abc' );
		$c     = BracketEngine::build( $teams, 'a different seed' );
		$this->assertSame( $a, $b );

		$sides = array();
		foreach ( self::round( $a, 'main', 1 ) as $f ) {
			$this->assertContains( $f['home_team'], array( $f['team_a'], $f['team_b'] ) );
			$sides[ $f['home_team'] === $f['team_a'] ? 'a' : 'b' ] = true;
		}
		$this->assertCount( 2, $sides, 'Both sides get the home team somewhere in 32 matches.' );
		$this->assertNotSame( array_column( self::round( $a, 'main', 1 ), 'home_team' ), array_column( self::round( $c, 'main', 1 ), 'home_team' ) );
		$this->assertSame( array(), array_filter( self::round( $a, 'main', 2 ), static fn( array $f ): bool => null !== $f['home_team'] ), 'Later rounds are set when the teams finish.' );
	}

	public function test_two_bye_teams_meeting_in_round_2_get_a_random_home_team(): void {
		// 17 teams: seeds 8 and 9 both have byes and meet in Round 2.
		$fixtures = BracketEngine::build( self::teams( 17 ), 'seed' );
		$meeting  = array_values(
			array_filter(
				self::round( $fixtures, 'main', 2 ),
				static fn( array $f ): bool => null !== $f['team_a'] && null !== $f['team_b']
			)
		);
		$this->assertNotSame( array(), $meeting );
		foreach ( $meeting as $f ) {
			$this->assertContains( $f['home_team'], array( $f['team_a'], $f['team_b'] ) );
		}
	}

	public function test_random_seeding_is_repeatable_and_a_real_shuffle(): void {
		$teams = array_map(
			static fn( int $id ): array => array(
				'id'             => $id,
				'combined_index' => null,
			),
			self::teams( 64 )
		);
		$one   = BracketEngine::order_teams( $teams, 'random', 'seed-one' );
		$this->assertSame( $one, BracketEngine::order_teams( array_reverse( $teams ), 'random', 'seed-one' ), 'The input order does not matter.' );
		$this->assertNotSame( $one, BracketEngine::order_teams( $teams, 'random', 'seed-two' ) );
		$this->assertNotSame( self::teams( 64 ), $one );
		$sorted = $one;
		sort( $sorted );
		$this->assertSame( self::teams( 64 ), $sorted, 'Every team once.' );
	}

	public function test_combined_index_seeding_puts_the_lowest_index_first(): void {
		$teams = array(
			array(
				'id'             => 1,
				'combined_index' => 20.5,
			),
			array(
				'id'             => 2,
				'combined_index' => 4.0,
			),
			array(
				'id'             => 3,
				'combined_index' => null,
			),
			array(
				'id'             => 4,
				'combined_index' => 4.0,
			),
			array(
				'id'             => 5,
				'combined_index' => 11.2,
			),
		);
		$this->assertSame( array( 2, 4, 5, 1, 3 ), BracketEngine::order_teams( $teams, 'combined_index', 'x' ) );
	}

	public function test_manual_seeding_keeps_the_organisers_order_and_adds_anyone_left_out(): void {
		$teams = array(
			array(
				'id'             => 1,
				'combined_index' => null,
			),
			array(
				'id'             => 2,
				'combined_index' => null,
			),
			array(
				'id'             => 3,
				'combined_index' => null,
			),
			array(
				'id'             => 4,
				'combined_index' => null,
			),
		);
		$this->assertSame( array( 3, 1, 2, 4 ), BracketEngine::order_teams( $teams, 'manual', 'x', array( 3, 1, 99, 3 ) ) );
	}

	public function test_swap_exchanges_two_seeds_and_refuses_strangers(): void {
		$this->assertSame( array( 10, 40, 30, 20 ), BracketEngine::swap( array( 10, 20, 30, 40 ), 20, 40 ) );
		$this->assertNull( BracketEngine::swap( array( 10, 20 ), 10, 99 ) );
		$this->assertNull( BracketEngine::swap( array( 10, 20 ), 10, 10 ) );
	}

	public function test_a_swap_changes_only_the_fixtures_of_the_two_teams(): void {
		$order = self::teams( 64 );
		$swap  = BracketEngine::swap( $order, 101, 164 );
		$this->assertNotNull( $swap );
		$before = BracketEngine::build( $order, 'seed' );
		$after  = BracketEngine::build( $swap, 'seed' );

		$changed = array();
		foreach ( $before as $i => $f ) {
			if ( $f !== $after[ $i ] ) {
				$changed[] = $f['key'];
			}
		}
		$this->assertSame( array( 'M-1-1' ), $changed, 'Seeds 1 and 64 play each other, so only that match changes.' );
		$this->assertSame( 164, $after[0]['team_a'] );
		$this->assertSame( 101, $after[0]['team_b'] );
	}

	public function test_round_counts_come_from_the_group_size(): void {
		$this->assertSame(
			array(
				'bracket_size'         => 32,
				'byes'                 => 0,
				'main_rounds'          => 5,
				'second_chance_rounds' => 4,
			),
			BracketEngine::sizes( 32 )
		);
		$this->assertSame( 6, BracketEngine::sizes( 33 )['main_rounds'] );
		$this->assertSame( 31, BracketEngine::sizes( 33 )['byes'] );
		$this->assertCount( 31 + 15, BracketEngine::structure( 32 ) );
	}

	public function test_warnings_name_the_byes_and_the_policy(): void {
		$this->assertSame( array(), BracketEngine::warnings( 64, 'exact_size' ) );
		$codes = static fn( int $n, string $policy ): array => array_column( BracketEngine::warnings( $n, $policy ), 'code' );

		$this->assertSame( array( 'byes', 'not_exact' ), $codes( 50, 'exact_size' ) );
		$this->assertSame( array( 'byes', 'overflow' ), $codes( 50, 'late_entry' ) );
		$this->assertSame( array( 'byes', 'guarantee' ), $codes( 50, 'r1_losers_only' ) );
		$this->assertSame( 14, BracketEngine::warnings( 50, 'late_entry' )[0]['byes'] );
		$this->assertSame( 7, BracketEngine::warnings( 50, 'late_entry' )[0]['reserved'] );
		$this->assertSame( array( 'not_exact' ), $codes( 8, 'exact_size' ) );
		$this->assertSame( array(), $codes( 8, 'late_entry' ) );
		$this->assertSame( array(), $codes( 16, 'exact_size' ) );
		$this->assertSame( array( 'too_small' ), $codes( 1, 'exact_size' ) );
		$this->assertSame( array( 'too_large' ), $codes( 65, 'exact_size' ) );
	}

	public function test_the_default_policy_publishes_only_power_of_two_groups(): void {
		$this->assertTrue( BracketEngine::can_publish( 64, 'exact_size' ) );
		$this->assertTrue( BracketEngine::can_publish( 32, 'exact_size' ) );
		$this->assertFalse( BracketEngine::can_publish( 50, 'exact_size' ) );
		$this->assertFalse( BracketEngine::can_publish( 8, 'exact_size' ), 'A full bracket of 8 is not one of the listed sizes.' );
		$this->assertFalse( BracketEngine::can_publish( 2, 'exact_size' ) );
		$this->assertTrue( BracketEngine::can_publish( 16, 'exact_size' ) );
		$this->assertTrue( BracketEngine::can_publish( 8, 'late_entry' ) );
		$this->assertTrue( BracketEngine::can_publish( 50, 'late_entry' ) );
		$this->assertTrue( BracketEngine::can_publish( 50, 'r1_losers_only' ) );
		$this->assertFalse( BracketEngine::can_publish( 65, 'late_entry' ) );
		$this->assertFalse( BracketEngine::can_publish( 1, 'late_entry' ) );
	}

	public function test_groups_are_cut_into_sizes_the_default_policy_can_publish(): void {
		$this->assertSame( array( 64, 32, 16 ), BracketEngine::group_sizes( 112 ) );
		$this->assertSame( array( 64, 64 ), BracketEngine::group_sizes( 128 ) );
		$this->assertSame( array( 64, 6 ), BracketEngine::group_sizes( 70 ) );
		$this->assertSame( array( 64, 32, 4 ), BracketEngine::group_sizes( 100 ) );
		$this->assertSame( array( 10 ), BracketEngine::group_sizes( 10 ) );
		$this->assertSame( array( 16 ), BracketEngine::group_sizes( 16 ) );
		$this->assertSame( array(), BracketEngine::group_sizes( 0 ) );
		foreach ( array( 18, 31, 47, 63, 95, 130 ) as $n ) {
			$this->assertSame( $n, array_sum( BracketEngine::group_sizes( $n ) ), "n=$n: every team is placed" );
		}
		// A lone team left over is never merged into a full group: full groups stay 64, 32 or 16 so the default policy can publish them.
		$this->assertSame( array( 64 ), BracketEngine::group_sizes( 65 ), 'One team over 64 does not break the full group.' );
		$this->assertSame( array( 16 ), BracketEngine::group_sizes( 17 ) );
		$this->assertSame( array( 64, 64 ), BracketEngine::group_sizes( 129 ) );
		$this->assertSame( array( 64, 16 ), BracketEngine::group_sizes( 81 ) );
		$this->assertSame( array( 64, 64, 64 ), BracketEngine::group_sizes( 193 ) );
		$this->assertSame( array(), BracketEngine::group_sizes( 1 ), 'A pool of one team makes no group: the team stays unassigned.' );
		foreach ( array( 17, 33, 65, 81, 129, 193 ) as $n ) {
			$this->assertSame( $n - 1, array_sum( BracketEngine::group_sizes( $n ) ), "n=$n: only the one lone team waits unassigned" );
			foreach ( BracketEngine::group_sizes( $n ) as $size ) {
				$this->assertContains( $size, BracketEngine::EXACT_SIZES, "n=$n: every group is one the default policy publishes" );
			}
		}
	}

	public function test_seeded_random_is_repeatable_and_in_range(): void {
		$one = new SeededRandom( 's' );
		$two = new SeededRandom( 's' );
		for ( $i = 0; $i < 200; $i++ ) {
			$value = $one->between( 3, 9 );
			$this->assertSame( $value, $two->between( 3, 9 ) );
			$this->assertGreaterThanOrEqual( 3, $value );
			$this->assertLessThanOrEqual( 9, $value );
		}
	}
}
