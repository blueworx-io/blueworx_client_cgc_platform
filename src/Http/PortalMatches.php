<?php
/**
 * The player portal's match screens: arrange a match, choose the lineup, and chat.
 *
 * @package CGC\Championship
 */

declare(strict_types=1);

namespace CGC\Championship\Http;

use CGC\Championship\Clock;
use CGC\Championship\Infrastructure\ChatService;
use CGC\Championship\Infrastructure\CourseRepository;
use CGC\Championship\Infrastructure\MatchRepository;
use CGC\Championship\Infrastructure\ProposalService;
use CGC\Championship\Infrastructure\ScheduleService;
use CGC\Championship\Infrastructure\TeamRepository;
use CGC\Championship\Infrastructure\TournamentRepository;
use WP_Error;

/**
 * Draws "Your matches" inside the player portal block (on the server) and handles its forms. Every handler
 * checks a nonce and that the person is signed in; the services check that the person is on the right team and
 * that the match is in the right state.
 */
final class PortalMatches {

	private const ACTIONS = array(
		'cgc_match_propose',
		'cgc_match_accept',
		'cgc_match_decline',
		'cgc_match_cancel',
		'cgc_match_suspend',
		'cgc_match_resume',
		'cgc_match_lineup',
		'cgc_chat_post',
		'cgc_chat_flag',
		'cgc_result_submit',
		'cgc_result_confirm',
		'cgc_result_dispute',
	);

	/**
	 * Hooks the handlers, the chat poll and the chat script.
	 */
	public static function register(): void {
		foreach ( self::ACTIONS as $action ) {
			add_action( 'admin_post_' . $action, array( self::class, 'dispatch' ) );
		}
		add_action( 'wp_ajax_cgc_chat_poll', array( self::class, 'poll' ) );
	}

	/**
	 * Runs the handler named by the current admin-post action.
	 */
	public static function dispatch(): void {
		$action = isset( $_POST['action'] ) ? sanitize_key( wp_unslash( (string) $_POST['action'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Checked next, once the action is known.
		if ( ! in_array( $action, self::ACTIONS, true ) ) {
			wp_die( esc_html__( 'Unknown action.', 'cgc' ), '', array( 'response' => 400 ) );
		}
		check_admin_referer( $action, '_cgc_nonce' );
		if ( ! is_user_logged_in() ) {
			self::finish( new WP_Error( 'cgc_signed_out', __( 'Sign in first.', 'cgc' ) ), '', self::int( 'match_id' ) );
		}
		$match_id = self::int( 'match_id' );
		$user_id  = get_current_user_id();
		// While the tournament is suspended nothing about a match changes. Chat stays open so the teams can still talk.
		if ( ! in_array( $action, array( 'cgc_chat_post', 'cgc_chat_flag' ), true ) ) {
			$closed = TournamentRepository::refuse_if_suspended_match( $match_id );
			if ( null !== $closed ) {
				self::finish( $closed, '', $match_id );
			}
		}
		$text = fn( string $key ): string => isset( $_POST[ $key ] ) ? mb_substr( sanitize_textarea_field( wp_unslash( (string) $_POST[ $key ] ) ), 0, 500 ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Checked above.

		switch ( $action ) {
			case 'cgc_match_propose':
				$slots = isset( $_POST['slots'] ) && is_array( $_POST['slots'] ) ? array_map( 'sanitize_text_field', wp_unslash( $_POST['slots'] ) ) : array(); // phpcs:ignore WordPress.Security.NonceVerification.Missing,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Checked above; each value is sanitised by the map.
				$done  = ProposalService::propose( $match_id, $user_id, array_values( $slots ), self::int( 'course_id' ) );
				self::finish( is_wp_error( $done ) ? $done : null, __( 'Dates sent to the other team.', 'cgc' ), $match_id );
				// no break: finish() never returns.
			case 'cgc_match_accept':
				$done = ProposalService::accept( $match_id, $user_id, self::int( 'proposal_id' ), self::int( 'slot' ), self::int( 'course_id' ) );
				self::finish( is_wp_error( $done ) ? $done : null, __( 'Date accepted. The match is arranged.', 'cgc' ), $match_id );
				// no break: finish() never returns.
			case 'cgc_match_decline':
				$done = ProposalService::decline( $match_id, $user_id, self::int( 'proposal_id' ), $text( 'reason' ) );
				self::finish( is_wp_error( $done ) ? $done : null, __( 'Dates declined. Propose your own dates next.', 'cgc' ), $match_id );
				// no break: finish() never returns.
			case 'cgc_match_cancel':
				$done = ScheduleService::cancel( $match_id, $user_id, $text( 'reason' ), ! empty( $_POST['emergency'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Checked above.
				self::finish(
					is_wp_error( $done ) ? $done : null,
					is_wp_error( $done ) || ! $done['late'] ? __( 'The match was cancelled. Propose new dates.', 'cgc' ) : __( 'The match was cancelled with less than 24 hours notice. The organiser has been told and may decide that you forfeit.', 'cgc' ),
					$match_id
				);
				// no break: finish() never returns.
			case 'cgc_match_suspend':
				$done = ScheduleService::suspend( $match_id, $user_id, self::int( 'hole' ), $text( 'score' ) );
				self::finish( is_wp_error( $done ) ? $done : null, __( 'The match is suspended. It resumes from the same hole and score.', 'cgc' ), $match_id );
				// no break: finish() never returns.
			case 'cgc_match_resume':
				$done = ScheduleService::resume( $match_id, $user_id );
				self::finish( is_wp_error( $done ) ? $done : null, __( 'The match is on again.', 'cgc' ), $match_id );
				// no break: finish() never returns.
			case 'cgc_match_lineup':
				$players = isset( $_POST['players'] ) && is_array( $_POST['players'] ) ? array_map( 'absint', wp_unslash( $_POST['players'] ) ) : array(); // phpcs:ignore WordPress.Security.NonceVerification.Missing,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Checked above; absint cleans each value.
				$done    = ScheduleService::set_lineup( $match_id, $user_id, array_values( $players ) );
				self::finish( is_wp_error( $done ) ? $done : null, __( 'Lineup saved.', 'cgc' ), $match_id );
				// no break: finish() never returns.
			case 'cgc_result_submit':
			case 'cgc_result_confirm':
			case 'cgc_result_dispute':
				$done = PortalResults::handle( $action, $match_id, $user_id );
				self::finish( is_wp_error( $done ) ? $done : null, is_wp_error( $done ) ? '' : $done, $match_id );
				// no break: finish() never returns.
			case 'cgc_chat_post':
				$done = ChatService::post( $match_id, $user_id, isset( $_POST['body'] ) ? (string) wp_unslash( $_POST['body'] ) : '' ); // phpcs:ignore WordPress.Security.NonceVerification.Missing,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Checked above; ChatService strips all markup.
				self::finish( is_wp_error( $done ) ? $done : null, __( 'Message sent.', 'cgc' ), $match_id );
				// no break: finish() never returns.
			case 'cgc_chat_flag':
				$done = ChatService::flag( self::int( 'message_id' ), $user_id );
				self::finish( is_wp_error( $done ) ? $done : null, __( 'Message flagged. An organiser will look at it.', 'cgc' ), $match_id );
				// no break: finish() never returns.
		}
	}

	/**
	 * Chat poll (every 30 seconds from the page): returns the HTML of the whole chat as it is now, so a message
	 * an organiser has hidden or a player has flagged changes on screen too, not only new messages.
	 */
	public static function poll(): void {
		check_ajax_referer( 'cgc_chat_poll', 'nonce' );
		$match_id = isset( $_GET['match'] ) ? absint( $_GET['match'] ) : 0;
		$messages = ChatService::messages( $match_id, get_current_user_id() );
		if ( is_wp_error( $messages ) ) {
			wp_send_json_error( array( 'message' => $messages->get_error_message() ), 403 );
		}
		$html = '';
		foreach ( $messages as $message ) {
			$html .= self::message_html( $message, $match_id );
		}
		wp_send_json_success( array( 'html' => $html ) );
	}

	/**
	 * One match: its state, the forms that fit it, the proposal history, and the chat.
	 *
	 * @param int $match_id Match.
	 */
	public static function detail( int $match_id ): void {
		$fixture = MatchRepository::get( $match_id );
		$user    = get_current_user_id();
		if ( null === $fixture || ! ChatService::can_use( $fixture, $user ) ) {
			echo '<p class="cgc-portal__notice cgc-portal__notice--error" role="alert">' . esc_html__( 'You are not on either team in that match.', 'cgc' ) . '</p>';
			return;
		}
		$fixture = MatchRepository::with_names( $fixture );
		$core    = MatchRepository::team_of_user( $fixture, $user, true );
		$member  = MatchRepository::team_of_user( $fixture, $user, false );
		$status  = (string) $fixture['status'];
		echo '<div id="cgc-match" class="cgc-col" data-match="' . esc_attr( (string) $match_id ) . '"><section class="cgc-card" id="cgc-arrange"><div class="cgc-card__head"><h3 class="cgc-card__title">' . esc_html__( 'Match details', 'cgc' ) . '</h3><span class="cgc-pill" data-cgc-status="' . esc_attr( $status ) . '">' . esc_html( MatchAdmin::status_label( $fixture ) ) . '</span></div>';
		echo '<p class="cgc-portal__meta">' . esc_html( (string) $fixture['team_a_name'] . ' v ' . (string) $fixture['team_b_name'] . ' · ' . (string) $fixture['code'] ) . '</p>';
		if ( ! empty( $fixture['scheduled_at'] ) ) {
			echo '<p>' . esc_html(
				/* translators: 1: date and time, 2: course. */
				sprintf( __( 'Played on %1$s at %2$s.', 'cgc' ), Admin::date_long( (string) $fixture['scheduled_at'] ), '' === $fixture['course_name'] ? __( 'a course to be confirmed', 'cgc' ) : (string) $fixture['course_name'] )
			) . '</p>';
		}
		echo '<p class="cgc-portal__help">' . esc_html(
			/* translators: %s: deadline date and time. */
			sprintf( __( 'The match must be played by %s.', 'cgc' ), Admin::date_long( (string) $fixture['deadline_at'] ) )
		) . '</p>';
		if ( $core > 0 && in_array( $status, array( MatchRepository::OPEN, MatchRepository::PROPOSING ), true ) ) {
			self::proposal_forms( $fixture, $core );
		} elseif ( $core > 0 && MatchRepository::AGREED === $status ) {
			self::agreed_forms( $fixture );
		} elseif ( $core > 0 && MatchRepository::SUSPENDED === $status ) {
			self::suspended_view( $fixture );
		}
		if ( $member > 0 ) {
			self::history( $match_id );
		}
		echo '</section>';

		if ( $core > 0 && in_array( $status, MatchRepository::ARRANGING, true ) ) {
			echo '<section class="cgc-card" id="cgc-lineup">';
			self::lineup_form( $fixture, $core );
			echo '</section>';
		}
		if ( $member > 0 ) {
			ob_start();
			PortalResults::render( $fixture, $core );
			$result = (string) ob_get_clean();
			if ( '' !== $result ) {
				echo '<section class="cgc-card" id="cgc-result">' . $result . '</section>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- PortalResults escapes each value it prints.
			}
			self::chat( $fixture, $user, __( 'Match chat', 'cgc' ) );
		}
		echo '</div>';
	}

	/**
	 * The proposal forms: respond to an open proposal, and propose dates.
	 *
	 * @param array<string, mixed> $fixture Match row with names.
	 * @param int                  $team  The signed-in person's team.
	 */
	private static function proposal_forms( array $fixture, int $team ): void {
		$opens = MatchRepository::opens_at( $fixture );
		if ( null !== $opens && $opens > Clock::now() ) {
			echo '<p class="cgc-portal__help" data-cgc-opens>' . esc_html(
				/* translators: %s: when the round opens. */
				sprintf( __( 'You can propose dates from %s, when this round opens. Until then you can use the match chat.', 'cgc' ), Admin::date_long( $opens->format( 'Y-m-d H:i:s' ) ) )
			) . '</p>';
			return;
		}
		$is_home = MatchRepository::home_team( $fixture ) === $team;
		$courses = CourseRepository::list_courses( 1, 1, 200 );
		foreach ( ProposalService::history( (int) $fixture['id'] ) as $proposal ) {
			if ( ProposalService::OPEN !== $proposal['status'] || (int) $proposal['team_id'] === $team ) {
				continue;
			}
			echo '<div class="cgc-portal__notice" data-cgc-open-proposal="' . esc_attr( (string) $proposal['id'] ) . '"><p>' . esc_html(
				/* translators: %s: team name. */
				sprintf( __( '%s proposed these dates:', 'cgc' ), (string) $proposal['team_name'] )
			) . '</p>';
			self::form_open( 'cgc_match_accept', (int) $fixture['id'] );
			echo '<input type="hidden" name="proposal_id" value="' . esc_attr( (string) $proposal['id'] ) . '">';
			foreach ( $proposal['slots'] as $i => $slot ) {
				echo '<p class="cgc-tick"><label><input type="radio" name="slot" value="' . esc_attr( (string) $i ) . '"' . ( 0 === $i ? ' checked' : '' ) . '> ' . esc_html( Admin::date_long( (string) $slot ) ) . '</label></p>';
			}
			if ( empty( $proposal['course_id'] ) ) {
				if ( $is_home ) {
					self::course_select( $courses );
				}
			} else {
				$course = CourseRepository::get_course( (int) $proposal['course_id'] );
				echo '<p class="cgc-portal__help">' . esc_html(
					/* translators: %s: course name. */
					sprintf( __( 'Course: %s', 'cgc' ), (string) ( $course['name'] ?? '' ) )
				) . '</p>';
			}
			echo '<button type="submit" class="cgc-portal__button">' . esc_html__( 'Accept this date', 'cgc' ) . '</button></form>';
			self::form_open( 'cgc_match_decline', (int) $fixture['id'] );
			echo '<input type="hidden" name="proposal_id" value="' . esc_attr( (string) $proposal['id'] ) . '"><label>' . esc_html__( 'Why do these dates not work?', 'cgc' ) . ' <input type="text" name="reason" required maxlength="500"></label> <button type="submit" class="cgc-portal__button cgc-portal__button--secondary">' . esc_html__( 'Decline', 'cgc' ) . '</button></form></div>';
		}

		echo '<h4>' . esc_html__( 'Propose dates', 'cgc' ) . '</h4>';
		echo '<p class="cgc-portal__help">' . esc_html__( 'Propose at least 3 dates, 2 of them on separate weekends (a Saturday or Sunday). If the other team has proposed dates, this counters them.', 'cgc' ) . '</p>';
		self::form_open( 'cgc_match_propose', (int) $fixture['id'], 'cgc-portal__form--grid' );
		for ( $i = 1; $i <= 4; $i++ ) {
			echo '<p><label>' . esc_html(
				/* translators: %d: date number. */
				sprintf( __( 'Date %d', 'cgc' ), $i )
			) . ' <input type="datetime-local" name="slots[]"' . ( $i <= 3 ? ' required' : '' ) . '></label></p>';
		}
		if ( $is_home ) {
			echo '<p class="cgc-portal__help">' . esc_html__( 'You are the home team, so you pick the course.', 'cgc' ) . '</p>';
			self::course_select( $courses );
		}
		echo '<button type="submit" class="cgc-portal__button">' . esc_html__( 'Send dates', 'cgc' ) . '</button></form>';
	}

	/**
	 * A course drop-down.
	 *
	 * @param list<array<string, mixed>> $courses Courses.
	 */
	private static function course_select( array $courses ): void {
		echo '<p><label>' . esc_html__( 'Course', 'cgc' ) . ' <select name="course_id" required><option value="">' . esc_html__( 'Choose a course', 'cgc' ) . '</option>';
		foreach ( $courses as $course ) {
			echo '<option value="' . esc_attr( (string) $course['id'] ) . '">' . esc_html( (string) $course['name'] ) . '</option>';
		}
		echo '</select></label></p>';
	}

	/**
	 * Cancel and suspend forms for an arranged match.
	 *
	 * @param array<string, mixed> $fixture Match row.
	 */
	private static function agreed_forms( array $fixture ): void {
		echo '<h4>' . esc_html__( 'Cancel or suspend', 'cgc' ) . '</h4>';
		echo '<p class="cgc-portal__help">' . esc_html__( 'Cancelling with less than 24 hours notice, without a valid emergency, may forfeit the match. The organiser decides.', 'cgc' ) . '</p>';
		self::form_open( 'cgc_match_cancel', (int) $fixture['id'] );
		echo '<label>' . esc_html__( 'Reason', 'cgc' ) . ' <input type="text" name="reason" required maxlength="500"></label> <span class="cgc-tick"><label><input type="checkbox" name="emergency" value="1"> ' . esc_html__( 'It is an emergency', 'cgc' ) . '</label></span> <button type="submit" class="cgc-portal__button cgc-portal__button--secondary">' . esc_html__( 'Cancel the match date', 'cgc' ) . '</button></form>';
		self::form_open( 'cgc_match_suspend', (int) $fixture['id'] );
		echo '<label>' . esc_html__( 'Hole play stopped on', 'cgc' ) . ' <input type="number" name="hole" min="1" max="18" required></label> <label>' . esc_html__( 'Score at that point', 'cgc' ) . ' <input type="text" name="score" required maxlength="100"></label> <button type="submit" class="cgc-portal__button cgc-portal__button--secondary">' . esc_html__( 'Suspend play', 'cgc' ) . '</button></form>';
	}

	/**
	 * A suspended match: where it stopped, and the resume button.
	 *
	 * @param array<string, mixed> $fixture Match row.
	 */
	private static function suspended_view( array $fixture ): void {
		$last = null;
		foreach ( MatchRepository::events( (int) $fixture['id'], 'suspended' ) as $event ) {
			$last = $event;
		}
		if ( null !== $last ) {
			echo '<p>' . esc_html(
				/* translators: 1: hole, 2: score, 3: resume deadline. */
				sprintf( __( 'Play stopped on hole %1$d (%2$s). Resume from there by %3$s.', 'cgc' ), (int) ( $last['payload']['hole'] ?? 0 ), (string) ( $last['payload']['score'] ?? '' ), Admin::date_long( (string) ( $last['payload']['resume_by'] ?? '' ) ) )
			) . '</p>';
		}
		self::form_open( 'cgc_match_resume', (int) $fixture['id'] );
		echo '<button type="submit" class="cgc-portal__button">' . esc_html__( 'Resume the match', 'cgc' ) . '</button></form>';
	}

	/**
	 * Choose who plays. The captain or the second player must play.
	 *
	 * @param array<string, mixed> $fixture Match row.
	 * @param int                  $team  The signed-in person's team.
	 */
	private static function lineup_form( array $fixture, int $team ): void {
		$chosen = ScheduleService::lineup( (int) $fixture['id'], $team );
		echo '<h3 class="cgc-card__title">' . esc_html__( 'Lineup', 'cgc' ) . '</h3><p class="cgc-portal__help">' . esc_html__( 'The captain or the second player must play every match. Reserves can step in for the other place.', 'cgc' ) . '</p>';
		self::form_open( 'cgc_match_lineup', (int) $fixture['id'] );
		foreach ( TeamRepository::members( $team, true ) as $member ) {
			echo '<p class="cgc-tick"><label><input type="checkbox" name="players[]" value="' . esc_attr( (string) $member['player_id'] ) . '"' . ( in_array( (int) $member['player_id'], $chosen, true ) ? ' checked' : '' ) . '> ' . esc_html( (string) $member['display_name'] ) . ' <span class="cgc-portal__badge">' . esc_html( PortalScreens::place( (string) $member['role'] ) ) . '</span></label></p>';
		}
		echo '<button type="submit" class="cgc-portal__button">' . esc_html__( 'Save lineup', 'cgc' ) . '</button></form>';
	}

	/**
	 * Every proposal, newest last.
	 *
	 * @param int $match_id Match.
	 */
	private static function history( int $match_id ): void {
		$history = ProposalService::history( $match_id );
		if ( array() === $history ) {
			return;
		}
		echo '<h4>' . esc_html__( 'Proposal history', 'cgc' ) . '</h4><ul class="cgc-portal__members" data-cgc-history>';
		foreach ( $history as $proposal ) {
			$dates = implode( ', ', array_map( static fn( $slot ): string => Admin::date_long( (string) $slot ), $proposal['slots'] ) );
			echo '<li>' . esc_html( (string) $proposal['team_name'] ) . ': ' . esc_html( $dates ) . ' <span class="cgc-portal__badge">' . esc_html( (string) $proposal['status'] ) . '</span></li>';
		}
		echo '</ul>';
	}

	/**
	 * The match chat.
	 *
	 * @param array<string, mixed> $fixture   Match row with names.
	 * @param int                  $user      Signed-in user.
	 * @param string               $title     Heading.
	 * @param bool                 $messaging Whether it is on the Messaging screen, so sending comes back there.
	 */
	public static function chat( array $fixture, int $user, string $title, bool $messaging = false ): void {
		$match_id = (int) $fixture['id'];
		$messages = ChatService::messages( $match_id, $user );
		$messages = is_wp_error( $messages ) ? array() : $messages;
		$last     = 0;
		$mine     = MatchRepository::team_of_user( $fixture, $user, false );
		$other    = MatchRepository::opponent( $fixture, $mine );
		// The file's own change time is the version, so a changed script is never served from a browser's old copy.
		wp_enqueue_script( 'cgc-chat', plugins_url( 'assets/cgc-chat.js', CGC_PLUGIN_FILE ), array(), CGC_VERSION . '.' . (string) filemtime( dirname( CGC_PLUGIN_FILE ) . '/assets/cgc-chat.js' ), true );
		echo '<section class="cgc-card cgc-chatcard" id="cgc-chat"><div class="cgc-chatcard__head">' . FrontViews::pair( $other, MatchRepository::team_name( $other ), false ) . '<div><h3 class="cgc-chatcard__title">' . esc_html( $title ) . '</h3><p>' . esc_html( (string) $fixture['team_a_name'] . ' vs ' . (string) $fixture['team_b_name'] . ' · ' . FrontViews::short_code( (string) $fixture['code'] ) ) . '</p></div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- FrontViews::pair() returns escaped HTML.
		if ( $messaging ) {
			echo '<a class="cgc-chip" href="' . esc_url( Portal::url( array( 'cgc_match' => (string) $match_id ) ) . '#cgc-match' ) . '">' . esc_html__( 'Open the match', 'cgc' ) . '</a>';
		}
		echo '</div><div class="cgc-chat" data-cgc-chat data-match="' . esc_attr( (string) $match_id ) . '" data-ajax="' . esc_url( admin_url( 'admin-ajax.php' ) ) . '" data-nonce="' . esc_attr( wp_create_nonce( 'cgc_chat_poll' ) ) . '" data-interval="30000" aria-live="polite"><div class="cgc-chat__messages" data-cgc-chat-messages tabindex="0" role="region" aria-label="' . esc_attr__( 'Messages', 'cgc' ) . '">';
		foreach ( $messages as $message ) {
			$last = max( $last, $message['id'] );
			echo self::message_html( $message, $match_id ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- message_html() escapes each value.
		}
		if ( array() === $messages ) {
			echo '<p class="cgc-note">' . esc_html__( 'No messages yet. Say hello and suggest some dates.', 'cgc' ) . '</p>';
		}
		echo '</div><span data-cgc-chat-last="' . esc_attr( (string) $last ) . '" hidden></span></div>';
		self::form_open( 'cgc_chat_post', $match_id, 'cgc-chatcard__form' );
		if ( $messaging ) {
			echo '<input type="hidden" name="cgc_from" value="messages">';
		}
		echo '<label class="cgc-sr" for="cgc-chat-body">' . esc_html__( 'Message', 'cgc' ) . '</label><textarea id="cgc-chat-body" name="body" rows="1" required maxlength="1000" placeholder="' . esc_attr__( 'Message both teams…', 'cgc' ) . '"></textarea><button type="submit" class="cgc-send" aria-label="' . esc_attr__( 'Send', 'cgc' ) . '">' . AppShell::icon( 'send', 16 ) . '</button></form>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- AppShell::icon() returns escaped HTML.
		echo '<p class="cgc-portal__help cgc-chatcard__help">' . esc_html__( 'Both teams, their reserves and the organisers can read this chat. Flag a message that breaks the rules.', 'cgc' ) . '</p></section>';
	}

	/**
	 * HTML of one chat message, with its flag button.
	 *
	 * @param array{id: int, user_id: int, author: string, body: string, flagged: bool, hidden: bool, created_at: string, mine: bool} $message Message.
	 * @param int                                                                                                                     $match_id Match.
	 */
	private static function message_html( array $message, int $match_id ): string {
		$html  = '<div class="cgc-chat__message' . ( $message['mine'] ? ' cgc-chat__message--mine' : '' ) . '" data-message="' . esc_attr( (string) $message['id'] ) . '">';
		$html .= '<div class="cgc-chat__bubble"><strong>' . esc_html( $message['author'] . ( $message['mine'] ? ' ' . __( '(you)', 'cgc' ) : '' ) ) . '</strong><p>' . esc_html( $message['body'] ) . '</p></div>';
		$html .= '<div class="cgc-chat__foot"><span>' . esc_html( Admin::date( $message['created_at'] ) ) . '</span>';
		if ( $message['hidden'] ) {
			return $html . '</div></div>';
		}
		if ( $message['flagged'] ) {
			return $html . '<span class="cgc-portal__badge">' . esc_html__( 'Flagged', 'cgc' ) . '</span></div></div>';
		}
		$html .= '<form method="post" class="cgc-portal__inline" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="cgc_chat_flag"><input type="hidden" name="message_id" value="' . esc_attr( (string) $message['id'] ) . '"><input type="hidden" name="match_id" value="' . esc_attr( (string) $match_id ) . '">';
		$html .= wp_nonce_field( 'cgc_chat_flag', '_cgc_nonce', false, false );
		return $html . '<button type="submit" class="cgc-portal__button cgc-portal__button--link">' . esc_html__( 'Flag', 'cgc' ) . '</button></form></div></div>';
	}

	/**
	 * Opens a form that posts to a handler here.
	 *
	 * @param string $action   Handler name.
	 * @param int    $match_id Match the form is about.
	 * @param string $extra    More CSS classes.
	 */
	public static function form_open( string $action, int $match_id, string $extra = '' ): void {
		echo '<form method="post" class="' . esc_attr( trim( 'cgc-portal__form ' . $extra ) ) . '" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" data-cgc-form="' . esc_attr( $action ) . '">';
		echo '<input type="hidden" name="action" value="' . esc_attr( $action ) . '"><input type="hidden" name="match_id" value="' . esc_attr( (string) $match_id ) . '">';
		wp_nonce_field( $action, '_cgc_nonce', false );
	}

	/**
	 * A posted whole number, 0 when missing.
	 *
	 * @param string $key Field name.
	 */
	private static function int( string $key ): int {
		return isset( $_POST[ $key ] ) ? absint( $_POST[ $key ] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Nonce checked in dispatch().
	}

	/**
	 * Leaves a message and sends the person back to the match. Never returns.
	 *
	 * @param WP_Error|null $error    An error to show, or null for success.
	 * @param string        $success  Message on success.
	 * @param int           $match_id Match to go back to.
	 */
	private static function finish( ?WP_Error $error, string $success, int $match_id ): never {
		$flash = null === $error ? Portal::flash( 'success', $success ) : Portal::flash( 'error', $error->get_error_message() );
		$args  = $match_id > 0 ? array( 'cgc_match' => (string) $match_id ) : array();
		// A message sent from the Messaging screen comes back there.
		$chat = isset( $_POST['cgc_from'] ) && 'messages' === $_POST['cgc_from']; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Nonce checked in dispatch(); compared with a fixed word.
		if ( $chat ) {
			$args['cgc_tab'] = 'messages';
		}
		wp_safe_redirect( add_query_arg( 'cgc_f', $flash, Portal::url( $args ) ) . ( $match_id > 0 && ! $chat ? '#cgc-match' : '' ) );
		exit;
	}
}
