<?php
/**
 * Reads and checks a Wedge webhook payload.
 *
 * @package CGC\Championship
 */

declare(strict_types=1);

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Messages go to the webhook log and the response, never into HTML.

namespace CGC\Championship\Domain\Wedge;

use InvalidArgumentException;

/**
 * Turns the decoded JSON of a Wedge event (BUILD_BRIEF section 9, "match.completed" example) into plain values the
 * result service can use, and refuses anything malformed. Only the fields CGC needs are read; the rest are ignored.
 */
final class WedgePayload {

	public const COMPLETED = 'match.completed';

	/**
	 * Events Wedge may send. Only match.completed creates a result; the others are recorded.
	 *
	 * @var list<string>
	 */
	public const EVENTS = array( 'round.started', 'hole.scored', 'match.completed', 'match.result_confirmed' );

	/**
	 * Reads a decoded payload.
	 *
	 * @param mixed $data Decoded JSON.
	 * @return array{
	 *     event: string,
	 *     event_id: string,
	 *     sent_at: string|null,
	 *     match_code: string,
	 *     teams: list<array{team_id: int, players: list<array{player_id: int, strokes: int|null}>}>,
	 *     gross: array<int, array<int, int|null>>,
	 *     result: array{winner_team_id: int|null, margin: string, holes_played: int, tiebreak: string|null},
	 *     signed_off: list<int>,
	 *     signed_off_at: list<string|null>
	 * }
	 * @throws InvalidArgumentException When the payload is not one CGC can read.
	 */
	public static function parse( mixed $data ): array {
		if ( ! is_array( $data ) ) {
			throw new InvalidArgumentException( 'The payload is not a JSON object.' );
		}
		$event = self::text( $data, 'event', 40 );
		if ( ! in_array( $event, self::EVENTS, true ) ) {
			throw new InvalidArgumentException( 'Unknown event.' );
		}
		$event_id = self::text( $data, 'event_id', 100 );
		if ( 1 !== preg_match( '/^[A-Za-z0-9_.:-]{1,100}$/', $event_id ) ) {
			throw new InvalidArgumentException( 'The event_id has characters that are not allowed.' );
		}
		$out = array(
			'event'         => $event,
			'event_id'      => $event_id,
			'sent_at'       => isset( $data['sent_at'] ) && is_string( $data['sent_at'] ) ? mb_substr( $data['sent_at'], 0, 40 ) : null,
			'match_code'    => '',
			'teams'         => array(),
			'gross'         => array(),
			'result'        => array(
				'winner_team_id' => null,
				'margin'         => '',
				'holes_played'   => 0,
				'tiebreak'       => null,
			),
			'signed_off'    => array(),
			'signed_off_at' => array(),
		);
		if ( self::COMPLETED !== $event ) {
			$out['match_code'] = isset( $data['cgc_match_id'] ) && is_string( $data['cgc_match_id'] ) ? mb_substr( $data['cgc_match_id'], 0, 100 ) : '';
			return $out;
		}

		$out['match_code'] = self::text( $data, 'cgc_match_id', 100 );
		$out['teams']      = self::teams( $data['teams'] ?? null );
		$out['gross']      = self::gross( $data['holes'] ?? null );

		$result = $data['result'] ?? null;
		if ( ! is_array( $result ) ) {
			throw new InvalidArgumentException( 'The result is missing.' );
		}
		$winner = $result['winner_team_id'] ?? null;
		if ( null !== $winner && ! self::is_whole( $winner ) ) {
			throw new InvalidArgumentException( 'The winning team is not a team id.' );
		}
		$tiebreak = $result['tiebreak'] ?? null;
		if ( is_array( $tiebreak ) ) {
			$tiebreak = trim( (string) ( $tiebreak['detail'] ?? '' ) );
		}
		$out['result'] = array(
			'winner_team_id' => null === $winner ? null : (int) $winner,
			'margin'         => isset( $result['margin'] ) && is_string( $result['margin'] ) ? mb_substr( trim( $result['margin'] ), 0, 40 ) : '',
			'holes_played'   => isset( $result['holes_played'] ) && self::is_whole( $result['holes_played'] ) ? (int) $result['holes_played'] : 0,
			'tiebreak'       => is_string( $tiebreak ) && '' !== trim( $tiebreak ) ? mb_substr( trim( $tiebreak ), 0, 500 ) : null,
		);
		foreach ( is_array( $data['signed_off_by'] ?? null ) ? $data['signed_off_by'] : array() as $sign ) {
			if ( is_array( $sign ) && isset( $sign['cgc_player_id'] ) && self::is_whole( $sign['cgc_player_id'] ) ) {
				$out['signed_off'][] = (int) $sign['cgc_player_id'];
				// When the player signed off (the end of their round), as sent. Null when Wedge gave no time.
				$out['signed_off_at'][] = isset( $sign['at'] ) && is_string( $sign['at'] ) ? mb_substr( $sign['at'], 0, 40 ) : null;
			}
		}
		return $out;
	}

	/**
	 * Margin texts compared without case or spacing, so "3&2" equals "3 & 2".
	 *
	 * @param string $text Margin.
	 */
	public static function normal_margin( string $text ): string {
		return strtolower( (string) preg_replace( '/\s+/', '', str_replace( '&amp;', '&', $text ) ) );
	}

	/**
	 * Reads the two teams.
	 *
	 * @param mixed $teams Decoded "teams".
	 * @return list<array{team_id: int, players: list<array{player_id: int, strokes: int|null}>}>
	 * @throws InvalidArgumentException When it is not two teams with players.
	 */
	private static function teams( mixed $teams ): array {
		if ( ! is_array( $teams ) || 2 !== count( $teams ) ) {
			throw new InvalidArgumentException( 'A completed match needs exactly two teams.' );
		}
		$out = array();
		foreach ( array_values( $teams ) as $team ) {
			if ( ! is_array( $team ) || ! isset( $team['cgc_team_id'] ) || ! self::is_whole( $team['cgc_team_id'] ) || ! is_array( $team['players'] ?? null ) || array() === $team['players'] || count( $team['players'] ) > 4 ) {
				throw new InvalidArgumentException( 'Each team needs a cgc_team_id and its players.' );
			}
			$players = array();
			foreach ( $team['players'] as $player ) {
				if ( ! is_array( $player ) || ! isset( $player['cgc_player_id'] ) || ! self::is_whole( $player['cgc_player_id'] ) ) {
					throw new InvalidArgumentException( 'Each player needs a cgc_player_id.' );
				}
				$players[] = array(
					'player_id' => (int) $player['cgc_player_id'],
					'strokes'   => isset( $player['strokes'] ) && self::is_whole( $player['strokes'] ) ? (int) $player['strokes'] : null,
				);
			}
			$out[] = array(
				'team_id' => (int) $team['cgc_team_id'],
				'players' => $players,
			);
		}
		return $out;
	}

	/**
	 * Reads the hole scores.
	 *
	 * @param mixed $holes Decoded "holes".
	 * @return array<int, array<int, int|null>> Gross by player id, then hole number.
	 * @throws InvalidArgumentException When the holes are not usable.
	 */
	private static function gross( mixed $holes ): array {
		if ( ! is_array( $holes ) || array() === $holes || count( $holes ) > 40 ) {
			throw new InvalidArgumentException( 'A completed match needs its hole scores.' );
		}
		$out = array();
		foreach ( $holes as $hole ) {
			if ( ! is_array( $hole ) || ! isset( $hole['hole'] ) || ! self::is_whole( $hole['hole'] ) || (int) $hole['hole'] < 1 || ! is_array( $hole['gross'] ?? null ) ) {
				throw new InvalidArgumentException( 'Each hole needs a number and gross scores.' );
			}
			foreach ( $hole['gross'] as $player_id => $shots ) {
				if ( ! self::is_whole( $player_id ) || ( null !== $shots && ! self::is_whole( $shots ) ) ) {
					throw new InvalidArgumentException( 'Gross scores must be whole numbers, or null for a pick-up.' );
				}
				$out[ (int) $player_id ][ (int) $hole['hole'] ] = null === $shots ? null : (int) $shots;
			}
		}
		foreach ( array_keys( $out ) as $player_id ) {
			ksort( $out[ $player_id ] );
		}
		return $out;
	}

	/**
	 * A required text field.
	 *
	 * @param array<mixed> $data Payload.
	 * @param string       $key  Field name.
	 * @param int          $max  Longest allowed.
	 * @throws InvalidArgumentException When it is missing or too long.
	 */
	private static function text( array $data, string $key, int $max ): string {
		$value = $data[ $key ] ?? null;
		if ( ! is_string( $value ) || '' === trim( $value ) || mb_strlen( $value ) > $max ) {
			throw new InvalidArgumentException( "The field $key is missing or not valid." );
		}
		return trim( $value );
	}

	/**
	 * Whether a value is a whole number (an int, or digits in a string such as a JSON object key).
	 *
	 * @param mixed $value Value.
	 */
	private static function is_whole( mixed $value ): bool {
		return is_int( $value ) || ( is_string( $value ) && 1 === preg_match( '/^[0-9]{1,12}$/', $value ) );
	}
}
