<?php
/**
 * Admin screen for results: the dispute queue, results waiting, missing scorecards, and the Wedge link.
 *
 * @package CGC\Championship
 */

declare(strict_types=1);

namespace CGC\Championship\Http;

use CGC\Championship\DemoMode;
use CGC\Championship\Domain\Scoring\ScorecardEngine;
use CGC\Championship\Infrastructure\DisputeService;
use CGC\Championship\Infrastructure\MatchQueries;
use CGC\Championship\Infrastructure\MatchRepository;
use CGC\Championship\Infrastructure\ResultService;
use CGC\Championship\Infrastructure\WedgeService;
use CGC\Championship\Infrastructure\WedgeSimulator;
use WP_Error;

/**
 * "CGC > Results". Built from the shared blueworx-admin-design system. Every action posts to admin-post.php with a
 * nonce and a capability check; the services it calls write the audit entries.
 */
final class ResultsAdmin {

	private const PAGE = 'cgc-results';

	/**
	 * Hooks the form handlers.
	 */
	public static function register(): void {
		add_action( 'admin_post_cgc_dispute_message', array( self::class, 'handle_message' ) );
		add_action( 'admin_post_cgc_dispute_resolve', array( self::class, 'handle_resolve' ) );
		add_action( 'admin_post_cgc_wedge_simulate', array( self::class, 'handle_simulate' ) );
	}

	/**
	 * Adds the screen under the CGC menu.
	 *
	 * @param string $menu_slug Slug of the parent menu.
	 */
	public static function add_menu( string $menu_slug ): void {
		Admin::register_screen( (string) add_submenu_page( $menu_slug, __( 'Results and disputes', 'cgc' ), __( 'Results', 'cgc' ), 'cgc_resolve_disputes', self::PAGE, array( self::class, 'page' ) ) );
	}

	/**
	 * The screen.
	 */
	public static function page(): void {
		if ( ! current_user_can( 'cgc_resolve_disputes' ) ) {
			wp_die( esc_html__( 'You do not have permission to see this page.', 'cgc' ), '', array( 'response' => 403 ) );
		}
		Admin::open( __( 'Results and disputes', 'cgc' ), __( 'Disputed results, results waiting for the other team, matches with no scorecard, and the Wedge link.', 'cgc' ) );
		self::disputes();
		self::awaiting();
		self::overdue();
		self::wedge();
		Admin::close();
	}

	/**
	 * The dispute queue.
	 */
	private static function disputes(): void {
		$queue = DisputeService::queue();
		echo '<section class="bw-card bw-card--flush"><div class="bw-card__head"><div class="bw-card__titles"><h2 class="bw-card__title">' . esc_html__( 'Dispute queue', 'cgc' ) . '</h2></div></div><div class="bw-card__body">';
		if ( array() === $queue ) {
			Admin::empty_state( __( 'No open disputes', 'cgc' ), __( 'A team that says a result is wrong, or a Wedge result that does not match the scores, appears here. You decide it with a reason, and the decision is final.', 'cgc' ) );
			echo '</div></section>';
			return;
		}
		echo '<div class="bw-tablescroll"><table class="bw-table" data-cgc-disputes><thead><tr><th>' . esc_html__( 'Match', 'cgc' ) . '</th><th>' . esc_html__( 'Raised', 'cgc' ) . '</th><th>' . esc_html__( 'Why', 'cgc' ) . '</th><th>' . esc_html__( 'Scorecards', 'cgc' ) . '</th><th>' . esc_html__( 'Decision', 'cgc' ) . '</th></tr></thead><tbody>';
		foreach ( $queue as $dispute ) {
			$match = $dispute['match'];
			echo '<tr data-dispute="' . esc_attr( (string) $dispute['id'] ) . '"><td><strong>' . esc_html( (string) $match['code'] ) . '</strong><span class="bw-table__sub">' . esc_html( (string) $match['team_a_name'] . ' v ' . (string) $match['team_b_name'] ) . '</span></td>';
			echo '<td><span data-cgc-raised="' . esc_attr( (string) $dispute['created_at'] ) . '">' . esc_html( Admin::date( (string) $dispute['created_at'] ) ) . '</span></td>';
			echo '<td>' . esc_html( (string) $dispute['reason'] );
			foreach ( $dispute['messages'] as $message ) {
				echo '<span class="bw-table__sub">' . esc_html(
					/* translators: %s: message text. */
					sprintf( __( 'You wrote: %s', 'cgc' ), (string) ( $message['payload']['message'] ?? '' ) )
				) . '</span>';
			}
			echo '</td><td>';
			foreach ( $dispute['results'] as $result ) {
				self::scorecard( $result );
			}
			echo '</td><td>';
			self::dispute_forms( $dispute );
			echo '</td></tr>';
		}
		echo '</tbody></table></div><p class="bw-table__sub" data-cgc-dispute-help>' . esc_html__( 'This is a simple example of a dispute flow: the team raises it in the app, you decide with a reason, and the decision is final. For the real process, see', 'cgc' ) . ' ' . wp_kses(
			DisputeService::process_link(),
			array(
				'a' => array(
					'href'                     => array(),
					'target'                   => array(),
					'rel'                      => array(),
					'aria-disabled'            => array(),
					'data-cgc-dispute-process' => array(),
				),
			)
		) . '.</p></div></section>';
	}

	/**
	 * One scorecard of a dispute: who sent it, what it says, and every score.
	 *
	 * @param array<string, mixed> $result Result row.
	 */
	private static function scorecard( array $result ): void {
		$computed = (array) $result['computed'];
		$source   = (string) ( $computed['source'] ?? 'manual' );
		$team     = (int) ( $computed['submitted_team_id'] ?? 0 );
		if ( 'wedge' === $source ) {
			$from = __( 'Wedge', 'cgc' );
		} elseif ( 'admin' === $source ) {
			$from = __( 'Organiser', 'cgc' );
		} else {
			$from = MatchRepository::team_name( $team );
		}
		echo '<div data-result="' . esc_attr( (string) $result['id'] ) . '"><p><strong>' . esc_html(
			/* translators: %s: who sent the scorecard. */
			sprintf( __( 'Scorecard from %s', 'cgc' ), $from )
		) . '</strong></p><p>' . esc_html(
			/* translators: 1: winner, 2: margin. */
			sprintf( __( '%1$s won (%2$s).', 'cgc' ), MatchRepository::team_name( (int) $result['winner_team_id'] ), (string) $result['margin_text'] )
		) . '</p>';
		if ( ! empty( $computed['wedge']['mismatches'] ) ) {
			foreach ( (array) $computed['wedge']['mismatches'] as $problem ) {
				echo '<p class="bw-table__sub">' . esc_html( (string) $problem ) . '</p>';
			}
		}
		$players = (array) ( $computed['players'] ?? array() );
		if ( array() !== $players && array() !== (array) $result['scores'] ) {
			echo '<details><summary>' . esc_html__( 'Every score', 'cgc' ) . '</summary><div class="bw-tablescroll"><table class="bw-table"><thead><tr><th>' . esc_html__( 'Hole', 'cgc' ) . '</th>';
			foreach ( $players as $info ) {
				echo '<th>' . esc_html( (string) $info['name'] . ' (' . (string) $info['strokes'] . ')' ) . '</th>';
			}
			echo '</tr></thead><tbody>';
			$holes = array();
			foreach ( (array) $result['scores'] as $by_hole ) {
				foreach ( array_keys( (array) $by_hole ) as $hole ) {
					$holes[ (int) $hole ] = true;
				}
			}
			ksort( $holes );
			foreach ( array_keys( $holes ) as $hole ) {
				echo '<tr><td>' . esc_html( (string) $hole ) . '</td>';
				foreach ( array_keys( $players ) as $player_id ) {
					$mine  = (array) ( $result['scores'][ $player_id ] ?? array() );
					$score = array_key_exists( $hole, $mine ) ? $mine[ $hole ] : '';
					echo '<td>' . esc_html( is_int( $score ) ? (string) $score : ( array_key_exists( $hole, $mine ) ? 'P' : '' ) ) . '</td>';
				}
				echo '</tr>';
			}
			echo '</tbody></table></div></details>';
		}
		echo '</div>';
	}

	/**
	 * Message both teams, and Rule & resolve.
	 *
	 * @param array<string, mixed> $dispute Dispute with match and results.
	 */
	private static function dispute_forms( array $dispute ): void {
		$id    = (int) $dispute['id'];
		$match = $dispute['match'];
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" data-decision="message"><input type="hidden" name="action" value="cgc_dispute_message"><input type="hidden" name="dispute_id" value="' . esc_attr( (string) $id ) . '">';
		wp_nonce_field( 'cgc_dispute_message', '_cgc_nonce', false );
		echo '<label class="screen-reader-text" for="cgc-msg-' . esc_attr( (string) $id ) . '">' . esc_html__( 'Message to both teams', 'cgc' ) . '</label><textarea class="bw-textarea" id="cgc-msg-' . esc_attr( (string) $id ) . '" name="message" rows="2" required maxlength="1000" placeholder="' . esc_attr__( 'Message to both teams', 'cgc' ) . '"></textarea> <button type="submit" class="bw-btn bw-btn--secondary bw-btn--sm">' . esc_html__( 'Message both teams', 'cgc' ) . '</button></form>';

		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" data-decision="resolve"><input type="hidden" name="action" value="cgc_dispute_resolve"><input type="hidden" name="dispute_id" value="' . esc_attr( (string) $id ) . '">';
		wp_nonce_field( 'cgc_dispute_resolve', '_cgc_nonce', false );
		$first = true;
		foreach ( $dispute['results'] as $i => $result ) {
			// A scorecard that leaves the match level does not decide it, so it cannot be accepted: only a ruling can.
			if ( (int) ( $result['winner_team_id'] ?? 0 ) <= 0 ) {
				continue;
			}
			echo '<p><label><input type="radio" name="choice" value="result:' . esc_attr( (string) $result['id'] ) . '"' . ( $first ? ' checked' : '' ) . '> ' . esc_html(
				/* translators: %d: scorecard number. */
				sprintf( __( 'Accept scorecard %d', 'cgc' ), $i + 1 )
			) . '</label></p>';
			$first = false;
		}
		echo '<p><label><input type="radio" name="choice" value="rule"' . ( $first ? ' checked' : '' ) . '> ' . esc_html__( 'Rule the winner myself:', 'cgc' ) . '</label> <span class="bw-select"><select class="bw-select__el" name="winner" aria-label="' . esc_attr__( 'Winner', 'cgc' ) . '"><option value="' . esc_attr( (string) $match['team_a_id'] ) . '">' . esc_html( (string) $match['team_a_name'] ) . '</option><option value="' . esc_attr( (string) $match['team_b_id'] ) . '">' . esc_html( (string) $match['team_b_name'] ) . '</option></select></span></p>';
		echo '<label class="screen-reader-text" for="cgc-ruling-' . esc_attr( (string) $id ) . '">' . esc_html__( 'Ruling and why', 'cgc' ) . '</label><textarea class="bw-textarea" id="cgc-ruling-' . esc_attr( (string) $id ) . '" name="ruling" rows="2" required maxlength="1000" placeholder="' . esc_attr__( 'Your ruling and why', 'cgc' ) . '"></textarea> <button type="submit" class="bw-btn bw-btn--primary bw-btn--sm">' . esc_html__( 'Rule & resolve', 'cgc' ) . '</button></form>';
	}

	/**
	 * Results waiting for the other team.
	 */
	private static function awaiting(): void {
		$rows = ResultService::awaiting();
		echo '<section class="bw-card bw-card--flush"><div class="bw-card__head"><div class="bw-card__titles"><h2 class="bw-card__title">' . esc_html__( 'Waiting for confirmation', 'cgc' ) . '</h2></div></div><div class="bw-card__body">';
		if ( array() === $rows ) {
			Admin::empty_state( __( 'Nothing waiting', 'cgc' ), __( 'A submitted scorecard waits here until the other team confirms it, disputes it, or 48 hours pass.', 'cgc' ) );
		} else {
			echo '<div class="bw-tablescroll"><table class="bw-table" data-cgc-awaiting><thead><tr><th>' . esc_html__( 'Match', 'cgc' ) . '</th><th>' . esc_html__( 'Result', 'cgc' ) . '</th><th>' . esc_html__( 'Confirmed automatically at', 'cgc' ) . '</th></tr></thead><tbody>';
			foreach ( $rows as $row ) {
				$at = MatchRepository::time( (string) $row['submitted_at'] );
				echo '<tr><td>' . esc_html( (string) $row['match']['code'] ) . '<span class="bw-table__sub">' . esc_html( (string) $row['match']['team_a_name'] . ' v ' . (string) $row['match']['team_b_name'] ) . '</span></td><td>' . esc_html( MatchRepository::team_name( (int) $row['winner_team_id'] ) . ' (' . (string) $row['margin_text'] . ')' ) . '</td><td>' . esc_html( null === $at ? '-' : Admin::date( $at->modify( '+' . ResultService::confirm_hours() . ' hours' )->format( 'Y-m-d H:i:s' ) ) ) . '</td></tr>';
			}
			echo '</tbody></table></div>';
		}
		echo '</div></section>';
	}

	/**
	 * Matches 48 hours past their date with no scorecard.
	 */
	private static function overdue(): void {
		$rows = ResultService::overdue_matches();
		echo '<section class="bw-card bw-card--flush"><div class="bw-card__head"><div class="bw-card__titles"><h2 class="bw-card__title">' . esc_html__( 'No scorecard 48 hours after the match', 'cgc' ) . '</h2></div></div><div class="bw-card__body">';
		if ( array() === $rows ) {
			Admin::empty_state( __( 'None overdue', 'cgc' ), __( 'A match with no scorecard 48 hours after its date appears here. It may be forfeited (Rule 5.10); nothing is forfeited automatically.', 'cgc' ) );
		} else {
			echo '<div class="bw-tablescroll"><table class="bw-table" data-cgc-overdue><thead><tr><th>' . esc_html__( 'Match', 'cgc' ) . '</th><th>' . esc_html__( 'Played on', 'cgc' ) . '</th><th>' . esc_html__( 'Status', 'cgc' ) . '</th></tr></thead><tbody>';
			foreach ( $rows as $row ) {
				echo '<tr data-match="' . esc_attr( (string) $row['id'] ) . '"><td>' . esc_html( (string) $row['code'] ) . '<span class="bw-table__sub">' . esc_html( (string) $row['team_a_name'] . ' v ' . (string) $row['team_b_name'] ) . '</span></td><td>' . esc_html( Admin::date( (string) $row['scheduled_at'] ) ) . '</td><td><span class="bw-badge bw-badge--warning">' . esc_html__( 'May forfeit', 'cgc' ) . '</span></td></tr>';
			}
			echo '</tbody></table></div>';
		}
		echo '</div></section>';
	}

	/**
	 * The Wedge events and, in demo mode, the simulator.
	 */
	private static function wedge(): void {
		echo '<section class="bw-card"><div class="bw-card__head"><div class="bw-card__titles"><h2 class="bw-card__title">' . esc_html__( 'Wedge link (demo only)', 'cgc' ) . '</h2></div></div><div class="bw-card__body">';
		echo '<p class="bw-field__help" data-cgc-scoring-route>' . esc_html__( 'Teams score their matches on the CGC scorecard in the player portal: that is how results are entered. The Wedge link below is not the scoring route, and "Simulate Wedge result" is for demos only.', 'cgc' ) . '</p>';
		echo '<p class="bw-field__help">' . esc_html(
			/* translators: %s: webhook address. */
			sprintf( __( 'Wedge sends signed results to %s. Each request is checked (signature and a timestamp within 5 minutes), each event id is kept once, and the result is worked out again from the scores.', 'cgc' ), rest_url( 'cgc/v1/wedge/webhook' ) )
		) . '</p>';
		if ( DemoMode::enabled() && current_user_can( 'cgc_manage_platform' ) ) {
			$open = MatchQueries::ready_for_result( 200 );
			if ( array() === $open ) {
				echo '<p>' . esc_html__( 'No match is ready for a simulated result.', 'cgc' ) . '</p>';
			} else {
				echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" data-cgc-simulate class="bw-toolbar"><input type="hidden" name="action" value="cgc_wedge_simulate">';
				wp_nonce_field( 'cgc_wedge_simulate', '_cgc_nonce', false );
				echo '<label class="bw-field__label" for="cgc-sim-match">' . esc_html__( 'Match', 'cgc' ) . '</label> <span class="bw-select"><select id="cgc-sim-match" class="bw-select__el" name="match_id">';
				foreach ( $open as $row ) {
					$fixture = MatchRepository::with_names( $row );
					echo '<option value="' . esc_attr( (string) $fixture['id'] ) . '">' . esc_html( (string) $fixture['code'] . ': ' . (string) $fixture['team_a_name'] . ' v ' . (string) $fixture['team_b_name'] ) . '</option>';
				}
				echo '</select></span> <button type="submit" name="wrong_margin" value="0" class="bw-btn bw-btn--primary bw-btn--sm">' . esc_html__( 'Simulate Wedge result', 'cgc' ) . '</button> <button type="submit" name="wrong_margin" value="1" class="bw-btn bw-btn--secondary bw-btn--sm">' . esc_html__( 'Simulate a Wedge result with a wrong margin', 'cgc' ) . '</button></form>';
			}
		}
		$events = WedgeService::recent();
		if ( array() === $events ) {
			echo '<p class="bw-field__help">' . esc_html__( 'No Wedge events yet.', 'cgc' ) . '</p>';
		} else {
			echo '<div class="bw-tablescroll"><table class="bw-table" data-cgc-wedge-events><thead><tr><th>' . esc_html__( 'Event', 'cgc' ) . '</th><th>' . esc_html__( 'Received', 'cgc' ) . '</th><th>' . esc_html__( 'Outcome', 'cgc' ) . '</th></tr></thead><tbody>';
			foreach ( $events as $event ) {
				$outcome = '' !== (string) $event['error'] ? (string) $event['error'] : ( empty( $event['processed_at'] ) ? __( 'Not processed', 'cgc' ) : __( 'Processed', 'cgc' ) );
				echo '<tr><td>' . esc_html( (string) $event['event_id'] ) . '</td><td>' . esc_html( Admin::date( (string) $event['received_at'] ) ) . '</td><td>' . esc_html( $outcome ) . '</td></tr>';
			}
			echo '</tbody></table></div>';
		}
		echo '</div></section>';
	}

	/**
	 * Messages both teams about a dispute.
	 */
	public static function handle_message(): void {
		self::guard( 'cgc_dispute_message', 'cgc_resolve_disputes' );
		$done = DisputeService::message( self::post_int( 'dispute_id' ), self::post_text( 'message' ) );
		Admin::back( self::PAGE, $done, __( 'Message sent to both teams.', 'cgc' ) );
	}

	/**
	 * Rule & resolve.
	 */
	public static function handle_resolve(): void {
		self::guard( 'cgc_dispute_resolve', 'cgc_resolve_disputes' );
		$done = DisputeService::resolve( self::post_int( 'dispute_id' ), self::post_text( 'choice' ), self::post_int( 'winner' ), self::post_text( 'ruling' ) );
		Admin::back( self::PAGE, $done, __( 'Ruling saved. The match is finished.', 'cgc' ) );
	}

	/**
	 * "Simulate Wedge result": signs a payload and sends it to the webhook route.
	 */
	public static function handle_simulate(): void {
		self::guard( 'cgc_wedge_simulate', 'cgc_manage_platform' );
		$sent = WedgeSimulator::simulate( self::post_int( 'match_id' ), 1 === self::post_int( 'wrong_margin' ) );
		$text = '';
		if ( ! is_wp_error( $sent ) ) {
			if ( $sent['status'] >= 400 ) {
				$sent = new WP_Error(
					'cgc_wedge_rejected',
					sprintf(
					/* translators: 1: HTTP status, 2: reason. */
						__( 'The webhook answered %1$d: %2$s', 'cgc' ),
						$sent['status'],
						(string) ( $sent['body']['message'] ?? '' )
					)
				);
			} else {
				$labels = array(
					'confirmed'            => __( 'Wedge result received and confirmed (both captains signed off).', 'cgc' ),
					'pending_confirmation' => __( 'Wedge result received. The teams now confirm or dispute it.', 'cgc' ),
					'disputed'             => __( 'Wedge result received, but it did not match the scores, so it is in the dispute queue.', 'cgc' ),
				);
				$text   = $labels[ (string) ( $sent['body']['status'] ?? '' ) ] ?? __( 'Wedge result received.', 'cgc' );
			}
		}
		Admin::back( self::PAGE, is_wp_error( $sent ) ? $sent : true, $text );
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
		return isset( $_POST[ $key ] ) ? mb_substr( sanitize_textarea_field( wp_unslash( (string) $_POST[ $key ] ) ), 0, 1000 ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Checked in guard().
	}
}
