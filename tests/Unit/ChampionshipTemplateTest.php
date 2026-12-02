<?php
/**
 * Championship template tests.
 *
 * @package CGC\Championship
 */

declare(strict_types=1);

namespace CGC\Championship\Tests\Unit;

use CGC\Championship\Domain\Championship\ChampionshipTemplate;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;

/**
 * The 2026 grid moved to 2027 keeps Monday starts, and the regions match the Venues page.
 */
final class ChampionshipTemplateTest extends TestCase {

	private const START_2027 = '2027-04-26';

	public function test_the_2027_grid_is_the_2026_grid_moved_by_whole_weeks(): void {
		$shift = ChampionshipTemplate::shift_days( self::START_2027 );
		$this->assertSame( 364, $shift );

		foreach ( ChampionshipTemplate::main_grid() as $round => $window ) {
			$start = new DateTimeImmutable( ChampionshipTemplate::shifted( $window[0], $shift ) );
			$end   = new DateTimeImmutable( ChampionshipTemplate::shifted( $window[1], $shift ) );
			$this->assertSame( '1', $start->format( 'N' ), 'Round ' . ( $round + 1 ) . ' starts on a Monday.' );
			$this->assertSame( '7', $end->format( 'N' ), 'Round ' . ( $round + 1 ) . ' ends on a Sunday.' );
			$this->assertSame( '2027', $start->format( 'Y' ) );
		}
	}

	public function test_a_64_group_uses_the_whole_grid_and_second_chance_runs_one_round_behind(): void {
		$shift = ChampionshipTemplate::shift_days( self::START_2027 );
		$first = ChampionshipTemplate::round_window( 'main', 1, 6, $shift );
		$last  = ChampionshipTemplate::round_window( 'main', 6, 6, $shift );
		$this->assertSame( array( '2027-04-26', '2027-05-23' ), array( $first['start'], $first['end'] ) );
		$this->assertSame( array( '2027-09-06', '2027-09-26' ), array( $last['start'], $last['end'] ) );

		$this->assertSame( ChampionshipTemplate::round_window( 'main', 2, 6, $shift ), ChampionshipTemplate::round_window( 'second_chance', 1, 5, $shift ) );
		$this->assertSame( $last, ChampionshipTemplate::round_window( 'second_chance', 5, 5, $shift ) );
		$this->assertNull( ChampionshipTemplate::round_window( 'main', 7, 6, $shift ) );
	}

	public function test_a_smaller_group_ends_on_the_same_day(): void {
		$shift = ChampionshipTemplate::shift_days( self::START_2027 );
		$last  = ChampionshipTemplate::round_window( 'main', 5, 5, $shift );
		$this->assertSame( '2027-09-26', $last['end'] );
		$this->assertSame( ChampionshipTemplate::round_window( 'main', 2, 6, $shift ), ChampionshipTemplate::round_window( 'main', 1, 5, $shift ) );
		$this->assertNull( ChampionshipTemplate::round_window( 'main', 1, 7, $shift ), 'A seventh round does not fit the grid.' );
	}

	public function test_a_round_closes_at_the_end_of_its_last_local_day(): void {
		$this->assertSame( '2027-05-23 22:59:59', ChampionshipTemplate::utc( '2027-05-23', true ), 'British summer time is one hour ahead of UTC.' );
		$this->assertSame( '2027-04-25 23:00:00', ChampionshipTemplate::utc( '2027-04-26', false ) );
	}

	public function test_the_four_stages_are_in_order(): void {
		$stages = ChampionshipTemplate::stages();
		$this->assertSame( array( 'group_ko', 'regional_final', 'group_final', 'grand_final' ), array_column( $stages, 'type' ) );
		$this->assertSame( array( 1, 2, 3, 4 ), array_column( $stages, 'seq' ) );
		$this->assertSame( 2, $stages[1]['rule']['top_n'] );
	}

	public function test_the_uk_regions_have_the_published_venues(): void {
		$venues = array();
		foreach ( ChampionshipTemplate::regions() as $region ) {
			if ( ChampionshipTemplate::KIND_UK === $region['kind'] ) {
				$venues[ $region['name'] ] = $region['venue'];
			}
		}
		$this->assertSame(
			array(
				'South West' => 'Celtic Manor',
				'North West' => 'Worsley Park',
				'Midlands'   => 'Breadsall Priory',
				'South East' => 'The Grove',
			),
			$venues
		);
		$kinds = array_column( ChampionshipTemplate::regions(), 'kind' );
		$this->assertContains( 'row', $kinds );
		$this->assertSame( 'Rest of World', ChampionshipTemplate::regions()[5]['name'] );
	}

	public function test_a_location_goes_to_its_kind_of_region(): void {
		$this->assertSame( 'uk_region', ChampionshipTemplate::kind_for_country( 'United Kingdom' ) );
		$this->assertSame( 'europe', ChampionshipTemplate::kind_for_country( 'Ireland' ) );
		$this->assertSame( 'row', ChampionshipTemplate::kind_for_country( 'Australia' ) );
		$this->assertSame( 'row', ChampionshipTemplate::kind_for_country( 'USA' ) );
	}
}
