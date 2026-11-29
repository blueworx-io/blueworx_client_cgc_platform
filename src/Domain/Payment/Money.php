<?php
/**
 * Money formatting.
 *
 * @package CGC\Championship
 */

declare(strict_types=1);

namespace CGC\Championship\Domain\Payment;

/**
 * Shows an amount held in pence, such as 15000 as "£150".
 */
final class Money {

	/**
	 * Formats pence for people. Whole amounts have no decimals.
	 *
	 * @param int    $pence    Amount in pence.
	 * @param string $currency Three-letter currency code.
	 */
	public static function format( int $pence, string $currency = 'GBP' ): string {
		$symbols = array(
			'GBP' => '£',
			'EUR' => '€',
			'USD' => '$',
		);
		$prefix  = $symbols[ $currency ] ?? $currency . ' ';
		$sign    = $pence < 0 ? '-' : '';
		$abs     = abs( $pence );
		$pounds  = intdiv( $abs, 100 );
		$rest    = $abs % 100;
		return $sign . $prefix . ( 0 === $rest ? (string) $pounds : $pounds . '.' . str_pad( (string) $rest, 2, '0', STR_PAD_LEFT ) );
	}
}
