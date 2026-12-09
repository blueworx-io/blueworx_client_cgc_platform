<?php
/**
 * Seeded randomness for the demo.
 *
 * @package CGC\Championship
 */

declare(strict_types=1);

namespace CGC\Championship\Demo;

/**
 * Deterministic random numbers. Every value comes from the seed and a text key, never from a running state, so a
 * result does not depend on the order things are asked in: the same seed and key always give the same answer.
 * Demo only.
 */
final class Rng {

	/**
	 * The seed of the season.
	 *
	 * @var int
	 */
	private int $seed;

	/**
	 * Constructor.
	 *
	 * @param int $seed Season seed (wp cgc seed --seed).
	 */
	public function __construct( int $seed ) {
		$this->seed = $seed;
	}

	/**
	 * A number from 0 up to (not including) 1.
	 *
	 * @param string $key What the number is for, such as "match:12:wedge".
	 */
	public function unit( string $key ): float {
		return hexdec( substr( hash( 'sha256', $this->seed . ':' . $key ), 0, 12 ) ) / 281474976710656.0;
	}

	/**
	 * A whole number from $min to $max, both included.
	 *
	 * @param string $key Key.
	 * @param int    $min Lowest.
	 * @param int    $max Highest.
	 */
	public function int( string $key, int $min, int $max ): int {
		return $min + (int) floor( $this->unit( $key ) * ( $max - $min + 1 ) );
	}

	/**
	 * True with the given chance (0 to 1).
	 *
	 * @param string $key    Key.
	 * @param float  $chance Chance of true.
	 */
	public function chance( string $key, float $chance ): bool {
		return $this->unit( $key ) < $chance;
	}

	/**
	 * A normally distributed number (mean 0, deviation 1).
	 *
	 * @param string $key Key.
	 */
	public function normal( string $key ): float {
		$u1 = max( 1.0e-9, $this->unit( $key . ':a' ) );
		$u2 = $this->unit( $key . ':b' );
		return sqrt( -2.0 * log( $u1 ) ) * cos( 2.0 * M_PI * $u2 );
	}

	/**
	 * One item of a list.
	 *
	 * @template T
	 * @param string                  $key   Key.
	 * @param non-empty-array<int, T> $items Items.
	 * @return T
	 */
	public function pick( string $key, array $items ) {
		$items = array_values( $items );
		return $items[ $this->int( $key, 0, count( $items ) - 1 ) ];
	}

	/**
	 * A list put in a seeded order.
	 *
	 * @param string            $key   Key.
	 * @param array<int, mixed> $items Items.
	 * @return array<int, mixed>
	 */
	public function shuffle( string $key, array $items ): array {
		$items = array_values( $items );
		$order = array();
		foreach ( $items as $i => $item ) {
			$order[ $i ] = $this->unit( $key . ':' . $i );
		}
		asort( $order );
		$out = array();
		foreach ( array_keys( $order ) as $i ) {
			$out[] = $items[ $i ];
		}
		return $out;
	}

	/**
	 * The seed.
	 */
	public function seed(): int {
		return $this->seed;
	}
}
