<?php
/**
 * Seeded random numbers.
 *
 * @package CGC\Championship
 */

declare(strict_types=1);

namespace CGC\Championship\Domain\Bracket;

/**
 * A random number source that gives the same numbers for the same seed text, on every server and
 * PHP version. The draw stores its seed, so an organiser can reproduce and audit it later. It is
 * not for secrets: it only has to be fair and repeatable.
 */
final class SeededRandom {

	/**
	 * How many numbers have been drawn.
	 *
	 * @var int
	 */
	private int $counter = 0;

	/**
	 * Starts a sequence.
	 *
	 * @param string $seed Seed text.
	 */
	public function __construct( private readonly string $seed ) {}

	/**
	 * The next whole number from $min to $max, both included, with no modulo bias.
	 *
	 * @param int $min Lowest value.
	 * @param int $max Highest value.
	 */
	public function between( int $min, int $max ): int {
		if ( $max <= $min ) {
			return $min;
		}
		$range = $max - $min + 1;
		// 24 bits, so every number fits a PHP integer on 32-bit servers too.
		$limit = intdiv( 16777216, $range ) * $range;
		do {
			$value = (int) hexdec( substr( hash( 'sha256', $this->seed . ':' . $this->counter ), 0, 6 ) );
			++$this->counter;
		} while ( $value >= $limit );
		return $min + $value % $range;
	}

	/**
	 * Shuffles a list (Fisher-Yates).
	 *
	 * @param array<int, int> $items Items.
	 * @return list<int>
	 */
	public function shuffle( array $items ): array {
		for ( $i = count( $items ) - 1; $i > 0; $i-- ) {
			$j           = $this->between( 0, $i );
			$swap        = $items[ $i ];
			$items[ $i ] = $items[ $j ];
			$items[ $j ] = $swap;
		}
		return $items;
	}
}
