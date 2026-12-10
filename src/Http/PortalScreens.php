<?php
/**
 * The signed-in player's screens: dashboard, next match, team, draws, leaderboards, messaging, notifications, profile.
 *
 * @package CGC\Championship
 */

declare(strict_types=1);

namespace CGC\Championship\Http;

use CGC\Championship\Clock;
use CGC\Championship\Domain\Presentation\Display;
use CGC\Championship\Domain\Registration\Eligibility;
use CGC\Championship\Infrastructure\BracketQueries;
use CGC\Championship\Infrastructure\ChatService;
use CGC\Championship\Infrastructure\MatchRepository;
use CGC\Championship\Infrastructure\PlayerRepository;
use CGC\Championship\Infrastructure\RouteStatus;
use CGC\Championship\Infrastructure\ScheduleService;
use CGC\Championship\Infrastructure\TeamRepository;
use CGC\Championship\Infrastructure\TournamentRepository;

/**
 * Screens of the player portal. "Home" is the dashboard. Until the player's group has a published draw it also holds the
 * team, notification and handicap cards, because entering and getting verified is all there is to do at that point.
 */
final class PortalScreens {

	/**
	 * Names of the screens, in menu order.
	 *
	 * @return array<string, string>
	 */
	private static function labels(): array {
		return array(
			'home'     => __( 'Dashboard', 'cgc' ),
			'match'    => __( 'Next match', 'cgc' ),
			'team'     => __( 'Your team', 'cgc' ),
			'draw'     => __( 'Main draw', 'cgc' ),
			'second'   => __( '2nd Chance', 'cgc' ),
			'messages' => __( 'Messaging', 'cgc' ),
			'boards'   => __( 'Leaderboards', 'cgc' ),
			'alerts'   => __( 'Notifications', 'cgc' ),
			'profile'  => __( 'Profile', 'cgc' ),
		);
	}

	/**
	 * The screen asked for in the address. A link to a match with no screen named opens the match screen.
	 */
	public static function current_tab(): string {
		$tab = isset( $_GET['cgc_tab'] ) ? sanitize_key( wp_unslash( (string) $_GET['cgc_tab'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only view choice.
		if ( '' === $tab && self::wanted_match() > 0 ) {
			return 'match';
		}
		return array_key_exists( $tab, self::labels() ) ? $tab : 'home';
	}

	/**
	 * The match asked for in the address, or 0.
	 */
	private static function wanted_match(): int {
		return isset( $_GET['cgc_match'] ) ? absint( $_GET['cgc_match'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only view choice.
	}

	/**
	 * Prints the whole app: top bar, side menu and the chosen screen.
	 *
	 * @param array<string, mixed>|null $team          The player's team, or null.
	 * @param array<string, mixed>      $player        The player.
	 * @param int                       $tournament_id Tournament.
	 * @param callable                  $before        Prints what comes above the screen: a one-time message, a waiting invite.
	 */
	public static function render( ?array $team, array $player, int $tournament_id, callable $before ): void {
		$tab   = self::current_tab();
		$under = null === $team ? __( 'Player', 'cgc' ) : __( 'Player', 'cgc' ) . ' · ' . (string) $team['name'];
		$next  = null === $team ? null : self::next_fixture( (int) $team['id'] );

		// phpcs:disable WordPress.Security.EscapeOutput.OutputNotEscaped -- Every AppShell method returns escaped HTML.
		echo AppShell::topbar( (string) $player['display_name'], $under, $tab ) . '<div class="cgc-body">';
		echo AppShell::sidebar( self::labels(), $tab, self::side_note( $next ) ) . AppShell::main( true, 'cgc-page cgc-page--' . $tab );
		$before();
		self::screen( $tab, $team, $player, $tournament_id, $next );
		echo AppShell::main( false ) . '</div>';
		// phpcs:enable WordPress.Security.EscapeOutput.OutputNotEscaped
	}

	/**
	 * Prints one screen.
	 *
	 * @param string                    $tab           Screen.
	 * @param array<string, mixed>|null $team          Team or null.
	 * @param array<string, mixed>      $player        Player.
	 * @param int                       $tournament_id Tournament.
	 * @param array<string, mixed>|null $next          Next match or null.
	 */
	private static function screen( string $tab, ?array $team, array $player, int $tournament_id, ?array $next ): void {
		if ( 'home' === $tab ) {
			self::dashboard( $team, $player, $tournament_id, $next );
			return;
		}
		// The draws print their own title, next to the bracket drop-down.
		if ( null === $team || ! in_array( $tab, array( 'draw', 'second' ), true ) ) {
			echo AppShell::title( self::labels()[ $tab ] ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in AppShell.
		}
		if ( 'team' === $tab ) {
			null === $team ? PortalView::create_team_card( $tournament_id ) : PortalView::team_card( $team, $player, $tournament_id );
		} elseif ( 'profile' === $tab ) {
			PortalView::profile_card( $player, $tournament_id );
		} elseif ( 'alerts' === $tab ) {
			PortalNotifications::list( get_current_user_id(), 50 );
		} elseif ( 'boards' === $tab ) {
			self::boards( $tournament_id, null === $team ? 0 : (int) $team['id'] );
		} elseif ( null === $team ) {
			echo '<div class="cgc-card"><p class="cgc-note" data-cgc-empty>' . esc_html__( 'Create or join a team first. This screen fills in once you are on one.', 'cgc' ) . '</p></div>';
		} elseif ( 'match' === $tab ) {
			self::match_screen( $team, $next );
		} elseif ( 'messages' === $tab ) {
			self::messages_screen( $team, $next );
		} else {
			self::draw_screen( $team, 'draw' === $tab ? 'main' : 'second_chance' );
		}
	}

	/**
	 * The note at the bottom of the side menu.
	 *
	 * @param array<string, mixed>|null $next Next match or null.
	 * @return array{title: string, text: string}|null
	 */
	private static function side_note( ?array $next ): ?array {
		if ( null === $next || empty( $next['deadline_at'] ) ) {
			return null;
		}
		$code = FrontViews::short_code( (string) $next['code'] );
		$text = MatchRepository::AGREED === (string) $next['status']
			/* translators: 1: match code, 2: date and time. */
			? sprintf( __( 'Your %1$s match is on %2$s.', 'cgc' ), $code, Admin::date( (string) $next['scheduled_at'] ) )
			/* translators: 1: match code, 2: date. */
			: sprintf( __( 'Your %1$s match must be played by %2$s. Arrange it with your opponents.', 'cgc' ), $code, self::day( (string) $next['deadline_at'] ) );
		return array(
			'title' => self::round_of( $next ),
			'text'  => $text,
		);
	}

	/**
	 * Name of the round a match is in.
	 *
	 * @param array<string, mixed> $fixture Match row.
	 */
	private static function round_of( array $fixture ): string {
		return FrontViews::round_name( (string) $fixture['bracket'], BracketQueries::round_size( $fixture ) );
	}

	/**
	 * "19 Jul 2027" from a UTC database time, in the site's timezone.
	 *
	 * @param string $mysql Time.
	 */
	private static function day( string $mysql ): string {
		$stamp = strtotime( $mysql . ' UTC' );
		return '' === $mysql || false === $stamp ? '' : wp_date( 'j M Y', $stamp );
	}

	/**
	 * The dashboard.
	 *
	 * @param array<string, mixed>|null $team          Team or null.
	 * @param array<string, mixed>      $player        Player.
	 * @param int                       $tournament_id Tournament.
	 * @param array<string, mixed>|null $next          Next match or null.
	 */
	private static function dashboard( ?array $team, array $player, int $tournament_id, ?array $next ): void {
		$first   = explode( ' ', trim( (string) $player['display_name'] ) )[0];
		$entered = BracketQueries::entered_teams( $tournament_id );
		$line    = $entered > 1
			/* translators: %d: number of teams. */
			? sprintf( __( '%d teams. Head-to-head matchplay. One champion.', 'cgc' ), $entered )
			: __( 'Head-to-head matchplay. One champion.', 'cgc' );

		// phpcs:disable WordPress.Security.EscapeOutput.OutputNotEscaped -- AppShell::title() and hero_picture() return escaped HTML.
		/* translators: %s: first name. */
		echo AppShell::title( __( 'Player dashboard', 'cgc' ), sprintf( __( 'Welcome back, %s', 'cgc' ), $first ), false );
		echo '<div data-cgc-dashboard><div class="cgc-hero"><div class="cgc-hero__text"><p class="cgc-hero__title">' . esc_html__( 'Club Championship', 'cgc' ) . '</p><p>' . esc_html( $line ) . '</p></div>' . self::hero_picture() . '</div>';
		// phpcs:enable WordPress.Security.EscapeOutput.OutputNotEscaped

		echo '<div class="cgc-side">';
		self::match_card( $team, $next );
		self::standings_card( $team, $next );
		echo '</div>';

		// Once a team is approved there is nothing left to fill in, even before the draw.
		if ( null !== $team && ( TeamRepository::APPROVED === $team['status'] || null !== BracketQueries::published_group( (int) ( $team['group_id'] ?? 0 ) ) ) ) {
			echo '<div class="cgc-grid cgc-grid--2">';
			self::team_summary( $team, $player );
			self::matches_summary( $team, $next );
			echo '</div></div>';
			return;
		}
		echo '</div>';

		// Nothing to play yet: what is left is entering, getting verified and reading the organisers' news.
		if ( null === $team ) {
			PortalView::create_team_card( $tournament_id );
		} else {
			PortalView::team_card( $team, $player, $tournament_id );
		}
		PortalNotifications::list( get_current_user_id() );
		PortalView::profile_card( $player, $tournament_id );
	}

	/**
	 * The right half of the dashboard banner: the page's featured image, or a drawn green when there is none.
	 */
	private static function hero_picture(): string {
		$page  = (int) get_queried_object_id();
		$image = $page > 0 ? get_the_post_thumbnail( $page, 'large', array( 'alt' => '' ) ) : '';
		if ( '' !== $image ) {
			return '<div class="cgc-hero__picture">' . $image . '</div>';
		}
		return '<div class="cgc-hero__picture" aria-hidden="true"><svg viewBox="0 0 560 320" preserveAspectRatio="xMidYMid slice" focusable="false"><circle cx="430" cy="90" r="150" fill="none" stroke="#fff" stroke-opacity=".05" stroke-width="44"/><path d="M0 236c90-42 190-52 300-26s190 22 260-14v124H0z" fill="#013623"/><path d="M0 276c120-40 230-40 330-18s160 16 230-6v68H0z" fill="#01462d"/><ellipse cx="352" cy="246" rx="96" ry="13" fill="#01623f"/><path d="M352 246V92" stroke="#e6efec" stroke-width="4" stroke-linecap="round"/><path d="M354 94l64 22-64 24z" fill="#b0cec3"/><ellipse cx="352" cy="247" rx="11" ry="3.5" fill="#00291a"/><circle cx="300" cy="243" r="6" fill="#fff"/></svg></div>';
	}

	/**
	 * The heading of a card with a link at its right.
	 *
	 * @param string $title Title.
	 * @param string $link  Link text.
	 * @param string $url   Link address.
	 */
	private static function card_head( string $title, string $link, string $url ): void {
		echo '<div class="cgc-card__head"><h3 class="cgc-card__title">' . esc_html( $title ) . '</h3><a class="cgc-more" href="' . esc_url( $url ) . '">' . esc_html( $link ) . ' <span aria-hidden="true">&rarr;</span></a></div>';
	}

	/**
	 * Standings: which bracket, which round, the deadline and how many teams are left.
	 *
	 * @param array<string, mixed>|null $team Team or null.
	 * @param array<string, mixed>|null $next Next match or null.
	 */
	private static function standings_card( ?array $team, ?array $next ): void {
		echo '<section class="cgc-card cgc-standings">';
		self::card_head( __( 'Standings', 'cgc' ), __( 'Full draw', 'cgc' ), Portal::url( array( 'cgc_tab' => null !== $next && 'second_chance' === $next['bracket'] ? 'second' : 'draw' ) ) );
		if ( null === $team ) {
			echo '<p class="cgc-note">' . esc_html__( 'You are not on a team yet.', 'cgc' ) . '</p></section>';
			return;
		}
		$route = RouteStatus::for_team( (int) $team['id'] );
		$rows  = array();
		if ( null !== $next ) {
			$rows[ __( 'Bracket', 'cgc' ) ]  = FrontViews::bracket_name( (string) $next['bracket'] );
			$rows[ __( 'Round', 'cgc' ) ]    = self::round_of( $next );
			$rows[ __( 'Deadline', 'cgc' ) ] = self::day( (string) ( $next['deadline_at'] ?? '' ) );
		}
		echo '<dl class="cgc-facts"><div><dt>' . esc_html__( 'Status', 'cgc' ) . '</dt><dd><span class="cgc-pill cgc-pill--' . esc_attr( $route['tone'] ) . '" data-cgc-route>' . esc_html( $route['label'] ) . '</span></dd></div>';
		foreach ( $rows as $label => $value ) {
			echo '<div><dt>' . esc_html( $label ) . '</dt><dd>' . esc_html( $value ) . '</dd></div>';
		}
		echo '</dl>';
		$group = BracketQueries::published_group( (int) ( $team['group_id'] ?? 0 ) );
		if ( null !== $group ) {
			$count = BracketQueries::standings( (int) $group['id'] );
			echo '<dl class="cgc-counts"><div><dt>' . esc_html__( 'Teams', 'cgc' ) . '</dt><dd>' . esc_html( (string) $count['teams'] ) . '</dd></div>';
			echo '<div><dt>' . esc_html__( 'Out', 'cgc' ) . '</dt><dd>' . esc_html( (string) $count['out'] ) . '</dd></div>';
			echo '<div><dt>' . esc_html__( 'Left', 'cgc' ) . '</dt><dd class="cgc-counts__left">' . esc_html( (string) $count['left'] ) . '</dd></div></dl>';
		}
		echo '</section>';
	}

	/**
	 * A handicap index as golfers write it: "12.4", or "+1.2" for better than scratch.
	 *
	 * @param mixed $index Stored index.
	 */
	public static function index( mixed $index ): string {
		if ( null === $index || '' === $index ) {
			return '–';
		}
		$value = (float) $index;
		return ( $value < 0 ? '+' : '' ) . number_format( abs( $value ), 1 );
	}

	/**
	 * A person's handicap line: "12.4 HCP · WHS #1010314839".
	 *
	 * @param array<string, mixed> $member Member row.
	 */
	private static function handicap_line( array $member ): string {
		$parts = array();
		if ( null !== ( $member['handicap_index'] ?? null ) ) {
			$parts[] = self::index( $member['handicap_index'] ) . ' ' . __( 'HCP', 'cgc' );
		}
		if ( '' !== (string) ( $member['whs_id'] ?? '' ) ) {
			$parts[] = __( 'WHS', 'cgc' ) . ' #' . (string) $member['whs_id'];
		}
		return array() === $parts ? __( 'No handicap yet', 'cgc' ) : implode( ' · ', $parts );
	}

	/**
	 * Dashboard card: the players of the team.
	 *
	 * @param array<string, mixed> $team   Team.
	 * @param array<string, mixed> $player Player.
	 */
	private static function team_summary( array $team, array $player ): void {
		$core     = array();
		$reserves = array();
		foreach ( TeamRepository::members( (int) $team['id'], true ) as $member ) {
			if ( Eligibility::ROLE_RESERVE === $member['role'] ) {
				$reserves[] = $member;
			} else {
				$core[] = $member;
			}
		}
		$url = Portal::url( array( 'cgc_tab' => 'team' ) );
		echo '<section class="cgc-card">';
		self::card_head( __( 'Your team', 'cgc' ), __( 'Edit team', 'cgc' ), $url );

		// phpcs:disable WordPress.Security.EscapeOutput.OutputNotEscaped -- FrontViews::avatar() returns escaped HTML.
		echo '<div class="cgc-split"><ul class="cgc-people">';
		foreach ( $core as $i => $member ) {
			echo '<li>' . FrontViews::avatar( (string) $member['display_name'], 0 === $i ? 'lg' : 'lg cgc-avatar--light' ) . '<span class="cgc-people__text"><strong>' . esc_html( (string) $member['display_name'] ) . '</strong><span>' . esc_html( self::handicap_line( $member ) ) . '</span></span>';
			echo Eligibility::ROLE_CAPTAIN === $member['role'] ? '<span class="cgc-tag">' . esc_html__( 'Captain', 'cgc' ) . '</span></li>' : '</li>';
		}
		echo '</ul><div><p class="cgc-label">' . esc_html__( 'Reserve players', 'cgc' ) . '</p><ul class="cgc-people cgc-people--small">';
		foreach ( $reserves as $member ) {
			echo '<li>' . FrontViews::avatar( (string) $member['display_name'], 'muted' ) . '<span class="cgc-people__text"><strong>' . esc_html( (string) $member['display_name'] ) . '</strong><span>' . esc_html( self::index( $member['handicap_index'] ?? null ) . ' ' . __( 'HCP', 'cgc' ) ) . '</span></span></li>';
		}
		// phpcs:enable WordPress.Security.EscapeOutput.OutputNotEscaped
		$taken = count( $reserves );
		for ( $i = $taken; $i < 2; $i++ ) {
			echo '<li><span class="cgc-avatar cgc-avatar--place" aria-hidden="true">+</span><span class="cgc-people__text cgc-people__none">' . esc_html__( 'Not assigned', 'cgc' ) . '</span>';
			if ( $i === $taken && (int) $team['captain_player_id'] === (int) $player['id'] ) {
				echo '<a class="cgc-chip" href="' . esc_url( $url . '#cgc-invite' ) . '">' . esc_html__( 'Invite', 'cgc' ) . '</a>';
			}
			echo '</li>';
		}
		echo '</ul></div></div></section>';
	}

	/**
	 * Dashboard card: the team's latest matches with their results.
	 *
	 * @param array<string, mixed>      $team Team.
	 * @param array<string, mixed>|null $next Next match or null.
	 */
	private static function matches_summary( array $team, ?array $next ): void {
		echo '<section class="cgc-card">';
		self::card_head( __( 'Your matches', 'cgc' ), __( 'View all', 'cgc' ), Portal::url( array( 'cgc_tab' => 'match' ) ) . '#cgc-matches' );
		$matches = MatchRepository::for_team( (int) $team['id'] );
		if ( array() === $matches ) {
			echo '<p class="cgc-note">' . esc_html__( 'Your first match appears here as soon as your opponents are known.', 'cgc' ) . '</p></section>';
			return;
		}
		self::match_rows( array_slice( $matches, -5 ), (int) $team['id'], null === $next ? 0 : (int) $next['id'] );
		echo '</section>';
	}

	/**
	 * Rows of matches: the round, the opponents and the result.
	 *
	 * @param list<array<string, mixed>> $matches Matches with names.
	 * @param int                        $team_id Team.
	 * @param int                        $next    Match to highlight.
	 */
	private static function match_rows( array $matches, int $team_id, int $next ): void {
		echo '<ul class="cgc-rows" data-cgc-matches>';
		foreach ( $matches as $fixture ) {
			$id     = (int) $fixture['id'];
			$result = self::result_pill( $fixture, $team_id, $id === $next );
			$rival  = MatchRepository::team_name( MatchRepository::opponent( $fixture, $team_id ) );
			echo '<li' . ( $id === $next ? ' class="cgc-rows__next"' : '' ) . '><a href="' . esc_url( Portal::url( array( 'cgc_match' => (string) $id ) ) . '#cgc-match' ) . '"><span class="cgc-rows__round">' . esc_html( self::round_of( $fixture ) );
			echo 'second_chance' === $fixture['bracket'] ? '<br><span class="cgc-rows__dot" aria-hidden="true"> &middot; </span>' . esc_html__( '2nd Chance', 'cgc' ) . '</span>' : '</span>';
			/* translators: %s: name of the other team. */
			echo '<span class="cgc-rows__name">' . esc_html( sprintf( __( 'vs %s', 'cgc' ), $rival ) ) . '</span><span class="cgc-result cgc-result--' . esc_attr( $result['tone'] ) . '">' . esc_html( $result['text'] ) . '</span></a></li>';
		}
		echo '</ul>';
	}

	/**
	 * How a match went for a team, in a word or two.
	 *
	 * @param array<string, mixed> $fixture Match.
	 * @param int                  $team_id Team.
	 * @param bool                 $next    Whether it is the next match to play.
	 * @return array{text: string, tone: string}
	 */
	private static function result_pill( array $fixture, int $team_id, bool $next ): array {
		if ( MatchRepository::COMPLETED === (string) $fixture['status'] ) {
			$won = (int) $fixture['winner_team_id'] === $team_id;
			return array(
				'text' => trim( ( $won ? __( 'Won', 'cgc' ) : __( 'Lost', 'cgc' ) ) . ' ' . (string) ( $fixture['margin_text'] ?? '' ) ),
				'tone' => $won ? 'won' : 'lost',
			);
		}
		$upcoming = in_array( (string) $fixture['status'], array( MatchRepository::OPEN, MatchRepository::PROPOSING, MatchRepository::AGREED ), true );
		return array(
			'text' => $upcoming ? __( 'Upcoming', 'cgc' ) : MatchAdmin::status_label( $fixture ),
			'tone' => $upcoming && $next ? 'next' : 'wait',
		);
	}

	/**
	 * A match as a green card: both teams, when it has to be played, and the buttons that fit its state.
	 *
	 * @param array<string, mixed>|null $team    Team or null.
	 * @param array<string, mixed>|null $fixture Match or null.
	 * @param bool                      $large   The big version at the top of the match screen.
	 */
	private static function match_card( ?array $team, ?array $fixture, bool $large = false ): void {
		// phpcs:disable WordPress.Security.EscapeOutput.OutputNotEscaped -- AppShell::icon() and FrontViews::pair() return escaped HTML; $tag is a fixed, escaped string.
		echo '<section class="cgc-next' . ( $large ? ' cgc-next--large' : '' ) . '" aria-labelledby="cgc-next-title" data-cgc-next-match>';
		if ( null === $team || null === $fixture ) {
			echo '<div class="cgc-next__top"><h3 id="cgc-next-title">' . AppShell::icon( 'match', 15 ) . esc_html__( 'Next match', 'cgc' ) . '</h3></div><p class="cgc-next__empty">' . esc_html( null === $team ? __( 'Enter a team to get a match.', 'cgc' ) : __( 'No match to play right now. It appears here when the draw is published or your next round opens.', 'cgc' ) ) . '</p></section>';
			return;
		}
		$mine   = (int) $team['id'];
		$other  = MatchRepository::opponent( $fixture, $mine );
		$name   = MatchRepository::team_name( $other );
		$home   = MatchRepository::home_team( $fixture );
		$code   = FrontViews::short_code( (string) $fixture['code'] );
		$round  = self::round_of( $fixture );
		$status = (string) $fixture['status'];
		$args   = array(
			'cgc_tab'   => 'match',
			'cgc_match' => (string) $fixture['id'],
		);
		$url    = Portal::url( $args );
		$chat   = Portal::url( array( 'cgc_tab' => 'messages' ) + $args );
		$tag    = '<span class="cgc-next__home">' . esc_html__( 'Home', 'cgc' ) . '</span>';

		echo '<div class="cgc-next__top"><h3 id="cgc-next-title">';
		if ( $large ) {
			/* translators: 1: round name, 2: match code. */
			echo esc_html( sprintf( __( '%1$s · Match %2$s', 'cgc' ), $round, $code ) ) . '</h3><a class="cgc-next__link" href="' . esc_url( Portal::url( array( 'cgc_tab' => 'team' ) ) ) . '">' . esc_html__( 'Manage team', 'cgc' );
		} else {
			/* translators: %s: round name. */
			echo AppShell::icon( 'match', 15 ) . esc_html( sprintf( __( 'Next match · %s', 'cgc' ), $round ) ) . '</h3><a class="cgc-next__link" href="' . esc_url( $url ) . '">' . esc_html__( 'Match details', 'cgc' );
		}
		echo ' <span aria-hidden="true">&rarr;</span></a></div>';

		echo '<div class="cgc-next__teams"><div>' . FrontViews::pair( $mine, (string) $team['name'], true ) . '<strong>' . esc_html( (string) $team['name'] ) . '</strong>' . ( $home === $mine ? $tag : '' ) . '</div>';
		echo '<span class="cgc-next__vs">' . esc_html__( 'VS', 'cgc' ) . '</span>';
		echo '<div><strong>' . esc_html( $name ) . '</strong>' . ( $home === $other ? $tag : '' ) . FrontViews::pair( $other, $name, false ) . '</div></div>';
		// phpcs:enable WordPress.Security.EscapeOutput.OutputNotEscaped

		echo '<div class="cgc-next__foot"><div class="cgc-next__facts">';
		if ( ! empty( $fixture['scheduled_at'] ) ) {
			/* translators: %s: date and time. */
			echo '<strong>' . esc_html( sprintf( __( 'Arranged for %s', 'cgc' ), Admin::date( (string) $fixture['scheduled_at'] ) ) ) . '</strong>';
		}
		$deadline = MatchRepository::time( (string) ( $fixture['deadline_at'] ?? '' ) );
		if ( null !== $deadline && MatchRepository::COMPLETED !== $status ) {
			$left = Display::countdown( $deadline->getTimestamp() - Clock::now()->getTimestamp() );
			/* translators: %s: date. */
			echo '<span>' . esc_html( sprintf( __( 'Match must be played by %s', 'cgc' ), self::day( (string) $fixture['deadline_at'] ) ) ) . ' · <span data-cgc-countdown="' . esc_attr( (string) $deadline->getTimestamp() ) . '">' . esc_html( $left['text'] ) . '</span></span>';
		}
		$place = (string) ( $fixture['course_name'] ?? '' );
		/* translators: %s: match code. */
		echo '<span>' . esc_html( sprintf( __( 'Match ID: %s', 'cgc' ), $code ) . ' · ' . ( '' === $place ? __( 'Location not set', 'cgc' ) : $place ) ) . '</span></div>';

		$buttons = array(
			MatchRepository::OPEN      => array( __( 'Arrange match', 'cgc' ), '#cgc-arrange' ),
			MatchRepository::PROPOSING => array( __( 'Agree a date', 'cgc' ), '#cgc-arrange' ),
			MatchRepository::AGREED    => array( __( 'Enter scores', 'cgc' ), '#cgc-result' ),
			MatchRepository::SUSPENDED => array( __( 'Resume match', 'cgc' ), '#cgc-arrange' ),
			MatchRepository::SUBMITTED => array( __( 'Check the result', 'cgc' ), '#cgc-result' ),
		);
		$button  = $buttons[ $status ] ?? array( __( 'See the result', 'cgc' ), '#cgc-result' );
		echo '<div class="cgc-next__buttons"><a class="cgc-btn cgc-btn--white" href="' . esc_url( $url . $button[1] ) . '">' . esc_html( $button[0] ) . '</a>';
		if ( ! $large && in_array( $status, MatchRepository::ARRANGING, true ) ) {
			echo '<a class="cgc-btn cgc-btn--clear" href="' . esc_url( $url . '#cgc-checklist' ) . '">' . esc_html__( 'Pre-match checklist', 'cgc' ) . '</a>';
		}
		echo '<a class="cgc-btn cgc-btn--clear" href="' . esc_url( $chat ) . '">' . esc_html__( 'Match chat', 'cgc' ) . '</a></div></div></section>';
	}

	/**
	 * The team's next match to play: soonest deadline among matches not finished.
	 *
	 * @param int $team_id Team.
	 * @return array<string, mixed>|null
	 */
	public static function next_fixture( int $team_id ): ?array {
		foreach ( MatchRepository::for_team( $team_id ) as $fixture ) {
			if ( MatchRepository::COMPLETED !== (string) $fixture['status'] ) {
				return $fixture;
			}
		}
		return null;
	}

	/**
	 * The match screen: the open match with its checklist, forms and chat, and the opponents at the side.
	 *
	 * @param array<string, mixed>      $team Team.
	 * @param array<string, mixed>|null $next Next match or null.
	 */
	private static function match_screen( array $team, ?array $next ): void {
		$mine    = (int) $team['id'];
		$wanted  = self::wanted_match();
		$fixture = 0 === $wanted ? $next : MatchRepository::get( $wanted );
		$ours    = null !== $fixture && in_array( $mine, array( (int) $fixture['team_a_id'], (int) $fixture['team_b_id'] ), true );
		$fixture = $ours ? MatchRepository::with_names( $fixture ) : null;

		echo '<div class="cgc-side cgc-side--wide"><div class="cgc-col">';
		if ( null !== $fixture || 0 === $wanted ) {
			self::match_card( $team, $fixture, true );
		}
		if ( null !== $fixture && in_array( (string) $fixture['status'], MatchRepository::ARRANGING, true ) ) {
			self::checklist_card( $fixture, $mine );
		}
		if ( null !== $fixture || $wanted > 0 ) {
			// For a match the team is not in, this says so.
			PortalMatches::detail( null === $fixture ? $wanted : (int) $fixture['id'] );
		}
		$matches = MatchRepository::for_team( $mine );
		if ( array() !== $matches ) {
			echo '<section class="cgc-card" id="cgc-matches"><h3 class="cgc-card__title">' . esc_html__( 'Your matches', 'cgc' ) . '</h3>';
			self::match_rows( $matches, $mine, null === $next ? 0 : (int) $next['id'] );
			echo '</section>';
		}
		echo '</div><div class="cgc-col">';
		if ( null !== $fixture ) {
			$other = MatchRepository::opponent( $fixture, $mine );
			self::opponents_card( $other );
			self::locations_card( $team, $other, (string) $fixture['course_name'] );
		}
		echo '</div></div>';
	}

	/**
	 * What still has to happen before the match, ticked off as it is done.
	 *
	 * @param array<string, mixed> $fixture Match with names.
	 * @param int                  $team_id The player's team.
	 */
	private static function checklist_card( array $fixture, int $team_id ): void {
		$verified = true;
		foreach ( array( (int) $fixture['team_a_id'], (int) $fixture['team_b_id'] ) as $id ) {
			foreach ( TeamRepository::members( $id, true ) as $member ) {
				if ( Eligibility::ROLE_RESERVE !== $member['role'] && PlayerRepository::VERIFIED !== $member['verification_status'] ) {
					$verified = false;
				}
			}
		}
		$items = array(
			array( __( 'Agree a date with your opponents', 'cgc' ), ! empty( $fixture['scheduled_at'] ), '#cgc-arrange' ),
			array( __( 'Choose the course', 'cgc' ), ! empty( $fixture['course_id'] ), '#cgc-arrange' ),
			array( __( 'Pick who is playing', 'cgc' ), array() !== ScheduleService::lineup( (int) $fixture['id'], $team_id ), '#cgc-lineup' ),
			array( __( 'Every handicap is verified', 'cgc' ), $verified, '#cgc-opponents' ),
		);
		echo '<section class="cgc-card" id="cgc-checklist"><h3 class="cgc-card__title">' . esc_html__( 'Pre-match checklist', 'cgc' ) . '</h3><p class="cgc-note">' . esc_html__( 'Complete the remaining items before match day.', 'cgc' ) . '</p><ul class="cgc-checklist">';
		foreach ( $items as $item ) {
			echo '<li><a href="' . esc_url( $item[2] ) . '"' . ( $item[1] ? ' data-done="1"' : '' ) . '><span class="cgc-checklist__box">' . ( $item[1] ? AppShell::icon( 'check', 12 ) : '' ) . '</span><span>' . esc_html( $item[0] ) . '</span><span class="cgc-sr"> ' . esc_html( $item[1] ? __( '(done)', 'cgc' ) : __( '(to do)', 'cgc' ) ) . '</span></a></li>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- AppShell::icon() returns escaped HTML.
		}
		echo '</ul></section>';
	}

	/**
	 * Who the player is up against. Names, clubs and handicaps only: the two teams talk in the match chat, so email
	 * addresses and phone numbers (some of them of under-18s) are never shown to the other side.
	 *
	 * @param int $team_id The other team.
	 */
	private static function opponents_card( int $team_id ): void {
		echo '<section class="cgc-card" id="cgc-opponents"><h3 class="cgc-card__title">' . esc_html__( 'Your opponents', 'cgc' ) . '</h3><p class="cgc-warning">' . esc_html__( 'Check that all player details are right before you start the match.', 'cgc' ) . '</p>';
		foreach ( TeamRepository::members( $team_id, true ) as $member ) {
			echo '<div class="cgc-opponent"><p class="cgc-label">' . esc_html( self::place( (string) $member['role'] ) ) . '</p>' . self::person( $member, 'deep' ) . '</div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in person().
		}
		echo '</section>';
	}

	/**
	 * "Player 1", "Player 2" or "Reserve".
	 *
	 * @param string $role Role key.
	 */
	public static function place( string $role ): string {
		$places = array(
			Eligibility::ROLE_CAPTAIN => __( 'Player 1', 'cgc' ),
			Eligibility::ROLE_PLAYER2 => __( 'Player 2', 'cgc' ),
			Eligibility::ROLE_RESERVE => __( 'Reserve', 'cgc' ),
		);
		return $places[ $role ] ?? $role;
	}

	/**
	 * A player with their golf details in grey boxes. Returns safe HTML.
	 *
	 * @param array<string, mixed>  $member Member row.
	 * @param string                $tone   Avatar colours.
	 * @param array<string, string> $extra  More boxes to show first (label => value).
	 */
	public static function person( array $member, string $tone, array $extra = array() ): string {
		$club  = (string) ( $member['home_club_name'] ?? '' );
		$whs   = (string) ( $member['whs_id'] ?? '' );
		$boxes = $extra + array(
			__( 'HCP index', 'cgc' ) => self::index( $member['handicap_index'] ?? null ),
			__( 'Status', 'cgc' )    => ! empty( $member['is_pro'] ) ? __( 'Professional', 'cgc' ) : __( 'Amateur', 'cgc' ),
			__( 'WHS ID', 'cgc' )    => '' === $whs ? '–' : $whs,
			__( 'Handicap', 'cgc' )  => PlayerRepository::VERIFIED === ( $member['verification_status'] ?? '' ) ? __( 'Verified', 'cgc' ) : __( 'Not verified', 'cgc' ),
		);
		$html  = '<div class="cgc-person cgc-person--big">' . FrontViews::avatar( (string) $member['display_name'], 'lg cgc-avatar--' . $tone );
		$html .= '<span class="cgc-people__text"><strong>' . esc_html( (string) $member['display_name'] ) . '</strong><span>' . esc_html( '' === $club ? __( 'No home club given', 'cgc' ) : $club ) . '</span></span>';
		$html .= ( Eligibility::ROLE_CAPTAIN === $member['role'] ? '<span class="cgc-tag">' . esc_html__( 'Captain', 'cgc' ) . '</span>' : '' ) . '</div><dl class="cgc-boxes">';
		foreach ( $boxes as $label => $value ) {
			$html .= '<div><dt>' . esc_html( (string) $label ) . '</dt><dd title="' . esc_attr( $value ) . '">' . esc_html( $value ) . '</dd></div>';
		}
		return $html . '</dl>';
	}

	/**
	 * Where both teams play from, and the course once it is chosen.
	 *
	 * @param array<string, mixed> $team   The player's team.
	 * @param int                  $other  The other team.
	 * @param string               $course Course name, or an empty string.
	 */
	private static function locations_card( array $team, int $other, string $course ): void {
		$rival = TeamRepository::get( $other );
		$rows  = array(
			array( (string) $team['name'], TournamentRepository::location_label( (int) $team['location_id'] ) ),
			array( (string) ( $rival['name'] ?? '' ), TournamentRepository::location_label( (int) ( $rival['location_id'] ?? 0 ) ) ),
			array( __( 'Course for this match', 'cgc' ), $course ),
		);
		echo '<section class="cgc-card"><h3 class="cgc-card__title">' . esc_html__( 'Team locations', 'cgc' ) . '</h3><ul class="cgc-places">';
		foreach ( $rows as $row ) {
			echo '<li>' . AppShell::icon( 'pin', 20 ) . '<span><strong>' . esc_html( '' === $row[1] ? __( 'Not set yet', 'cgc' ) : $row[1] ) . '</strong><span>' . esc_html( $row[0] ) . '</span></span></li>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- AppShell::icon() returns escaped HTML.
		}
		echo '</ul></section>';
	}

	/**
	 * Main draw, 2nd Chance or Group Final bracket of the player's group.
	 *
	 * @param array<string, mixed> $team    Team.
	 * @param string               $bracket main or second_chance.
	 */
	private static function draw_screen( array $team, string $bracket ): void {
		$group_id = (int) ( $team['group_id'] ?? 0 );
		$group    = $group_id > 0 ? BracketQueries::published_group( $group_id ) : null;
		if ( null === $group ) {
			echo AppShell::title( FrontViews::bracket_name( $bracket ), '', false ) . '<div class="cgc-card"><p class="cgc-note" data-cgc-empty>' . esc_html__( 'Your group has no published draw yet.', 'cgc' ) . '</p></div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in AppShell.
			return;
		}
		$has = BracketQueries::brackets( $group_id );
		if ( 'main' === $bracket && isset( $_GET['cgc_bracket'] ) && 'final' === $_GET['cgc_bracket'] && in_array( 'final', $has, true ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only view choice, compared with a fixed word.
			$bracket = 'final';
		}
		$links = array();
		foreach ( $has as $key ) {
			$args = array( 'cgc_tab' => 'second_chance' === $key ? 'second' : 'draw' );
			if ( 'final' === $key ) {
				$args['cgc_bracket'] = 'final';
			}
			$links[] = array(
				'label' => FrontViews::bracket_name( $key ),
				'url'   => Portal::url( $args ),
				'on'    => $key === $bracket,
			);
		}
		$title = FrontViews::bracket_name( $bracket );
		/* translators: 1: group name, 2: number of teams. */
		$under = sprintf( __( '%1$s · %2$d teams · your team is highlighted', 'cgc' ), (string) $group['name'], BracketQueries::standings( $group_id )['teams'] );
		// phpcs:disable WordPress.Security.EscapeOutput.OutputNotEscaped -- AppShell and FrontViews return escaped HTML.
		echo '<div class="cgc-headrow"><div>' . AppShell::title( $title, $under, false ) . '</div><div class="cgc-headrow__end">' . FrontViews::legend( true ) . FrontViews::menu( $title, $links ) . '</div></div>';
		echo FrontViews::bracket( $group_id, $bracket, $title, (int) $team['id'] );
		// phpcs:enable WordPress.Security.EscapeOutput.OutputNotEscaped
	}

	/**
	 * Leaderboards of the Regional Finals and the Grand Final.
	 *
	 * @param int $tournament_id Tournament.
	 * @param int $team_id       The player's team (0 for none).
	 */
	private static function boards( int $tournament_id, int $team_id ): void {
		$events = BracketQueries::events_with_entries( $tournament_id );
		if ( array() === $events ) {
			echo '<section class="cgc-card"><p class="cgc-note" data-cgc-empty>' . esc_html__( 'Leaderboards appear when teams qualify for a Regional Final.', 'cgc' ) . '</p></section>';
		}
		foreach ( $events as $event ) {
			echo '<section class="cgc-card"><h3 class="cgc-card__title">' . esc_html( (string) $event['name'] ) . '</h3>' . FrontViews::leaderboard( $event, $team_id ) . '</section>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in FrontViews.
		}
	}

	/**
	 * Messaging: the chat of one match, with the team's other match chats beside it.
	 *
	 * @param array<string, mixed>      $team Team.
	 * @param array<string, mixed>|null $next Next match or null.
	 */
	private static function messages_screen( array $team, ?array $next ): void {
		$matches = MatchRepository::for_team( (int) $team['id'] );
		if ( array() === $matches ) {
			echo '<section class="cgc-card"><p class="cgc-note" data-cgc-empty>' . esc_html__( 'Each match has a chat with your opponents. It opens when the draw is published.', 'cgc' ) . '</p></section>';
			return;
		}
		$wanted = self::wanted_match();
		$open   = $next ?? $matches[ count( $matches ) - 1 ];
		foreach ( $matches as $fixture ) {
			if ( (int) $fixture['id'] === $wanted ) {
				$open = $fixture;
			}
		}
		// With one match there is nothing to choose between, so the chat takes the whole width.
		$several = count( $matches ) > 1;
		echo '<div class="cgc-messages' . ( $several ? '' : ' cgc-messages--one' ) . '">';
		if ( $several ) {
			self::threads( $team, $matches, (int) $open['id'] );
		}
		/* translators: %s: round name. */
		PortalMatches::chat( $open, get_current_user_id(), sprintf( __( '%s match chat', 'cgc' ), self::round_of( $open ) ), true );
		echo '</div>';
	}

	/**
	 * The list of chats, one for each match, newest first.
	 *
	 * @param array<string, mixed>       $team    Team.
	 * @param list<array<string, mixed>> $matches Matches with names.
	 * @param int                        $open    Match whose chat is open.
	 */
	private static function threads( array $team, array $matches, int $open ): void {
		echo '<section class="cgc-card cgc-threads"><h3 class="cgc-card__title">' . esc_html__( 'Match chats', 'cgc' ) . '</h3><ul data-cgc-threads>';
		foreach ( array_reverse( $matches ) as $fixture ) {
			$messages = ChatService::messages( (int) $fixture['id'], get_current_user_id() );
			$last     = is_array( $messages ) && array() !== $messages ? end( $messages ) : null;
			$opponent = MatchRepository::team_name( MatchRepository::opponent( $fixture, (int) $team['id'] ) );
			$url      = Portal::url(
				array(
					'cgc_tab'   => 'messages',
					'cgc_match' => (string) $fixture['id'],
				)
			);
			echo '<li><a href="' . esc_url( $url ) . '"' . ( (int) $fixture['id'] === $open ? ' aria-current="true"' : '' ) . '>' . FrontViews::avatar( $opponent, 'deep' ) . '<span class="cgc-people__text"><strong>' . esc_html( $opponent ) . '</strong><span>' . esc_html( is_array( $last ) ? mb_substr( (string) $last['author'] . ': ' . (string) $last['body'], 0, 120 ) : __( 'No messages yet', 'cgc' ) ) . '</span></span></a></li>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- FrontViews::avatar() returns escaped HTML.
		}
		echo '</ul></section>';
	}
}
