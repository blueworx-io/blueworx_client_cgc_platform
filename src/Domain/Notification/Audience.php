<?php
/**
 * Who an announcement goes to.
 *
 * @package CGC\Championship
 */

declare(strict_types=1);

namespace CGC\Championship\Domain\Notification;

/**
 * An audience is a set of filters that all have to match (BUILD_BRIEF section 4, "Send announcements by cohort"):
 * region, group, bracket, round, "unplayed with less than N hours to the deadline", and captains only. A filter
 * left empty matches everyone, so an audience with no filters is "all".
 */
final class Audience {

	public const BRACKETS = array( 'main', 'second_chance' );

	public const DEFAULT_HOURS = 72;
	public const MAX_HOURS     = 720;
	public const MAX_ROUND     = 12;

	/**
	 * Cleans raw input into an audience. Anything unknown is dropped.
	 *
	 * @param array<string, mixed> $raw Raw values: regions, groups, brackets, rounds (lists), unplayed (flag), hours, captains_only (flag).
	 * @return array{regions: list<int>, groups: list<int>, brackets: list<string>, rounds: list<int>, unplayed_hours: int, captains_only: bool}
	 */
	public static function normalise( array $raw ): array {
		$hours = 0;
		if ( ! empty( $raw['unplayed'] ) ) {
			$hours = (int) ( $raw['hours'] ?? self::DEFAULT_HOURS );
			$hours = $hours < 1 || $hours > self::MAX_HOURS ? self::DEFAULT_HOURS : $hours;
		}
		return array(
			'regions'        => self::ids( $raw['regions'] ?? array() ),
			'groups'         => self::ids( $raw['groups'] ?? array() ),
			'brackets'       => array_values( array_intersect( self::BRACKETS, self::strings( $raw['brackets'] ?? array() ) ) ),
			'rounds'         => array_values( array_filter( self::ids( $raw['rounds'] ?? array() ), static fn( int $round ): bool => $round <= self::MAX_ROUND ) ),
			'unplayed_hours' => $hours,
			'captains_only'  => ! empty( $raw['captains_only'] ),
		);
	}

	/**
	 * Whether no filter is set, so everyone is reached.
	 *
	 * @param array{regions: list<int>, groups: list<int>, brackets: list<string>, rounds: list<int>, unplayed_hours: int, captains_only: bool} $audience Normalised audience.
	 */
	public static function is_all( array $audience ): bool {
		return array() === $audience['regions'] && array() === $audience['groups'] && array() === $audience['brackets']
			&& array() === $audience['rounds'] && 0 === $audience['unplayed_hours'] && ! $audience['captains_only'];
	}

	/**
	 * Whether the audience needs a look at the team's matches (bracket, round or unplayed).
	 *
	 * @param array{regions: list<int>, groups: list<int>, brackets: list<string>, rounds: list<int>, unplayed_hours: int, captains_only: bool} $audience Normalised audience.
	 */
	public static function needs_matches( array $audience ): bool {
		return array() !== $audience['brackets'] || array() !== $audience['rounds'] || $audience['unplayed_hours'] > 0;
	}

	/**
	 * Turns the stored JSON back into an audience.
	 *
	 * @param string $json Stored audience_json.
	 * @return array{regions: list<int>, groups: list<int>, brackets: list<string>, rounds: list<int>, unplayed_hours: int, captains_only: bool}
	 */
	public static function from_json( string $json ): array {
		$data = json_decode( $json, true );
		$data = is_array( $data ) ? $data : array();
		return self::normalise(
			array(
				'regions'       => $data['regions'] ?? array(),
				'groups'        => $data['groups'] ?? array(),
				'brackets'      => $data['brackets'] ?? array(),
				'rounds'        => $data['rounds'] ?? array(),
				'unplayed'      => ! empty( $data['unplayed_hours'] ),
				'hours'         => $data['unplayed_hours'] ?? 0,
				'captains_only' => ! empty( $data['captains_only'] ),
			)
		);
	}

	/**
	 * Says the audience in words.
	 *
	 * @param array{regions: list<int>, groups: list<int>, brackets: list<string>, rounds: list<int>, unplayed_hours: int, captains_only: bool} $audience Normalised audience.
	 * @param array<int, string>                                                                                                                $regions  Region id => name.
	 * @param array<int, string>                                                                                                                $groups   Group id => name.
	 */
	public static function describe( array $audience, array $regions = array(), array $groups = array() ): string {
		if ( self::is_all( $audience ) ) {
			return __( 'Everyone entered', 'cgc' );
		}
		$parts = array();
		if ( array() !== $audience['regions'] ) {
			$parts[] = sprintf(
				/* translators: %s: region names. */
				__( 'Region: %s', 'cgc' ),
				implode( ', ', array_map( static fn( int $id ): string => $regions[ $id ] ?? '#' . $id, $audience['regions'] ) )
			);
		}
		if ( array() !== $audience['groups'] ) {
			$parts[] = sprintf(
				/* translators: %s: group names. */
				__( 'Group: %s', 'cgc' ),
				implode( ', ', array_map( static fn( int $id ): string => $groups[ $id ] ?? '#' . $id, $audience['groups'] ) )
			);
		}
		if ( array() !== $audience['brackets'] ) {
			$parts[] = sprintf(
				/* translators: %s: bracket names. */
				__( 'Bracket: %s', 'cgc' ),
				implode( ', ', array_map( static fn( string $bracket ): string => self::bracket_label( $bracket ), $audience['brackets'] ) )
			);
		}
		if ( array() !== $audience['rounds'] ) {
			$parts[] = sprintf(
				/* translators: %s: round numbers. */
				__( 'Round: %s', 'cgc' ),
				implode( ', ', $audience['rounds'] )
			);
		}
		if ( $audience['unplayed_hours'] > 0 ) {
			$parts[] = sprintf(
				/* translators: %d: hours. */
				__( 'Unplayed with less than %d hours to the deadline', 'cgc' ),
				$audience['unplayed_hours']
			);
		}
		if ( $audience['captains_only'] ) {
			$parts[] = __( 'Captains only', 'cgc' );
		}
		return implode( '; ', $parts );
	}

	/**
	 * Name of a bracket.
	 *
	 * @param string $bracket Bracket key.
	 */
	public static function bracket_label( string $bracket ): string {
		return 'second_chance' === $bracket ? __( '2nd Chance', 'cgc' ) : __( 'Main', 'cgc' );
	}

	/**
	 * Positive whole numbers from a list.
	 *
	 * @param mixed $values Raw list.
	 * @return list<int>
	 */
	private static function ids( mixed $values ): array {
		$out = array();
		foreach ( is_array( $values ) ? $values : array() as $value ) {
			if ( is_scalar( $value ) && ctype_digit( (string) $value ) && (int) $value > 0 ) {
				$out[ (int) $value ] = (int) $value;
			}
		}
		return array_values( $out );
	}

	/**
	 * Strings from a list.
	 *
	 * @param mixed $values Raw list.
	 * @return list<string>
	 */
	private static function strings( mixed $values ): array {
		$out = array();
		foreach ( is_array( $values ) ? $values : array() as $value ) {
			if ( is_string( $value ) ) {
				$out[] = $value;
			}
		}
		return $out;
	}
}
