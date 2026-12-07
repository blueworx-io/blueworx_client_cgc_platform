<?php
/**
 * Ranks teams on points with CGC's tie-break cascade.
 *
 * @package CGC\Championship
 */

declare(strict_types=1);

namespace CGC\Championship\Domain\Finals;

use CGC\Championship\Domain\Bracket\SeededRandom;

/**
 * Tie-break cascade (BUILD_BRIEF section 6, Regional Final): points, then countback over the last 9, 6, 3 and 1 holes,
 * then the lower combined index, then a recorded random draw. The countback order is the golf convention and needs CGC's
 * confirmation. The draw is a seeded shuffle, so the stored seed reproduces it exactly. Pure: no database.
 */
final class Leaderboard {

	public const BY_POINTS    = '';
	public const BY_COUNTBACK = 'countback';
	public const BY_INDEX     = 'combined_index';
	public const BY_DRAW      = 'random_draw';

	/**
	 * Holes counted back, in order: the last 9, 6, 3, then 1 hole of an 18-hole round.
	 *
	 * @var list<int>
	 */
	public const COUNTBACK = array( 9, 6, 3, 1 );

	/**
	 * Ranks the teams. Every team gets its own place: a tie that survives every step is settled by the draw.
	 *
	 * @param list<array{team_id: int, points: int, holes: array<int, int>, combined_index: float|null}> $teams Points, the points on each hole (hole number to points) and the combined index of the two core players.
	 * @param string                                                                                     $seed  Seed of the recorded draw.
	 * @return list<array{team_id: int, rank: int, points: int, decided_by: string, drawn: bool}> Best first. decided_by says how the team beat the one just above it ('' when its points were different, or it is first).
	 */
	public static function rank( array $teams, string $seed ): array {
		$ids = array_map( static fn( array $t ): int => $t['team_id'], $teams );
		sort( $ids );
		// The draw order is fixed by the sorted team ids and the seed, so it never depends on the order the teams came in.
		$order = array_flip( ( new SeededRandom( $seed ) )->shuffle( $ids ) );

		usort(
			$teams,
			static function ( array $a, array $b ) use ( $order ): int {
				$step = self::compare( $a, $b );
				return 0 !== $step[0] ? $step[0] : $order[ $a['team_id'] ] <=> $order[ $b['team_id'] ];
			}
		);

		$ranked = array();
		foreach ( $teams as $i => $team ) {
			$by    = self::BY_POINTS;
			$drawn = false;
			if ( $i > 0 ) {
				$step  = self::compare( $teams[ $i - 1 ], $team );
				$by    = 0 === $step[0] ? self::BY_DRAW : $step[1];
				$drawn = self::BY_DRAW === $by;
			}
			$ranked[] = array(
				'team_id'    => $team['team_id'],
				'rank'       => $i + 1,
				'points'     => $team['points'],
				'decided_by' => $by,
				'drawn'      => $drawn,
			);
		}
		return $ranked;
	}

	/**
	 * Whether the ranking needed the random draw anywhere.
	 *
	 * @param list<array{drawn: bool}> $ranked Result of rank().
	 */
	public static function needs_draw( array $ranked ): bool {
		foreach ( $ranked as $row ) {
			if ( $row['drawn'] ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Compares two teams without the draw: negative when $a is ahead.
	 *
	 * @param array{team_id: int, points: int, holes: array<int, int>, combined_index: float|null} $a Team.
	 * @param array{team_id: int, points: int, holes: array<int, int>, combined_index: float|null} $b Team.
	 * @return array{0: int, 1: string} The comparison and the step that decided it.
	 */
	private static function compare( array $a, array $b ): array {
		if ( $a['points'] !== $b['points'] ) {
			return array( $b['points'] <=> $a['points'], self::BY_POINTS );
		}
		foreach ( self::COUNTBACK as $last ) {
			$mine   = self::last_holes( $a['holes'], $last );
			$theirs = self::last_holes( $b['holes'], $last );
			if ( $mine !== $theirs ) {
				return array( $theirs <=> $mine, self::BY_COUNTBACK . '_' . $last );
			}
		}
		$index_a = $a['combined_index'];
		$index_b = $b['combined_index'];
		if ( null !== $index_a && null !== $index_b && abs( $index_a - $index_b ) > 0.00001 ) {
			return array( $index_a <=> $index_b, self::BY_INDEX );
		}
		return array( 0, self::BY_DRAW );
	}

	/**
	 * Points on the last N holes of the round (the highest hole numbers present).
	 *
	 * @param array<int, int> $holes Hole number to points.
	 * @param int             $count How many holes.
	 */
	private static function last_holes( array $holes, int $count ): int {
		if ( array() === $holes ) {
			return 0;
		}
		$last = max( array_keys( $holes ) );
		$sum  = 0;
		foreach ( $holes as $number => $points ) {
			if ( $number > $last - $count ) {
				$sum += $points;
			}
		}
		return $sum;
	}
}
