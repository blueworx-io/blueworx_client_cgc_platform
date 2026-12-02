<?php
/**
 * Rules for the dates a team proposes.
 *
 * @package CGC\Championship
 */

declare(strict_types=1);

namespace CGC\Championship\Domain\Scheduling;

use DateTimeImmutable;
use DateTimeZone;

/**
 * Rule 5.4: each team proposes at least 3 dates, 2 of them on separate weekends. Pure: no database, no WordPress.
 */
final class ProposalRules {

	public const MIN_DATES    = 3;
	public const MIN_WEEKENDS = 2;

	/**
	 * Parses a proposed time. Accepts "Y-m-d H:i" or "Y-m-dTH:i" (as a date field posts it), read in the given zone.
	 *
	 * @param string       $text Text from the form.
	 * @param DateTimeZone $zone Time zone the player typed it in.
	 */
	public static function parse( string $text, DateTimeZone $zone ): ?DateTimeImmutable {
		$text = trim( str_replace( 'T', ' ', $text ) );
		$time = DateTimeImmutable::createFromFormat( '!Y-m-d H:i', $text, $zone );
		if ( false === $time || $time->format( 'Y-m-d H:i' ) !== $text ) {
			return null;
		}
		return $time;
	}

	/**
	 * Key of the weekend a time falls on (the Saturday's date), or null for a weekday.
	 *
	 * @param DateTimeImmutable $time Time, in the zone the weekend is judged in.
	 */
	public static function weekend_key( DateTimeImmutable $time ): ?string {
		$day = (int) $time->format( 'N' );
		if ( 6 === $day ) {
			return $time->format( 'Y-m-d' );
		}
		if ( 7 === $day ) {
			return $time->modify( '-1 day' )->format( 'Y-m-d' );
		}
		return null;
	}

	/**
	 * Checks a proposal. Returns a plain message for each broken rule; an empty list means it is valid.
	 *
	 * @param array<int, DateTimeImmutable> $times    Proposed times (each in the zone weekends are judged in).
	 * @param DateTimeImmutable             $earliest Nothing may be before this (now, or when the round opens).
	 * @param DateTimeImmutable|null        $latest   Nothing may be after this (the match deadline).
	 * @return list<string>
	 */
	public static function problems( array $times, DateTimeImmutable $earliest, ?DateTimeImmutable $latest ): array {
		$problems = array();
		$seen     = array();
		foreach ( $times as $time ) {
			// Two tee times on one day are one date.
			$seen[ $time->format( 'Y-m-d' ) ] = true;
		}
		if ( count( $seen ) < self::MIN_DATES ) {
			$problems[] = __( 'Propose at least 3 different dates (two times on one day count as one date).', 'cgc' );
		}
		$weekends = array();
		$too_soon = false;
		$too_late = false;
		foreach ( $times as $time ) {
			$key = self::weekend_key( $time );
			if ( null !== $key ) {
				$weekends[ $key ] = true;
			}
			$too_soon = $too_soon || $time < $earliest;
			$too_late = $too_late || ( null !== $latest && $time > $latest );
		}
		if ( $too_soon ) {
			$problems[] = __( 'Every date must be in the future and inside the round.', 'cgc' );
		}
		if ( $too_late ) {
			$problems[] = __( 'Every date must be on or before the match deadline.', 'cgc' );
		}
		if ( count( $weekends ) < self::MIN_WEEKENDS ) {
			$problems[] = __( 'At least 2 of the dates must be on separate weekends (a Saturday or Sunday).', 'cgc' );
		}
		return $problems;
	}
}
