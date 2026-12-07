<?php
/**
 * Bracket engine: seeding, byes and the pre-linked Main and 2nd Chance brackets.
 *
 * @package CGC\Championship
 */

declare(strict_types=1);

namespace CGC\Championship\Domain\Bracket;

/**
 * Pure rules, no database (BUILD_BRIEF section 6). A group of n teams gets a Main Bracket of
 * log2(P) rounds, where P is n rounded up to a power of two, and a 2nd Chance Bracket one round
 * shorter. A full 64-team group has 63 Main and 31 2nd Chance fixtures: 94.
 *
 * A fixture is an array with: key ("M-1-5"), bracket (main or second_chance), round, slot, seed_a,
 * seed_b (Main Round 1 only), team_a, team_b, home_team, status (bye or pending), next and
 * loser_next (each null or bracket, round, slot, side). Sides are "a" and "b".
 */
final class BracketEngine {

	public const MAIN          = 'main';
	public const SECOND_CHANCE = 'second_chance';

	public const MAX_SIZE = 64;

	public const POLICY_EXACT_SIZE = 'exact_size';
	public const POLICY_LATE_ENTRY = 'late_entry';
	public const POLICY_R1_ONLY    = 'r1_losers_only';

	public const SEED_RANDOM         = 'random';
	public const SEED_COMBINED_INDEX = 'combined_index';
	public const SEED_MANUAL         = 'manual';

	/**
	 * Smallest power of two that is at least $n.
	 *
	 * @param int $n Number of teams.
	 */
	public static function next_pow2( int $n ): int {
		$p = 1;
		while ( $p < $n ) {
			$p *= 2;
		}
		return $p;
	}

	/**
	 * Whether a number is a power of two.
	 *
	 * @param int $n Number.
	 */
	public static function is_pow2( int $n ): bool {
		return $n > 0 && 0 === ( $n & ( $n - 1 ) );
	}

	/**
	 * Standard seed order: consecutive pairs are the Round 1 matches, and seeds 1 and 2 can only meet in the final.
	 *
	 * @param int $p Bracket size, a power of two.
	 * @return list<int>
	 */
	public static function seed_order( int $p ): array {
		$order = array( 1 );
		$size  = 1;
		while ( $size < $p ) {
			$size *= 2;
			$next  = array();
			foreach ( $order as $seed ) {
				$next[] = $seed;
				$next[] = $size + 1 - $seed;
			}
			$order = $next;
		}
		return $order;
	}

	/**
	 * Sizes for a group of n teams.
	 *
	 * @param int $n Number of teams.
	 * @return array{bracket_size: int, byes: int, main_rounds: int, second_chance_rounds: int}
	 */
	public static function sizes( int $n ): array {
		$p      = self::next_pow2( max( 2, $n ) );
		$rounds = (int) round( log( $p, 2 ) );
		return array(
			'bracket_size'         => $p,
			'byes'                 => $p - $n,
			'main_rounds'          => $rounds,
			'second_chance_rounds' => max( 0, $rounds - 1 ),
		);
	}

	/**
	 * The seeds that skip Round 1: seeds 1 to b.
	 *
	 * @param int $n Number of teams.
	 * @return list<int>
	 */
	public static function bye_seeds( int $n ): array {
		$byes = self::sizes( $n )['byes'];
		return $byes > 0 ? range( 1, $byes ) : array();
	}

	/**
	 * Every fixture of a group of n teams, pre-linked, with seeds in place of teams.
	 *
	 * @param int    $n      Number of teams, 2 to 64.
	 * @param string $policy Bye policy. Under late_entry the Round 1 losers are packed into the first 2nd Chance Round 1 matches, so the 2nd Chance Round 2 places that no match feeds stay free for bye teams that lose in Main Round 2.
	 * @return list<array<string, mixed>>
	 */
	public static function structure( int $n, string $policy = self::POLICY_EXACT_SIZE ): array {
		$sizes       = self::sizes( $n );
		$order       = self::seed_order( $sizes['bracket_size'] );
		$main_rounds = $sizes['main_rounds'];
		$sc_rounds   = $sizes['second_chance_rounds'];
		$fixtures    = array();
		$packed      = self::POLICY_LATE_ENTRY === $policy && $sc_rounds >= 2;
		$ranks       = array();
		$losers      = 0;
		if ( $packed ) {
			// The played Round 1 matches in slot order: the k-th one sends its loser to the k-th place of 2nd Chance Round 1.
			$first_round = intdiv( $sizes['bracket_size'], 2 );
			for ( $slot = 1; $slot <= $first_round; $slot++ ) {
				if ( $order[ 2 * $slot - 1 ] <= $n ) {
					$ranks[ $slot ] = ++$losers;
				}
			}
		}

		for ( $round = 1; $round <= $main_rounds; $round++ ) {
			$count = intdiv( $sizes['bracket_size'], 2 ** $round );
			for ( $slot = 1; $slot <= $count; $slot++ ) {
				$seed_a = null;
				$seed_b = null;
				if ( 1 === $round ) {
					$seed_a = $order[ 2 * $slot - 2 ];
					$seed_b = $order[ 2 * $slot - 1 ];
					if ( $seed_b > $n ) {
						$seed_b = null; // A bye: only seeds above n are missing, and they are always the second of a pair.
					}
				}
				$fixtures[] = array(
					'key'        => self::key( self::MAIN, $round, $slot ),
					'bracket'    => self::MAIN,
					'round'      => $round,
					'slot'       => $slot,
					'seed_a'     => $seed_a,
					'seed_b'     => $seed_b,
					'team_a'     => null,
					'team_b'     => null,
					'home_team'  => null,
					'status'     => 1 === $round && null === $seed_b ? 'bye' : 'pending',
					'next'       => $round < $main_rounds ? self::link( self::MAIN, $round + 1, $slot ) : null,
					// Round 1 losers drop to 2nd Chance: match i goes to 2nd Chance Round 1 match ceil(i/2), side a for odd i.
					'loser_next' => 1 === $round && $sc_rounds > 0 ? self::loser_link( $slot, $packed, $ranks[ $slot ] ?? 0, $losers ) : null,
				);
			}
		}

		for ( $round = 1; $round <= $sc_rounds; $round++ ) {
			$count = intdiv( $sizes['bracket_size'], 2 ** ( $round + 1 ) );
			if ( $packed && 1 === $round ) {
				$count = intdiv( $losers, 2 );
			}
			for ( $slot = 1; $slot <= $count; $slot++ ) {
				$fixtures[] = array(
					'key'        => self::key( self::SECOND_CHANCE, $round, $slot ),
					'bracket'    => self::SECOND_CHANCE,
					'round'      => $round,
					'slot'       => $slot,
					'seed_a'     => null,
					'seed_b'     => null,
					'team_a'     => null,
					'team_b'     => null,
					'home_team'  => null,
					'status'     => 'pending',
					'next'       => $round < $sc_rounds ? self::link( self::SECOND_CHANCE, $round + 1, $slot ) : null,
					'loser_next' => null,
				);
			}
		}
		return $fixtures;
	}

	/**
	 * Where the loser of Main Round 1 match $slot goes. Normally 2nd Chance Round 1 match ceil(slot/2). Under
	 * late_entry (packed) the k-th played match goes to 2nd Chance Round 1 match ceil(k/2), and an odd last loser
	 * goes straight to the next place of 2nd Chance Round 2.
	 *
	 * @param int  $slot   Main Round 1 slot.
	 * @param bool $packed Whether the late_entry packing applies.
	 * @param int  $rank   Position among the played Round 1 matches (packed only).
	 * @param int  $losers Number of played Round 1 matches (packed only).
	 * @return array{bracket: string, round: int, slot: int, side: string}|null
	 */
	private static function loser_link( int $slot, bool $packed, int $rank, int $losers ): ?array {
		if ( ! $packed ) {
			return self::link( self::SECOND_CHANCE, 1, $slot );
		}
		if ( $rank <= 0 ) {
			return null; // A bye: nobody loses.
		}
		if ( $rank <= 2 * intdiv( $losers, 2 ) ) {
			return self::link( self::SECOND_CHANCE, 1, $rank );
		}
		return self::link( self::SECOND_CHANCE, 2, intdiv( $losers, 2 ) + 1 );
	}

	/**
	 * How many 2nd Chance Round 2 places a late_entry group keeps free for bye teams that lose in Main Round 2:
	 * floor(byes / 2). More bye teams than that losing in Round 2 is an overflow that needs an admin decision.
	 *
	 * @param int $n Number of teams.
	 */
	public static function late_entry_places( int $n ): int {
		$sizes = self::sizes( $n );
		return $sizes['second_chance_rounds'] >= 2 ? intdiv( $sizes['byes'], 2 ) : 0;
	}

	/**
	 * Fixtures with teams in place. A bye team is already in Round 2. Round 1 home teams are random
	 * but come from the draw seed, so the same seed gives the same draw.
	 *
	 * @param array<int, int> $team_ids_by_seed Team ids: the first is seed 1.
	 * @param string          $draw_seed        Seed text stored with the draw.
	 * @param string          $policy           Bye policy.
	 * @return list<array<string, mixed>>
	 */
	public static function build( array $team_ids_by_seed, string $draw_seed, string $policy = self::POLICY_EXACT_SIZE ): array {
		$team_ids_by_seed = array_values( $team_ids_by_seed );
		$fixtures         = self::structure( count( $team_ids_by_seed ), $policy );
		$index            = array();
		foreach ( $fixtures as $i => $fixture ) {
			$index[ $fixture['key'] ] = $i;
		}

		foreach ( $fixtures as $i => $fixture ) {
			if ( self::MAIN !== $fixture['bracket'] || 1 !== $fixture['round'] ) {
				continue;
			}
			$fixture['team_a'] = $team_ids_by_seed[ (int) $fixture['seed_a'] - 1 ];
			$fixture['team_b'] = null === $fixture['seed_b'] ? null : $team_ids_by_seed[ (int) $fixture['seed_b'] - 1 ];
			if ( null !== $fixture['team_b'] ) {
				$side                 = ( new SeededRandom( $draw_seed . ':home:' . $fixture['slot'] ) )->between( 0, 1 );
				$fixture['home_team'] = 0 === $side ? $fixture['team_a'] : $fixture['team_b'];
			}
			$fixtures[ $i ] = $fixture;
		}

		// A bye team goes straight into its Round 2 slot.
		foreach ( $fixtures as $fixture ) {
			if ( 'bye' !== $fixture['status'] || null === $fixture['next'] ) {
				continue;
			}
			$target = $index[ self::key( $fixture['next']['bracket'], $fixture['next']['round'], $fixture['next']['slot'] ) ];
			$column = 'a' === $fixture['next']['side'] ? 'team_a' : 'team_b';

			$fixtures[ $target ][ $column ] = $fixture['team_a'];
		}

		// Two bye teams meeting in Round 2 both finished at the same time (BUILD_BRIEF section 6): home is random.
		foreach ( $fixtures as $i => $fixture ) {
			if ( 1 !== $fixture['round'] && null !== $fixture['team_a'] && null !== $fixture['team_b'] ) {
				$side                        = ( new SeededRandom( $draw_seed . ':home:' . $fixture['key'] ) )->between( 0, 1 );
				$fixtures[ $i ]['home_team'] = 0 === $side ? $fixture['team_a'] : $fixture['team_b'];
			}
		}
		return $fixtures;
	}

	/**
	 * Puts teams in seed order. Returns team ids, the first being seed 1.
	 *
	 * @param list<array{id: int, combined_index: float|null, place?: string}> $teams Teams of the group. "place" is "country|city" (random method: teams near each other are drawn together).
	 * @param string                                                           $method random, combined_index or manual.
	 * @param string                                                           $seed   Seed text (random method).
	 * @param array<int, int>                                                  $manual Team ids in the organiser's order (manual method).
	 * @return list<int>
	 */
	public static function order_teams( array $teams, string $method, string $seed, array $manual = array() ): array {
		$by_id  = array();
		$places = array();
		foreach ( $teams as $team ) {
			$by_id[ $team['id'] ]  = $team['combined_index'];
			$places[ $team['id'] ] = (string) ( $team['place'] ?? '' );
		}
		$ids = array_keys( $by_id );
		sort( $ids );

		if ( self::SEED_COMBINED_INDEX === $method ) {
			// The lowest combined handicap index is the strongest. A team with no index goes last.
			usort(
				$ids,
				static function ( int $a, int $b ) use ( $by_id ): int {
					$index_a = $by_id[ $a ] ?? PHP_FLOAT_MAX;
					$index_b = $by_id[ $b ] ?? PHP_FLOAT_MAX;
					return array( $index_a, $a ) <=> array( $index_b, $b );
				}
			);
			return $ids;
		}
		if ( self::SEED_MANUAL === $method ) {
			$ordered = array();
			foreach ( $manual as $id ) {
				if ( array_key_exists( $id, $by_id ) && ! in_array( $id, $ordered, true ) ) {
					$ordered[] = $id;
				}
			}
			foreach ( $ids as $id ) {
				if ( ! in_array( $id, $ordered, true ) ) {
					$ordered[] = $id; // Anyone the organiser left out goes last.
				}
			}
			return $ordered;
		}
		$shuffled = ( new SeededRandom( $seed . ':shuffle' ) )->shuffle( $ids );
		return self::keep_near_together( $shuffled, $places );
	}

	/**
	 * Makes a random draw geographical: the seeds are drawn at random, then each Round 1 match is given the team that
	 * is nearest to its first team, so teams near each other meet first where possible. The same seed always gives the
	 * same draw. Teams with no known place are left where the shuffle put them.
	 *
	 * Seeds that have a bye are filled first, from the shuffle. Then each Round 1 match takes the next unplaced team
	 * (in shuffle order) and the closest unplaced team to it: the same city, then the same country, then anyone.
	 *
	 * @param array<int, int>    $shuffled Team ids in random order.
	 * @param array<int, string> $places   "country|city" by team id. Empty text means unknown.
	 * @return list<int> Team ids by seed.
	 */
	private static function keep_near_together( array $shuffled, array $places ): array {
		$n = count( $shuffled );
		if ( $n < 4 || array() === array_filter( $places, static fn( string $place ): bool => '' !== $place ) ) {
			return $shuffled;
		}
		$p     = self::next_pow2( $n );
		$order = self::seed_order( $p );
		$slots = array(); // Seed number => team id.
		$pool  = $shuffled;

		// Seeds 1 to b skip Round 1: they are filled from the shuffle.
		for ( $seed = 1; $seed <= $p - $n; $seed++ ) {
			$slots[ $seed ] = array_shift( $pool );
		}
		// Round 1 matches: consecutive pairs of the seed order, both seeds real teams.
		for ( $i = 0; $i + 1 < $p; $i += 2 ) {
			$a = $order[ $i ];
			$b = $order[ $i + 1 ];
			if ( $a > $n || $b > $n || isset( $slots[ $a ] ) || isset( $slots[ $b ] ) ) {
				continue;
			}
			$first         = array_shift( $pool );
			$slots[ $a ]   = $first;
			$best          = 0;
			$best_distance = PHP_INT_MAX;
			foreach ( $pool as $position => $candidate ) {
				$distance = self::distance( $places[ $first ] ?? '', $places[ $candidate ] ?? '' );
				if ( $distance < $best_distance ) {
					$best          = $position;
					$best_distance = $distance;
				}
			}
			$slots[ $b ] = $pool[ $best ];
			array_splice( $pool, $best, 1 );
		}
		ksort( $slots );
		return array_values( $slots );
	}

	/**
	 * How far apart two places are: 0 for the same city, 1 for the same country, 2 otherwise (or when either is unknown).
	 *
	 * @param string $a "country|city".
	 * @param string $b "country|city".
	 */
	private static function distance( string $a, string $b ): int {
		if ( '' === $a || '' === $b ) {
			return 2;
		}
		if ( $a === $b ) {
			return 0;
		}
		$country_a = explode( '|', $a )[0];
		$country_b = explode( '|', $b )[0];
		return $country_a === $country_b ? 1 : 2;
	}

	/**
	 * Exchanges two teams' seeds.
	 *
	 * @param array<int, int> $order  Team ids by seed.
	 * @param int             $team_a First team.
	 * @param int             $team_b Second team.
	 * @return list<int>|null The new order, or null when either team is not in the draw or they are the same team.
	 */
	public static function swap( array $order, int $team_a, int $team_b ): ?array {
		$i = array_search( $team_a, $order, true );
		$j = array_search( $team_b, $order, true );
		if ( false === $i || false === $j || $i === $j ) {
			return null;
		}
		$order[ $i ] = $team_b;
		$order[ $j ] = $team_a;
		return array_values( $order );
	}

	/**
	 * Problems with a group's size, as codes with numbers. The screen turns them into sentences.
	 *
	 * @param int    $n      Number of teams.
	 * @param string $policy exact_size, late_entry or r1_losers_only.
	 * @return list<array{code: string, byes: int, reserved: int}>
	 */
	public static function warnings( int $n, string $policy ): array {
		if ( $n < 2 ) {
			return array(
				array(
					'code'     => 'too_small',
					'byes'     => 0,
					'reserved' => 0,
				),
			);
		}
		if ( $n > self::MAX_SIZE ) {
			return array(
				array(
					'code'     => 'too_large',
					'byes'     => 0,
					'reserved' => 0,
				),
			);
		}
		$byes = self::sizes( $n )['byes'];
		if ( 0 === $byes ) {
			return array();
		}
		$reserved = intdiv( $byes, 2 );
		$second   = match ( $policy ) {
			self::POLICY_LATE_ENTRY => 'overflow',
			default => 'guarantee',
		};
		return array(
			array(
				'code'     => 'byes',
				'byes'     => $byes,
				'reserved' => $reserved,
			),
			array(
				'code'     => $second,
				'byes'     => $byes,
				'reserved' => $reserved,
			),
		);
	}

	/**
	 * Whether a group of this size can be published: 2 to 64 teams, under any bye policy. A group smaller than 64 is
	 * never topped up: it plays with byes (CGC, Demo Build Brief section 10).
	 *
	 * @param int    $n      Number of teams.
	 * @param string $policy Bye policy (not used: every policy publishes every size from 2 to 64).
	 */
	public static function can_publish( int $n, string $policy ): bool {
		unset( $policy );
		return $n >= 2 && $n <= self::MAX_SIZE;
	}

	/**
	 * Cuts a region's teams into groups: full groups of 64, then one smaller group with the rest. A group smaller than
	 * 64 is never filled up with teams from elsewhere, and none is over 64; the smaller group plays with byes. Only when
	 * the rest is a single team (which cannot play on its own) is the last full group shared with it, so 65 teams make
	 * groups of 33 and 32. A region with one team makes no group: the team stays unassigned until another joins.
	 *
	 * @param int $teams Teams in the region.
	 * @return array<int, int> Group sizes, largest first.
	 */
	public static function group_sizes( int $teams ): array {
		if ( $teams < 2 ) {
			return array();
		}
		$sizes = array();
		while ( $teams > self::MAX_SIZE ) {
			$sizes[] = self::MAX_SIZE;
			$teams  -= self::MAX_SIZE;
		}
		if ( 1 === $teams && array() !== $sizes ) {
			// A lone team cannot play: share the last full group with it.
			array_pop( $sizes );
			$sizes[] = intdiv( self::MAX_SIZE + 2, 2 );
			$teams   = intdiv( self::MAX_SIZE + 1, 2 );
		}
		$sizes[] = $teams;
		return $sizes;
	}

	/**
	 * Fixture key.
	 *
	 * @param string $bracket Bracket.
	 * @param int    $round   Round.
	 * @param int    $slot    Slot.
	 */
	public static function key( string $bracket, int $round, int $slot ): string {
		return ( self::MAIN === $bracket ? 'M' : 'S' ) . '-' . $round . '-' . $slot;
	}

	/**
	 * Where a winner or loser goes: the match in the next round that slot $from feeds, and the
	 * side (odd slots fill side a, even slots side b).
	 *
	 * @param string $bracket Bracket.
	 * @param int    $round   Round.
	 * @param int    $from    Slot of the match that feeds it.
	 * @return array{bracket: string, round: int, slot: int, side: string}
	 */
	private static function link( string $bracket, int $round, int $from ): array {
		return array(
			'bracket' => $bracket,
			'round'   => $round,
			'slot'    => intdiv( $from + 1, 2 ),
			'side'    => 1 === $from % 2 ? 'a' : 'b',
		);
	}
}
