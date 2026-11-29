<?php
/**
 * Tier badge for a player's profile.
 *
 * @package CGC\Championship
 */

declare(strict_types=1);

namespace CGC\Championship\Domain\Registration;

use CGC\Championship\Domain\Handicap\HandicapProfile;

/**
 * Turns "rounds in the last 12 months" into the T1/T2 badge, using the CGC tier rules
 * (Rules 2.2 to 2.5). Fewer rounds than the minimum means no tier, and the player cannot be verified.
 */
final class TierBadge {

	/**
	 * Tier number for a count of rounds, or null when there are too few.
	 *
	 * @param int $rounds_12m Rounds recorded in the 12 months before the start date.
	 */
	public static function tier_for_rounds( int $rounds_12m ): ?int {
		if ( $rounds_12m < 0 ) {
			return null;
		}
		$rule = HandicapProfile::cgc()->tier_for_rounds( $rounds_12m );
		return null === $rule ? null : $rule['tier'];
	}

	/**
	 * Rounds needed for a tier, from the CGC tier rules.
	 *
	 * @param int $tier Tier number.
	 */
	public static function min_rounds( int $tier ): int {
		$rule = HandicapProfile::cgc()->tier_by_number( $tier );
		return null === $rule ? 0 : $rule['min_rounds'];
	}

	/**
	 * Short label such as "T1", or "No tier".
	 *
	 * @param int $rounds_12m Rounds in the last 12 months.
	 */
	public static function label( int $rounds_12m ): string {
		$tier = self::tier_for_rounds( $rounds_12m );
		return null === $tier ? __( 'No tier', 'cgc' ) : 'T' . $tier;
	}
}
