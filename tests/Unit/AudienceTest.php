<?php
/**
 * Announcement audience rules.
 *
 * @package CGC\Championship
 */

declare(strict_types=1);

namespace CGC\Championship\Tests\Unit;

use CGC\Championship\Domain\Notification\Audience;
use PHPUnit\Framework\TestCase;

/**
 * Which filters an announcement audience accepts, and how it is described.
 */
final class AudienceTest extends TestCase {

	public function test_no_filters_means_everyone(): void {
		$audience = Audience::normalise( array() );
		$this->assertTrue( Audience::is_all( $audience ) );
		$this->assertFalse( Audience::needs_matches( $audience ) );
	}

	public function test_input_is_cleaned(): void {
		$audience = Audience::normalise(
			array(
				'regions'       => array( '3', 'x', '-1', 0, '4' ),
				'groups'        => '7',
				'brackets'      => array( 'main', 'bogus', 'second_chance' ),
				'rounds'        => array( '2', '99', '3' ),
				'unplayed'      => '1',
				'hours'         => '48',
				'captains_only' => '1',
			)
		);
		$this->assertSame( array( 3, 4 ), $audience['regions'] );
		$this->assertSame( array(), $audience['groups'], 'A single value instead of a list is ignored.' );
		$this->assertSame( array( 'main', 'second_chance' ), $audience['brackets'] );
		$this->assertSame( array( 2, 3 ), $audience['rounds'], 'Round 99 does not exist.' );
		$this->assertSame( 48, $audience['unplayed_hours'] );
		$this->assertTrue( $audience['captains_only'] );
		$this->assertTrue( Audience::needs_matches( $audience ) );
		$this->assertFalse( Audience::is_all( $audience ) );
	}

	public function test_unplayed_without_the_flag_is_off_and_bad_hours_use_the_default(): void {
		$this->assertSame( 0, Audience::normalise( array( 'hours' => '48' ) )['unplayed_hours'] );
		$this->assertSame(
			72,
			Audience::normalise(
				array(
					'unplayed' => '1',
					'hours'    => '0',
				)
			)['unplayed_hours']
		);
		$this->assertSame(
			72,
			Audience::normalise(
				array(
					'unplayed' => '1',
					'hours'    => '99999',
				)
			)['unplayed_hours']
		);
		$this->assertSame( 72, Audience::normalise( array( 'unplayed' => '1' ) )['unplayed_hours'] );
	}

	public function test_the_stored_json_gives_the_same_audience_back(): void {
		$audience = Audience::normalise(
			array(
				'regions'       => array( 5 ),
				'unplayed'      => '1',
				'hours'         => '72',
				'captains_only' => '1',
			)
		);
		$this->assertSame( $audience, Audience::from_json( (string) json_encode( $audience ) ) );
		$this->assertTrue( Audience::is_all( Audience::from_json( 'not json' ) ) );
	}

	public function test_the_audience_is_described_in_words(): void {
		$audience = Audience::normalise(
			array(
				'regions'       => array( 5 ),
				'unplayed'      => '1',
				'hours'         => '72',
				'captains_only' => '1',
			)
		);
		$text     = Audience::describe( $audience, array( 5 => 'SW' ) );
		$this->assertStringContainsString( 'SW', $text );
		$this->assertStringContainsString( '72', $text );
		$this->assertStringContainsString( 'Captains only', $text );
		$this->assertSame( 'Everyone entered', Audience::describe( Audience::normalise( array() ) ) );
	}
}
