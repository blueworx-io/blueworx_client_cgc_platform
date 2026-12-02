<?php
/**
 * Rules for who plays a match.
 *
 * @package CGC\Championship
 */

declare(strict_types=1);

namespace CGC\Championship\Domain\Scheduling;

/**
 * Rules 3.1 to 3.3: a team has a captain, a second player and up to 2 reserves. Reserves may play, but the
 * captain or the second player must play every match.
 */
final class LineupRules {

	/**
	 * Problems with a chosen lineup. An empty list means it is valid.
	 *
	 * @param array<int, string> $roles     Role of every member of the team, by player id (captain, player2, reserve).
	 * @param array<int, int>    $chosen    Player ids chosen to play.
	 * @param int                $team_size Players per side (the tournament's team size).
	 * @return list<string>
	 */
	public static function problems( array $roles, array $chosen, int $team_size ): array {
		$problems = array();
		$chosen   = array_values( array_unique( $chosen ) );
		foreach ( $chosen as $player_id ) {
			if ( ! isset( $roles[ $player_id ] ) ) {
				$problems[] = __( 'Every player in the lineup must be a member of the team.', 'cgc' );
				break;
			}
		}
		if ( count( $chosen ) !== $team_size ) {
			$problems[] = sprintf(
				/* translators: %d: players per side. */
				_n( 'Choose exactly %d player.', 'Choose exactly %d players.', $team_size, 'cgc' ),
				$team_size
			);
		}
		$has_core = false;
		foreach ( $chosen as $player_id ) {
			if ( in_array( $roles[ $player_id ] ?? '', array( 'captain', 'player2' ), true ) ) {
				$has_core = true;
			}
		}
		if ( ! $has_core ) {
			$problems[] = __( 'The captain or the second player must play every match.', 'cgc' );
		}
		return $problems;
	}
}
