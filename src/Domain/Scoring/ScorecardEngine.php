<?php
/**
 * Works out a played match from the gross scores.
 *
 * @package CGC\Championship
 */

declare(strict_types=1);

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Messages go to callers that turn them into WP_Error, never into HTML.

namespace CGC\Championship\Domain\Scoring;

use CGC\Championship\Domain\Course\Tee;
use CGC\Championship\Domain\Handicap\StrokeAllocator;
use InvalidArgumentException;

/**
 * Nobody types a result. Players enter what they scored on each hole (gross), and this turns that and each
 * player's strokes into the hole results, the winner and the margin, with MatchplayScorer (BUILD_BRIEF section 2,
 * "Result submission" and "Tie after 18"). A match level after 18 holes goes to sudden death (extra holes entered
 * as holes 19, 20 and so on) or, where the course does not allow that, a putt-off with a declared winner and detail.
 */
final class ScorecardEngine {

	public const REGULATION   = 'regulation';
	public const SUDDEN_DEATH = 'sudden_death';
	public const PUTT_OFF     = 'putt_off';

	public const FINAL      = 'final';
	public const TIED       = 'tied';
	public const INCOMPLETE = 'incomplete';

	private const MAX_GROSS = 30;

	/**
	 * Scores a match.
	 *
	 * @param Tee                                        $tee      Tee that supplies each hole's stroke index.
	 * @param list<array{player_id: int, strokes: int}>  $side_a   Side A players and their strokes for the match.
	 * @param list<array{player_id: int, strokes: int}>  $side_b   Side B players.
	 * @param array<int, array<int, int|null>>           $gross    Gross score by player id and hole number. Null is a pick-up. Holes in play order from 1.
	 * @param array{winner: string, detail: string}|null $putt_off Putt-off result for a match still level after the holes played. Winner is "a" or "b".
	 * @return array{
	 *     state: string,
	 *     method: string|null,
	 *     winner: string|null,
	 *     margin_text: string|null,
	 *     holes_played: int,
	 *     state_text: string,
	 *     holes: list<array{hole: int, net_a: int|null, net_b: int|null, result: string, lead: int}>,
	 *     ignored_holes: int,
	 *     tiebreak: array{method: string, winner: string, detail: string}|null
	 * }
	 * @throws InvalidArgumentException When the scores cannot be scored (a hole that is not on the tee, a score that is not a number of shots, or a putt-off that does not fit).
	 */
	public static function compute( Tee $tee, array $side_a, array $side_b, array $gross, ?array $putt_off = null ): array {
		$players = array();
		foreach ( array(
			'a' => $side_a,
			'b' => $side_b,
		) as $key => $side ) {
			if ( array() === $side ) {
				throw new InvalidArgumentException( 'Both sides need at least one player.' );
			}
			$players[ $key ] = array();
			foreach ( $side as $player ) {
				$holes = $gross[ $player['player_id'] ] ?? array();
				foreach ( $holes as $number => $shots ) {
					if ( $number < 1 ) {
						throw new InvalidArgumentException( 'Hole numbers start at 1.' );
					}
					if ( null !== $shots && ( $shots < 1 || $shots > self::MAX_GROSS ) ) {
						throw new InvalidArgumentException( "A score of $shots on hole $number is not a number of shots." );
					}
				}
				$players[ $key ][] = array(
					'strokes' => $player['strokes'],
					'gross'   => $holes,
				);
			}
		}

		$holes  = MatchplayScorer::holes_from_gross( $tee, $players['a'], $players['b'] );
		$scored = MatchplayScorer::score( $holes, false );

		// Every player needs a score (or P for a pick-up) on every hole that counts. A blank is never read as a pick-up.
		foreach ( array_merge( $side_a, $side_b ) as $player ) {
			for ( $hole = 1; $hole <= $scored['holes_played']; $hole++ ) {
				if ( ! array_key_exists( $hole, $gross[ $player['player_id'] ] ?? array() ) ) {
					throw new InvalidArgumentException( "Enter a score, or P for a pick-up, for every player on hole $hole." );
				}
			}
		}

		$state  = self::INCOMPLETE;
		$method = null;
		$winner = null;
		$margin = $scored['margin_text'];
		$tie    = null;

		if ( $scored['decided'] ) {
			if ( null !== $putt_off ) {
				throw new InvalidArgumentException( 'A putt-off is only for a match that is still level after the holes played.' );
			}
			$state  = self::FINAL;
			$winner = $scored['winner'];
			$method = $scored['holes_played'] > MatchplayScorer::HOLES ? self::SUDDEN_DEATH : self::REGULATION;
		} elseif ( $scored['needs_extra_holes'] || ( $scored['holes_played'] > MatchplayScorer::HOLES && 0 === $scored['lead'] ) ) {
			$state = self::TIED;
			if ( null !== $putt_off ) {
				if ( ! in_array( $putt_off['winner'], array( 'a', 'b' ), true ) ) {
					throw new InvalidArgumentException( 'Say which side won the putt-off.' );
				}
				$detail = trim( $putt_off['detail'] );
				if ( '' === $detail ) {
					throw new InvalidArgumentException( 'Describe the putt-off (for example: 7 ft, 2 holed against 1).' );
				}
				$state  = self::FINAL;
				$method = self::PUTT_OFF;
				$winner = $putt_off['winner'];
				$margin = __( 'Putt-off', 'cgc' );
				$tie    = array(
					'method' => self::PUTT_OFF,
					'winner' => $winner,
					'detail' => mb_substr( $detail, 0, 500 ),
				);
			}
		} elseif ( null !== $putt_off ) {
			throw new InvalidArgumentException( 'A putt-off is only for a match that is still level after 18 holes.' );
		}

		return array(
			'state'         => $state,
			'method'        => $method,
			'winner'        => $winner,
			'margin_text'   => $margin,
			'holes_played'  => $scored['holes_played'],
			'state_text'    => $scored['state_text'],
			'holes'         => $scored['holes'],
			'ignored_holes' => $scored['ignored_holes'],
			'tiebreak'      => $tie,
		);
	}

	/**
	 * Strokes a player receives on each hole of a tee.
	 *
	 * @param Tee $tee     Tee.
	 * @param int $strokes Strokes for the match.
	 * @return array<int, int> Hole number to strokes.
	 */
	public static function strokes_by_hole( Tee $tee, int $strokes ): array {
		$out = array();
		foreach ( $tee->holes as $hole ) {
			$out[ $hole->hole ] = StrokeAllocator::on_hole( $strokes, $hole->si );
		}
		return $out;
	}
}
