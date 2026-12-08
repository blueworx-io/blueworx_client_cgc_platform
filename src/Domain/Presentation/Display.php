<?php
/**
 * Small display rules shared by the player, public and admin screens. No WordPress calls: easy to test.
 *
 * @package CGC\Championship
 */

declare(strict_types=1);

namespace CGC\Championship\Domain\Presentation;

/**
 * Initials for avatar circles, countdown wording, bracket round names and paging maths.
 */
final class Display {

	/**
	 * Up to two capital letters for an avatar circle: "Bluebird Boys" gives "BB", "Luke" gives "L".
	 *
	 * @param string $name A person or team name.
	 */
	public static function initials( string $name ): string {
		$words = preg_split( '/[\s\-_]+/u', trim( $name ), -1, PREG_SPLIT_NO_EMPTY );
		if ( false === $words || array() === $words ) {
			return '?';
		}
		$first = mb_strtoupper( mb_substr( (string) $words[0], 0, 1 ) );
		if ( count( $words ) < 2 ) {
			return $first;
		}
		return $first . mb_strtoupper( mb_substr( (string) $words[ count( $words ) - 1 ], 0, 1 ) );
	}

	/**
	 * How long is left until a deadline, in words a player scans quickly.
	 *
	 * @param int $seconds Seconds until the deadline (negative once it has passed).
	 * @return array{text: string, tone: string} Tone is "ok" (more than 3 days), "soon" (3 days or less) or "late".
	 */
	public static function countdown( int $seconds ): array {
		if ( $seconds <= 0 ) {
			return array(
				'text' => 'Deadline passed',
				'tone' => 'late',
			);
		}
		$days    = intdiv( $seconds, 86400 );
		$hours   = intdiv( $seconds % 86400, 3600 );
		$minutes = intdiv( $seconds % 3600, 60 );
		if ( $days > 0 ) {
			$text = $days . ( 1 === $days ? ' day ' : ' days ' ) . $hours . ' h left';
		} elseif ( $hours > 0 ) {
			$text = $hours . ' h ' . $minutes . ' min left';
		} else {
			$text = max( 1, $minutes ) . ' min left';
		}
		return array(
			'text' => $text,
			'tone' => $days > 3 || ( 3 === $days && ( $hours > 0 || $minutes > 0 ) ) ? 'ok' : 'soon',
		);
	}

	/**
	 * The name of a knockout round from how many matches it has (byes count as matches).
	 *
	 * @param int $matches Matches in the round.
	 */
	public static function round_name( int $matches ): string {
		return match ( true ) {
			$matches <= 1 => 'Final',
			2 === $matches => 'Semi-finals',
			4 === $matches => 'Quarter-finals',
			default => 'Round of ' . ( $matches * 2 ),
		};
	}

	/**
	 * Whether the text is a real calendar day written as YYYY-MM-DD.
	 *
	 * @param string $text Text to check.
	 */
	public static function is_date( string $text ): bool {
		$date = \DateTimeImmutable::createFromFormat( '!Y-m-d', $text );
		// Written back the same way, so a day that does not exist (31 June, 29 February 2027) is refused, not rolled over.
		return false !== $date && $date->format( 'Y-m-d' ) === $text;
	}

	/**
	 * Which slice of a long list to show.
	 *
	 * @param int $total    Items in the whole list.
	 * @param int $page     Wanted page, 1 based. Out of range is pulled back in.
	 * @param int $per_page Items on a page.
	 * @return array{page: int, pages: int, per_page: int, offset: int, from: int, to: int, total: int}
	 */
	public static function page_window( int $total, int $page, int $per_page ): array {
		$per_page = max( 1, $per_page );
		$total    = max( 0, $total );
		$pages    = max( 1, (int) ceil( $total / $per_page ) );
		$page     = min( max( 1, $page ), $pages );
		$offset   = ( $page - 1 ) * $per_page;
		return array(
			'page'     => $page,
			'pages'    => $pages,
			'per_page' => $per_page,
			'offset'   => $offset,
			'from'     => 0 === $total ? 0 : $offset + 1,
			'to'       => min( $total, $offset + $per_page ),
			'total'    => $total,
		);
	}
}
