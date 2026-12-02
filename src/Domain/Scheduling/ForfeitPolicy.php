<?php
/**
 * What happens to a match that reached its deadline without a confirmed result.
 *
 * @package CGC\Championship
 */

declare(strict_types=1);

namespace CGC\Championship\Domain\Scheduling;

/**
 * BUILD_BRIEF section 6, "Deadline forfeit policy" [INFERRED; an admin can override]: look at who engaged.
 * A team engaged when it proposed valid dates or accepted the other team's date.
 */
final class ForfeitPolicy {

	public const WALKOVER_A     = 'walkover_a';
	public const WALKOVER_B     = 'walkover_b';
	public const DOUBLE_FORFEIT = 'double_forfeit';
	public const COIN_TOSS      = 'coin_toss';
	public const AUTO_CONFIRM   = 'auto_confirm';

	/**
	 * The outcome at the deadline.
	 *
	 * @param bool $a_engaged        Team A proposed valid dates or accepted a date.
	 * @param bool $b_engaged        Team B proposed valid dates or accepted a date.
	 * @param bool $result_submitted A result was submitted but not confirmed.
	 */
	public static function decide( bool $a_engaged, bool $b_engaged, bool $result_submitted = false ): string {
		if ( $result_submitted ) {
			return self::AUTO_CONFIRM;
		}
		if ( $a_engaged && $b_engaged ) {
			return self::COIN_TOSS;
		}
		if ( $a_engaged ) {
			return self::WALKOVER_A;
		}
		if ( $b_engaged ) {
			return self::WALKOVER_B;
		}
		return self::DOUBLE_FORFEIT;
	}
}
