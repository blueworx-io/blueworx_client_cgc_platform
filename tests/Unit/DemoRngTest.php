<?php
/**
 * Demo randomness and layout tests.
 *
 * @package CGC\Championship
 */

declare(strict_types=1);

namespace CGC\Championship\Tests\Unit;

use CGC\Championship\Demo\Layout;
use CGC\Championship\Demo\Presets;
use CGC\Championship\Demo\Rng;
use PHPUnit\Framework\TestCase;

/**
 * The seeded random numbers, the group layout and the preset dates behind `wp cgc seed` and `simulate`.
 */
final class DemoRngTest extends TestCase {

	public function test_the_same_seed_and_key_always_give_the_same_number(): void {
		$a = new Rng( 42 );
		$b = new Rng( 42 );
		$this->assertSame( $a->unit( 'match:X:class' ), $b->unit( 'match:X:class' ) );
		$this->assertNotSame( $a->unit( 'match:X:class' ), $a->unit( 'match:Y:class' ) );
		$this->assertNotSame( ( new Rng( 43 ) )->unit( 'match:X:class' ), $a->unit( 'match:X:class' ) );
	}

	public function test_an_answer_does_not_depend_on_the_order_of_questions(): void {
		$a      = new Rng( 7 );
		$first  = array( $a->int( 'one', 1, 100 ), $a->int( 'two', 1, 100 ) );
		$b      = new Rng( 7 );
		$second = array( $b->int( 'two', 1, 100 ) );
		$second = array( $b->int( 'one', 1, 100 ), $second[0] );
		$this->assertSame( $first, $second );
	}

	public function test_values_stay_inside_their_range(): void {
		$rng = new Rng( 1 );
		for ( $i = 0; $i < 300; $i++ ) {
			$this->assertGreaterThanOrEqual( 3, $rng->int( 'k' . $i, 3, 9 ) );
			$this->assertLessThanOrEqual( 9, $rng->int( 'k' . $i, 3, 9 ) );
			$this->assertLessThan( 1.0, $rng->unit( 'u' . $i ) );
		}
	}

	public function test_a_chance_of_zero_never_happens_and_one_always_does(): void {
		$rng = new Rng( 5 );
		for ( $i = 0; $i < 100; $i++ ) {
			$this->assertFalse( $rng->chance( 'n' . $i, 0.0 ) );
			$this->assertTrue( $rng->chance( 'y' . $i, 1.0 ) );
		}
	}

	public function test_shuffle_keeps_every_item_and_repeats(): void {
		$rng  = new Rng( 9 );
		$list = range( 1, 18 );
		$one  = $rng->shuffle( 'si', $list );
		$this->assertSame( $list, array_values( array_intersect( $list, $one ) ) );
		$this->assertCount( 18, array_unique( $one ) );
		$this->assertSame( $one, ( new Rng( 9 ) )->shuffle( 'si', $list ) );
	}

	public function test_the_demo_layout_has_the_groups_of_the_brief(): void {
		$names = array_column( Layout::groups( Layout::SCALE_DEMO ), 'name' );
		$this->assertSame( array( 'SW-1', 'SW-2', 'NW-1', 'NW-2', 'MID-1', 'SE-1', 'SE-2', 'EUR-1', 'AUS-1', 'USA-NYC', 'UAE', 'CAN-TOR' ), $names );
		$sizes = array_column( Layout::groups( Layout::SCALE_DEMO ), 'size', 'name' );
		$this->assertSame( 32, $sizes['AUS-1'] );
		$this->assertSame( 24, $sizes['UAE'] );
		$this->assertSame( 16, $sizes['CAN-TOR'] );
		$this->assertContains( Layout::hero_group(), $names );
		$this->assertLessThan( 64, $sizes[ Layout::hero_group() ], 'The hero group has byes.' );
		$policies = array_column( Layout::groups( Layout::SCALE_DEMO ), 'policy', 'name' );
		$this->assertSame( 'late_entry', $policies[ Layout::hero_group() ], 'A bye team that loses round 2 needs a reserved 2nd Chance place.' );
		$this->assertSame( 'late_entry', $policies['UAE'] );
	}

	public function test_the_full_layout_is_about_2500_teams(): void {
		$total = array_sum( array_column( Layout::groups( Layout::SCALE_FULL ), 'size' ) );
		$this->assertGreaterThan( 2300, $total );
		$this->assertLessThan( 2700, $total );
		$this->assertGreaterThanOrEqual( 40, count( Layout::groups( Layout::SCALE_FULL ) ) );
	}

	public function test_presets_are_in_date_order_and_parse(): void {
		$last = '';
		foreach ( Presets::all() as $preset ) {
			$this->assertGreaterThan( $last, $preset['at'] );
			$this->assertSame( $preset['at'], Presets::parse( $preset['at'] ) );
			$last = $preset['at'];
		}
		$this->assertSame( '2027-07-01 12:00', Presets::parse( '2027-07-01' ) );
		$this->assertSame( '2027-06-10 12:00', Presets::parse( '2027-06-10T12:00' ) );
		$this->assertNull( Presets::parse( 'next Tuesday' ) );
		$this->assertCount( 10, Presets::all() );
	}

	public function test_round_one_mid_way_is_a_saturday_at_noon(): void {
		// The bots play in the evening, so on a Saturday at noon the walkthrough still has matches to score by hand.
		$this->assertSame( 'Saturday 12:00', gmdate( 'l H:i', (int) strtotime( (string) ( Presets::get( 'main-r1-mid' )['at'] ?? '' ) . ' UTC' ) ) );
	}

	public function test_only_presets_still_to_come_are_built(): void {
		$this->assertCount( 10, Presets::due( '2027-01-15 09:00' ) );
		$this->assertSame( 'regional-finals-week', Presets::due( '2027-10-05 08:00' )[0]['key'] );
		// With the season played out, the earlier snapshots must not be overwritten with the Grand Final.
		$this->assertSame( array( 'grand-final' ), array_column( Presets::due( '2027-11-26 12:00' ), 'key' ) );
		$this->assertSame( array(), Presets::due( '2027-11-27 12:00' ) );
	}
}
