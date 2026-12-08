<?php
/**
 * Tests for the display rules.
 *
 * @package CGC\Championship
 */

declare(strict_types=1);

namespace CGC\Championship\Tests\Unit;

use CGC\Championship\Domain\Presentation\Display;
use PHPUnit\Framework\TestCase;

/**
 * Initials, countdown wording, round names and paging.
 */
final class DisplayTest extends TestCase {

	public function test_initials(): void {
		$this->assertSame( 'BB', Display::initials( 'Bluebird Boys' ) );
		$this->assertSame( 'L', Display::initials( 'luke' ) );
		$this->assertSame( 'JS', Display::initials( 'Jo Anne Smith' ) );
		$this->assertSame( 'ÉD', Display::initials( 'élodie-dupont' ) );
		$this->assertSame( '?', Display::initials( '   ' ) );
	}

	public function test_countdown_wording_and_tone(): void {
		$this->assertSame( 'late', Display::countdown( 0 )['tone'] );
		$this->assertSame( 'late', Display::countdown( -50 )['tone'] );
		$this->assertSame( '5 days 3 h left', Display::countdown( 5 * 86400 + 3 * 3600 + 59 )['text'] );
		$this->assertSame( 'ok', Display::countdown( 5 * 86400 )['tone'] );
		$this->assertSame( '1 day 0 h left', Display::countdown( 86400 )['text'] );
		$this->assertSame( 'soon', Display::countdown( 3 * 86400 )['tone'] );
		$this->assertSame( 'ok', Display::countdown( 3 * 86400 + 60 )['tone'] );
		$this->assertSame( '5 h 30 min left', Display::countdown( 5 * 3600 + 30 * 60 )['text'] );
		$this->assertSame( '1 min left', Display::countdown( 20 )['text'] );
	}

	public function test_round_names(): void {
		$this->assertSame( 'Final', Display::round_name( 1 ) );
		$this->assertSame( 'Semi-finals', Display::round_name( 2 ) );
		$this->assertSame( 'Quarter-finals', Display::round_name( 4 ) );
		$this->assertSame( 'Round of 16', Display::round_name( 8 ) );
		$this->assertSame( 'Round of 64', Display::round_name( 32 ) );
	}

	public function test_page_window(): void {
		$w = Display::page_window( 2500, 3, 50 );
		$this->assertSame( 50, $w['pages'] );
		$this->assertSame( 100, $w['offset'] );
		$this->assertSame( 101, $w['from'] );
		$this->assertSame( 150, $w['to'] );

		$last = Display::page_window( 101, 99, 50 );
		$this->assertSame( 3, $last['page'] );
		$this->assertSame( 100, $last['offset'] );
		$this->assertSame( 101, $last['to'] );

		$empty = Display::page_window( 0, 5, 50 );
		$this->assertSame( 1, $empty['page'] );
		$this->assertSame( 0, $empty['from'] );
		$this->assertSame( 0, $empty['to'] );

		$this->assertSame( 1, Display::page_window( 10, -4, 0 )['page'] );
	}

	public function test_a_date_must_be_a_real_day(): void {
		$this->assertTrue( Display::is_date( '2027-06-14' ) );
		$this->assertTrue( Display::is_date( '2028-02-29' ) );
		// strtotime() would roll these over to another day; they are not dates.
		$this->assertFalse( Display::is_date( '2027-02-30' ) );
		$this->assertFalse( Display::is_date( '2027-13-01' ) );
		$this->assertFalse( Display::is_date( '2027-02-29' ) );
		$this->assertFalse( Display::is_date( '2027-6-14' ) );
		$this->assertFalse( Display::is_date( '14/06/2027' ) );
		$this->assertFalse( Display::is_date( '' ) );
	}
}
