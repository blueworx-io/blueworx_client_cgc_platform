<?php
/**
 * The ways an organiser can end a match by hand.
 *
 * @package CGC\Championship
 */

declare(strict_types=1);

namespace CGC\Championship\Domain\Bracket;

/**
 * Pure rules for the admin override drawer (BUILD_BRIEF section 6, manual override). Each method says what is stored
 * as the result method, whether anyone needs to win, and whether the match counts as played (a loser of a played match
 * can still drop to the 2nd Chance Bracket; a forfeit or a toss does not count as playing).
 */
final class ResultOverride {

	/**
	 * Method => stored method, whether a winner is needed, whether the match counts as played.
	 *
	 * @var array<string, array{stored: string, winner: bool, played: bool}>
	 */
	private const METHODS = array(
		'walkover'       => array(
			'stored' => 'walkover',
			'winner' => true,
			'played' => false,
		),
		'forfeit'        => array(
			'stored' => 'forfeit',
			'winner' => true,
			'played' => false,
		),
		'double_forfeit' => array(
			'stored' => 'double_forfeit',
			'winner' => false,
			'played' => false,
		),
		'coin_toss'      => array(
			'stored' => 'coin_toss',
			'winner' => true,
			'played' => false,
		),
		'putt_off'       => array(
			'stored' => 'putt_off',
			'winner' => true,
			'played' => true,
		),
		'admin_decision' => array(
			'stored' => 'admin_override',
			'winner' => true,
			'played' => true,
		),
	);

	/**
	 * The method keys, in the order the drawer shows them.
	 *
	 * @return list<string>
	 */
	public static function methods(): array {
		return array_keys( self::METHODS );
	}

	/**
	 * Whether a method is one the drawer offers.
	 *
	 * @param string $method Method key.
	 */
	public static function is_method( string $method ): bool {
		return isset( self::METHODS[ $method ] );
	}

	/**
	 * What a method needs.
	 *
	 * @param string $method Method key.
	 * @return array{stored: string, winner: bool, played: bool}|null
	 */
	public static function describe( string $method ): ?array {
		return self::METHODS[ $method ] ?? null;
	}

	/**
	 * Checks a method and a winner against the two teams of a match.
	 *
	 * @param string $method  Method key.
	 * @param int    $winner  Chosen winner (0 for none).
	 * @param int    $team_a  Team A.
	 * @param int    $team_b  Team B.
	 * @return string Empty when fine, otherwise a code: bad_method, winner_needed, winner_not_allowed or winner_not_in_match.
	 */
	public static function problem( string $method, int $winner, int $team_a, int $team_b ): string {
		$info = self::describe( $method );
		if ( null === $info ) {
			return 'bad_method';
		}
		if ( $info['winner'] && $winner <= 0 ) {
			return 'winner_needed';
		}
		if ( ! $info['winner'] && $winner > 0 ) {
			return 'winner_not_allowed';
		}
		if ( $winner > 0 && $winner !== $team_a && $winner !== $team_b ) {
			return 'winner_not_in_match';
		}
		return '';
	}

	/**
	 * Whether a 2nd Chance drop is possible after a result of this stored method.
	 *
	 * @param string $stored Stored result method.
	 */
	public static function counts_as_played( string $stored ): bool {
		foreach ( self::METHODS as $info ) {
			if ( $info['stored'] === $stored ) {
				return $info['played'];
			}
		}
		return in_array( $stored, array( 'regulation', 'sudden_death' ), true );
	}
}
