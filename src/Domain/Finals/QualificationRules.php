<?php
/**
 * Stage qualification rules: who goes where after the group knockout.
 *
 * @package CGC\Championship
 */

declare(strict_types=1);

namespace CGC\Championship\Domain\Finals;

use CGC\Championship\Domain\Championship\ChampionshipTemplate;

/**
 * BUILD_BRIEF section 6, "Stage qualification rules" (stored as qualification_rule_json on each stage). Pure: no database.
 *
 * A UK or Europe group sends its Main winner and its 2nd Chance winner to that region's Regional Final. A Rest of World
 * group sends the same two teams to a Group Final, and the winner goes to the Grand Final. A Regional Final sends its top
 * N to the Grand Final (N is a setting per region: Seb's answer, Grand Final places vary to balance numbers).
 */
final class QualificationRules {

	public const ROUTE_MAIN          = 'main';
	public const ROUTE_SECOND_CHANCE = 'second_chance';
	public const ROUTE_GOLDEN_TICKET = 'golden_ticket';
	public const ROUTE_GROUP_FINAL   = 'group_final';

	public const DEST_REGIONAL    = 'regional_final';
	public const DEST_GROUP_FINAL = 'group_final';
	public const DEST_GRAND_FINAL = 'grand_final';

	public const DEFAULT_PLACES = 2;

	/**
	 * Every route a team can have.
	 *
	 * @return list<string>
	 */
	public static function routes(): array {
		return array( self::ROUTE_MAIN, self::ROUTE_SECOND_CHANCE, self::ROUTE_GOLDEN_TICKET, self::ROUTE_GROUP_FINAL );
	}

	/**
	 * The rule of one stage type as the template ships it.
	 *
	 * @param string $stage_type group_ko, regional_final, group_final or grand_final.
	 * @return array<string, mixed>
	 */
	public static function defaults( string $stage_type ): array {
		foreach ( ChampionshipTemplate::stages() as $stage ) {
			if ( $stage['type'] === $stage_type ) {
				return $stage['rule'];
			}
		}
		return array();
	}

	/**
	 * A stage's stored rule, with the template's values filling anything missing.
	 *
	 * @param string      $stage_type Stage type.
	 * @param string|null $json       qualification_rule_json as stored.
	 * @return array<string, mixed>
	 */
	public static function for_stage( string $stage_type, ?string $json ): array {
		$stored = null === $json || '' === $json ? null : json_decode( $json, true );
		return array_replace_recursive( self::defaults( $stage_type ), is_array( $stored ) ? $stored : array() );
	}

	/**
	 * Where a team that won its group bracket goes.
	 *
	 * @param string               $region_kind uk_region, europe or row.
	 * @param string               $route       main or second_chance.
	 * @param array<string, mixed> $rule        The group stage's rule (for_stage()).
	 * @return string|null regional_final, group_final, or null when the route does not qualify.
	 */
	public static function destination( string $region_kind, string $route, array $rule ): ?string {
		$block = ChampionshipTemplate::KIND_ROW === $region_kind ? ( $rule['row'] ?? array() ) : ( $rule['uk_europe'] ?? array() );
		$key   = self::ROUTE_MAIN === $route ? 'main_winner' : ( self::ROUTE_SECOND_CHANCE === $route ? 'second_chance_winner' : '' );
		$to    = is_array( $block ) && '' !== $key ? (string) ( $block[ $key ] ?? '' ) : '';
		return in_array( $to, array( self::DEST_REGIONAL, self::DEST_GROUP_FINAL ), true ) ? $to : null;
	}

	/**
	 * The teams a finished group sends on, in order (Main winner first). A bracket with no winner sends nobody.
	 *
	 * @param string               $region_kind         uk_region, europe or row.
	 * @param int|null             $main_winner         Winner of the Main final.
	 * @param int|null             $second_chance_winner Winner of the 2nd Chance final.
	 * @param array<string, mixed> $rule                The group stage's rule.
	 * @return list<array{team_id: int, route: string, destination: string}>
	 */
	public static function group_qualifiers( string $region_kind, ?int $main_winner, ?int $second_chance_winner, array $rule ): array {
		$out = array();
		foreach ( array(
			self::ROUTE_MAIN          => $main_winner,
			self::ROUTE_SECOND_CHANCE => $second_chance_winner,
		) as $route => $team ) {
			$to = self::destination( $region_kind, $route, $rule );
			if ( null !== $team && $team > 0 && null !== $to ) {
				$out[] = array(
					'team_id'     => $team,
					'route'       => $route,
					'destination' => $to,
				);
			}
		}
		return $out;
	}

	/**
	 * How many teams a Regional Final sends to the Grand Final: the region's own setting, else the stage rule, else 2.
	 *
	 * @param int                  $region_places The region's setting. 0 means not set.
	 * @param array<string, mixed> $rule          The Regional Final stage's rule.
	 */
	public static function places( int $region_places, array $rule ): int {
		if ( $region_places > 0 ) {
			return $region_places;
		}
		$top = (int) ( $rule['top_n'] ?? 0 );
		return $top > 0 ? $top : self::DEFAULT_PLACES;
	}

	/**
	 * Whether the 2nd Chance penalty applies to an entry: only a 2nd Chance qualifier at a Regional Final (Rule 9.2).
	 * It is removed at the Grand Final.
	 *
	 * @param string $route      The entry's route.
	 * @param string $event_kind regional_final or grand_final.
	 */
	public static function penalty_applies( string $route, string $event_kind ): bool {
		return self::ROUTE_SECOND_CHANCE === $route && self::DEST_REGIONAL === $event_kind;
	}
}
