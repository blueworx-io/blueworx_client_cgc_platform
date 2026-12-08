<?php
/**
 * Server-rendered pieces shared by the player portal and the public site: avatars, brackets and leaderboards.
 *
 * @package CGC\Championship
 */

declare(strict_types=1);

namespace CGC\Championship\Http;

use CGC\Championship\Domain\Presentation\Display;
use CGC\Championship\Infrastructure\BracketQueries;
use CGC\Championship\Infrastructure\FinalsService;

/**
 * Every method returns escaped HTML.
 */
final class FrontViews {

	/**
	 * Loads the front-end stylesheet (deep green and cream) once.
	 */
	public static function enqueue(): void {
		wp_enqueue_style( 'cgc-front', plugins_url( 'assets/cgc-front.css', CGC_PLUGIN_FILE ), array(), CGC_VERSION );
	}

	/**
	 * A circle with the initials of a name.
	 *
	 * @param string $name Person or team.
	 */
	public static function avatar( string $name ): string {
		return '<span class="cgc-avatar" aria-hidden="true">' . esc_html( Display::initials( $name ) ) . '</span>';
	}

	/**
	 * One bracket as columns of rounds.
	 *
	 * @param int    $group_id  Group (the caller has checked it may be shown).
	 * @param string $bracket   main, second_chance or final.
	 * @param string $label     Accessible name of the bracket.
	 * @param int    $highlight Team id to mark as "your team" (0 for none).
	 */
	public static function bracket( int $group_id, string $bracket, string $label, int $highlight = 0 ): string {
		$rounds = BracketQueries::rounds( $group_id, $bracket );
		if ( array() === $rounds ) {
			return '<p class="cgc-note" data-cgc-empty>' . esc_html__( 'No matches in this bracket yet.', 'cgc' ) . '</p>';
		}
		$html = '<div class="cgc-bracket" role="region" tabindex="0" aria-label="' . esc_attr( $label ) . '" data-cgc-bracket="' . esc_attr( $bracket ) . '">';
		foreach ( $rounds as $round_no => $matches ) {
			$name  = 'final' === $bracket ? __( 'Group Final', 'cgc' ) : Display::round_name( count( $matches ) );
			$html .= '<div class="cgc-bracket__round"><h4 class="cgc-bracket__title">' . esc_html( $name ) . ' <span class="cgc-bracket__no">R' . esc_html( (string) $round_no ) . '</span></h4>';
			foreach ( $matches as $match ) {
				$bye   = 'bye' === (string) $match['status'];
				$html .= '<div class="cgc-match' . ( $bye ? ' cgc-match--bye' : '' ) . '" data-match="' . esc_attr( (string) $match['id'] ) . '">';
				foreach ( array( 'a', 'b' ) as $side ) {
					$team_id = (int) ( $match[ 'team_' . $side . '_id' ] ?? 0 );
					$name    = (string) ( $match[ $side . '_name' ] ?? '' );
					$classes = 'cgc-match__team';
					if ( $team_id > 0 && $team_id === (int) $match['winner_team_id'] ) {
						$classes .= ' cgc-match__team--won';
					}
					if ( $highlight > 0 && $team_id === $highlight ) {
						$classes .= ' cgc-match__team--mine';
					}
					if ( '' === $name ) {
						$name = $bye && 'b' === $side ? __( 'Bye', 'cgc' ) : __( 'To be decided', 'cgc' );
					}
					$html .= '<div class="' . esc_attr( $classes ) . '">' . ( $team_id > 0 ? self::avatar( $name ) : '' ) . '<span>' . esc_html( $name ) . '</span></div>';
				}
				if ( 'completed' === (string) $match['status'] && '' !== (string) ( $match['margin_text'] ?? '' ) ) {
					$html .= '<div class="cgc-match__meta">' . esc_html( (string) $match['margin_text'] ) . '</div>';
				}
				$html .= '</div>';
			}
			$html .= '</div>';
		}
		return $html . '</div>';
	}

	/**
	 * The leaderboard of a Regional Final or the Grand Final.
	 *
	 * @param array<string, mixed> $event     Event row (see FinalsService::events()).
	 * @param int                  $highlight Team id to mark (0 for none).
	 */
	public static function leaderboard( array $event, int $highlight = 0 ): string {
		$board = FinalsService::leaderboard( (int) $event['id'] );
		if ( is_wp_error( $board ) || array() === $board['rows'] ) {
			return '<p class="cgc-note" data-cgc-empty>' . esc_html__( 'No scores yet.', 'cgc' ) . '</p>';
		}
		$rounds = FinalsService::rounds( (int) $event['id'] );
		$html   = '<div class="cgc-tablewrap" role="region" tabindex="0" aria-label="' . esc_attr( (string) $event['name'] ) . '"><table class="cgc-table" data-cgc-leaderboard="' . esc_attr( (string) $event['id'] ) . '"><caption class="screen-reader-text">' . esc_html( (string) $event['name'] ) . '</caption><thead><tr><th scope="col">#</th><th scope="col">' . esc_html__( 'Team', 'cgc' ) . '</th>';
		foreach ( $rounds as $round ) {
			/* translators: %d: round number. */
			$html .= '<th scope="col">' . esc_html( sprintf( __( 'R%d', 'cgc' ), (int) $round['round_no'] ) ) . '</th>';
		}
		$html .= '<th scope="col">' . esc_html__( 'Points', 'cgc' ) . '</th></tr></thead><tbody>';
		foreach ( $board['rows'] as $row ) {
			$mine  = $highlight > 0 && (int) $row['team_id'] === $highlight;
			$html .= '<tr' . ( $mine ? ' class="cgc-table__mine"' : '' ) . '><td>' . esc_html( (string) $row['rank'] ) . '</td><td>' . self::avatar( (string) $row['name'] ) . ' ' . esc_html( (string) $row['name'] );
			if ( ! empty( $row['penalty'] ) ) {
				$html .= ' <span class="cgc-pill">' . esc_html__( '2nd Chance', 'cgc' ) . '</span>';
			}
			$html .= '</td>';
			foreach ( $rounds as $round ) {
				$points = $row['rounds'][ (int) $round['round_no'] ] ?? null;
				$html  .= '<td>' . ( null === $points ? '&ndash;' : esc_html( (string) $points ) ) . '</td>';
			}
			$html .= '<td><strong>' . esc_html( (string) $row['points'] ) . '</strong></td></tr>';
		}
		return $html . '</tbody></table></div>';
	}

	/**
	 * "20 Oct 2027" from a date column, or an empty string.
	 *
	 * @param mixed $date Y-m-d.
	 */
	public static function date( mixed $date ): string {
		if ( empty( $date ) ) {
			return '';
		}
		$stamp = strtotime( (string) $date . ' 12:00:00 UTC' );
		return false === $stamp ? '' : wp_date( 'j M Y', $stamp );
	}
}
