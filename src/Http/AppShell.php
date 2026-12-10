<?php
/**
 * The frame around the player portal and the public site: the full-screen page, the top bar, the side menu and the
 * public navigation.
 *
 * @package CGC\Championship
 */

declare(strict_types=1);

namespace CGC\Championship\Http;

use CGC\Championship\DemoMode;
use CGC\Championship\Domain\Payment\Money;
use CGC\Championship\Infrastructure\NotificationService;
use CGC\Championship\Infrastructure\TournamentRepository;
use WP_Post;

/**
 * Pages that hold one of the plugin's blocks are shown full screen, without the theme's header and footer, so they
 * look like an app. A site can switch that off with the "cgc_full_screen" filter; the blocks then sit inside the theme.
 */
final class AppShell {

	private const ICONS = array(
		'home'     => 'M3 9l9-7 9 7v11a2 2 0 01-2 2H5a2 2 0 01-2-2z',
		'match'    => 'M4 21V4M4 4h12l-2 4 2 4H4',
		'team'     => 'M17 21v-2a4 4 0 00-4-4H7a4 4 0 00-4 4v2M12 11a4 4 0 100-8 4 4 0 000 8',
		'draw'     => 'M3 4h5M3 8h5M8 6h4v6M3 16h5M3 20h5M8 18h4v-6M12 12h9',
		'second'   => 'M3 12a9 9 0 109-9 9 9 0 00-6.4 2.6L3 8M3 3v5h5',
		'boards'   => 'M6 9H4.5a2.5 2.5 0 010-5H6M18 9h1.5a2.5 2.5 0 000-5H18M6 3h12v6a6 6 0 01-12 0V3M9 21h6M12 15v6',
		'messages' => 'M21 15a2 2 0 01-2 2H7l-4 4V5a2 2 0 012-2h14a2 2 0 012 2z',
		'alerts'   => 'M18 8a6 6 0 00-12 0c0 7-3 9-3 9h18s-3-2-3-9M13.7 21a2 2 0 01-3.4 0',
		'profile'  => 'M2 5h20v14H2zM8.5 12a2 2 0 100-4 2 2 0 000 4M5 16c.6-1.6 2-2.4 3.5-2.4s2.9.8 3.5 2.4M15 10h4M15 14h4',
		'out'      => 'M9 21H5a2 2 0 01-2-2V5a2 2 0 012-2h4M16 17l5-5-5-5M21 12H9',
		'in'       => 'M15 3h4a2 2 0 012 2v14a2 2 0 01-2 2h-4M10 17l5-5-5-5M15 12H3',
		'check'    => 'M20 6L9 17l-5-5',
		'cross'    => 'M18 6L6 18M6 6l12 12',
		'down'     => 'M6 9l6 6 6-6',
		'pin'      => 'M21 10c0 7-9 12-9 12s-9-5-9-12a9 9 0 0118 0M12 13a3 3 0 100-6 3 3 0 000 6',
		'send'     => 'M22 2L11 13M22 2l-7 20-4-9-9-4 20-7z',
	);

	/**
	 * Hooks the full-screen page.
	 */
	public static function register(): void {
		add_filter( 'template_include', array( self::class, 'template' ), 99 );
		add_filter( 'body_class', array( self::class, 'body_class' ) );
		add_filter( 'show_admin_bar', array( self::class, 'admin_bar' ), 99 );
		add_action( 'wp_enqueue_scripts', array( self::class, 'enqueue' ) );
	}

	/**
	 * Whether the page being shown is drawn full screen by this plugin.
	 */
	public static function active(): bool {
		if ( is_admin() || ! is_page() ) {
			return false;
		}
		$post = get_queried_object();
		if ( ! $post instanceof WP_Post || post_password_required( $post ) ) {
			return false;
		}
		if ( ! has_block( Portal::BLOCK, $post ) && ! has_block( PublicSite::BLOCK, $post ) ) {
			return false;
		}
		/**
		 * Whether pages with a CGC block are shown full screen, without the theme's header and footer.
		 *
		 * @param bool    $full Full screen.
		 * @param WP_Post $post Page.
		 */
		return (bool) apply_filters( 'cgc_full_screen', true, $post );
	}

	/**
	 * Uses the plugin's own page file for its full-screen pages.
	 *
	 * @param string $template The theme's file.
	 */
	public static function template( string $template ): string {
		$own = dirname( CGC_PLUGIN_FILE ) . '/templates/app.php';
		return self::active() && is_readable( $own ) ? $own : $template;
	}

	/**
	 * Marks a full-screen page for the stylesheet.
	 *
	 * @param string[] $classes Body classes.
	 * @return string[]
	 */
	public static function body_class( array $classes ): array {
		if ( self::active() ) {
			$classes[] = 'cgc-app';
		}
		return $classes;
	}

	/**
	 * Players do not need WordPress's own bar on top of the app. Organisers keep it: it is their way to wp-admin.
	 *
	 * @param bool $show Whether WordPress would show it.
	 */
	public static function admin_bar( bool $show ): bool {
		return $show && ( ! self::active() || current_user_can( 'cgc_manage_tournament' ) || current_user_can( 'edit_pages' ) );
	}

	/**
	 * Loads the stylesheet in the page's head, so the page never shows unstyled first.
	 */
	public static function enqueue(): void {
		if ( self::active() ) {
			FrontViews::enqueue();
		}
	}

	/**
	 * A line icon.
	 *
	 * @param string $name Icon name.
	 * @param int    $size Width and height in pixels.
	 */
	public static function icon( string $name, int $size = 17 ): string {
		$path = self::ICONS[ $name ] ?? '';
		return '<svg width="' . $size . '" height="' . $size . '" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true" focusable="false"><path d="' . esc_attr( $path ) . '"/></svg>';
	}

	/**
	 * The logo.
	 *
	 * @param string $file File in assets/brand.
	 * @param string $alt  Text for screen readers.
	 */
	public static function logo( string $file = 'wedge.svg', string $alt = 'Wedge' ): string {
		return '<img class="cgc-logo" src="' . esc_url( plugins_url( 'assets/brand/' . $file, CGC_PLUGIN_FILE ) ) . '" alt="' . esc_attr( $alt ) . '" width="90" height="36">';
	}

	/**
	 * Opening or closing tag of the part of the screen that changes. It is the page's main landmark only on a full-screen
	 * page: inside a theme, the theme has already opened one.
	 *
	 * @param bool   $open    Open or close.
	 * @param string $classes CSS classes.
	 */
	public static function main( bool $open, string $classes = '' ): string {
		$tag = self::active() ? 'main' : 'div';
		return $open ? '<' . $tag . ' id="cgc-main" class="' . esc_attr( $classes ) . '" tabindex="-1">' : '</' . $tag . '>';
	}

	/**
	 * The bar across the top: logo, demo role switcher, shortcuts and who is signed in.
	 *
	 * @param string $name  Name to show.
	 * @param string $under Small text under the name.
	 * @param string $tab   Portal tab that is open, or an empty string on the public site.
	 */
	public static function topbar( string $name, string $under, string $tab = '' ): string {
		$signed_in = is_user_logged_in();
		$html      = '<header class="cgc-topbar"><a class="cgc-topbar__logo" href="' . esc_url( PublicSite::url( 'landing' ) ) . '">' . self::logo() . '</a>';
		$html     .= self::active() ? RoleSwitcher::in_page() : '';
		$html     .= '<div class="cgc-topbar__end">';
		if ( '' !== $tab ) {
			$html .= '<a class="cgc-round" href="' . esc_url( Portal::url( array( 'cgc_tab' => 'draw' ) ) ) . '" aria-label="' . esc_attr__( 'Main draw', 'cgc' ) . '"' . ( 'draw' === $tab ? ' data-on="1"' : '' ) . '>' . self::icon( 'draw' ) . '</a>';
			$html .= PortalNotifications::bell( get_current_user_id() );
		}
		$html .= '<p class="cgc-who cgc-portal__who">' . FrontViews::avatar( $name ) . '<span class="cgc-who__text"><strong>' . esc_html( $name ) . '</strong><span>' . esc_html( $under ) . '</span></span></p>';
		$html .= $signed_in
			? '<a class="cgc-round" href="' . esc_url( wp_logout_url( '' === $tab ? PublicSite::url( 'landing' ) : Portal::url() ) ) . '" aria-label="' . esc_attr__( 'Sign out', 'cgc' ) . '">' . self::icon( 'out', 15 ) . '</a>'
			: '<a class="cgc-round" href="' . esc_url( Portal::url() . '#cgc-signin' ) . '" aria-label="' . esc_attr__( 'Sign in', 'cgc' ) . '">' . self::icon( 'in', 15 ) . '</a>';
		return $html . '</div></header>';
	}

	/**
	 * The top bar of the public site. It only carries the demo role switcher and who is signed in, so it is there only
	 * while demo mode is on.
	 */
	public static function public_topbar(): string {
		if ( ! DemoMode::enabled() || ! self::active() ) {
			return '';
		}
		$user = wp_get_current_user();
		return $user->exists()
			? self::topbar( (string) $user->display_name, __( 'Signed in', 'cgc' ) )
			: self::topbar( __( 'Guest', 'cgc' ), __( 'Public visitor', 'cgc' ) );
	}

	/**
	 * The public site's navigation.
	 *
	 * @param string $current landing, brackets, leaderboards or enter.
	 */
	public static function public_nav( string $current ): string {
		$tournament = TournamentRepository::get( TournamentRepository::default_id() );
		$fee        = Money::format( TournamentRepository::entry_fee_pence(), (string) ( $tournament['currency'] ?? 'GBP' ) );
		$links      = array(
			'landing'      => __( 'Home', 'cgc' ),
			'brackets'     => __( 'Main draw', 'cgc' ),
			'leaderboards' => __( 'Leaderboards', 'cgc' ),
		);
		$html       = '<nav class="cgc-pubnav" aria-label="' . esc_attr__( 'Championship', 'cgc' ) . '"><a class="cgc-pubnav__brand" href="' . esc_url( PublicSite::url( 'landing' ) ) . '">' . self::logo() . '<span>' . esc_html__( 'Club Championship', 'cgc' ) . '</span></a><ul>';
		foreach ( $links as $view => $label ) {
			$html .= '<li><a href="' . esc_url( PublicSite::url( $view ) ) . '"' . ( $current === $view ? ' aria-current="page"' : '' ) . '>' . ( 'brackets' === $view ? self::icon( 'draw', 15 ) : '' ) . esc_html( $label ) . '</a></li>';
		}
		$html .= '</ul><a class="cgc-btn cgc-btn--sm" href="' . esc_url( Portal::url() ) . '"' . ( 'enter' === $current ? ' aria-current="page"' : '' ) . '>';
		/* translators: %s: entry fee, such as £150. */
		return $html . esc_html( sprintf( __( 'Enter now — %s', 'cgc' ), $fee ) ) . '</a></nav>';
	}

	/**
	 * The player's side menu, with the note about the next match at the bottom.
	 *
	 * @param array<string, string>                   $tabs    Tab => label.
	 * @param string                                  $current Open tab.
	 * @param array{title: string, text: string}|null $note    Note, or null for none.
	 */
	public static function sidebar( array $tabs, string $current, ?array $note ): string {
		$unread = NotificationService::unread_count( get_current_user_id() );
		$html   = '<nav class="cgc-sidebar" aria-label="' . esc_attr__( 'Player sections', 'cgc' ) . '"><p class="cgc-sidebar__title" aria-hidden="true">' . esc_html__( 'Player', 'cgc' ) . '</p><ul class="cgc-tabs" data-cgc-tabs>';
		foreach ( $tabs as $key => $label ) {
			$url   = 'home' === $key ? Portal::url() : Portal::url( array( 'cgc_tab' => $key ) );
			$html .= '<li><a href="' . esc_url( $url ) . '"' . ( $current === $key ? ' aria-current="page"' : '' ) . ' data-tab="' . esc_attr( $key ) . '">' . self::icon( $key ) . '<span>' . esc_html( $label ) . '</span>';
			if ( 'alerts' === $key && $unread > 0 ) {
				/* translators: %d: number of unread notifications. */
				$html .= '<span class="cgc-badge"><span aria-hidden="true">' . esc_html( (string) $unread ) . '</span><span class="cgc-sr">' . esc_html( sprintf( _n( '%d unread', '%d unread', $unread, 'cgc' ), $unread ) ) . '</span></span>';
			}
			$html .= '</a></li>';
		}
		$html .= '</ul>';
		if ( null !== $note ) {
			$html .= '<div class="cgc-sidebar__note"><strong>' . esc_html( $note['title'] ) . '</strong><p>' . esc_html( $note['text'] ) . '</p></div>';
		}
		return $html . '</nav>';
	}

	/**
	 * A screen's title, with the way back to the dashboard.
	 *
	 * @param string $title Title.
	 * @param string $under Text under it.
	 * @param bool   $back  Whether to show the link back.
	 */
	public static function title( string $title, string $under = '', bool $back = true ): string {
		$html = $back ? '<p class="cgc-back"><a href="' . esc_url( Portal::url() ) . '"><span aria-hidden="true">&larr;</span> ' . esc_html__( 'Back to dashboard', 'cgc' ) . '</a></p>' : '';
		return $html . '<h2 class="cgc-title">' . esc_html( $title ) . '</h2>' . ( '' === $under ? '' : '<p class="cgc-subtitle">' . esc_html( $under ) . '</p>' );
	}
}
