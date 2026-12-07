<?php
/**
 * Playing handicaps at the finals, with the 2nd Chance penalty.
 *
 * @package CGC\Championship
 */

declare(strict_types=1);

namespace CGC\Championship\Domain\Finals;

use CGC\Championship\Domain\Handicap\HandicapEngine;
use CGC\Championship\Domain\Handicap\HandicapProfile;
use CGC\Championship\Domain\Handicap\PlayerHandicap;
use CGC\Championship\Domain\Handicap\PlayerHandicapInput;

/**
 * A 2nd Chance qualifier plays one stroke fewer at a Regional Final and is back to normal at the Grand Final (Rule 9.2).
 * The profile carries how many strokes and whether it is taken from every player or once from the team; the entry carries
 * whether it applies (QualificationRules::penalty_applies()). Pure: no database.
 */
final class FinalsHandicaps {

	/**
	 * A stage's profile with the penalty setting put in.
	 *
	 * @param HandicapProfile $base  The stage's profile.
	 * @param int             $shots Strokes taken off.
	 * @param string          $scope per_player or per_team.
	 */
	public static function profile( HandicapProfile $base, int $shots, string $scope ): HandicapProfile {
		return $base->with(
			array(
				'penalty_shots' => max( 0, $shots ),
				'penalty_scope' => HandicapProfile::PENALTY_PER_TEAM === $scope ? HandicapProfile::PENALTY_PER_TEAM : HandicapProfile::PENALTY_PER_PLAYER,
			)
		);
	}

	/**
	 * Every player's strokes in a four-ball Stableford round.
	 *
	 * @param array<int, PlayerHandicapInput> $players Players, with the penalty flag already set from the entry.
	 * @param HandicapProfile                 $profile Profile from profile().
	 * @return list<PlayerHandicap>
	 */
	public static function calculate( array $players, HandicapProfile $profile ): array {
		return HandicapEngine::calculate( $players, $profile, HandicapEngine::FORMAT_STABLEFORD );
	}
}
