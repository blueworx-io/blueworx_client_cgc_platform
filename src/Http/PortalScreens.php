<?php
/**
 * The signed-in player's screens: dashboard, next match, team, draws, leaderboards, messages and notifications.
 *
 * Mobile first: one column, 44px touch targets, tabs that wrap. Everything is drawn on the server.
 *
 * @package CGC\Championship
 */

declare(strict_types=1);

namespace CGC\Championship\Http;

// Table names come from Schema::table(), never from input.
// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery

use CGC\Championship\Clock;
use CGC\Championship\Domain\Presentation\Display;
use CGC\Championship\Infrastructure\BracketQueries;
use CGC\Championship\Infrastructure\ChatService;
use CGC\Championship\Infrastructure\MatchRepository;
use CGC\Championship\Infrastructure\NotificationService;
use CGC\Championship\Infrastructure\RouteStatus;
use CGC\Championship\Infrastructure\Schema;
use CGC\Championship\Infrastructure\TeamRepository;
use CGC\Championship\Infrastructure\TournamentRepository;

/**
 * Tabs of the player portal. The default tab ("Home") is the dashboard followed by the team, matches and profile
 * cards, so every form stays one page away from the player's first screen.
 */
final class PortalScreens {

	public const TABS = array(
		'home'     => 'Home',
		'match'    => 'Next match',
		'team'     => 'Your team',
		'draw'     => 'Main draw',
		'second'   => '2nd Chance',
		'boards'   => 'Leaderboards',
		'messages' => 'Messages',
		'alerts'   => 'Notifications',
		'profile'  => 'Profile',
	);

	/**
	 * Hooks the notification actions.
	 */
	public static function register(): void {
		add_action( 'admin_post_cgc_notifications_read', array( self::class, 'handle_read' ) );
	}

	/**
	 * The tab asked for in the address.
	 */
	public static function current_tab(): string {
		$tab = isset( $_GET['cgc_tab'] ) ? sanitize_key( wp_unslash( (string) $_GET['cgc_tab'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only view choice.
		return array_key_exists( $tab, self::TABS ) ? $tab : 'home';
	}

	/**
	 * Prints the tab bar and the chosen screen.
	 *
	 * @param array<string, mixed>|null $team          The player's team, or null.
	 * @param array<string, mixed>      $player        The player.
	 * @param int                       $tournament_id Tournament.
	 */
	public static function render( ?array $team, array $player, int $tournament_id ): void {
		$tab    = self::current_tab();
		$unread = self::unread_count();
		$labels = array(
			'home'     => __( 'Home', 'cgc' ),
			'match'    => __( 'Next match', 'cgc' ),
			'team'     => __( 'Your team', 'cgc' ),
			'draw'     => __( 'Main draw', 'cgc' ),
			'second'   => __( '2nd Chance', 'cgc' ),
			'boards'   => __( 'Leaderboards', 'cgc' ),
			'messages' => __( 'Messages', 'cgc' ),
			'alerts'   => __( 'Notifications', 'cgc' ),
			'profile'  => __( 'Profile', 'cgc' ),
		);
		echo '<nav aria-label="' . esc_attr__( 'Player sections', 'cgc' ) . '"><ul class="cgc-tabs" data-cgc-tabs>';
		foreach ( $labels as $key => $label ) {
			$url = 'home' === $key ? Portal::url() : Portal::url( array( 'cgc_tab' => $key ) );
			echo '<li><a href="' . esc_url( $url ) . '"' . ( $tab === $key ? ' aria-current="page"' : '' ) . ' data-tab="' . esc_attr( $key ) . '">' . esc_html( $label );
			if ( 'alerts' === $key && $unread > 0 ) {
				/* translators: %d: number of unread notifications. */
				echo ' <span class="cgc-badge" aria-label="' . esc_attr( sprintf( _n( '%d unread', '%d unread', $unread, 'cgc' ), $unread ) ) . '">' . esc_html( (string) $unread ) . '</span>';
			}
			echo '</a></li>';
		}
		echo '</ul></nav>';

		if ( 'home' === $tab ) {
			self::dashboard( $team, $player, $unread );
			if ( null === $team ) {
				PortalView::create_team_card( $tournament_id );
			} else {
				PortalView::team_card( $team, $player, $tournament_id );
				PortalMatches::render( $team, $player );
			}
			PortalView::profile_card( $player, $tournament_id );
			return;
		}
		if ( 'team' === $tab ) {
			null === $team ? PortalView::create_team_card( $tournament_id ) : PortalView::team_card( $team, $player, $tournament_id );
			return;
		}
		if ( 'profile' === $tab ) {
			PortalView::profile_card( $player, $tournament_id );
			return;
		}
		if ( 'alerts' === $tab ) {
			self::notifications_screen();
			return;
		}
		if ( 'boards' === $tab ) {
			self::boards( $tournament_id, null === $team ? 0 : (int) $team['id'] );
			return;
		}
		if ( null === $team ) {
			echo '<div class="cgc-card"><p class="cgc-note" data-cgc-empty>' . esc_html__( 'Create or join a team first. This screen fills in once you are on one.', 'cgc' ) . '</p></div>';
			return;
		}
		if ( 'match' === $tab ) {
			self::next_match_screen( $team, $player );
		} elseif ( 'draw' === $tab || 'second' === $tab ) {
			self::draw_screen( $team, 'draw' === $tab ? 'main' : 'second_chance' );
		} elseif ( 'messages' === $tab ) {
			self::messages_screen( $team );
		}
	}

	/**
	 * The dashboard cards: next match with a countdown, route status, team and unread notifications.
	 *
	 * @param array<string, mixed>|null $team   Team or null.
	 * @param array<string, mixed>      $player Player.
	 * @param int                       $unread Unread notifications.
	 */
	private static function dashboard( ?array $team, array $player, int $unread ): void {
		echo '<div data-cgc-dashboard><div class="cgc-grid cgc-grid--2">';
		self::next_match_card( $team );
		echo '<div class="cgc-card"><h3>' . esc_html__( 'Route status', 'cgc' ) . '</h3>';
		if ( null === $team ) {
			echo '<p class="cgc-note">' . esc_html__( 'You are not on a team yet.', 'cgc' ) . '</p>';
		} else {
			$route = RouteStatus::for_team( (int) $team['id'] );
			echo '<p><span class="cgc-pill cgc-pill--' . esc_attr( $route['tone'] ) . '" data-cgc-route>' . esc_html( $route['label'] ) . '</span></p>';
			echo '<h3>' . esc_html__( 'Your team', 'cgc' ) . '</h3><p>' . FrontViews::avatar( (string) $team['name'] ) . ' <strong>' . esc_html( (string) $team['name'] ) . '</strong></p><ul class="cgc-list">'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in FrontViews::avatar().
			foreach ( TeamRepository::members( (int) $team['id'], true ) as $member ) {
				echo '<li>' . FrontViews::avatar( (string) $member['display_name'] ) . '<span>' . esc_html( (string) $member['display_name'] ) . '</span><span class="cgc-pill">' . esc_html( ucfirst( (string) $member['role'] ) ) . '</span></li>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in FrontViews::avatar().
			}
			echo '</ul>';
		}
		/* translators: %d: number of unread notifications. */
		echo '<p><a href="' . esc_url( Portal::url( array( 'cgc_tab' => 'alerts' ) ) ) . '">' . esc_html( sprintf( _n( '%d unread notification', '%d unread notifications', $unread, 'cgc' ), $unread ) ) . '</a></p>';
		echo '</div></div></div>';
		unset( $player );
	}

	/**
	 * The soonest match that still needs playing, as a green hero card with a countdown.
	 *
	 * @param array<string, mixed>|null $team Team or null.
	 */
	private static function next_match_card( ?array $team ): void {
		echo '<section class="cgc-card cgc-card--hero" aria-labelledby="cgc-next-title" data-cgc-next-match><h2 id="cgc-next-title">' . esc_html__( 'Next match', 'cgc' ) . '</h2>';
		$next = null === $team ? null : self::next_fixture( (int) $team['id'] );
		if ( null === $next ) {
			echo '<p>' . esc_html( null === $team ? __( 'Enter a team to get a match.', 'cgc' ) : __( 'No match to play right now. It appears here when the draw is published or your next round opens.', 'cgc' ) ) . '</p></section>';
			return;
		}
		$mine     = (int) $team['id'];
		$opponent = MatchRepository::opponent( $next, $mine );
		$name     = MatchRepository::team_name( $opponent );
		$home     = MatchRepository::home_team( $next ) === $mine;
		$deadline = MatchRepository::time( (string) ( $next['deadline_at'] ?? '' ) );
		echo '<p class="cgc-hero__vs">' . FrontViews::avatar( (string) $team['name'] ) . '<span>' . esc_html( (string) $team['name'] ) . '</span><span aria-hidden="true">v</span>' . FrontViews::avatar( $name ) . '<strong>' . esc_html( $name ) . '</strong></p>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in FrontViews::avatar().
		echo '<p><span class="cgc-pill">' . esc_html( $home ? __( 'Home', 'cgc' ) : __( 'Away', 'cgc' ) ) . '</span> <span class="cgc-pill">' . esc_html( MatchAdmin::status_label( $next ) ) . '</span></p>';
		if ( null !== $deadline ) {
			$left = Display::countdown( $deadline->getTimestamp() - Clock::now()->getTimestamp() );
			echo '<p class="cgc-countdown" data-cgc-countdown="' . esc_attr( (string) $deadline->getTimestamp() ) . '">' . esc_html( $left['text'] ) . '</p>';
			/* translators: %s: deadline date and time. */
			echo '<p>' . esc_html( sprintf( __( 'Play by %s', 'cgc' ), Admin::date_long( (string) $next['deadline_at'] ) ) ) . '</p>';
		}
		echo '<p><a class="cgc-btn" href="' . esc_url( Portal::url( array( 'cgc_match' => (string) $next['id'] ) ) . '#cgc-match' ) . '">' . esc_html__( 'Open match', 'cgc' ) . '</a></p></section>';
	}

	/**
	 * The team's next match to play: soonest deadline among matches not finished.
	 *
	 * @param int $team_id Team.
	 * @return array<string, mixed>|null
	 */
	public static function next_fixture( int $team_id ): ?array {
		foreach ( MatchRepository::for_team( $team_id ) as $fixture ) {
			if ( ! in_array( (string) $fixture['status'], array( MatchRepository::COMPLETED ), true ) ) {
				return $fixture;
			}
		}
		return null;
	}

	/**
	 * The Next match tab: the match list and the open match, with its forms and chat.
	 *
	 * @param array<string, mixed> $team   Team.
	 * @param array<string, mixed> $player Player.
	 */
	private static function next_match_screen( array $team, array $player ): void {
		self::next_match_card( $team );
		$wanted = isset( $_GET['cgc_match'] ) ? absint( $_GET['cgc_match'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only view choice.
		if ( 0 === $wanted ) {
			$next   = self::next_fixture( (int) $team['id'] );
			$wanted = null === $next ? 0 : (int) $next['id'];
			if ( $wanted > 0 ) {
				$_GET['cgc_match'] = (string) $wanted;
			}
		}
		PortalMatches::render( $team, $player );
	}

	/**
	 * Main draw or 2nd Chance bracket of the player's group.
	 *
	 * @param array<string, mixed> $team    Team.
	 * @param string               $bracket main or second_chance.
	 */
	private static function draw_screen( array $team, string $bracket ): void {
		$group_id = (int) ( $team['group_id'] ?? 0 );
		$group    = $group_id > 0 ? BracketQueries::published_group( $group_id ) : null;
		$title    = 'main' === $bracket ? __( 'Main draw', 'cgc' ) : __( '2nd Chance draw', 'cgc' );
		echo '<section class="cgc-card"><h2>' . esc_html( $title ) . '</h2>';
		if ( null === $group ) {
			echo '<p class="cgc-note" data-cgc-empty>' . esc_html__( 'Your group has no published draw yet.', 'cgc' ) . '</p></section>';
			return;
		}
		echo '<p class="cgc-note">' . esc_html( (string) $group['name'] ) . '</p>' . FrontViews::bracket( $group_id, $bracket, $title, (int) $team['id'] ) . '</section>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in FrontViews.
	}

	/**
	 * Leaderboards of the Regional Finals and the Grand Final.
	 *
	 * @param int $tournament_id Tournament.
	 * @param int $team_id       The player's team (0 for none).
	 */
	private static function boards( int $tournament_id, int $team_id ): void {
		$events = BracketQueries::events_with_entries( $tournament_id );
		echo '<section class="cgc-card"><h2>' . esc_html__( 'Leaderboards', 'cgc' ) . '</h2>';
		if ( array() === $events ) {
			echo '<p class="cgc-note" data-cgc-empty>' . esc_html__( 'Leaderboards appear when teams qualify for a Regional Final.', 'cgc' ) . '</p>';
		}
		foreach ( $events as $event ) {
			echo '<h3>' . esc_html( (string) $event['name'] ) . '</h3>' . FrontViews::leaderboard( $event, $team_id ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in FrontViews.
		}
		echo '</section>';
	}

	/**
	 * Messaging: one row per match chat, newest message first, linking to the match.
	 *
	 * @param array<string, mixed> $team Team.
	 */
	private static function messages_screen( array $team ): void {
		echo '<section class="cgc-card"><h2>' . esc_html__( 'Messages', 'cgc' ) . '</h2>';
		$matches = MatchRepository::for_team( (int) $team['id'] );
		if ( array() === $matches ) {
			echo '<p class="cgc-note" data-cgc-empty>' . esc_html__( 'Each match has a chat with your opponents. It opens when the draw is published.', 'cgc' ) . '</p></section>';
			return;
		}
		echo '<ul class="cgc-list" data-cgc-threads>';
		foreach ( $matches as $fixture ) {
			$messages = ChatService::messages( (int) $fixture['id'], get_current_user_id() );
			$last     = is_array( $messages ) && array() !== $messages ? end( $messages ) : null;
			$opponent = MatchRepository::team_name( MatchRepository::opponent( $fixture, (int) $team['id'] ) );
			$url      = Portal::url(
				array(
					'cgc_tab'   => 'match',
					'cgc_match' => (string) $fixture['id'],
				)
			) . '#cgc-match';
			echo '<li>' . FrontViews::avatar( $opponent ) . '<span><a href="' . esc_url( $url ) . '">' . esc_html( $opponent ) . '</a><br><span class="cgc-note">' . esc_html( is_array( $last ) ? mb_substr( (string) $last['author'] . ': ' . (string) $last['body'], 0, 120 ) : __( 'No messages yet', 'cgc' ) ) . '</span></span></li>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in FrontViews::avatar().
		}
		echo '</ul></section>';
	}

	/**
	 * The notifications list with a "mark all read" button.
	 */
	private static function notifications_screen(): void {
		$rows = NotificationService::for_user( get_current_user_id(), 50 );
		echo '<section class="cgc-card"><h2>' . esc_html__( 'Notifications', 'cgc' ) . '</h2>';
		if ( array() === $rows ) {
			echo '<p class="cgc-note" data-cgc-empty>' . esc_html__( 'Nothing yet. Match news and announcements appear here.', 'cgc' ) . '</p></section>';
			return;
		}
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="cgc_notifications_read">';
		wp_nonce_field( 'cgc_notifications_read', '_cgc_nonce' );
		echo '<button type="submit" class="cgc-btn cgc-btn--ghost">' . esc_html__( 'Mark all as read', 'cgc' ) . '</button></form>';
		echo '<ul class="cgc-list cgc-list--unread" data-cgc-notifications>';
		foreach ( $rows as $row ) {
			$payload = json_decode( (string) $row['payload_json'], true );
			$payload = is_array( $payload ) ? $payload : array();
			echo '<li data-unread="' . ( empty( $row['read_at'] ) ? '1' : '0' ) . '"><span><strong>' . esc_html( (string) ( $payload['subject'] ?? $row['type'] ) ) . '</strong><br><span class="cgc-note">' . esc_html( (string) ( $payload['message'] ?? '' ) ) . '</span></span></li>';
		}
		echo '</ul></section>';
	}

	/**
	 * Number of notifications the signed-in person has not read.
	 */
	public static function unread_count(): int {
		global $wpdb;

		$table = Schema::table( 'notifications' );
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE user_id = %d AND read_at IS NULL", get_current_user_id() ) );
	}

	/**
	 * Marks the signed-in person's notifications as read.
	 */
	public static function handle_read(): void {
		global $wpdb;

		check_admin_referer( 'cgc_notifications_read', '_cgc_nonce' );
		if ( ! is_user_logged_in() ) {
			wp_die( esc_html__( 'Sign in first.', 'cgc' ), '', array( 'response' => 403 ) );
		}
		$wpdb->query( $wpdb->prepare( 'UPDATE ' . Schema::table( 'notifications' ) . ' SET read_at = %s, updated_at = %s WHERE user_id = %d AND read_at IS NULL', Clock::mysql(), Clock::mysql(), get_current_user_id() ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Table name from Schema, values prepared.
		wp_safe_redirect( Portal::url( array( 'cgc_tab' => 'alerts' ) ) );
		exit;
	}
}
