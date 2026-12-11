<?php
/**
 * Server-rendered pieces shared by the player portal and the public site: avatars, brackets and leaderboards.
 *
 * @package CGC\Championship
 */

declare(strict_types=1);

namespace CGC\Championship\Http;

use CGC\Championship\Domain\Presentation\Display;
use CGC\Championship\Domain\Registration\Eligibility;
use CGC\Championship\Infrastructure\BracketQueries;
use CGC\Championship\Infrastructure\FinalsService;
use CGC\Championship\Infrastructure\MatchRepository;
use CGC\Championship\Infrastructure\TeamRepository;

/**
 * Every method returns escaped HTML.
 */
final class FrontViews {

	/**
	 * Loads the front-end stylesheet once, and the heading font on the public side.
	 *
	 * Clash Display's licence allows any website to use it but not to hand out the font files, so it comes from
	 * Fontshare's own service. The "cgc_heading_font_url" filter takes the address of another stylesheet (a copy the site
	 * downloaded and hosts itself) or an empty string for none. Headings fall back to the system font.
	 */
	public static function enqueue(): void {
		if ( ! is_admin() ) {
			$font = (string) apply_filters( 'cgc_heading_font_url', 'https://api.fontshare.com/v2/css?f%5B%5D=clash-display@600,700&display=swap' );
			if ( '' !== $font ) {
				wp_enqueue_style( 'cgc-heading-font', $font, array(), null ); // phpcs:ignore WordPress.WP.EnqueuedResourceParameters.MissingVersion -- The address is another service's; an extra argument would miss its cache.
			}
		}
		wp_enqueue_style( 'cgc-front', plugins_url( 'assets/cgc-front.css', CGC_PLUGIN_FILE ), array(), CGC_VERSION );
	}

	/**
	 * A circle with the initials of a name.
	 *
	 * @param string $name Person or team.
	 * @param string $tone Colours: empty (dark green), light, white, deep, muted or empty-place.
	 */
	public static function avatar( string $name, string $tone = '' ): string {
		return '<span class="cgc-avatar' . ( '' === $tone ? '' : ' cgc-avatar--' . esc_attr( $tone ) ) . '" aria-hidden="true">' . esc_html( Display::initials( $name ) ) . '</span>';
	}

	/**
	 * Two overlapping circles: the captain and the second player of a team.
	 *
	 * @param int    $team_id Team.
	 * @param string $name    Team name, used when the team has no players yet.
	 * @param bool   $mine    Whether it is the signed-in player's team (lighter circles).
	 */
	public static function pair( int $team_id, string $name, bool $mine ): string {
		$names = array();
		foreach ( TeamRepository::members( $team_id, true ) as $member ) {
			if ( Eligibility::ROLE_RESERVE !== $member['role'] ) {
				$names[] = (string) $member['display_name'];
			}
		}
		$names = array() === $names ? array( $name ) : array_slice( $names, 0, 2 );
		$html  = '<span class="cgc-pair">';
		foreach ( $names as $i => $person ) {
			$html .= self::avatar( $person, $mine ? ( 0 === $i ? 'white' : 'light' ) : 'deep' );
		}
		return $html . '</span>';
	}

	/**
	 * The name of a round: "Round of 64", "Semi-finals", or "Group Final".
	 *
	 * @param string $bracket main, second_chance or final.
	 * @param int    $matches Matches in the round.
	 */
	public static function round_name( string $bracket, int $matches ): string {
		return 'final' === $bracket ? __( 'Group Final', 'cgc' ) : Display::round_name( $matches );
	}

	/**
	 * What to call a bracket.
	 *
	 * @param string $bracket main, second_chance or final.
	 */
	public static function bracket_name( string $bracket ): string {
		$names = array(
			'main'          => __( 'Main draw', 'cgc' ),
			'second_chance' => __( '2nd Chance draw', 'cgc' ),
			'final'         => __( 'Group Final', 'cgc' ),
		);
		return $names[ $bracket ] ?? $bracket;
	}

	/**
	 * The short end of a match code: "CGC27-NW-G2-M-R3-05" gives "R3-05".
	 *
	 * @param string $code Match code.
	 */
	public static function short_code( string $code ): string {
		return 1 === preg_match( '/(R\d+-\d+)$/', $code, $found ) ? $found[1] : $code;
	}

	/**
	 * What the colours of a bracket mean.
	 *
	 * @param bool $mine Whether a team is marked as the viewer's own.
	 */
	public static function legend( bool $mine ): string {
		return '<ul class="cgc-legend"><li class="cgc-legend__won">' . esc_html__( 'Winner', 'cgc' ) . '</li><li class="cgc-legend__out">' . esc_html__( 'Knocked out', 'cgc' ) . '</li>' . ( $mine ? '<li class="cgc-legend__mine">' . esc_html__( 'Your team', 'cgc' ) . '</li>' : '' ) . '</ul>';
	}

	/**
	 * A drop-down of links, such as the brackets of a group. Works without JavaScript.
	 *
	 * @param string                                            $current Text on the button.
	 * @param list<array{label: string, url: string, on: bool}> $links   Links.
	 */
	public static function menu( string $current, array $links ): string {
		$html = '<details class="cgc-menu" data-cgc-menu><summary>' . esc_html( $current ) . AppShell::icon( 'down', 12 ) . '</summary><ul>';
		foreach ( $links as $link ) {
			$html .= '<li><a href="' . esc_url( $link['url'] ) . '"' . ( $link['on'] ? ' aria-current="true"' : '' ) . '>' . esc_html( $link['label'] ) . '</a></li>';
		}
		return $html . '</ul></details>';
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
		$columns = array_values( $rounds );
		$html    = '<div class="cgc-bracket" role="region" tabindex="0" aria-label="' . esc_attr( $label ) . '" data-cgc-bracket="' . esc_attr( $bracket ) . '">';
		foreach ( $columns as $i => $matches ) {
			$joins = self::joins( $matches, $columns[ $i + 1 ] ?? array() );
			$html .= '<div class="cgc-bracket__round' . ( '' === $joins ? '' : ' cgc-bracket__round--' . $joins ) . '"><h3 class="cgc-bracket__title">' . esc_html( self::round_name( $bracket, count( $matches ) ) ) . '</h3><div class="cgc-bracket__matches">';
			foreach ( $matches as $match ) {
				$html .= '<div class="cgc-bracket__slot">' . self::bracket_match( $match, $highlight ) . '</div>';
			}
			$html .= '</div></div>';
		}
		return $html . '</div>';
	}

	/**
	 * How the matches of a round lead into the next one, so the lines between them are only drawn where they are true.
	 *
	 * @param list<array<string, mixed>> $matches Matches of the round, in order.
	 * @param list<array<string, mixed>> $next    Matches of the next round, in order.
	 * @return string "pairs" (two matches meet in one), "straight" (one leads to one) or an empty string.
	 */
	private static function joins( array $matches, array $next ): string {
		if ( array() === $next ) {
			return '';
		}
		$found = array(
			'pairs'    => count( $matches ) === 2 * count( $next ),
			'straight' => count( $matches ) === count( $next ),
		);
		foreach ( $matches as $i => $match ) {
			$to                = (int) ( $match['next_match_id'] ?? 0 );
			$found['pairs']    = $found['pairs'] && (int) ( $next[ intdiv( $i, 2 ) ]['id'] ?? 0 ) === $to;
			$found['straight'] = $found['straight'] && (int) ( $next[ $i ]['id'] ?? 0 ) === $to;
		}
		return $found['pairs'] ? 'pairs' : ( $found['straight'] ? 'straight' : '' );
	}

	/**
	 * One match of a bracket: two teams, the score of the winner, the match code and the date.
	 *
	 * @param array<string, mixed> $fixture   Match row (see BracketQueries::rounds()).
	 * @param int                  $highlight Team id to mark as "your team" (0 for none).
	 */
	private static function bracket_match( array $fixture, int $highlight ): string {
		$status = (string) $fixture['status'];
		$bye    = 'bye' === $status;
		$winner = (int) $fixture['winner_team_id'];
		$done   = 'completed' === $status && $winner > 0;
		$mine   = $highlight > 0 && in_array( $highlight, array( (int) $fixture['team_a_id'], (int) $fixture['team_b_id'] ), true );
		$html   = '<div class="cgc-match' . ( $bye ? ' cgc-match--bye' : '' ) . ( $mine ? ' cgc-match--mine' : '' ) . '" data-match="' . esc_attr( (string) $fixture['id'] ) . '">';
		foreach ( array( 'a', 'b' ) as $side ) {
			$team_id = (int) ( $fixture[ 'team_' . $side . '_id' ] ?? 0 );
			$name    = (string) ( $fixture[ $side . '_name' ] ?? '' );
			$own     = $highlight > 0 && $team_id === $highlight;
			$classes = 'cgc-match__team';
			$badge   = $bye ? '' : '<span class="cgc-score" aria-hidden="true">&ndash;</span>';
			if ( $team_id > 0 && $team_id === $winner ) {
				$classes .= ' cgc-match__team--won';
				$margin   = trim( (string) ( $fixture['margin_text'] ?? '' ) );
				$badge    = $bye ? '' : '<span class="cgc-score cgc-score--won"><span class="cgc-sr">' . esc_html__( 'Won', 'cgc' ) . ' </span>' . ( '' === $margin ? AppShell::icon( 'check', 11 ) : esc_html( $margin ) ) . '</span>';
			} elseif ( $done && $team_id > 0 ) {
				$classes .= ' cgc-match__team--lost';
				$badge    = '<span class="cgc-score cgc-score--lost"><span class="cgc-sr">' . esc_html__( 'Lost', 'cgc' ) . '</span>' . AppShell::icon( 'cross', 11 ) . '</span>';
			}
			if ( $own ) {
				$classes .= ' cgc-match__team--mine';
			}
			if ( '' === $name ) {
				$name = $bye && 'b' === $side ? __( 'Bye', 'cgc' ) : __( 'To be decided', 'cgc' );
			}
			$avatar = $team_id > 0 ? self::avatar( $name, $own ? '' : 'muted' ) : '<span class="cgc-avatar cgc-avatar--place" aria-hidden="true"></span>';
			$html  .= '<div class="' . esc_attr( $classes ) . '">' . $avatar . '<span class="cgc-match__name" title="' . esc_attr( $name ) . '">' . esc_html( $name ) . '</span>' . $badge . '</div>';
		}
		return $html . self::match_footer( $fixture ) . '</div>';
	}

	/**
	 * The bottom line of a bracket match: its code, and when it was played or has to be played.
	 *
	 * @param array<string, mixed> $fixture Match row.
	 */
	private static function match_footer( array $fixture ): string {
		$status = (string) $fixture['status'];
		$day    = static function ( string $value ): string {
			$stamp = strtotime( $value . ' UTC' );
			return '' === $value || false === $stamp ? '' : wp_date( 'j M', $stamp );
		};
		$text   = '';
		$open   = true;
		if ( 'bye' === $status ) {
			$text = __( 'Straight through', 'cgc' );
			$open = false;
		} elseif ( 'completed' === $status ) {
			$date = $day( (string) ( $fixture['played_at'] ?? '' ) );
			$date = '' === $date ? $day( (string) ( $fixture['scheduled_at'] ?? '' ) ) : $date;
			$date = '' === $date ? $day( (string) ( $fixture['completed_at'] ?? '' ) ) : $date;
			/* translators: %s: day and month. */
			$text = '' === $date ? __( 'Played', 'cgc' ) : sprintf( __( 'Played %s', 'cgc' ), $date );
			$open = false;
		} elseif ( in_array( $status, array( MatchRepository::SUBMITTED, MatchRepository::DISPUTED, MatchRepository::AWAITING_ADMIN ), true ) ) {
			$text = __( 'Under review', 'cgc' );
		} elseif ( ! empty( $fixture['deadline_at'] ) ) {
			/* translators: %s: day and month. */
			$text = sprintf( __( 'By %s', 'cgc' ), $day( (string) $fixture['deadline_at'] ) );
		}
		return '<div class="cgc-match__meta"><span>' . esc_html( self::short_code( (string) ( $fixture['code'] ?? '' ) ) ) . '</span><span' . ( $open ? ' class="cgc-match__due"' : '' ) . '>' . esc_html( $text ) . '</span></div>';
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
			$html .= '<tr' . ( $mine ? ' class="cgc-table__mine"' : '' ) . '><td>' . esc_html( (string) $row['rank'] ) . '</td><td><span class="cgc-person">' . self::avatar( (string) $row['name'], $mine ? '' : 'muted' ) . '<span>' . esc_html( (string) $row['name'] );
			if ( ! empty( $row['penalty'] ) ) {
				$html .= ' <span class="cgc-pill cgc-pill--second">' . esc_html__( '2nd Chance', 'cgc' ) . '</span>';
			}
			$html .= '</span></span></td>';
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
