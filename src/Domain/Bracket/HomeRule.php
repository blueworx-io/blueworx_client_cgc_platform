<?php
/**
 * Who is the home team of a match played after earlier matches.
 *
 * @package CGC\Championship
 */

declare(strict_types=1);

namespace CGC\Championship\Domain\Bracket;

/**
 * Pure rule (BUILD_BRIEF section 2 and 6, Rule 5.2): the team that finished its previous match first is home.
 * A tie, or a team whose previous "match" was a bye (nothing was played, so nothing finished), is a random pick
 * that the caller records. A walkover, forfeit or coin toss counts from the moment the decision was confirmed.
 */
final class HomeRule {

	public const SIDE_A = 'a';
	public const SIDE_B = 'b';

	/**
	 * Which side is home.
	 *
	 * @param string|null $finished_a When team A's previous match ended (UTC database time), null when it has none or it was a bye.
	 * @param string|null $finished_b The same for team B.
	 * @return array{side: string|null, method: string} Side a or b (null when it must be drawn at random), and "earlier" or "random".
	 */
	public static function decide( ?string $finished_a, ?string $finished_b ): array {
		if ( null === $finished_a || '' === $finished_a || null === $finished_b || '' === $finished_b || $finished_a === $finished_b ) {
			return array(
				'side'   => null,
				'method' => 'random',
			);
		}
		return array(
			'side'   => $finished_a < $finished_b ? self::SIDE_A : self::SIDE_B,
			'method' => 'earlier',
		);
	}
}
