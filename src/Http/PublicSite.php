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

use CGC\Championship\Clock;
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
		// phpcs:disable WordPress.Security.EscapeOutput.OutputNotEscaped -- Every AppShell method returns escaped HTML.
		echo '<section class="cgc-public cgc-public--' . esc_attr( $view ) . '" data-cgc-public="' . esc_attr( $view ) . '">' . AppShell::public_topbar() . AppShell::public_nav( $view );
		echo AppShell::main( true, 'cgc-public__main' );
		if ( 'brackets' === $view ) {
			self::brackets( $attributes );
		} elseif ( 'leaderboards' === $view ) {
			self::leaderboards( $attributes );
		} else {
			self::landing( $attributes );
		}
		/* translators: %s: year. */
		echo AppShell::main( false ) . '<footer class="cgc-public__foot"><span>' . esc_html( sprintf( __( '© %s Creator Golf Club', 'cgc' ), Clock::now()->format( 'Y' ) ) ) . '</span><span>' . esc_html__( 'Powered by CGC Platform', 'cgc' ) . '</span></footer></section>';
		// phpcs:enable WordPress.Security.EscapeOutput.OutputNotEscaped
		return (string) ob_get_clean();
	}

	/**
	 * The words at the top of a view: an h2 and an optional introduction.
	 *
	 * @param array<string, mixed> $attributes Block attributes.
	 * @param string               $fallback   Heading when none was typed.
	 * @param string               $under      Introduction when none was typed.
	 */
	private static function heading( array $attributes, string $fallback, string $under = '' ): string {
		$heading = isset( $attributes['heading'] ) && '' !== trim( (string) $attributes['heading'] ) ? (string) $attributes['heading'] : $fallback;
		$intro   = ! empty( $attributes['intro'] ) ? (string) $attributes['intro'] : $under;
		// The page's own title is the page's h1, so the block starts at h2.
		return '<h2 class="cgc-title cgc-public__title">' . esc_html( $heading ) . '</h2>' . ( '' === $intro ? '' : '<p class="cgc-subtitle">' . esc_html( $intro ) . '</p>' );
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
		$season        = null === $tournament ? '' : TournamentRepository::start_date( $tournament_id )->format( 'Y' );
		/* translators: %s: entry fee, such as £150. */
		$cta = sprintf( __( 'Enter your team — %s', 'cgc' ), $fee );

		echo '<div class="cgc-landing"><div class="cgc-landing__inner"><p class="cgc-eyebrow">' . esc_html( trim( __( 'Creator Golf Club', 'cgc' ) . ( '' === $season ? '' : ' · ' . __( 'Season', 'cgc' ) . ' ' . $season ) ) ) . '</p>';
		echo self::heading( $attributes, __( 'The Club Championship', 'cgc' ), __( 'Two players, one team. Knockout matchplay in your region, a second chance if you lose, and a Grand Final in Vilamoura.', 'cgc' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in heading().
		echo '<p class="cgc-landing__buttons"><a class="cgc-btn cgc-btn--white cgc-btn--lg" href="' . esc_url( Portal::url() ) . '" data-cgc-enter>' . esc_html( $cta ) . '</a><a class="cgc-btn cgc-btn--clear cgc-btn--lg" href="' . esc_url( self::url( 'brackets' ) ) . '">' . esc_html__( 'View the main draw', 'cgc' ) . '</a></p></div></div>';

		$steps = array(
			/* translators: %s: entry fee, such as £150. */
			array( __( 'Register your pair', 'cgc' ), sprintf( __( 'Enter with a partner, add up to two reserves, and pay the %s team entry online.', 'cgc' ), $fee ) ),
			array( __( 'Arrange your matches', 'cgc' ), __( 'Each round has a deadline. Chat with your opponents here to agree a course and a tee time.', 'cgc' ) ),
			array( __( 'Follow it live', 'cgc' ), __( 'Results reach the public draw as soon as they are confirmed. Winners move on automatically.', 'cgc' ) ),
		);
		echo '<div class="cgc-public__wrap"><div class="cgc-grid cgc-grid--3">';
		foreach ( $steps as $i => $step ) {
			echo '<div class="cgc-step"><p class="cgc-step__no" aria-hidden="true">0' . esc_html( (string) ( $i + 1 ) ) . '</p><h3>' . esc_html( $step[0] ) . '</h3><p>' . esc_html( $step[1] ) . '</p></div>';
		}
		echo '</div><div class="cgc-grid cgc-grid--2 cgc-landing__lists"><section class="cgc-card" aria-labelledby="cgc-pub-brackets"><h3 class="cgc-card__title" id="cgc-pub-brackets">' . esc_html__( 'Main draw by region', 'cgc' ) . '</h3>';
		self::group_links( $tournament_id );
		echo '</section><section class="cgc-card" aria-labelledby="cgc-pub-boards"><h3 class="cgc-card__title" id="cgc-pub-boards">' . esc_html__( 'Leaderboards', 'cgc' ) . '</h3>';
		$events = BracketQueries::events_with_entries( $tournament_id );
		if ( array() === $events ) {
			echo '<p class="cgc-note" data-cgc-empty>' . esc_html__( 'Leaderboards appear when the first teams qualify.', 'cgc' ) . '</p>';
		} else {
			echo '<ul class="cgc-chips">';
			foreach ( $events as $event ) {
				echo '<li><a class="cgc-chip" href="' . esc_url( self::url( 'leaderboards', array( 'cgc_event' => (string) $event['id'] ) ) ) . '">' . esc_html( (string) $event['name'] ) . '</a></li>';
			}
			echo '</ul>';
		}
		echo '</section></div></div>';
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
			echo '<h4 class="cgc-label">' . esc_html( (string) $region ) . '</h4><ul class="cgc-chips" data-cgc-groups>';
			foreach ( $list as $group ) {
				echo '<li><a class="cgc-chip" href="' . esc_url( self::url( 'brackets', array( 'cgc_group' => (string) $group['id'] ) ) ) . '">' . esc_html( (string) $group['name'] ) . '</a></li>';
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
		// phpcs:disable WordPress.Security.EscapeOutput.OutputNotEscaped -- heading() and every FrontViews method return escaped HTML.
		if ( null === $group ) {
			echo '<div class="cgc-public__wrap">' . self::heading( $attributes, __( 'Live draw', 'cgc' ), __( 'Pick a group to follow its Main draw and 2nd Chance draw.', 'cgc' ) );
			if ( $wanted > 0 ) {
				echo '<p class="cgc-warning" role="status">' . esc_html__( 'That group has no published draw.', 'cgc' ) . '</p>';
			}
			echo '<div class="cgc-card">';
			self::group_links( TournamentRepository::default_id() );
			echo '</div></div>';
			return;
		}
		$links = array();
		foreach ( BracketQueries::published_groups( TournamentRepository::default_id() ) as $other ) {
			$links[] = array(
				'label' => (string) $other['name'],
				'url'   => self::url( 'brackets', array( 'cgc_group' => (string) $other['id'] ) ),
				'on'    => (int) $other['id'] === (int) $group['id'],
			);
		}
		/* translators: %d: number of teams. */
		$under = sprintf( __( 'Live draw · %d teams · updates as results are confirmed', 'cgc' ), BracketQueries::standings( (int) $group['id'] )['teams'] );
		echo '<div class="cgc-public__wrap cgc-public__wrap--wide"><p class="cgc-back"><a href="' . esc_url( self::url( 'brackets' ) ) . '"><span aria-hidden="true">&larr;</span> ' . esc_html__( 'All groups', 'cgc' ) . '</a></p>';
		echo '<div class="cgc-headrow"><div>' . self::heading( array(), (string) $group['name'], $under ) . '</div><div class="cgc-headrow__end">' . FrontViews::legend( false ) . FrontViews::menu( (string) $group['name'], $links ) . '</div></div>';
		foreach ( BracketQueries::brackets( (int) $group['id'] ) as $bracket ) {
			$name = FrontViews::bracket_name( $bracket );
			echo '<section class="cgc-public__draw"><h3 class="cgc-card__title">' . esc_html( $name ) . '</h3>' . FrontViews::bracket( (int) $group['id'], $bracket, $name ) . '</section>';
		}
		echo '</div>';
		// phpcs:enable WordPress.Security.EscapeOutput.OutputNotEscaped
	}

	/**
	 * Leaderboards view: the Grand Final first, then each Regional Final; one event at a time.
	 *
	 * @param array<string, mixed> $attributes Block attributes.
	 */
	private static function leaderboards( array $attributes ): void {
		echo '<div class="cgc-public__wrap">' . self::heading( $attributes, __( 'Leaderboards', 'cgc' ), __( 'Regional Finals and the Grand Final, best score first.', 'cgc' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in heading().
		$events = BracketQueries::events_with_entries( TournamentRepository::default_id() );
		if ( array() === $events ) {
			echo '<div class="cgc-card"><p class="cgc-note" data-cgc-empty>' . esc_html__( 'Leaderboards appear when the first teams qualify.', 'cgc' ) . '</p></div></div>';
			return;
		}
		usort( $events, static fn( array $a, array $b ): int => ( 'grand_final' === $b['kind'] ? 1 : 0 ) <=> ( 'grand_final' === $a['kind'] ? 1 : 0 ) );
		$wanted   = isset( $_GET['cgc_event'] ) ? absint( $_GET['cgc_event'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Public read-only view choice.
		$selected = $events[0];
		echo '<nav aria-label="' . esc_attr__( 'Events', 'cgc' ) . '"><ul class="cgc-pills" data-cgc-events>';
		foreach ( $events as $event ) {
			if ( (int) $event['id'] === $wanted ) {
				$selected = $event;
			}
		}
		foreach ( $events as $event ) {
			$current = (int) $event['id'] === (int) $selected['id'];
			echo '<li><a href="' . esc_url( self::url( 'leaderboards', array( 'cgc_event' => (string) $event['id'] ) ) ) . '"' . ( $current ? ' aria-current="page"' : '' ) . '>' . esc_html( (string) $event['name'] ) . '</a></li>';
		}
		echo '</ul></nav><section class="cgc-card"><h3 class="cgc-card__title">' . esc_html( (string) $selected['name'] ) . '</h3>';
		$where = implode( ' · ', array_filter( array( (string) ( $selected['venue_name'] ?? '' ), FrontViews::date( $selected['event_date'] ?? '' ) ) ) );
		if ( '' !== $where ) {
			echo '<p class="cgc-note">' . esc_html( $where ) . '</p>';
		}
		echo FrontViews::leaderboard( $selected ) . '</section></div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in FrontViews.
	}
}
