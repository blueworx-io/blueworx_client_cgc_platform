<?php
/**
 * Demo date presets.
 *
 * @package CGC\Championship
 */

declare(strict_types=1);

namespace CGC\Championship\Demo;

use CGC\Championship\Clock;
use CGC\Championship\DemoMode;
use WP_Error;

/**
 * The moments of the season the demo console jumps to (BUILD_BRIEF section 7), and the jump itself.
 *
 * Going forward simulates from where the clock is. Going backwards restores the latest snapshot from before the
 * target and simulates forward, because history cannot be replayed in reverse. A snapshot saved for a preset makes
 * its jump instant. Demo only.
 */
final class Presets {

	/**
	 * The presets: key, label and the demo time (UTC) of the 2027 season.
	 *
	 * @return list<array{key: string, label: string, at: string}>
	 */
	public static function all(): array {
		return array(
			array(
				'key'   => 'entries-open',
				'label' => __( 'Entries open', 'cgc' ),
				'at'    => '2027-01-15 09:00',
			),
			array(
				'key'   => 'golden-ticket-draw',
				'label' => __( 'Golden Ticket draw', 'cgc' ),
				'at'    => '2027-04-09 12:00',
			),
			array(
				'key'   => 'draw-published',
				'label' => __( 'Draw published', 'cgc' ),
				'at'    => '2027-04-26 12:00',
			),
			array(
				'key'   => 'main-r1-mid',
				'label' => __( 'Main R1 mid-way', 'cgc' ),
				'at'    => '2027-05-08 12:00',
			),
			array(
				'key'   => 'second-chance-populated',
				'label' => __( 'R1 closed, 2nd Chance populated', 'cgc' ),
				'at'    => '2027-05-25 12:00',
			),
			array(
				'key'   => 'main-r3-mid',
				'label' => __( 'Main R3 mid-way', 'cgc' ),
				'at'    => '2027-07-05 12:00',
			),
			array(
				'key'   => 'r6-closing',
				'label' => __( 'R6 and 2nd Chance R5 closing', 'cgc' ),
				'at'    => '2027-09-25 12:00',
			),
			array(
				'key'   => 'row-group-finals',
				'label' => __( 'Rest of World Group Finals', 'cgc' ),
				'at'    => '2027-10-04 12:00',
			),
			array(
				'key'   => 'regional-finals-week',
				'label' => __( 'Regional Finals week', 'cgc' ),
				'at'    => '2027-10-12 12:00',
			),
			array(
				'key'   => 'grand-final',
				'label' => __( 'Grand Final', 'cgc' ),
				'at'    => '2027-11-26 12:00',
			),
		);
	}

	/**
	 * A preset by key.
	 *
	 * @param string $key Preset key.
	 * @return array{key: string, label: string, at: string}|null
	 */
	public static function get( string $key ): ?array {
		foreach ( self::all() as $preset ) {
			if ( $preset['key'] === $key ) {
				return $preset;
			}
		}
		return null;
	}

	/**
	 * Moves the demo to a date, by the quickest way: simulate on, or restore a snapshot and simulate on.
	 *
	 * @param string $target Y-m-d H:i (UTC) or Y-m-d (noon).
	 * @return array<string, mixed>|WP_Error What was done.
	 */
	public static function jump( string $target ): array|WP_Error {
		if ( ! DemoMode::enabled() ) {
			return new WP_Error( 'cgc_not_demo', __( 'Time travel only works in demo mode.', 'cgc' ) );
		}
		$when = self::parse( $target );
		if ( null === $when ) {
			return new WP_Error( 'cgc_bad_date', __( 'Use a date such as 2027-07-01 or 2027-07-01 12:00.', 'cgc' ) );
		}
		$now      = Clock::now()->format( 'Y-m-d H:i:s' );
		$goal     = $when . ':00';
		$best     = null;
		$restored = '';
		foreach ( Snapshots::all() as $snap ) {
			// Going on: a snapshot between now and the target is a shortcut. Going back: the latest one before the target.
			$usable = $goal >= $now ? ( $snap['clock'] > $now && $snap['clock'] <= $goal ) : $snap['clock'] <= $goal;
			if ( $usable && ( null === $best || $snap['clock'] > $best['clock'] ) ) {
				$best = $snap;
			}
		}
		if ( null !== $best ) {
			$done = Snapshots::restore( $best['name'] );
			if ( is_wp_error( $done ) ) {
				return $done;
			}
			$restored = $best['name'];
		} elseif ( $goal < $now ) {
			return new WP_Error( 'cgc_no_snapshot_before', __( 'There is no snapshot from before that date. Reset, seed again and simulate forward.', 'cgc' ) );
		}
		$result = Simulator::to( $when );
		return is_wp_error( $result ) ? $result : $result + array( 'restored' => $restored );
	}

	/**
	 * Normalises a date or date and time to "Y-m-d H:i".
	 *
	 * @param string $text Text.
	 */
	public static function parse( string $text ): ?string {
		$text = trim( str_replace( 'T', ' ', $text ) );
		if ( 1 === preg_match( '/^\d{4}-\d{2}-\d{2}$/', $text ) ) {
			$text .= ' 12:00';
		}
		$time = \DateTimeImmutable::createFromFormat( '!Y-m-d H:i', substr( $text, 0, 16 ), new \DateTimeZone( 'UTC' ) );
		return false === $time ? null : $time->format( 'Y-m-d H:i' );
	}

	/**
	 * The presets that are not in the past yet. A snapshot of an earlier one cannot be made any more: saving it now
	 * would put today's state under its name.
	 *
	 * @param string $now Demo time, Y-m-d H:i.
	 * @return list<array{key: string, label: string, at: string}>
	 */
	public static function due( string $now ): array {
		return array_values( array_filter( self::all(), static fn( array $preset ): bool => $preset['at'] >= $now ) );
	}

	/**
	 * Builds a snapshot for each preset still to come, playing the season on from now. Snapshots of earlier presets are
	 * left as they are. Run it once after seeding (slow: it plays the whole season), so the console's jumps are quick.
	 *
	 * @return list<string>|WP_Error Names of the snapshots saved.
	 */
	public static function build_snapshots(): array|WP_Error {
		$saved = array();
		$due   = self::due( Clock::now()->format( 'Y-m-d H:i' ) );
		if ( array() === $due ) {
			return new WP_Error( 'cgc_presets_past', __( 'The season is past every preset. Go back to an earlier date first.', 'cgc' ) );
		}
		foreach ( $due as $preset ) {
			$now = Clock::now()->format( 'Y-m-d H:i' );
			if ( $preset['at'] > $now ) {
				$result = Simulator::to( $preset['at'] );
				if ( is_wp_error( $result ) ) {
					return $result;
				}
			}
			$done = Snapshots::save( $preset['key'] );
			if ( is_wp_error( $done ) ) {
				return $done;
			}
			$saved[] = $preset['key'];
		}
		return $saved;
	}
}
