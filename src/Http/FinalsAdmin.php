<?php
/**
 * Admin screens for the finals: qualification, Regional Finals, Group Finals, the Grand Final and Golden Tickets.
 *
 * @package CGC\Championship
 */

declare(strict_types=1);

namespace CGC\Championship\Http;

use CGC\Championship\Domain\Finals\GrandFinalStandings;
use CGC\Championship\Domain\Finals\Leaderboard;
use CGC\Championship\Infrastructure\CourseRepository;
use CGC\Championship\Infrastructure\FinalsService;
use CGC\Championship\Infrastructure\GoldenTicketService;
use CGC\Championship\Infrastructure\MatchQueries;
use CGC\Championship\Infrastructure\MatchRepository;
use CGC\Championship\Infrastructure\MatchTransaction;
use CGC\Championship\Infrastructure\QualificationService;
use CGC\Championship\Infrastructure\TournamentRepository;
use WP_Error;

/**
 * Built from the shared blueworx-admin-design system. Every action posts to admin-post.php with a nonce and a capability
 * check; the services write the audit entries.
 */
final class FinalsAdmin {

	private const PAGE   = 'cgc-finals';
	private const TICKET = 'cgc-golden-tickets';
	private const CAP    = 'cgc_manage_tournament';

	/**
	 * Hooks the form handlers.
	 */
	public static function register(): void {
		foreach ( array( 'qualify', 'places', 'round', 'scores', 'matchplay', 'close', 'draw', 'cutoff', 'assign', 'respond', 'expire' ) as $action ) {
			add_action( 'admin_post_cgc_finals_' . $action, array( self::class, 'handle_' . $action ) );
		}
	}

	/**
	 * Adds the screens under the CGC menu.
	 *
	 * @param string $menu_slug Slug of the parent menu.
	 */
	public static function add_menu( string $menu_slug ): void {
		Admin::register_screen( (string) add_submenu_page( $menu_slug, __( 'Finals', 'cgc' ), __( 'Finals', 'cgc' ), self::CAP, self::PAGE, array( self::class, 'page' ) ) );
		Admin::register_screen( (string) add_submenu_page( $menu_slug, __( 'Golden Tickets', 'cgc' ), __( 'Golden Tickets', 'cgc' ), self::CAP, self::TICKET, array( self::class, 'page_tickets' ) ) );
	}

	/**
	 * A button-sized form that posts one action.
	 *
	 * @param string               $action Action name after cgc_finals_.
	 * @param array<string, mixed> $fields Hidden fields.
	 * @param string               $label  Button text.
	 * @param string               $classes Button classes.
	 * @param string               $extra  More markup (already escaped) put before the button.
	 */
	private static function form( string $action, array $fields, string $label, string $classes = 'bw-btn bw-btn--secondary bw-btn--sm', string $extra = '' ): void {
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="bw-toolbar"><input type="hidden" name="action" value="cgc_finals_' . esc_attr( $action ) . '">';
		foreach ( $fields as $name => $value ) {
			echo '<input type="hidden" name="' . esc_attr( (string) $name ) . '" value="' . esc_attr( (string) $value ) . '">';
		}
		wp_nonce_field( 'cgc_finals_' . $action, '_cgc_nonce', false );
		echo $extra; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Built by this class from escaped parts.
		echo '<button type="submit" class="' . esc_attr( $classes ) . '">' . esc_html( $label ) . '</button></form>';
	}

	/**
	 * Opens a card.
	 *
	 * @param string $title Title.
	 * @param string $attr  Extra attributes (escaped).
	 */
	private static function card_open( string $title, string $attr = '' ): void {
		echo '<section class="bw-card bw-card--flush" ' . $attr . '><div class="bw-card__head"><div class="bw-card__titles"><h2 class="bw-card__title">' . esc_html( $title ) . '</h2></div></div><div class="bw-card__body">'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Attributes are built by this class.
	}

	/**
	 * Closes a card.
	 */
	private static function card_close(): void {
		echo '</div></section>';
	}

	/**
	 * A badge for a route.
	 *
	 * @param string $route Route.
	 */
	private static function route_badge( string $route ): string {
		$labels  = array(
			'main'          => __( 'Main winner', 'cgc' ),
			'second_chance' => __( '2nd Chance winner', 'cgc' ),
			'golden_ticket' => __( 'Golden Ticket', 'cgc' ),
			'group_final'   => __( 'Group Final winner', 'cgc' ),
		);
		$classes = array(
			'main'          => 'bw-badge--success',
			'second_chance' => 'bw-badge--accent',
			'golden_ticket' => 'bw-badge--warning',
			'group_final'   => 'bw-badge--neutral',
		);
		return '<span class="bw-badge ' . esc_attr( $classes[ $route ] ?? 'bw-badge--neutral' ) . '">' . esc_html( $labels[ $route ] ?? $route ) . '</span>';
	}

	/**
	 * The Finals screen.
	 */
	public static function page(): void {
		self::check();
		$tournament = Admin::tournament_id();
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Read-only view of a score card.
		$round = isset( $_GET['round'] ) ? absint( $_GET['round'] ) : 0;
		$team  = isset( $_GET['team'] ) ? absint( $_GET['team'] ) : 0;
		// phpcs:enable
		Admin::open( __( 'Finals', 'cgc' ), __( 'Who qualifies from each group, the Regional Finals, the Rest of World Group Finals and the Grand Final in Vilamoura.', 'cgc' ) );
		Admin::tournament_picker( self::PAGE, $tournament );
		if ( $round > 0 && $team > 0 ) {
			self::score_card( $tournament, $round, $team );
			Admin::close();
			return;
		}
		self::qualification_card( $tournament );
		self::group_finals_card( $tournament );
		foreach ( FinalsService::events( $tournament ) as $event ) {
			self::event_card( $event );
		}
		Admin::close();
	}

	/**
	 * Who each group sent on.
	 *
	 * @param int $tournament Tournament.
	 */
	private static function qualification_card( int $tournament ): void {
		$rows = QualificationService::overview( $tournament );
		self::card_open( __( 'Qualification', 'cgc' ), 'data-cgc-qualification' );
		echo '<p class="bw-field__help">' . esc_html__( 'A UK or Europe group sends its Main winner and its 2nd Chance winner to its region\'s Regional Final. A Rest of World group sends them to a Group Final, and the winner goes to the Grand Final. It happens by itself when the last match is played; the button works it out again.', 'cgc' ) . '</p>';
		if ( array() === $rows ) {
			Admin::empty_state( __( 'No published groups yet', 'cgc' ), __( 'Groups appear here once their draw is published.', 'cgc' ) );
		} else {
			echo '<div class="bw-tablescroll"><table class="bw-table"><thead><tr><th>' . esc_html__( 'Group', 'cgc' ) . '</th><th>' . esc_html__( 'Main winner', 'cgc' ) . '</th><th>' . esc_html__( '2nd Chance winner', 'cgc' ) . '</th><th>' . esc_html__( 'Goes to', 'cgc' ) . '</th><th></th></tr></thead><tbody>';
			foreach ( $rows as $row ) {
				$dest = 'regional_final' === $row['destination'] ? __( 'Regional Final', 'cgc' ) : ( 'group_final' === $row['destination'] ? __( 'Group Final', 'cgc' ) : __( 'Set the group\'s region', 'cgc' ) );
				echo '<tr data-group="' . esc_attr( (string) $row['id'] ) . '"><td><strong>' . esc_html( $row['name'] ) . '</strong><span class="bw-table__sub">' . esc_html( $row['region'] ) . '</span></td>';
				echo '<td>' . ( '' === $row['main'] ? '<span class="bw-badge bw-badge--neutral">' . esc_html__( 'Not decided', 'cgc' ) . '</span>' : esc_html( $row['main'] ) ) . '</td>';
				echo '<td>' . ( '' === $row['second'] ? '<span class="bw-badge bw-badge--neutral">' . esc_html__( 'Not decided', 'cgc' ) . '</span>' : esc_html( $row['second'] ) ) . '</td>';
				echo '<td>' . esc_html( $dest ) . ' <span class="bw-table__sub">' . esc_html(
					sprintf(
						/* translators: %d: number of teams. */
						_n( '%d team sent', '%d teams sent', (int) $row['sent'], 'cgc' ),
						(int) $row['sent']
					)
				) . '</span></td><td>';
				self::form( 'qualify', array( 'group_id' => $row['id'] ), __( 'Work out again', 'cgc' ) );
				echo '</td></tr>';
			}
			echo '</tbody></table></div>';
		}
		self::card_close();
	}

	/**
	 * The Rest of World Group Finals.
	 *
	 * @param int $tournament Tournament.
	 */
	private static function group_finals_card( int $tournament ): void {
		$rows = array_filter( MatchQueries::for_admin( 500 ), static fn( array $m ): bool => 'final' === (string) $m['bracket'] );
		if ( array() === $rows ) {
			return;
		}
		self::card_open( __( 'Rest of World Group Finals', 'cgc' ), 'data-cgc-group-finals' );
		echo '<p class="bw-field__help">' . esc_html__( 'The Main winner is at home against the 2nd Chance winner. They play it like any other match, between 28 September and 20 October; the winner goes to the Grand Final.', 'cgc' ) . '</p>';
		echo '<div class="bw-tablescroll"><table class="bw-table"><thead><tr><th>' . esc_html__( 'Match', 'cgc' ) . '</th><th>' . esc_html__( 'Status', 'cgc' ) . '</th><th>' . esc_html__( 'Winner', 'cgc' ) . '</th></tr></thead><tbody>';
		foreach ( $rows as $row ) {
			echo '<tr data-group-final="' . esc_attr( (string) $row['id'] ) . '"><td><strong>' . esc_html( (string) $row['code'] ) . '</strong><span class="bw-table__sub">' . esc_html( (string) $row['team_a_name'] . ' (home) v ' . (string) $row['team_b_name'] ) . '</span></td><td>' . esc_html( (string) $row['status'] ) . '</td><td>' . esc_html( empty( $row['winner_team_id'] ) ? '' : MatchRepository::team_name( (int) $row['winner_team_id'] ) ) . '</td></tr>';
		}
		echo '</tbody></table></div>';
		self::card_close();
		unset( $tournament );
	}

	/**
	 * One event: settings, rounds, leaderboard and closing.
	 *
	 * @param array<string, mixed> $event Event row.
	 */
	private static function event_card( array $event ): void {
		$id       = (int) $event['id'];
		$regional = FinalsService::REGIONAL === (string) $event['kind'];
		$open     = FinalsService::OPEN === (string) $event['status'];
		self::card_open( (string) $event['name'], 'data-cgc-event="' . esc_attr( (string) $id ) . '"' );
		$meta = array();
		if ( '' !== (string) ( $event['venue_name'] ?? '' ) ) {
			$meta[] = (string) $event['venue_name'];
		}
		if ( ! empty( $event['event_date'] ) ) {
			$meta[] = (string) $event['event_date'];
		}
		echo '<p>' . ( $open ? '<span class="bw-badge bw-badge--warning">' . esc_html__( 'Open', 'cgc' ) . '</span>' : '<span class="bw-badge bw-badge--success">' . esc_html__( 'Finished', 'cgc' ) . '</span>' ) . ' ' . esc_html( implode( ' · ', $meta ) ) . '</p>';
		if ( $regional ) {
			$places = FinalsService::places( $event );
			echo '<p class="bw-field__help">' . esc_html(
				sprintf(
					/* translators: %d: number of teams. */
					_n( 'One round of four-ball Stableford. The top %d team goes to the Grand Final.', 'One round of four-ball Stableford. The top %d teams go to the Grand Final.', $places, 'cgc' ),
					$places
				)
			) . ' ' . esc_html__( 'Ties: points, then the last 9, 6, 3 and 1 holes, then the lower combined index, then a recorded random draw. 2nd Chance teams play one stroke fewer.', 'cgc' ) . '</p>';
			if ( $open && ! empty( $event['region_id'] ) ) {
				self::form(
					'places',
					array( 'region_id' => $event['region_id'] ),
					__( 'Save places', 'cgc' ),
					'bw-btn bw-btn--secondary bw-btn--sm',
					'<label class="bw-field__label" for="cgc-places-' . esc_attr( (string) $id ) . '">' . esc_html__( 'Grand Final places', 'cgc' ) . '</label> <input type="number" class="bw-input bw-input--sm" id="cgc-places-' . esc_attr( (string) $id ) . '" name="places" min="1" max="16" value="' . esc_attr( (string) $places ) . '"> '
				);
			}
		} else {
			echo '<p class="bw-field__help">' . esc_html__( 'Three rounds, each with its own format (CGC has not published them), feeding one leaderboard. Penalties from the Regional Finals no longer apply here.', 'cgc' ) . '</p>';
		}

		self::rounds_table( $event, $open );
		$board = FinalsService::leaderboard( $id );
		if ( is_wp_error( $board ) ) {
			echo '<p>' . esc_html( $board->get_error_message() ) . '</p>';
			self::card_close();
			return;
		}
		self::leaderboard_table( $event, $board, $open );
		if ( $open && array() !== $board['rows'] ) {
			if ( ! $board['complete'] ) {
				echo '<p class="bw-field__help" data-cgc-missing>' . esc_html__( 'Missing: ', 'cgc' ) . esc_html( implode( '; ', array_slice( $board['missing'], 0, 6 ) ) ) . '</p>';
			}
			self::form( 'close', array( 'event_id' => $id ), $regional ? __( 'Close and send the top teams to the Grand Final', 'cgc' ) : __( 'Close the Grand Final', 'cgc' ), 'bw-btn bw-btn--primary' );
		}
		self::card_close();
	}

	/**
	 * The rounds of an event, each with its settings form.
	 *
	 * @param array<string, mixed> $event Event row.
	 * @param bool                 $open  Whether the event is open.
	 */
	private static function rounds_table( array $event, bool $open ): void {
		$courses  = CourseRepository::list_courses( 1, 1, 200 );
		$labels   = array(
			GrandFinalStandings::STABLEFORD => __( 'Four-ball Stableford', 'cgc' ),
			GrandFinalStandings::MATCHPLAY  => __( 'Matchplay final (top two)', 'cgc' ),
		);
		$regional = FinalsService::REGIONAL === (string) $event['kind'];
		echo '<div class="bw-tablescroll"><table class="bw-table"><thead><tr><th>' . esc_html__( 'Round', 'cgc' ) . '</th><th>' . esc_html__( 'Format', 'cgc' ) . '</th><th>' . esc_html__( 'Course', 'cgc' ) . '</th><th>' . esc_html__( 'Date', 'cgc' ) . '</th><th></th></tr></thead><tbody>';
		foreach ( FinalsService::rounds( (int) $event['id'] ) as $round ) {
			$rid = (int) $round['id'];
			echo '<tr data-round="' . esc_attr( (string) $rid ) . '"><td>' . esc_html( (string) $round['round_no'] ) . '</td>';
			if ( ! $open ) {
				echo '<td>' . esc_html( $labels[ (string) $round['format'] ] ?? (string) $round['format'] ) . '</td><td>' . esc_html( self::course_name( $courses, (int) $round['course_id'] ) ) . '</td><td>' . esc_html( (string) $round['play_date'] ) . '</td><td></td></tr>';
				continue;
			}
			echo '<td colspan="4"><form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="bw-toolbar"><input type="hidden" name="action" value="cgc_finals_round"><input type="hidden" name="round_id" value="' . esc_attr( (string) $rid ) . '">';
			wp_nonce_field( 'cgc_finals_round', '_cgc_nonce', false );
			echo '<label class="screen-reader-text" for="cgc-fmt-' . esc_attr( (string) $rid ) . '">' . esc_html__( 'Format', 'cgc' ) . '</label><span class="bw-select"><select id="cgc-fmt-' . esc_attr( (string) $rid ) . '" class="bw-select__el" name="format">';
			foreach ( $labels as $key => $label ) {
				if ( $regional && GrandFinalStandings::STABLEFORD !== $key ) {
					continue;
				}
				echo '<option value="' . esc_attr( $key ) . '"' . selected( (string) $round['format'], $key, false ) . '>' . esc_html( $label ) . '</option>';
			}
			echo '</select></span> <label class="screen-reader-text" for="cgc-course-' . esc_attr( (string) $rid ) . '">' . esc_html__( 'Course', 'cgc' ) . '</label><span class="bw-select"><select id="cgc-course-' . esc_attr( (string) $rid ) . '" class="bw-select__el" name="course_id"><option value="0">' . esc_html__( 'No course yet', 'cgc' ) . '</option>';
			foreach ( $courses as $course ) {
				echo '<option value="' . esc_attr( (string) $course['id'] ) . '"' . selected( (int) $round['course_id'], (int) $course['id'], false ) . '>' . esc_html( (string) $course['name'] ) . '</option>';
			}
			echo '</select></span> <label class="screen-reader-text" for="cgc-date-' . esc_attr( (string) $rid ) . '">' . esc_html__( 'Date', 'cgc' ) . '</label><input type="date" class="bw-input bw-input--sm" id="cgc-date-' . esc_attr( (string) $rid ) . '" name="play_date" value="' . esc_attr( (string) $round['play_date'] ) . '"> <button type="submit" class="bw-btn bw-btn--secondary bw-btn--sm">' . esc_html__( 'Save round', 'cgc' ) . '</button></form></td></tr>';
		}
		echo '</tbody></table></div>';
	}

	/**
	 * A course's name from the list.
	 *
	 * @param list<array<string, mixed>> $courses Courses.
	 * @param int                        $id      Course id.
	 */
	private static function course_name( array $courses, int $id ): string {
		foreach ( $courses as $course ) {
			if ( (int) $course['id'] === $id ) {
				return (string) $course['name'];
			}
		}
		return '';
	}

	/**
	 * The leaderboard of an event with the score links.
	 *
	 * @param array<string, mixed> $event Event row.
	 * @param array<string, mixed> $board From FinalsService::leaderboard().
	 * @param bool                 $open  Whether the event is open.
	 */
	private static function leaderboard_table( array $event, array $board, bool $open ): void {
		if ( array() === $board['rows'] ) {
			Admin::empty_state( __( 'No teams yet', 'cgc' ), __( 'Teams appear here when their group finishes.', 'cgc' ) );
			return;
		}
		$rounds = FinalsService::rounds( (int) $event['id'] );
		$how    = array(
			'countback_9'         => __( 'countback, last 9', 'cgc' ),
			'countback_6'         => __( 'countback, last 6', 'cgc' ),
			'countback_3'         => __( 'countback, last 3', 'cgc' ),
			'countback_1'         => __( 'countback, last hole', 'cgc' ),
			Leaderboard::BY_INDEX => __( 'lower combined index', 'cgc' ),
			Leaderboard::BY_DRAW  => __( 'random draw', 'cgc' ),
			'matchplay'           => __( 'matchplay', 'cgc' ),
		);
		echo '<div class="bw-tablescroll"><table class="bw-table" data-cgc-leaderboard><thead><tr><th>#</th><th>' . esc_html__( 'Team', 'cgc' ) . '</th><th>' . esc_html__( 'Route', 'cgc' ) . '</th>';
		foreach ( $rounds as $round ) {
			echo '<th>' . esc_html(
				sprintf(
					/* translators: %d: round number. */
					__( 'R%d', 'cgc' ),
					(int) $round['round_no']
				)
			) . '</th>';
		}
		echo '<th>' . esc_html__( 'Total', 'cgc' ) . '</th><th>' . esc_html__( 'Decided by', 'cgc' ) . '</th><th></th></tr></thead><tbody>';
		foreach ( $board['rows'] as $row ) {
			echo '<tr data-team="' . esc_attr( (string) $row['team_id'] ) . '"><td>' . esc_html( (string) $row['rank'] ) . '</td><td><strong>' . esc_html( (string) $row['name'] ) . '</strong>';
			if ( ! empty( $row['penalty'] ) ) {
				echo ' <span class="bw-badge bw-badge--warning">' . esc_html__( 'One stroke fewer', 'cgc' ) . '</span>';
			}
			if ( '' !== (string) $row['matchplay'] ) {
				echo ' <span class="bw-badge bw-badge--accent">' . esc_html( 'won' === $row['matchplay'] ? __( 'Won the final', 'cgc' ) : __( 'Lost the final', 'cgc' ) ) . '</span>';
			}
			echo '</td><td>' . self::route_badge( (string) $row['route'] ) . '</td>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in route_badge().
			foreach ( $rounds as $round ) {
				$points = $row['rounds'][ (int) $round['round_no'] ] ?? null;
				echo '<td>' . ( null === $points ? '&ndash;' : esc_html( (string) $points ) ) . '</td>';
			}
			echo '<td><strong>' . esc_html( (string) $row['points'] ) . '</strong></td><td>' . esc_html( $how[ (string) $row['decided_by'] ] ?? '' ) . '</td><td>';
			if ( $open ) {
				foreach ( $rounds as $round ) {
					if ( GrandFinalStandings::STABLEFORD === (string) $round['format'] ) {
						$url = add_query_arg(
							array(
								'page'  => self::PAGE,
								'round' => (int) $round['id'],
								'team'  => (int) $row['team_id'],
							),
							admin_url( 'admin.php' )
						);
						echo '<a class="bw-btn bw-btn--secondary bw-btn--sm" href="' . esc_url( $url ) . '">' . esc_html(
							sprintf(
								/* translators: %d: round number. */
								__( 'Scores R%d', 'cgc' ),
								(int) $round['round_no']
							)
						) . '</a> ';
					}
				}
			}
			echo '</td></tr>';
		}
		echo '</tbody></table></div>';
		if ( $board['needs_draw'] ) {
			echo '<p class="bw-field__help">' . esc_html__( 'Two or more teams are still level after every step, so a random draw splits them. Its seed is stored when you close the event.', 'cgc' ) . '</p>';
		}
		if ( $open ) {
			foreach ( $rounds as $round ) {
				if ( GrandFinalStandings::MATCHPLAY === (string) $round['format'] ) {
					self::matchplay_form( $event, $round );
				}
			}
		}
	}

	/**
	 * The winner of a matchplay round.
	 *
	 * @param array<string, mixed> $event Event row.
	 * @param array<string, mixed> $round Round row.
	 */
	private static function matchplay_form( array $event, array $round ): void {
		$ids   = FinalsService::finalists( $event, $round );
		$extra = '<span class="bw-select"><select class="bw-select__el" name="winner" aria-label="' . esc_attr__( 'Winner', 'cgc' ) . '">';
		foreach ( $ids as $team ) {
			$extra .= '<option value="' . esc_attr( (string) $team ) . '"' . selected( (int) $round['winner_team_id'], $team, false ) . '>' . esc_html( MatchRepository::team_name( $team ) ) . '</option>';
		}
		$extra .= '</select></span> <input type="text" class="bw-input bw-input--sm" name="margin" maxlength="40" placeholder="' . esc_attr__( 'Margin, such as 3&2', 'cgc' ) . '" aria-label="' . esc_attr__( 'Margin', 'cgc' ) . '"> ';
		echo '<p><strong>' . esc_html(
			sprintf(
				/* translators: %d: round number. */
				__( 'Round %d: matchplay between the top two', 'cgc' ),
				(int) $round['round_no']
			)
		) . '</strong></p>';
		if ( 2 === count( $ids ) ) {
			self::form( 'matchplay', array( 'round_id' => $round['id'] ), __( 'Record the winner', 'cgc' ), 'bw-btn bw-btn--secondary bw-btn--sm', $extra );
		}
	}

	/**
	 * The score card form for one team in one round.
	 *
	 * @param int $tournament Tournament.
	 * @param int $round_id   Round.
	 * @param int $team_id    Team.
	 */
	private static function score_card( int $tournament, int $round_id, int $team_id ): void {
		$round = FinalsService::round( $round_id );
		$event = null === $round ? null : FinalsService::event( (int) $round['event_id'] );
		$entry = null === $round ? null : FinalsService::entry_of( (int) $round['event_id'], $team_id );
		$back  = add_query_arg(
			array(
				'page'       => self::PAGE,
				'tournament' => $tournament,
			),
			admin_url( 'admin.php' )
		);
		if ( null === $round || null === $event || null === $entry ) {
			Admin::empty_state( __( 'Nothing to score', 'cgc' ), __( 'That team is not in that round.', 'cgc' ) );
			echo '<p><a class="bw-btn bw-btn--secondary" href="' . esc_url( $back ) . '">' . esc_html__( 'Back to the finals', 'cgc' ) . '</a></p>';
			return;
		}
		self::card_open( MatchRepository::team_name( $team_id ) . ' · ' . $event['name'] . ' · ' . sprintf( /* translators: %d: round number. */ __( 'Round %d', 'cgc' ), (int) $round['round_no'] ), 'data-cgc-score-card' );
		$players = FinalsService::playing_handicaps( $round, $entry );
		if ( is_wp_error( $players ) ) {
			echo '<div class="bw-notice bw-notice--warning" role="status"><i class="bw-icon bw-notice__icon" data-lucide="triangle-alert"></i><div class="bw-notice__body"><p class="bw-notice__text">' . esc_html( $players->get_error_message() ) . '</p></div></div>';
			echo '<p><a class="bw-btn bw-btn--secondary" href="' . esc_url( $back ) . '">' . esc_html__( 'Back to the finals', 'cgc' ) . '</a></p>';
			self::card_close();
			return;
		}
		$known = FinalsService::saved_gross( $round_id, $team_id );
		echo '<p class="bw-field__help">' . esc_html__( 'Enter each player\'s gross score on every hole. Leave a hole blank for a pick-up. The strokes below include the 2nd Chance penalty where it applies.', 'cgc' ) . '</p>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="cgc_finals_scores"><input type="hidden" name="round_id" value="' . esc_attr( (string) $round_id ) . '"><input type="hidden" name="team_id" value="' . esc_attr( (string) $team_id ) . '"><input type="hidden" name="tournament" value="' . esc_attr( (string) $tournament ) . '">';
		wp_nonce_field( 'cgc_finals_scores', '_cgc_nonce', false );
		echo '<div class="bw-tablescroll"><table class="bw-table"><thead><tr><th>' . esc_html__( 'Player', 'cgc' ) . '</th><th>' . esc_html__( 'Strokes', 'cgc' ) . '</th>';
		for ( $hole = 1; $hole <= 18; $hole++ ) {
			echo '<th>' . esc_html( (string) $hole ) . '</th>';
		}
		echo '</tr></thead><tbody>';
		foreach ( $players as $player ) {
			$pid = (int) $player['player_id'];
			echo '<tr data-player="' . esc_attr( (string) $pid ) . '"><td>' . esc_html( $player['name'] ) . '</td><td>' . esc_html( (string) $player['strokes'] ) . ( $player['penalty'] > 0 ? ' <span class="bw-badge bw-badge--warning">-' . esc_html( (string) $player['penalty'] ) . '</span>' : '' ) . '</td>';
			for ( $hole = 1; $hole <= 18; $hole++ ) {
				$value = $known[ $pid ][ $hole ] ?? '';
				echo '<td><input type="number" class="bw-input bw-input--sm" name="gross[' . esc_attr( (string) $pid ) . '][' . esc_attr( (string) $hole ) . ']" min="1" max="20" value="' . esc_attr( (string) $value ) . '" aria-label="' . esc_attr( $player['name'] . ' ' . sprintf( /* translators: %d: hole number. */ __( 'hole %d', 'cgc' ), $hole ) ) . '"></td>';
			}
			echo '</tr>';
		}
		echo '</tbody></table></div><p><button type="submit" class="bw-btn bw-btn--primary">' . esc_html__( 'Save the scores', 'cgc' ) . '</button> <a class="bw-btn bw-btn--secondary" href="' . esc_url( $back ) . '">' . esc_html__( 'Back to the finals', 'cgc' ) . '</a></p></form>';
		self::card_close();
	}

	/**
	 * The Golden Tickets screen.
	 */
	public static function page_tickets(): void {
		self::check();
		$tournament = Admin::tournament_id();
		Admin::open( __( 'Golden Tickets', 'cgc' ), __( 'Four tickets drawn from UK, Ireland and Europe teams that paid before the cut-off. Each is a direct entry to a Regional Final chosen by you.', 'cgc' ) );
		Admin::tournament_picker( self::TICKET, $tournament );
		$draw     = GoldenTicketService::draw_for( $tournament );
		$cutoff   = GoldenTicketService::cutoff( $tournament );
		$eligible = GoldenTicketService::eligible( $tournament );

		self::card_open( __( 'The draw', 'cgc' ), 'data-cgc-draw' );
		echo '<p>' . esc_html(
			sprintf(
				/* translators: 1: number of teams, 2: cut-off time. */
				_n( '%1$d team is eligible (paid before %2$s).', '%1$d teams are eligible (paid before %2$s).', count( $eligible ), 'cgc' ),
				count( $eligible ),
				Admin::date_long( $cutoff )
			)
		) . '</p>';
		if ( null === $draw ) {
			self::form(
				'cutoff',
				array( 'tournament' => $tournament ),
				__( 'Save the cut-off', 'cgc' ),
				'bw-btn bw-btn--secondary bw-btn--sm',
				'<label class="bw-field__label" for="cgc-cutoff">' . esc_html__( 'Last day to pay', 'cgc' ) . '</label> <input type="date" class="bw-input bw-input--sm" id="cgc-cutoff" name="cutoff" value="' . esc_attr( wp_date( 'Y-m-d', (int) strtotime( $cutoff . ' UTC' ) ) ) . '"> '
			);
			self::form(
				'draw',
				array( 'tournament' => $tournament ),
				__( 'Draw the four tickets', 'cgc' ),
				'bw-btn bw-btn--primary',
				'<label class="bw-field__label" for="cgc-seed">' . esc_html__( 'Seed (leave blank for a random one)', 'cgc' ) . '</label> <input type="text" class="bw-input bw-input--sm" id="cgc-seed" name="seed" maxlength="100"> '
			);
		} else {
			echo '<p>' . esc_html(
				sprintf(
					/* translators: 1: seed, 2: number of teams, 3: time. */
					__( 'Drawn with seed %1$s from %2$d teams on %3$s. The same seed gives the same draw.', 'cgc' ),
					(string) $draw['rng_seed'],
					(int) $draw['eligible_count'],
					Admin::date_long( (string) $draw['drawn_at'] )
				)
			) . '</p>';
			self::form( 'expire', array( 'tournament' => $tournament ), __( 'Check for expired tickets now', 'cgc' ) );
		}
		self::card_close();

		$tickets = GoldenTicketService::tickets( $tournament );
		if ( array() === $tickets ) {
			Admin::close();
			return;
		}
		$events = array_filter( FinalsService::events( $tournament ), static fn( array $e ): bool => FinalsService::REGIONAL === (string) $e['kind'] && FinalsService::OPEN === (string) $e['status'] );
		self::card_open( __( 'Tickets', 'cgc' ), 'data-cgc-tickets' );
		echo '<div class="bw-tablescroll"><table class="bw-table"><thead><tr><th>' . esc_html__( 'Team', 'cgc' ) . '</th><th>' . esc_html__( 'Status', 'cgc' ) . '</th><th>' . esc_html__( 'Answer by', 'cgc' ) . '</th><th>' . esc_html__( 'Regional Final', 'cgc' ) . '</th><th></th></tr></thead><tbody>';
		$classes = array(
			'offered'  => 'bw-badge--warning',
			'accepted' => 'bw-badge--success',
			'declined' => 'bw-badge--danger',
			'expired'  => 'bw-badge--neutral',
		);
		foreach ( $tickets as $ticket ) {
			$tid    = (int) $ticket['id'];
			$status = (string) $ticket['status'];
			echo '<tr data-ticket="' . esc_attr( (string) $tid ) . '"><td><strong>' . esc_html( (string) $ticket['team_name'] ) . '</strong>' . ( empty( $ticket['replaces_id'] ) ? '' : '<span class="bw-table__sub">' . esc_html__( 'Reassigned ticket', 'cgc' ) . '</span>' ) . '</td>';
			echo '<td><span class="bw-badge ' . esc_attr( $classes[ $status ] ?? 'bw-badge--neutral' ) . '">' . esc_html( ucfirst( $status ) ) . '</span></td><td>' . esc_html( Admin::date( (string) $ticket['respond_by'] ) ) . '</td><td>';
			if ( in_array( $status, array( 'offered', 'accepted' ), true ) ) {
				$extra = '<label class="screen-reader-text" for="cgc-ev-' . esc_attr( (string) $tid ) . '">' . esc_html__( 'Regional Final', 'cgc' ) . '</label><span class="bw-select"><select id="cgc-ev-' . esc_attr( (string) $tid ) . '" class="bw-select__el" name="event_id">';
				foreach ( $events as $event ) {
					$extra .= '<option value="' . esc_attr( (string) $event['id'] ) . '"' . selected( (int) $ticket['event_id'], (int) $event['id'], false ) . '>' . esc_html( (string) $event['name'] ) . '</option>';
				}
				$extra .= '</select></span> ';
				self::form(
					'assign',
					array(
						'ticket_id'  => $tid,
						'tournament' => $tournament,
					),
					__( 'Assign', 'cgc' ),
					'bw-btn bw-btn--secondary bw-btn--sm',
					$extra
				);
			} else {
				echo esc_html( (string) $ticket['event_name'] );
			}
			echo '</td><td>';
			if ( 'offered' === $status ) {
				echo '<div class="bw-toolbar">';
				self::form(
					'respond',
					array(
						'ticket_id'  => $tid,
						'answer'     => 'accept',
						'tournament' => $tournament,
					),
					__( 'Team accepts', 'cgc' ),
					'bw-btn bw-btn--primary bw-btn--sm'
				);
				self::form(
					'respond',
					array(
						'ticket_id'  => $tid,
						'answer'     => 'decline',
						'tournament' => $tournament,
					),
					__( 'Team declines', 'cgc' )
				);
				echo '</div>';
			}
			echo '</td></tr>';
		}
		echo '</tbody></table></div>';
		echo '<p class="bw-field__help">' . esc_html__( 'A Regional Final must exist before a ticket can be assigned to it: it is made when the first group of its region finishes. A ticket nobody answers by the date expires and goes to the next team in the draw. A team that qualifies by playing keeps that route; its ticket stays as a backup and is not passed down.', 'cgc' ) . '</p>';
		self::card_close();
		Admin::close();
		unset( $tournament );
	}

	/**
	 * Stops anyone without the capability.
	 */
	private static function check(): void {
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( esc_html__( 'You do not have permission to see this page.', 'cgc' ), '', array( 'response' => 403 ) );
		}
	}

	/**
	 * Checks the nonce and the capability of a form post.
	 *
	 * @param string $action Nonce action.
	 */
	private static function guard( string $action ): void {
		check_admin_referer( 'cgc_finals_' . $action, '_cgc_nonce' );
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( esc_html__( 'You do not have permission to do that.', 'cgc' ), '', array( 'response' => 403 ) );
		}
	}

	/**
	 * A posted whole number, 0 when missing.
	 *
	 * @param string $key Field name.
	 */
	private static function post_int( string $key ): int {
		return isset( $_POST[ $key ] ) ? absint( $_POST[ $key ] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Checked in guard().
	}

	/**
	 * A posted text value, cleaned.
	 *
	 * @param string $key Field name.
	 */
	private static function post_text( string $key ): string {
		return isset( $_POST[ $key ] ) ? mb_substr( sanitize_text_field( wp_unslash( (string) $_POST[ $key ] ) ), 0, 200 ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Checked in guard().
	}

	/**
	 * Works out the qualifiers of one group, or all.
	 */
	public static function handle_qualify(): void {
		self::guard( 'qualify' );
		$group = self::post_int( 'group_id' );
		$error = null;
		$count = 0;
		foreach ( 0 === $group ? array_column( QualificationService::overview( Admin::tournament_id() ), 'id' ) : array( $group ) as $id ) {
			$result = QualificationService::evaluate_group_now( (int) $id );
			if ( is_wp_error( $result ) ) {
				$error = $result;
				break;
			}
			++$count;
		}
		Admin::back( self::PAGE, $error ?? true, __( 'Qualifiers worked out.', 'cgc' ) );
	}

	/**
	 * Saves a region's Grand Final places.
	 */
	public static function handle_places(): void {
		self::guard( 'places' );
		Admin::back( self::PAGE, FinalsService::set_places( self::post_int( 'region_id' ), self::post_int( 'places' ), get_current_user_id() ), __( 'Grand Final places saved.', 'cgc' ) );
	}

	/**
	 * Saves a round's format, course and date.
	 */
	public static function handle_round(): void {
		self::guard( 'round' );
		Admin::back( self::PAGE, FinalsService::configure_round( self::post_int( 'round_id' ), self::post_text( 'format' ), self::post_int( 'course_id' ), self::post_text( 'play_date' ) ), __( 'Round saved.', 'cgc' ) );
	}

	/**
	 * Saves a team's scores for a round.
	 */
	public static function handle_scores(): void {
		self::guard( 'scores' );
		$gross = array();
		// Each value is checked as a whole number inside FinalsService::record_scores().
		$posted = isset( $_POST['gross'] ) && is_array( $_POST['gross'] ) ? wp_unslash( $_POST['gross'] ) : array(); // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Nonce checked in guard(); values validated as integers by the service.
		foreach ( $posted as $player => $holes ) {
			foreach ( is_array( $holes ) ? $holes : array() as $hole => $value ) {
				$gross[ absint( $player ) ][ absint( $hole ) ] = is_scalar( $value ) ? sanitize_text_field( (string) $value ) : '';
			}
		}
		$user   = get_current_user_id();
		$result = MatchTransaction::run( 1, static fn(): array|WP_Error => FinalsService::record_scores( self::post_int( 'round_id' ), self::post_int( 'team_id' ), $gross, $user ) );
		Admin::back( self::PAGE, is_wp_error( $result ) ? $result : true, __( 'Scores saved.', 'cgc' ) );
	}

	/**
	 * Records the winner of a matchplay round.
	 */
	public static function handle_matchplay(): void {
		self::guard( 'matchplay' );
		$result = MatchTransaction::run( 1, static fn(): bool|WP_Error => FinalsService::record_matchplay( self::post_int( 'round_id' ), self::post_int( 'winner' ), self::post_text( 'margin' ) ) );
		Admin::back( self::PAGE, is_wp_error( $result ) ? $result : true, __( 'Result recorded.', 'cgc' ) );
	}

	/**
	 * Closes an event.
	 */
	public static function handle_close(): void {
		self::guard( 'close' );
		$result = FinalsService::close_event( self::post_int( 'event_id' ), get_current_user_id() );
		Admin::back( self::PAGE, is_wp_error( $result ) ? $result : true, __( 'Event closed. The top teams are entered in the Grand Final.', 'cgc' ) );
	}

	/**
	 * Runs the Golden Ticket draw.
	 */
	public static function handle_draw(): void {
		self::guard( 'draw' );
		$result = GoldenTicketService::draw( self::post_int( 'tournament' ), self::post_text( 'seed' ), get_current_user_id() );
		Admin::back( self::TICKET, is_wp_error( $result ) ? $result : true, __( 'The four Golden Tickets are drawn.', 'cgc' ) );
	}

	/**
	 * Saves the Golden Ticket cut-off.
	 */
	public static function handle_cutoff(): void {
		self::guard( 'cutoff' );
		Admin::back( self::TICKET, GoldenTicketService::set_cutoff( self::post_int( 'tournament' ), self::post_text( 'cutoff' ) ), __( 'Cut-off saved.', 'cgc' ) );
	}

	/**
	 * Assigns a ticket's Regional Final.
	 */
	public static function handle_assign(): void {
		self::guard( 'assign' );
		Admin::back( self::TICKET, GoldenTicketService::assign( self::post_int( 'ticket_id' ), self::post_int( 'event_id' ) ), __( 'Regional Final assigned.', 'cgc' ) );
	}

	/**
	 * Records a team's answer to a ticket on its behalf.
	 */
	public static function handle_respond(): void {
		self::guard( 'respond' );
		Admin::back( self::TICKET, GoldenTicketService::respond( self::post_int( 'ticket_id' ), 'accept' === self::post_text( 'answer' ) ), __( 'Answer recorded.', 'cgc' ) );
	}

	/**
	 * Expires unanswered tickets now.
	 */
	public static function handle_expire(): void {
		self::guard( 'expire' );
		$count = GoldenTicketService::expire_due();
		Admin::back(
			self::TICKET,
			true,
			sprintf(
				/* translators: %d: number of tickets. */
				_n( '%d ticket expired and was reassigned.', '%d tickets expired and were reassigned.', $count, 'cgc' ),
				$count
			)
		);
	}
}
