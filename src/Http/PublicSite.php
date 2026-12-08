<?php
/**
 * The public site: landing page, brackets per region and group, Regional and Grand Final leaderboards.
 *
 * One block (cgc/public-site) with three views. Drawn on the server so the pages can be cached and indexed.
 *
 * @package CGC\Championship
 */

declare(strict_types=1);

namespace CGC\Championship\Http;

use CGC\Championship\Domain\Payment\Money;
use CGC\Championship\Infrastructure\BracketQueries;
use CGC\Championship\Infrastructure\TournamentRepository;
use WP_Post;

/**
 * Public, read-only. Nothing here changes data, and nothing private is shown: only groups whose draw is published.
 */
final class PublicSite {

	public const BLOCK  = 'cgc/public-site';
	public const OPTION = 'cgc_public_pages';
	public const VIEWS  = array( 'landing', 'brackets', 'leaderboards' );

	/**
	 * Hooks the block and the page tracking.
	 */
	public static function register(): void {
		add_action( 'init', array( self::class, 'register_block' ) );
		add_action( 'save_post_page', array( self::class, 'remember_page' ), 10, 2 );
	}

	/**
	 * Registers the block and a starting layout for each view.
	 */
	public static function register_block(): void {
		$dir = dirname( CGC_PLUGIN_FILE ) . '/blocks/public-site';
		if ( is_readable( $dir . '/block.json' ) ) {
			register_block_type( $dir );
		}
		if ( ! function_exists( 'register_block_pattern' ) ) {
			return;
		}
		$titles = array(
			'landing'      => __( 'CGC landing page', 'cgc' ),
			'brackets'     => __( 'CGC brackets page', 'cgc' ),
			'leaderboards' => __( 'CGC leaderboards page', 'cgc' ),
		);
		foreach ( $titles as $view => $title ) {
			register_block_pattern(
				'cgc/public-' . $view,
				array(
					'title'      => $title,
					'categories' => array( 'cgc' ),
					'postTypes'  => array( 'page' ),
					'content'    => '<!-- wp:cgc/public-site {"view":"' . $view . '"} /-->',
				)
			);
		}
	}

	/**
	 * Remembers which page shows which view, so the pages can link to each other.
	 *
	 * @param int     $post_id Page id.
	 * @param WP_Post $post    Page.
	 */
	public static function remember_page( int $post_id, WP_Post $post ): void {
		if ( wp_is_post_revision( $post_id ) ) {
			return;
		}
		$pages = self::pages();
		foreach ( $pages as $view => $id ) {
			if ( $id === $post_id ) {
				unset( $pages[ $view ] );
			}
		}
		if ( 'publish' === $post->post_status ) {
			foreach ( self::views_in( parse_blocks( $post->post_content ) ) as $view ) {
				$pages[ $view ] = $post_id;
			}
		}
		update_option( self::OPTION, $pages, false );
	}

	/**
	 * The views a list of parsed blocks shows (looking inside groups and columns).
	 *
	 * @param array<int, array<string, mixed>> $blocks Parsed blocks.
	 * @return list<string>
	 */
	private static function views_in( array $blocks ): array {
		$found = array();
		foreach ( $blocks as $block ) {
			if ( self::BLOCK === ( $block['blockName'] ?? '' ) ) {
				$view = (string) ( $block['attrs']['view'] ?? 'landing' );
				if ( in_array( $view, self::VIEWS, true ) ) {
					$found[] = $view;
				}
			}
			if ( ! empty( $block['innerBlocks'] ) && is_array( $block['innerBlocks'] ) ) {
				$found = array_merge( $found, self::views_in( $block['innerBlocks'] ) );
			}
		}
		return $found;
	}

	/**
	 * Page ids by view.
	 *
	 * @return array<string, int>
	 */
	public static function pages(): array {
		$stored = get_option( self::OPTION, array() );
		$out    = array();
		foreach ( is_array( $stored ) ? $stored : array() as $view => $id ) {
			if ( in_array( $view, self::VIEWS, true ) ) {
				$out[ (string) $view ] = (int) $id;
			}
		}
		return $out;
	}

	/**
	 * Address of the page that shows a view, with extra query arguments. Falls back to the home page.
	 *
	 * @param string                $view landing, brackets or leaderboards.
	 * @param array<string, string> $args Query arguments to add.
	 */
	public static function url( string $view, array $args = array() ): string {
		$id   = self::pages()[ $view ] ?? 0;
		$base = $id > 0 && 'publish' === get_post_status( $id ) ? (string) get_permalink( $id ) : home_url( '/' );
		return $args ? add_query_arg( $args, $base ) : $base;
	}

	/**
	 * The block's HTML.
	 *
	 * @param array<string, mixed> $attributes Block attributes: view, heading, intro.
	 */
	public static function render( array $attributes ): string {
		$view = isset( $attributes['view'] ) ? (string) $attributes['view'] : 'landing';
		$view = in_array( $view, self::VIEWS, true ) ? $view : 'landing';
		FrontViews::enqueue();

		ob_start();
		echo '<section class="cgc-public cgc-public--' . esc_attr( $view ) . '" data-cgc-public="' . esc_attr( $view ) . '">';
		if ( 'brackets' === $view ) {
			self::brackets( $attributes );
		} elseif ( 'leaderboards' === $view ) {
			self::leaderboards( $attributes );
		} else {
			self::landing( $attributes );
		}
		echo '<p class="cgc-powered">' . esc_html__( 'Powered by CGC Platform', 'cgc' ) . '</p></section>';
		return (string) ob_get_clean();
	}

	/**
	 * The words at the top of a view: an h2 and an optional introduction.
	 *
	 * @param array<string, mixed> $attributes Block attributes.
	 * @param string               $fallback   Heading when none was typed.
	 */
	private static function heading( array $attributes, string $fallback ): string {
		$heading = isset( $attributes['heading'] ) && '' !== trim( (string) $attributes['heading'] ) ? (string) $attributes['heading'] : $fallback;
		// The page's own title is the page's h1 (the theme prints it), so the block starts at h2.
		$html    = '<h2 class="cgc-public__title">' . esc_html( $heading ) . '</h2>';
		if ( ! empty( $attributes['intro'] ) ) {
			$html .= '<p>' . esc_html( (string) $attributes['intro'] ) . '</p>';
		}
		return $html;
	}

	/**
	 * Landing page: the entry button, how it works, bracket and leaderboard links.
	 *
	 * @param array<string, mixed> $attributes Block attributes.
	 */
	private static function landing( array $attributes ): void {
		$tournament_id = TournamentRepository::default_id();
		$tournament    = TournamentRepository::get( $tournament_id );
		$fee           = Money::format( TournamentRepository::entry_fee_pence(), (string) ( $tournament['currency'] ?? 'GBP' ) );
		/* translators: %s: entry fee, such as £150. */
		$cta = sprintf( __( 'Enter your team — %s', 'cgc' ), $fee );

		echo '<div class="cgc-landing__hero">' . self::heading( $attributes, null === $tournament ? __( 'Creator Golf Club Championship', 'cgc' ) : (string) $tournament['name'] ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in heading().
		echo '<p>' . esc_html__( 'Two players, one team, a knockout in your region and a Grand Final in Vilamoura.', 'cgc' ) . '</p>';
		echo '<p><a class="cgc-btn" href="' . esc_url( Portal::url() ) . '" data-cgc-enter>' . esc_html( $cta ) . '</a></p></div>';

		echo '<div class="cgc-grid cgc-grid--3"><div class="cgc-card"><h2>' . esc_html__( '1. Enter', 'cgc' ) . '</h2><p>' . esc_html__( 'Create an account, name your team and invite your partner.', 'cgc' ) . '</p></div>';
		echo '<div class="cgc-card"><h2>' . esc_html__( '2. Play', 'cgc' ) . '</h2><p>' . esc_html__( 'Arrange each knockout match with your opponents. Lose once and the 2nd Chance bracket picks you up.', 'cgc' ) . '</p></div>';
		echo '<div class="cgc-card"><h2>' . esc_html__( '3. Qualify', 'cgc' ) . '</h2><p>' . esc_html__( 'Group winners reach the Regional Final, and the best regional teams play the Grand Final.', 'cgc' ) . '</p></div></div>';

		echo '<section class="cgc-card" aria-labelledby="cgc-pub-brackets"><h2 id="cgc-pub-brackets">' . esc_html__( 'Brackets', 'cgc' ) . '</h2>';
		self::group_links( $tournament_id );
		echo '</section><section class="cgc-card" aria-labelledby="cgc-pub-boards"><h2 id="cgc-pub-boards">' . esc_html__( 'Leaderboards', 'cgc' ) . '</h2>';
		$events = BracketQueries::events_with_entries( $tournament_id );
		if ( array() === $events ) {
			echo '<p class="cgc-note" data-cgc-empty>' . esc_html__( 'Leaderboards appear when the first teams qualify.', 'cgc' ) . '</p>';
		} else {
			echo '<ul class="cgc-list">';
			foreach ( $events as $event ) {
				echo '<li><a href="' . esc_url( self::url( 'leaderboards', array( 'cgc_event' => (string) $event['id'] ) ) ) . '">' . esc_html( (string) $event['name'] ) . '</a></li>';
			}
			echo '</ul>';
		}
		echo '</section>';
	}

	/**
	 * Links to the bracket page of every published group, by region.
	 *
	 * @param int $tournament_id Tournament.
	 */
	private static function group_links( int $tournament_id ): void {
		$groups = BracketQueries::published_groups( $tournament_id );
		if ( array() === $groups ) {
			echo '<p class="cgc-note" data-cgc-empty>' . esc_html__( 'Brackets appear when each group\'s draw is published.', 'cgc' ) . '</p>';
			return;
		}
		$by_region = array();
		foreach ( $groups as $group ) {
			$region_name = (string) ( $group['region_name'] ?? '' );
			if ( '' === $region_name ) {
				$region_name = __( 'Other', 'cgc' );
			}
			$by_region[ $region_name ][] = $group;
		}
		foreach ( $by_region as $region => $list ) {
			echo '<h3>' . esc_html( (string) $region ) . '</h3><ul class="cgc-list" data-cgc-groups>';
			foreach ( $list as $group ) {
				echo '<li><a href="' . esc_url( self::url( 'brackets', array( 'cgc_group' => (string) $group['id'] ) ) ) . '">' . esc_html( (string) $group['name'] ) . '</a></li>';
			}
			echo '</ul>';
		}
	}

	/**
	 * Brackets view: a group's Main, 2nd Chance and Group Final brackets, or the list of groups.
	 *
	 * @param array<string, mixed> $attributes Block attributes.
	 */
	private static function brackets( array $attributes ): void {
		$wanted = isset( $_GET['cgc_group'] ) ? absint( $_GET['cgc_group'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Public read-only view choice.
		$group  = $wanted > 0 ? BracketQueries::published_group( $wanted ) : null;
		echo self::heading( $attributes, null === $group ? __( 'Brackets', 'cgc' ) : (string) $group['name'] ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in heading().
		if ( null === $group ) {
			if ( $wanted > 0 ) {
				echo '<p class="cgc-note" role="status">' . esc_html__( 'That group has no published draw.', 'cgc' ) . '</p>';
			}
			echo '<div class="cgc-card">';
			self::group_links( TournamentRepository::default_id() );
			echo '</div>';
			return;
		}
		echo '<p><a href="' . esc_url( self::url( 'brackets' ) ) . '">' . esc_html__( 'All groups', 'cgc' ) . '</a></p>';
		$titles = array(
			'main'          => __( 'Main draw', 'cgc' ),
			'second_chance' => __( '2nd Chance draw', 'cgc' ),
			'final'         => __( 'Group Final', 'cgc' ),
		);
		foreach ( BracketQueries::brackets( (int) $group['id'] ) as $bracket ) {
			echo '<section class="cgc-card"><h2>' . esc_html( $titles[ $bracket ] ) . '</h2>' . FrontViews::bracket( (int) $group['id'], $bracket, $titles[ $bracket ] ) . '</section>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in FrontViews.
		}
	}

	/**
	 * Leaderboards view: the Grand Final first, then each Regional Final; one event at a time.
	 *
	 * @param array<string, mixed> $attributes Block attributes.
	 */
	private static function leaderboards( array $attributes ): void {
		echo self::heading( $attributes, __( 'Leaderboards', 'cgc' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in heading().
		$events = BracketQueries::events_with_entries( TournamentRepository::default_id() );
		if ( array() === $events ) {
			echo '<p class="cgc-note" data-cgc-empty>' . esc_html__( 'Leaderboards appear when the first teams qualify.', 'cgc' ) . '</p>';
			return;
		}
		usort( $events, static fn( array $a, array $b ): int => ( 'grand_final' === $b['kind'] ? 1 : 0 ) <=> ( 'grand_final' === $a['kind'] ? 1 : 0 ) );
		$wanted   = isset( $_GET['cgc_event'] ) ? absint( $_GET['cgc_event'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Public read-only view choice.
		$selected = $events[0];
		echo '<nav aria-label="' . esc_attr__( 'Events', 'cgc' ) . '"><ul class="cgc-tabs" data-cgc-events>';
		foreach ( $events as $event ) {
			if ( (int) $event['id'] === $wanted ) {
				$selected = $event;
			}
		}
		foreach ( $events as $event ) {
			$current = (int) $event['id'] === (int) $selected['id'];
			echo '<li><a href="' . esc_url( self::url( 'leaderboards', array( 'cgc_event' => (string) $event['id'] ) ) ) . '"' . ( $current ? ' aria-current="page"' : '' ) . '>' . esc_html( (string) $event['name'] ) . '</a></li>';
		}
		echo '</ul></nav><section class="cgc-card"><h2>' . esc_html( (string) $selected['name'] ) . '</h2>';
		$where = trim( (string) ( $selected['venue_name'] ?? '' ) . ' ' . FrontViews::date( $selected['event_date'] ?? '' ) );
		if ( '' !== $where ) {
			echo '<p class="cgc-note">' . esc_html( $where ) . '</p>';
		}
		echo FrontViews::leaderboard( $selected ) . '</section>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in FrontViews.
	}
}
