<?php
/**
 * The default "CGC Championship" template: stages, regions and the round date grid.
 *
 * @package CGC\Championship
 */

declare(strict_types=1);

namespace CGC\Championship\Domain\Championship;

use DateTimeImmutable;
use DateTimeZone;

/**
 * CGC's published 2026 structure (BUILD_BRIEF section 2), moved on to a later season by whole
 * weeks so every round still starts on a Monday. No 2027 calendar is published, so the 2027 dates
 * are a placeholder [INFERRED] until CGC gives the real ones.
 */
final class ChampionshipTemplate {

	public const KEY = 'cgc_championship_2027';

	/**
	 * First day of Main Round 1 in the published 2026 grid (a Monday).
	 */
	public const GRID_START = '2026-04-27';

	public const TIMEZONE = 'Europe/London';

	public const KIND_UK     = 'uk_region';
	public const KIND_EUROPE = 'europe';
	public const KIND_ROW    = 'row';

	/**
	 * Main Bracket round windows in 2026 (first and last day).
	 *
	 * @return list<array{0: string, 1: string}>
	 */
	public static function main_grid(): array {
		return array(
			array( '2026-04-27', '2026-05-24' ),
			array( '2026-05-25', '2026-06-21' ),
			array( '2026-06-22', '2026-07-19' ),
			array( '2026-07-20', '2026-08-16' ),
			array( '2026-08-17', '2026-09-06' ),
			array( '2026-09-07', '2026-09-27' ),
		);
	}

	/**
	 * 2nd Chance Bracket round windows in 2026: one round behind the Main Bracket.
	 *
	 * @return list<array{0: string, 1: string}>
	 */
	public static function second_chance_grid(): array {
		return array_slice( self::main_grid(), 1 );
	}

	/**
	 * Whole days between the published 2026 start and the start of this season's Round 1.
	 *
	 * @param string $main_start First day of Main Round 1, as Y-m-d.
	 */
	public static function shift_days( string $main_start ): int {
		$utc  = new DateTimeZone( 'UTC' );
		$from = new DateTimeImmutable( self::GRID_START, $utc );
		$to   = new DateTimeImmutable( $main_start, $utc );
		return (int) $from->diff( $to )->format( '%r%a' );
	}

	/**
	 * First and last day of one round. A bracket with fewer rounds than the grid has uses the last
	 * windows of it, so every bracket ends on the same day (27 September in 2026).
	 *
	 * @param string $bracket Bracket: main or second_chance.
	 * @param int    $round   Round number from 1.
	 * @param int    $rounds  How many rounds this bracket has.
	 * @param int    $shift   Days to move the 2026 grid by (shift_days()).
	 * @return array{start: string, end: string}|null Null when the round is outside the grid.
	 */
	public static function round_window( string $bracket, int $round, int $rounds, int $shift ): ?array {
		$grid   = 'main' === $bracket ? self::main_grid() : self::second_chance_grid();
		$offset = count( $grid ) - $rounds;
		$index  = $offset + $round - 1;
		if ( $round < 1 || $round > $rounds || $offset < 0 || ! isset( $grid[ $index ] ) ) {
			return null;
		}
		return array(
			'start' => self::shifted( $grid[ $index ][0], $shift ),
			'end'   => self::shifted( $grid[ $index ][1], $shift ),
		);
	}

	/**
	 * A 2026 date moved by a number of days.
	 *
	 * @param string $date  Y-m-d in the 2026 grid.
	 * @param int    $shift Days.
	 */
	public static function shifted( string $date, int $shift ): string {
		return ( new DateTimeImmutable( $date, new DateTimeZone( 'UTC' ) ) )->modify( ( $shift >= 0 ? '+' : '' ) . $shift . ' days' )->format( 'Y-m-d' );
	}

	/**
	 * The UTC database time for the start (00:00:00) or the end (23:59:59) of a local day. Matches
	 * can be played until 23:59 on the last day of a round.
	 *
	 * @param string $date   Y-m-d in the championship's timezone.
	 * @param bool   $ending True for the end of the day.
	 */
	public static function utc( string $date, bool $ending ): string {
		$local = new DateTimeImmutable( $date . ( $ending ? ' 23:59:59' : ' 00:00:00' ), new DateTimeZone( self::TIMEZONE ) );
		return $local->setTimezone( new DateTimeZone( 'UTC' ) )->format( 'Y-m-d H:i:s' );
	}

	/**
	 * The four stages, with 2026 dates (first and last day) to be moved by shift_days().
	 *
	 * @return list<array{seq: int, type: string, format: string, from: string, to: string, rule: array<string, mixed>}>
	 */
	public static function stages(): array {
		return array(
			array(
				'seq'    => 1,
				'type'   => 'group_ko',
				'format' => 'knockout_mp',
				'from'   => '2026-04-27',
				'to'     => '2026-09-27',
				'rule'   => array(
					'uk_europe' => array(
						// The 2nd Chance penalty (one stroke per player) is the "second_chance_penalty" setting, not part of the template.
						'main_winner'          => 'regional_final',
						'second_chance_winner' => 'regional_final',
					),
					'row'       => array(
						'main_winner'          => 'group_final',
						'second_chance_winner' => 'group_final',
					),
				),
			),
			array(
				'seq'    => 2,
				'type'   => 'regional_final',
				'format' => 'fourball_stableford',
				'from'   => '2026-10-01',
				'to'     => '2026-10-20',
				'rule'   => array(
					'top_n'     => 2,
					'to'        => 'grand_final',
					'tie_break' => array( 'points', 'countback_9_6_3_1', 'lower_combined_index', 'random_draw' ),
				),
			),
			array(
				'seq'    => 3,
				'type'   => 'group_final',
				'format' => 'knockout_mp',
				'from'   => '2026-09-28',
				'to'     => '2026-10-20',
				'rule'   => array(
					'home'   => 'main_winner',
					'winner' => 'grand_final',
				),
			),
			array(
				'seq'    => 4,
				'type'   => 'grand_final',
				'format' => 'multi_round',
				'from'   => '2026-11-23',
				'to'     => '2026-11-26',
				'rule'   => array(
					'rounds'          => 3,
					'penalty_removed' => true,
				),
			),
		);
	}

	/**
	 * The regions. UK regions have a Regional Final venue and date (2026 day, moved by shift_days()).
	 * Travel allowance is stored for reporting only (Rule 9.6).
	 *
	 * @return list<array{code: string, name: string, kind: string, venue: string, final_on: string, travel_pence: int}>
	 */
	public static function regions(): array {
		return array(
			array(
				'code'         => 'SW',
				'name'         => 'South West',
				'kind'         => self::KIND_UK,
				'venue'        => 'Celtic Manor',
				'final_on'     => '2026-10-01',
				'travel_pence' => 25000,
			),
			array(
				'code'         => 'NW',
				'name'         => 'North West',
				'kind'         => self::KIND_UK,
				'venue'        => 'Worsley Park',
				'final_on'     => '2026-10-12',
				'travel_pence' => 25000,
			),
			array(
				'code'         => 'MID',
				'name'         => 'Midlands',
				'kind'         => self::KIND_UK,
				'venue'        => 'Breadsall Priory',
				'final_on'     => '2026-10-15',
				'travel_pence' => 25000,
			),
			array(
				'code'         => 'SE',
				'name'         => 'South East',
				'kind'         => self::KIND_UK,
				'venue'        => 'The Grove',
				'final_on'     => '2026-10-20',
				'travel_pence' => 25000,
			),
			// How Ireland, Belgium and the Netherlands map to a Regional Final is [OPEN]. They share one Europe region, with no venue yet.
			array(
				'code'         => 'EU',
				'name'         => 'Europe',
				'kind'         => self::KIND_EUROPE,
				'venue'        => '',
				'final_on'     => '',
				'travel_pence' => 25000,
			),
			array(
				'code'         => 'ROW',
				'name'         => 'Rest of World',
				'kind'         => self::KIND_ROW,
				'venue'        => '',
				'final_on'     => '',
				'travel_pence' => 0,
			),
		);
	}

	/**
	 * Which kind of region a playing location belongs to.
	 *
	 * @param string $country Country as stored on the location.
	 * @return string uk_region, europe or row.
	 */
	public static function kind_for_country( string $country ): string {
		if ( 'United Kingdom' === $country ) {
			return self::KIND_UK;
		}
		if ( in_array( $country, array( 'Ireland', 'Belgium', 'Netherlands' ), true ) ) {
			return self::KIND_EUROPE;
		}
		return self::KIND_ROW;
	}
}
