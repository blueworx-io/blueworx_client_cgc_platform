<?php
/**
 * Wedge webhook rules: the signature, the 300 second window and the payload reader.
 *
 * @package CGC\Championship
 */

declare(strict_types=1);

namespace CGC\Championship\Tests\Unit;

use CGC\Championship\Domain\Wedge\WedgePayload;
use CGC\Championship\Domain\Wedge\WedgeSignature;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

/**
 * BUILD_BRIEF section 5 ("Wedge webhook endpoint") and section 9 (the match.completed payload).
 */
final class WedgeWebhookRulesTest extends TestCase {

	private const SECRET = 'a-test-secret-of-some-length-0123456789';
	private const NOW    = 1800000000;

	public function test_a_correctly_signed_fresh_request_verifies(): void {
		$body      = '{"event":"match.completed"}';
		$signature = WedgeSignature::sign( self::SECRET, self::NOW, $body );

		$this->assertStringStartsWith( 'sha256=', $signature );
		$this->assertTrue( WedgeSignature::verify( self::SECRET, (string) self::NOW, $signature, $body, self::NOW ) );
	}

	public function test_the_signature_covers_the_timestamp_and_the_exact_body(): void {
		$body      = '{"a":1}';
		$signature = WedgeSignature::sign( self::SECRET, self::NOW, $body );

		$this->assertFalse( WedgeSignature::verify( self::SECRET, (string) self::NOW, $signature, '{"a":2}', self::NOW ) );
		$this->assertFalse( WedgeSignature::verify( self::SECRET, (string) ( self::NOW + 1 ), $signature, $body, self::NOW ) );
		$this->assertFalse( WedgeSignature::verify( 'another-secret-another-secret-123456', (string) self::NOW, $signature, $body, self::NOW ) );
		$this->assertFalse( WedgeSignature::verify( self::SECRET, (string) self::NOW, 'sha256=' . str_repeat( '0', 64 ), $body, self::NOW ) );
		$this->assertFalse( WedgeSignature::verify( self::SECRET, (string) self::NOW, '', $body, self::NOW ) );
		$this->assertFalse( WedgeSignature::verify( self::SECRET, (string) self::NOW, substr( $signature, 7 ), $body, self::NOW ), 'The sha256= prefix is required.' );
	}

	public function test_a_timestamp_older_than_300_seconds_is_refused(): void {
		$body = '{}';
		$old  = self::NOW - 301;
		$edge = self::NOW - 300;

		$this->assertFalse( WedgeSignature::verify( self::SECRET, (string) $old, WedgeSignature::sign( self::SECRET, $old, $body ), $body, self::NOW ) );
		$this->assertTrue( WedgeSignature::verify( self::SECRET, (string) $edge, WedgeSignature::sign( self::SECRET, $edge, $body ), $body, self::NOW ) );
	}

	public function test_a_timestamp_too_far_in_the_future_is_refused(): void {
		$body   = '{}';
		$future = self::NOW + 301;

		$this->assertFalse( WedgeSignature::verify( self::SECRET, (string) $future, WedgeSignature::sign( self::SECRET, $future, $body ), $body, self::NOW ) );
	}

	public function test_a_missing_or_malformed_timestamp_or_secret_never_verifies(): void {
		$body = '{}';

		$this->assertFalse( WedgeSignature::verify( self::SECRET, '', WedgeSignature::sign( self::SECRET, self::NOW, $body ), $body, self::NOW ) );
		$this->assertFalse( WedgeSignature::verify( self::SECRET, 'yesterday', WedgeSignature::sign( self::SECRET, self::NOW, $body ), $body, self::NOW ) );
		$this->assertFalse( WedgeSignature::verify( '', (string) self::NOW, WedgeSignature::sign( '', self::NOW, $body ), $body, self::NOW ) );
	}

	/**
	 * The example payload of BUILD_BRIEF section 9, trimmed to one hole.
	 *
	 * @return array<string, mixed>
	 */
	private function payload(): array {
		return array(
			'event'          => 'match.completed',
			'event_id'       => 'evt_01JCGC8Q3',
			'sent_at'        => '2027-06-14T16:42:10Z',
			'cgc_match_id'   => 'CGC27-NW-G2-M-R2-14',
			'wedge_round_id' => 'rnd_8f3a',
			'teams'          => array(
				array(
					'cgc_team_id' => 123,
					'players'     => array(
						array(
							'cgc_player_id' => 11,
							'strokes'       => 0,
						),
						array(
							'cgc_player_id' => 12,
							'strokes'       => 7,
						),
					),
				),
				array(
					'cgc_team_id' => 456,
					'players'     => array(
						array(
							'cgc_player_id' => 21,
							'strokes'       => 15,
						),
						array(
							'cgc_player_id' => 22,
							'strokes'       => 20,
						),
					),
				),
			),
			'holes'          => array(
				array(
					'hole'  => 1,
					'par'   => 4,
					'si'    => 7,
					'gross' => array(
						'11' => 5,
						'12' => 4,
						'21' => 4,
						'22' => null,
					),
				),
			),
			'result'         => array(
				'winner_team_id' => 123,
				'margin'         => '3&2',
				'holes_played'   => 16,
				'extra_holes'    => 0,
				'tiebreak'       => null,
			),
			'signed_off_by'  => array(
				array(
					'cgc_player_id' => 11,
					'at'            => '2027-06-14T16:40:02Z',
				),
				array(
					'cgc_player_id' => 21,
					'at'            => '2027-06-14T16:41:30Z',
				),
			),
		);
	}

	public function test_the_example_payload_is_read(): void {
		$read = WedgePayload::parse( $this->payload() );

		$this->assertSame( 'match.completed', $read['event'] );
		$this->assertSame( 'evt_01JCGC8Q3', $read['event_id'] );
		$this->assertSame( 'CGC27-NW-G2-M-R2-14', $read['match_code'] );
		$this->assertSame( 123, $read['teams'][0]['team_id'] );
		$this->assertSame( 7, $read['teams'][0]['players'][1]['strokes'] );
		$this->assertSame(
			array(
				11 => array( 1 => 5 ),
				12 => array( 1 => 4 ),
				21 => array( 1 => 4 ),
				22 => array( 1 => null ),
			),
			$read['gross']
		);
		$this->assertSame( 123, $read['result']['winner_team_id'] );
		$this->assertSame( '3&2', $read['result']['margin'] );
		$this->assertSame( array( 11, 21 ), $read['signed_off'] );
		$this->assertSame( array( '2027-06-14T16:40:02Z', '2027-06-14T16:41:30Z' ), $read['signed_off_at'], 'The sign-off times show when the round was played, which a replay card is checked against.' );
	}

	public function test_a_sign_off_without_a_time_keeps_its_place_with_no_time(): void {
		$data                     = $this->payload();
		$data['signed_off_by'][0] = array( 'cgc_player_id' => 11 );
		$read                     = WedgePayload::parse( $data );

		$this->assertSame( array( 11, 21 ), $read['signed_off'] );
		$this->assertSame( array( null, '2027-06-14T16:41:30Z' ), $read['signed_off_at'] );
	}

	public function test_an_event_other_than_completed_needs_only_its_name_and_id(): void {
		$read = WedgePayload::parse(
			array(
				'event'    => 'hole.scored',
				'event_id' => 'evt_9',
			)
		);

		$this->assertSame( 'hole.scored', $read['event'] );
		$this->assertSame( array(), $read['teams'] );
	}

	public function test_a_bad_payload_is_refused(): void {
		$bad_id             = $this->payload();
		$bad_id['event_id'] = 'evt 1; DROP TABLE';
		$one_team           = $this->payload();
		array_pop( $one_team['teams'] );
		$no_holes          = $this->payload();
		$no_holes['holes'] = array();
		$unknown           = $this->payload();
		$unknown['event']  = 'match.exploded';

		foreach ( array( $bad_id, $one_team, $no_holes, $unknown, 'not an object', array() ) as $payload ) {
			try {
				WedgePayload::parse( $payload );
				$this->fail( 'The payload should have been refused.' );
			} catch ( InvalidArgumentException $e ) {
				$this->assertNotSame( '', $e->getMessage() );
			}
		}
	}

	public function test_margins_compare_without_spacing_or_case(): void {
		$this->assertSame( WedgePayload::normal_margin( '3 & 2' ), WedgePayload::normal_margin( '3&2' ) );
		$this->assertSame( WedgePayload::normal_margin( '1 UP' ), WedgePayload::normal_margin( '1 up' ) );
		$this->assertNotSame( WedgePayload::normal_margin( '3&2' ), WedgePayload::normal_margin( '2&1' ) );
	}
}
