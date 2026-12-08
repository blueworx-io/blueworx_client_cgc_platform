<?php
/**
 * Admin screens for matches: the decision queue, all matches, and chat moderation.
 *
 * @package CGC\Championship
 */

declare(strict_types=1);

namespace CGC\Championship\Http;

use CGC\Championship\Domain\Presentation\Display;
use CGC\Championship\Infrastructure\ChatService;
use CGC\Championship\Infrastructure\CourseRepository;
use CGC\Championship\Infrastructure\DeadlineService;
use CGC\Championship\Infrastructure\MatchQueries;
use CGC\Championship\Infrastructure\MatchRepository;
use CGC\Championship\Infrastructure\ProposalService;
use CGC\Championship\Settings;
use WP_Error;

/**
 * The organiser's match screens, built from the shared blueworx-admin-design system. Every action posts to
 * admin-post.php with a nonce and a capability check; the services it calls write the audit entries.
 */
final class MatchAdmin {

	private const MATCHES = 'cgc-matches';
	private const CHAT    = 'cgc-chat';

	/**
	 * Hooks the form handlers.
	 */
	public static function register(): void {
		add_action( 'admin_post_cgc_match_coin_toss', array( self::class, 'handle_coin_toss' ) );
		add_action( 'admin_post_cgc_match_late_decide', array( self::class, 'handle_late_decide' ) );
		add_action( 'admin_post_cgc_match_suspended_decide', array( self::class, 'handle_suspended_decide' ) );
		add_action( 'admin_post_cgc_match_setting', array( self::class, 'handle_setting' ) );
		add_action( 'admin_post_cgc_chat_moderate', array( self::class, 'handle_moderate' ) );
	}

	/**
	 * Adds the screens under the CGC menu.
	 *
	 * @param string $menu_slug Slug of the parent menu.
	 */
	public static function add_menu( string $menu_slug ): void {
		Admin::register_screen( (string) add_submenu_page( $menu_slug, __( 'Matches', 'cgc' ), __( 'Matches', 'cgc' ), 'cgc_manage_tournament', self::MATCHES, array( self::class, 'page_matches' ) ) );
		Admin::register_screen( (string) add_submenu_page( $menu_slug, __( 'Chat moderation', 'cgc' ), __( 'Chat moderation', 'cgc' ), 'cgc_moderate_chat', self::CHAT, array( self::class, 'page_chat' ) ) );
	}

	/**
	 * Matches that need a decision, the coin toss setting, and every match.
	 */
	public static function page_matches(): void {
		if ( ! current_user_can( 'cgc_manage_tournament' ) ) {
			wp_die( esc_html__( 'You do not have permission to see this page.', 'cgc' ), '', array( 'response' => 403 ) );
		}
		Admin::open( __( 'Matches', 'cgc' ), __( 'Matches that need an organiser, and where every match stands.', 'cgc' ) );
		$queue = DeadlineService::queue();

		echo '<section class="bw-card bw-card--flush"><div class="bw-card__head"><div class="bw-card__titles"><h2 class="bw-card__title">' . esc_html__( 'Needs a decision', 'cgc' ) . '</h2></div></div><div class="bw-card__body">';
		if ( array() === $queue ) {
			Admin::empty_state( __( 'Nothing waiting', 'cgc' ), __( 'Coin tosses, late cancellations and overdue suspended matches appear here.', 'cgc' ) );
		} else {
			echo '<div class="bw-tablescroll"><table class="bw-table" data-cgc-queue><thead><tr><th>' . esc_html__( 'Match', 'cgc' ) . '</th><th>' . esc_html__( 'Why', 'cgc' ) . '</th><th>' . esc_html__( 'Decision', 'cgc' ) . '</th></tr></thead><tbody>';
			foreach ( $queue as $fixture ) {
				echo '<tr data-match="' . esc_attr( (string) $fixture['id'] ) . '"><td><strong>' . esc_html( (string) $fixture['code'] ) . '</strong><span class="bw-table__sub">' . esc_html( (string) $fixture['team_a_name'] . ' v ' . (string) $fixture['team_b_name'] ) . '</span></td><td>';
				foreach ( $fixture['reasons'] as $text ) {
					echo '<p>' . esc_html( (string) $text ) . '</p>';
				}
				echo '</td><td>';
				foreach ( array_keys( $fixture['reasons'] ) as $code ) {
					self::decision_form( (int) $fixture['id'], (string) $code, (int) ( $fixture['late_event_id'] ?? 0 ) );
				}
				echo '</td></tr>';
			}
			echo '</tbody></table></div>';
		}
		echo '</div></section>';

		$mode = 'date' === Settings::get( 'coin_toss_mode', 'winner' ) ? 'date' : 'winner';
		echo '<section class="bw-card"><div class="bw-card__head"><div class="bw-card__titles"><h2 class="bw-card__title">' . esc_html__( 'Coin toss', 'cgc' ) . '</h2></div></div><div class="bw-card__body">';
		echo '<p class="bw-field__help">' . esc_html__( 'CGC\'s rules disagree: Rule 5.7 says the toss decides the winner, the FAQ says it settles the date. Choose which one a toss decides.', 'cgc' ) . '</p>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" data-cgc-setting>';
		echo '<input type="hidden" name="action" value="cgc_match_setting">';
		wp_nonce_field( 'cgc_match_setting', '_cgc_nonce', false );
		echo '<div class="bw-fields"><div class="bw-field"><label class="bw-field__label" for="cgc-coin-toss-mode">' . esc_html__( 'A coin toss decides', 'cgc' ) . '</label><span class="bw-select"><select id="cgc-coin-toss-mode" class="bw-select__el" name="coin_toss_mode">';
		echo '<option value="winner"' . selected( $mode, 'winner', false ) . '>' . esc_html__( 'The winner of the match', 'cgc' ) . '</option>';
		echo '<option value="date"' . selected( $mode, 'date', false ) . '>' . esc_html__( 'The date of the match', 'cgc' ) . '</option>';
		echo '</select></span></div></div><p><button type="submit" class="bw-btn bw-btn--primary">' . esc_html__( 'Save', 'cgc' ) . '</button></p></form>';
		echo '</div></section>';

		$window = Display::page_window( MatchQueries::count_for_admin(), isset( $_GET['paged'] ) ? absint( $_GET['paged'] ) : 1, 50 ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only paging.
		$rows   = MatchQueries::for_admin( $window['per_page'], 1, $window['offset'] );
		echo '<section class="bw-card bw-card--flush"><div class="bw-card__head"><div class="bw-card__titles"><h2 class="bw-card__title">' . esc_html__( 'All matches', 'cgc' ) . '</h2></div></div><div class="bw-card__body">';
		if ( ! is_array( $rows ) || array() === $rows ) {
			Admin::empty_state( __( 'No matches yet', 'cgc' ), __( 'Matches appear here when a draw is published and both teams are known.', 'cgc' ) );
		} else {
			echo '<div class="bw-tablescroll"><table class="bw-table" data-cgc-matches><thead><tr>';
			foreach ( array( __( 'Match', 'cgc' ), __( 'Teams', 'cgc' ), __( 'Status', 'cgc' ), __( 'Played on', 'cgc' ), __( 'Deadline', 'cgc' ), __( 'Proposals', 'cgc' ) ) as $heading ) {
				echo '<th>' . esc_html( $heading ) . '</th>';
			}
			echo '</tr></thead><tbody>';
			foreach ( $rows as $row ) {
				$fixture = MatchRepository::with_names( $row );
				echo '<tr><td>' . esc_html( (string) $fixture['code'] ) . '</td><td>' . esc_html( (string) $fixture['team_a_name'] . ' v ' . (string) $fixture['team_b_name'] ) . '</td><td><span class="bw-badge bw-badge--neutral">' . esc_html( self::status_label( $fixture ) ) . '</span></td><td>' . esc_html( empty( $fixture['scheduled_at'] ) ? '-' : Admin::date( (string) $fixture['scheduled_at'] ) ) . '</td><td>' . esc_html( empty( $fixture['deadline_at'] ) ? '-' : Admin::date( (string) $fixture['deadline_at'] ) ) . '</td><td>' . esc_html( (string) count( ProposalService::history( (int) $fixture['id'] ) ) ) . '</td></tr>';
			}
			echo '</tbody></table></div>';
			ControlRoom::pager( $window, array( 'page' => self::MATCHES ) );
		}
		echo '</div></section>';
		Admin::close();
	}

	/**
	 * Flagged and hidden chat messages.
	 */
	public static function page_chat(): void {
		if ( ! current_user_can( 'cgc_moderate_chat' ) ) {
			wp_die( esc_html__( 'You do not have permission to see this page.', 'cgc' ), '', array( 'response' => 403 ) );
		}
		Admin::open( __( 'Chat moderation', 'cgc' ), __( 'Messages that players flagged in a match chat, and messages you have hidden.', 'cgc' ) );
		$messages = ChatService::flagged();
		echo '<section class="bw-card bw-card--flush"><div class="bw-card__body">';
		if ( array() === $messages ) {
			Admin::empty_state( __( 'No flagged messages', 'cgc' ), __( 'A player can flag a message in a match chat. It appears here for you to hide or clear.', 'cgc' ) );
		} else {
			echo '<div class="bw-tablescroll"><table class="bw-table" data-cgc-flagged><thead><tr><th>' . esc_html__( 'Match', 'cgc' ) . '</th><th>' . esc_html__( 'Author', 'cgc' ) . '</th><th>' . esc_html__( 'Message', 'cgc' ) . '</th><th>' . esc_html__( 'Status', 'cgc' ) . '</th><th>' . esc_html__( 'Decision', 'cgc' ) . '</th></tr></thead><tbody>';
			foreach ( $messages as $message ) {
				echo '<tr data-message="' . esc_attr( (string) $message['id'] ) . '"><td>' . esc_html( (string) $message['match_code'] ) . '</td><td>' . esc_html( (string) $message['author'] ) . '</td><td>' . esc_html( (string) $message['body'] ) . '</td><td>';
				echo $message['hidden'] ? '<span class="bw-badge bw-badge--neutral">' . esc_html__( 'Hidden', 'cgc' ) . '</span>' : '<span class="bw-badge bw-badge--warning">' . esc_html__( 'Flagged', 'cgc' ) . '</span>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Both branches are escaped literals.
				echo '</td><td><form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="bw-toolbar"><input type="hidden" name="action" value="cgc_chat_moderate"><input type="hidden" name="message_id" value="' . esc_attr( (string) $message['id'] ) . '">';
				wp_nonce_field( 'cgc_chat_moderate', '_cgc_nonce', false );
				echo '<label class="screen-reader-text" for="cgc-mod-reason-' . esc_attr( (string) $message['id'] ) . '">' . esc_html__( 'Reason', 'cgc' ) . '</label><input type="text" class="bw-input bw-input--sm" id="cgc-mod-reason-' . esc_attr( (string) $message['id'] ) . '" name="reason" placeholder="' . esc_attr__( 'Reason', 'cgc' ) . '" required maxlength="500">';
				if ( $message['hidden'] ) {
					echo ' <button type="submit" name="moderation" value="restore" class="bw-btn bw-btn--secondary bw-btn--sm">' . esc_html__( 'Restore', 'cgc' ) . '</button>';
				} else {
					echo ' <button type="submit" name="moderation" value="hide" class="bw-btn bw-btn--primary bw-btn--sm">' . esc_html__( 'Hide message', 'cgc' ) . '</button> <button type="submit" name="moderation" value="dismiss" class="bw-btn bw-btn--secondary bw-btn--sm">' . esc_html__( 'Clear flag', 'cgc' ) . '</button>';
				}
				echo '</form></td></tr>';
			}
			echo '</tbody></table></div>';
		}
		echo '</div></section>';
		Admin::close();
	}

	/**
	 * Tosses the coin for a match both teams engaged in.
	 */
	public static function handle_coin_toss(): void {
		self::guard( 'cgc_match_coin_toss', 'cgc_override_results' );
		$play_on = self::post_text( 'play_on' );
		$mode    = 'ruling' === self::post_text( 'decision' ) ? 'ruling' : '';
		$result  = DeadlineService::coin_toss( self::post_int( 'match_id' ), $mode, null, '' === $play_on ? '' : str_replace( 'T', ' ', $play_on ) . ':00', self::post_int( 'course_id' ) );
		$text    = '';
		if ( ! is_wp_error( $result ) ) {
			if ( 'ruling' === $result['mode'] ) {
				$text = __( 'Committee ruling saved: the match date is set and both teams are told.', 'cgc' );
			} elseif ( 'double_forfeit' === $result['mode'] ) {
				$text = __( 'No toss was needed: both teams have left, so the match is a double forfeit.', 'cgc' );
			} elseif ( 'walkover' === $result['mode'] ) {
				$text = sprintf(
					/* translators: %s: team name. */
					__( 'No toss was needed: the other team has left, so %s won by walkover.', 'cgc' ),
					MatchRepository::team_name( $result['winner_team_id'] )
				);
			} else {
				$text = sprintf(
					/* translators: %s: team name. */
					__( 'Coin tossed: %s won.', 'cgc' ),
					MatchRepository::team_name( $result['winner_team_id'] )
				);
			}
		}
		Admin::back( self::MATCHES, is_wp_error( $result ) ? $result : true, $text );
	}

	/**
	 * Decides a late cancellation.
	 */
	public static function handle_late_decide(): void {
		self::guard( 'cgc_match_late_decide', 'cgc_override_results' );
		$result = DeadlineService::decide_late_cancel( self::post_int( 'match_id' ), self::post_int( 'event_id' ), self::post_text( 'decision' ), self::post_text( 'reason' ) );
		Admin::back( self::MATCHES, $result, __( 'Decision saved.', 'cgc' ) );
	}

	/**
	 * Decides a suspended match that was not resumed in time.
	 */
	public static function handle_suspended_decide(): void {
		self::guard( 'cgc_match_suspended_decide', 'cgc_override_results' );
		$result = DeadlineService::decide_suspended( self::post_int( 'match_id' ), self::post_text( 'decision' ), self::post_text( 'reason' ) );
		Admin::back( self::MATCHES, $result, __( 'Decision saved.', 'cgc' ) );
	}

	/**
	 * Saves the coin toss mode.
	 */
	public static function handle_setting(): void {
		self::guard( 'cgc_match_setting', 'cgc_manage_tournament' );
		$mode = self::post_text( 'coin_toss_mode' );
		if ( ! in_array( $mode, array( 'winner', 'date' ), true ) ) {
			Admin::back( self::MATCHES, new WP_Error( 'cgc_bad_setting', __( 'Choose the winner or the date.', 'cgc' ) ), '' );
		}
		$saved = Settings::set( 'coin_toss_mode', $mode );
		Admin::back( self::MATCHES, $saved ? true : new WP_Error( 'cgc_setting_not_saved', __( 'WordPress could not save the setting. Try again.', 'cgc' ) ), __( 'Saved.', 'cgc' ) );
	}

	/**
	 * Hides, restores or clears a flagged message.
	 */
	public static function handle_moderate(): void {
		self::guard( 'cgc_chat_moderate', 'cgc_moderate_chat' );
		$result = ChatService::moderate( self::post_int( 'message_id' ), self::post_text( 'moderation' ), self::post_text( 'reason' ) );
		Admin::back( self::CHAT, $result, __( 'Moderation saved.', 'cgc' ) );
	}

	/**
	 * The decision buttons for one reason a match is in the queue.
	 *
	 * @param int    $match_id Match.
	 * @param string $code     Reason code from DeadlineService::open_flags().
	 * @param int    $event_id The late cancellation being decided (late_cancel only).
	 */
	private static function decision_form( int $match_id, string $code, int $event_id = 0 ): void {
		$buttons = array(
			'coin_toss'   => array(
				'cgc_match_coin_toss',
				array(
					''       => __( 'Toss the coin', 'cgc' ),
					'ruling' => __( 'Committee ruling: play on this date', 'cgc' ),
				),
				false,
			),
			'late_cancel' => array(
				'cgc_match_late_decide',
				array(
					'forfeit' => __( 'Cancelling team forfeits', 'cgc' ),
					'dismiss' => __( 'Dismiss the flag', 'cgc' ),
				),
				true,
			),
			'suspended'   => array(
				'cgc_match_suspended_decide',
				array(
					'replay'    => __( 'Replay the match', 'cgc' ),
					'coin_flip' => __( 'Flip a coin', 'cgc' ),
				),
				true,
			),
		);
		if ( ! isset( $buttons[ $code ] ) ) {
			echo '<span class="bw-table__sub">' . esc_html__( 'Contact the teams, then toss or override if needed.', 'cgc' ) . '</span>';
			return;
		}
		list( $action, $choices, $needs_reason ) = $buttons[ $code ];
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="bw-toolbar" data-decision="' . esc_attr( $code ) . '"><input type="hidden" name="action" value="' . esc_attr( $action ) . '"><input type="hidden" name="match_id" value="' . esc_attr( (string) $match_id ) . '">';
		wp_nonce_field( $action, '_cgc_nonce', false );
		if ( 'coin_toss' === $code ) {
			echo '<label class="screen-reader-text" for="cgc-play-on-' . esc_attr( (string) $match_id ) . '">' . esc_html__( 'Play on (for a Committee ruling, or a date toss with no proposed date still ahead)', 'cgc' ) . '</label><input type="datetime-local" class="bw-input bw-input--sm" id="cgc-play-on-' . esc_attr( (string) $match_id ) . '" name="play_on" title="' . esc_attr__( 'Play on: needed for a Committee ruling; for a toss only when it decides the date and no proposed date is still ahead', 'cgc' ) . '"> ';
		}
		if ( 'coin_toss' === $code ) {
			// Only used when the toss decides the date. A course chosen here replaces the one the teams proposed.
			echo '<span class="bw-select"><select class="bw-select__el" name="course_id" aria-label="' . esc_attr__( 'Course (replaces the teams\' choice, date toss only)', 'cgc' ) . '"><option value="">' . esc_html__( 'Course (optional, replaces the teams\' choice)', 'cgc' ) . '</option>';
			foreach ( CourseRepository::list_courses( 1, 1, 200 ) as $course ) {
				echo '<option value="' . esc_attr( (string) $course['id'] ) . '">' . esc_html( (string) $course['name'] ) . '</option>';
			}
			echo '</select></span> ';
		}
		if ( 'late_cancel' === $code ) {
			echo '<input type="hidden" name="event_id" value="' . esc_attr( (string) $event_id ) . '">';
		}
		if ( $needs_reason ) {
			echo '<label class="screen-reader-text" for="cgc-reason-' . esc_attr( $code . $match_id ) . '">' . esc_html__( 'Reason', 'cgc' ) . '</label><input type="text" class="bw-input bw-input--sm" id="cgc-reason-' . esc_attr( $code . $match_id ) . '" name="reason" placeholder="' . esc_attr__( 'Reason', 'cgc' ) . '" required maxlength="500"> ';
		}
		foreach ( $choices as $value => $label ) {
			echo '<button type="submit" class="bw-btn bw-btn--primary bw-btn--sm"' . ( '' === (string) $value ? '' : ' name="decision" value="' . esc_attr( (string) $value ) . '"' ) . '>' . esc_html( $label ) . '</button> ';
		}
		echo '</form>';
	}

	/**
	 * Plain label for a match status.
	 *
	 * @param array<string, mixed> $fixture Match row.
	 */
	public static function status_label( array $fixture ): string {
		$labels = array(
			'open'             => __( 'Open: no dates yet', 'cgc' ),
			'proposing'        => __( 'Dates being agreed', 'cgc' ),
			'agreed'           => __( 'Date agreed', 'cgc' ),
			'suspended'        => __( 'Suspended', 'cgc' ),
			'awaiting_admin'   => __( 'Waiting for the organiser', 'cgc' ),
			'result_submitted' => __( 'Result waiting for confirmation', 'cgc' ),
			'disputed'         => __( 'Result disputed', 'cgc' ),
			'completed'        => __( 'Finished', 'cgc' ),
		);
		return $labels[ (string) $fixture['status'] ] ?? (string) $fixture['status'];
	}

	/**
	 * Checks the nonce and the capability of a form post.
	 *
	 * @param string $action Nonce action and handler name.
	 * @param string $cap    Capability.
	 */
	private static function guard( string $action, string $cap ): void {
		check_admin_referer( $action, '_cgc_nonce' );
		if ( ! current_user_can( $cap ) ) {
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
		return isset( $_POST[ $key ] ) ? mb_substr( sanitize_text_field( wp_unslash( (string) $_POST[ $key ] ) ), 0, 500 ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Checked in guard().
	}
}
