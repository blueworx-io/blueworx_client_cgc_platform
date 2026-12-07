<?php
/**
 * The Golden Ticket draw: who is eligible and who is drawn.
 *
 * @package CGC\Championship
 */

declare(strict_types=1);

namespace CGC\Championship\Domain\Finals;

use CGC\Championship\Domain\Bracket\SeededRandom;
use CGC\Championship\Domain\Championship\ChampionshipTemplate;

/**
 * Four tickets, each a direct entry to one Regional Final chosen by the organiser. Eligible: a UK, Ireland or Europe team
 * that paid in full before the cut-off, one automatic entry per paid team (BUILD_BRIEF section 2, Golden Tickets). The draw
 * is a seeded shuffle of the sorted team ids, so the stored seed reproduces it exactly. Pure: no database.
 */
final class GoldenTicketDraw {

	public const TICKETS = 4;

	/**
	 * Team statuses that never take part (not entered, or out of the championship).
	 *
	 * @var list<string>
	 */
	private const EXCLUDED = array( '', 'draft', 'withdrawn', 'dq' );

	/**
	 * Teams that may be drawn.
	 *
	 * @param list<array{id: int, status: string, paid_at: string|null, country: string, region_kind?: string}> $teams  Team rows with the kind of the region an organiser set by hand (uk_region, europe or row; empty when none is set) and the country of their playing location, which stands in until a region is set.
	 * @param string                                                                                            $cutoff Cut-off as a UTC database time (Y-m-d H:i:s).
	 * @return list<int> Team ids, lowest first.
	 */
	public static function eligible( array $teams, string $cutoff ): array {
		$ids = array();
		foreach ( $teams as $team ) {
			$paid = (string) ( $team['paid_at'] ?? '' );
			if ( in_array( $team['status'], self::EXCLUDED, true ) || '' === $paid || $paid > $cutoff ) {
				continue;
			}
			$kind = '' !== (string) ( $team['region_kind'] ?? '' ) ? (string) $team['region_kind'] : ChampionshipTemplate::kind_for_country( $team['country'] );
			if ( ! in_array( $kind, array( ChampionshipTemplate::KIND_UK, ChampionshipTemplate::KIND_EUROPE ), true ) ) {
				continue;
			}
			$ids[ $team['id'] ] = $team['id'];
		}
		sort( $ids );
		return array_values( $ids );
	}

	/**
	 * Every eligible team in drawn order. The first four hold the tickets; the rest are the order for reassigning an
	 * expired ticket.
	 *
	 * @param array<int, int> $eligible Eligible team ids.
	 * @param string          $seed     Seed text.
	 * @return list<int>
	 */
	public static function order( array $eligible, string $seed ): array {
		$ids = array_values( array_unique( array_map( 'intval', $eligible ) ) );
		sort( $ids );
		return ( new SeededRandom( $seed ) )->shuffle( $ids );
	}

	/**
	 * The teams that win a ticket.
	 *
	 * @param array<int, int> $eligible Eligible team ids.
	 * @param string          $seed     Seed text.
	 * @param int             $tickets  How many tickets.
	 * @return list<int>
	 */
	public static function pick( array $eligible, string $seed, int $tickets = self::TICKETS ): array {
		return array_slice( self::order( $eligible, $seed ), 0, max( 0, $tickets ) );
	}
}
