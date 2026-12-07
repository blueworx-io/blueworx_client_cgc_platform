<?php
/**
 * The Grand Final's combined leaderboard over its rounds.
 *
 * @package CGC\Championship
 */

declare(strict_types=1);

namespace CGC\Championship\Domain\Finals;

/**
 * The Grand Final has three configurable rounds that feed one leaderboard (Luke, 7 Dec: CGC has not published the
 * formats, so each round has its own format setting and the default is better-ball Stableford, like the Regional Finals).
 * Stableford rounds add their points. A matchplay round (the brief's alternative for round 3) is played by the top two
 * after the rounds before it: its winner finishes first and the other finalist second. Pure: no database.
 */
final class GrandFinalStandings {

	public const STABLEFORD = 'fourball_stableford';
	public const MATCHPLAY  = 'matchplay';

	/**
	 * The formats a round can have.
	 *
	 * @return list<string>
	 */
	public static function formats(): array {
		return array( self::STABLEFORD, self::MATCHPLAY );
	}

	/**
	 * The formats a round gets by default: three better-ball Stableford rounds.
	 *
	 * @param int $rounds Number of rounds.
	 * @return list<string>
	 */
	public static function default_formats( int $rounds = 3 ): array {
		return array_fill( 0, max( 1, $rounds ), self::STABLEFORD );
	}

	/**
	 * Teams ranked after the rounds played so far.
	 *
	 * @param list<array{format: string, scores: list<array{team_id: int, points: int, holes: array<int, int>}>, winner_team_id: int|null}> $rounds  The rounds in order. A round with no scores and no winner has not been played.
	 * @param array<int, float|null>                                                                                                        $indexes Combined index by team id.
	 * @param array<int, int>                                                                                                               $teams   Everyone entered.
	 * @param string                                                                                                                        $seed    Seed of the recorded draw.
	 * @return list<array{team_id: int, rank: int, points: int, decided_by: string, drawn: bool, matchplay: string}> matchplay is 'won', 'lost' or ''.
	 */
	public static function standings( array $rounds, array $indexes, array $teams, string $seed ): array {
		$totals = array();
		$holes  = array();
		foreach ( $teams as $team ) {
			$totals[ $team ] = 0;
			$holes[ $team ]  = array();
		}
		$ranked_before = null;
		$final         = null;
		foreach ( $rounds as $round ) {
			if ( self::MATCHPLAY === $round['format'] ) {
				if ( null !== $round['winner_team_id'] && $round['winner_team_id'] > 0 ) {
					$final = array(
						'winner' => $round['winner_team_id'],
						'pair'   => null === $ranked_before ? array() : array_slice( array_map( static fn( array $r ): int => $r['team_id'], $ranked_before ), 0, 2 ),
					);
				}
				continue;
			}
			foreach ( $round['scores'] as $score ) {
				if ( ! isset( $totals[ $score['team_id'] ] ) ) {
					continue;
				}
				$totals[ $score['team_id'] ] += $score['points'];
				// Countback uses the holes of the latest round a team has scored.
				$holes[ $score['team_id'] ] = $score['holes'];
			}
			$ranked_before = self::order( $totals, $holes, $indexes, $seed );
		}
		$ranked = self::order( $totals, $holes, $indexes, $seed );
		$marks  = array();
		if ( null !== $final && 2 === count( $final['pair'] ) && in_array( $final['winner'], $final['pair'], true ) ) {
			$other  = $final['pair'][0] === $final['winner'] ? $final['pair'][1] : $final['pair'][0];
			$first  = array(
				array( 'team_id' => $final['winner'] ) + self::row_for( $ranked, $final['winner'] ),
				array( 'team_id' => $other ) + self::row_for( $ranked, $other ),
			);
			$marks  = array(
				$final['winner'] => 'won',
				$other           => 'lost',
			);
			$tail   = array_values( array_filter( $ranked, static fn( array $r ): bool => $r['team_id'] !== $final['winner'] && $r['team_id'] !== $other ) );
			$ranked = array_merge( $first, $tail );
			foreach ( $ranked as $i => $row ) {
				$ranked[ $i ]['rank'] = $i + 1;
			}
			$ranked[0]['decided_by'] = Leaderboard::BY_POINTS;
			$ranked[1]['decided_by'] = 'matchplay';
			$ranked[1]['drawn']      = false;
		}
		foreach ( $ranked as $i => $row ) {
			$ranked[ $i ]['matchplay'] = $marks[ $row['team_id'] ] ?? '';
		}
		return $ranked;
	}

	/**
	 * The two teams that play a matchplay round: the top two after the Stableford rounds before it.
	 *
	 * @param list<array{format: string, scores: list<array{team_id: int, points: int, holes: array<int, int>}>, winner_team_id: int|null}> $earlier Rounds before the matchplay round.
	 * @param array<int, float|null>                                                                                                        $indexes Combined index by team id.
	 * @param array<int, int>                                                                                                               $teams   Everyone entered.
	 * @param string                                                                                                                        $seed    Seed of the recorded draw.
	 * @return list<int>
	 */
	public static function finalists( array $earlier, array $indexes, array $teams, string $seed ): array {
		$ranked = self::standings( $earlier, $indexes, $teams, $seed );
		return array_slice( array_map( static fn( array $r ): int => $r['team_id'], $ranked ), 0, 2 );
	}

	/**
	 * Ranks totals with the tie-break cascade.
	 *
	 * @param array<int, int>             $totals  Points by team.
	 * @param array<int, array<int, int>> $holes   Holes of the latest scored round by team.
	 * @param array<int, float|null>      $indexes Combined index by team.
	 * @param string                      $seed    Draw seed.
	 * @return list<array{team_id: int, rank: int, points: int, decided_by: string, drawn: bool}>
	 */
	private static function order( array $totals, array $holes, array $indexes, string $seed ): array {
		$teams = array();
		foreach ( $totals as $team => $points ) {
			$teams[] = array(
				'team_id'        => (int) $team,
				'points'         => $points,
				'holes'          => $holes[ $team ] ?? array(),
				'combined_index' => $indexes[ $team ] ?? null,
			);
		}
		return Leaderboard::rank( $teams, $seed );
	}

	/**
	 * A team's row from a ranking.
	 *
	 * @param list<array<string, mixed>> $ranked Ranking.
	 * @param int                        $team   Team id.
	 * @return array{rank: int, points: int, decided_by: string, drawn: bool}
	 */
	private static function row_for( array $ranked, int $team ): array {
		foreach ( $ranked as $row ) {
			if ( $row['team_id'] === $team ) {
				return array(
					'rank'       => (int) $row['rank'],
					'points'     => (int) $row['points'],
					'decided_by' => (string) $row['decided_by'],
					'drawn'      => (bool) $row['drawn'],
				);
			}
		}
		return array(
			'rank'       => 0,
			'points'     => 0,
			'decided_by' => '',
			'drawn'      => false,
		);
	}
}
