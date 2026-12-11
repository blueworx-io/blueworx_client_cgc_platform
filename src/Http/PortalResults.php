<?php
/**
 * The player portal's result screens: enter the scorecard, confirm it, or dispute it.
 *
 * @package CGC\Championship
 */

declare(strict_types=1);

namespace CGC\Championship\Http;

use CGC\Championship\Domain\Scheduling\ProposalRules;
use CGC\Championship\Domain\Scoring\ScorecardEngine;
use CGC\Championship\Infrastructure\DisputeService;
use CGC\Championship\Infrastructure\MatchHandicaps;
use CGC\Championship\Infrastructure\MatchRepository;
use CGC\Championship\Infrastructure\ResultService;
use WP_Error;

/**
 * Drawn inside the match detail of "Your matches". The scorecard asks for each player's gross score on each hole and
 * shows the strokes that player gets there; the winner and the margin are worked out by the engine and never typed.
 * Nonces and the signed-in check are done by PortalMatches::dispatch(); the services check the team and the state.
 */
final class PortalResults {

	/**
	 * The last hole the scorecard has a box for: 18 holes and 18 sudden-death holes.
	 */
	public const LAST_HOLE = 36;

	public const ACTIONS = array( 'cgc_result_submit', 'cgc_result_confirm', 'cgc_result_dispute' );

	/**
	 * Runs a result action for the signed-in user.
	 *
	 * @param string $action   One of ACTIONS.
	 * @param int    $match_id Match.
	 * @param int    $user_id  Signed-in user.
	 * @return string|WP_Error The success message, or the error.
	 */
	public static function handle( string $action, int $match_id, int $user_id ): string|WP_Error {
		if ( 'cgc_result_confirm' === $action ) {
			$done = ResultService::confirm( $match_id, $user_id );
			return is_wp_error( $done ) ? $done : __( 'Result confirmed. The match is finished.', 'cgc' );
		}
		$fixture = MatchRepository::get( $match_id );
		if ( null === $fixture || empty( $fixture['team_a_id'] ) || empty( $fixture['team_b_id'] ) ) {
			return new WP_Error( 'cgc_no_match', __( 'That match does not exist yet.', 'cgc' ) );
		}
		$submit   = 'cgc_result_submit' === $action;
		$gross    = array();
		$putt_off = null;
		$ids      = array();
		// A scorecard needs the sides (strokes) to know which players are in the match. A dispute may go without one.
		$sides = MatchHandicaps::for_match( $fixture, false );
		if ( is_wp_error( $sides ) && $submit ) {
			return $sides;
		}
		if ( ! is_wp_error( $sides ) ) {
			foreach ( array_merge( $sides['a'], $sides['b'] ) as $player ) {
				$ids[] = $player['player_id'];
			}
		}
		$posted = isset( $_POST['gross'] ) && is_array( $_POST['gross'] ) ? wp_unslash( $_POST['gross'] ) : array(); // phpcs:ignore WordPress.Security.NonceVerification.Missing,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Nonce checked in PortalMatches::dispatch(); ResultService::clean_gross() accepts only digits, P, X and a dash.
		$clean  = ResultService::clean_gross( $posted, $ids );
		if ( is_wp_error( $clean ) ) {
			if ( $submit || 'cgc_empty_scorecard' !== $clean->get_error_code() ) {
				return $clean;
			}
		} else {
			$gross = $clean;
			$side  = isset( $_POST['putt_off_winner'] ) ? sanitize_key( wp_unslash( (string) $_POST['putt_off_winner'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Nonce checked in PortalMatches::dispatch().
			if ( '' !== $side ) {
				$putt_off = array(
					'winner' => $side,
					'detail' => isset( $_POST['putt_off_detail'] ) ? mb_substr( sanitize_text_field( wp_unslash( (string) $_POST['putt_off_detail'] ) ), 0, 500 ) : '', // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Nonce checked in PortalMatches::dispatch().
				);
			}
		}
		if ( $submit ) {
			$finished = null;
			$typed    = isset( $_POST['finished_at'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['finished_at'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Nonce checked in PortalMatches::dispatch().
			if ( '' !== $typed ) {
				$local = ProposalRules::parse( $typed, wp_timezone() );
				if ( null === $local ) {
					return new WP_Error( 'cgc_bad_finish', __( 'Enter the time you finished playing as a date and time.', 'cgc' ) );
				}
				$finished = $local->setTimezone( new \DateTimeZone( 'UTC' ) )->format( 'Y-m-d H:i:s' );
			}
			$done = ResultService::submit( $match_id, $user_id, $gross, $putt_off, 1, $finished );
			return is_wp_error( $done ) ? $done : sprintf(
				/* translators: 1: margin, 2: hours. */
				__( 'Scorecard sent (%1$s). Sending it confirms it for your team. The other team has %2$d hours to confirm or dispute it. If they say nothing, it is confirmed automatically.', 'cgc' ),
				(string) $done['computed']['margin_text'],
				ResultService::confirm_hours()
			);
		}
		$reason = isset( $_POST['reason'] ) ? mb_substr( sanitize_textarea_field( wp_unslash( (string) $_POST['reason'] ) ), 0, 1000 ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Nonce checked in PortalMatches::dispatch().
		$done   = ResultService::dispute( $match_id, $user_id, $reason, $gross, $putt_off );
		return is_wp_error( $done ) ? $done : __( 'Dispute sent. An organiser will look at both scorecards and decide. The decision is final.', 'cgc' );
	}

	/**
	 * Prints what a team can do about the result of a match.
	 *
	 * @param array<string, mixed> $fixture Match row with names.
	 * @param int                  $core    Team of the signed-in captain or second player (0 when not one).
	 */
	public static function render( array $fixture, int $core ): void {
		$status   = (string) $fixture['status'];
		$match_id = (int) $fixture['id'];
		if ( in_array( $status, MatchRepository::ARRANGING, true ) ) {
			if ( $core > 0 ) {
				echo '<h3 class="cgc-card__title">' . esc_html__( 'Enter the scorecard', 'cgc' ) . '</h3><p class="cgc-portal__help">' . esc_html__( 'Enter what each player scored on each hole (the shots taken, not the net score). Use P for a pick-up. The strokes each player gets on a hole are shown in the box. The winner and the margin are worked out for you. Submit within 48 hours of the match. Sending it confirms it for your team; the other team then confirms it too.', 'cgc' ) . '</p>';
				self::form( $fixture, 'cgc_result_submit', __( 'Submit the scorecard', 'cgc' ), false );
			}
			return;
		}
		$results = ResultService::for_match( $match_id, array( ResultService::SUBMITTED, ResultService::DISPUTED, ResultService::CONFIRMED, ResultService::AUTO_CONFIRMED ) );
		if ( array() === $results ) {
			return;
		}
		$latest = $results[ count( $results ) - 1 ];
		echo '<h3 class="cgc-card__title">' . esc_html__( 'Result', 'cgc' ) . '</h3>';
		self::summary( $fixture, $latest );
		self::confirmations( $fixture, $latest );
		if ( MatchRepository::SUBMITTED === $status && $core > 0 && (int) ( $latest['computed']['submitted_team_id'] ?? 0 ) !== $core ) {
			$left = MatchRepository::time( (string) $latest['submitted_at'] );
			if ( null !== $left ) {
				echo '<p class="cgc-portal__help" data-cgc-confirm-by>' . esc_html(
					/* translators: %s: date and time. */
					sprintf( __( 'If you do nothing, this result is confirmed on %s.', 'cgc' ), Admin::date_long( $left->modify( '+' . ResultService::confirm_hours() . ' hours' )->format( 'Y-m-d H:i:s' ) ) )
				) . '</p>';
			}
			PortalMatches::form_open( 'cgc_result_confirm', $match_id );
			echo '<button type="submit" class="cgc-portal__button">' . esc_html__( 'Confirm this result', 'cgc' ) . '</button></form>';
			echo '<h3 class="cgc-card__title">' . esc_html__( 'Dispute this result', 'cgc' ) . '</h3><p class="cgc-portal__help">' . esc_html__( 'If it is wrong, say why. You can add your own scorecard below. An organiser looks at both and decides. The decision is final.', 'cgc' ) . ' ' . wp_kses_post( self::process_help() ) . '</p>';
			self::form( $fixture, 'cgc_result_dispute', __( 'Dispute the result', 'cgc' ), true );
		} elseif ( MatchRepository::SUBMITTED === $status && $core > 0 ) {
			echo '<p class="cgc-portal__help">' . esc_html__( 'Waiting for the other team to confirm or dispute it.', 'cgc' ) . '</p>';
		}
		if ( MatchRepository::DISPUTED === $status ) {
			echo '<p class="cgc-portal__notice" role="status" data-cgc-disputed>' . esc_html__( 'This result is disputed. An organiser will decide, and may message both teams. The decision is final.', 'cgc' ) . ' ' . wp_kses_post( self::process_help() ) . '</p>';
		}
	}

	/**
	 * A sentence that points to "CGC support's dispute process" (a placeholder link until CGC gives the address). Safe HTML.
	 */
	private static function process_help(): string {
		return wp_kses(
			esc_html__( 'For the real process, see', 'cgc' ) . ' ' . DisputeService::process_link() . '.',
			array(
				'a' => array(
					'href'                     => array(),
					'target'                   => array(),
					'rel'                      => array(),
					'aria-disabled'            => array(),
					'data-cgc-dispute-process' => array(),
				),
			)
		);
	}

	/**
	 * Who has confirmed a result. Sending the scorecard confirms it for the team that sent it; the other team confirms
	 * it, or it is confirmed automatically when the confirm window passes with no answer.
	 *
	 * @param array<string, mixed> $fixture Match row with names.
	 * @param array<string, mixed> $result  Result row.
	 */
	private static function confirmations( array $fixture, array $result ): void {
		$status = (string) $result['status'];
		if ( ! in_array( $status, array( ResultService::SUBMITTED, ResultService::CONFIRMED, ResultService::AUTO_CONFIRMED ), true ) || 'admin' === (string) ( $result['source'] ?? '' ) ) {
			return;
		}
		$sender = (int) ( $result['computed']['submitted_team_id'] ?? 0 );
		if ( $sender <= 0 ) {
			return;
		}
		echo '<ul class="cgc-portal__help" data-cgc-confirmations>';
		foreach ( array( (int) $fixture['team_a_id'], (int) $fixture['team_b_id'] ) as $team ) {
			if ( $team === $sender ) {
				$text = __( 'confirmed (sent the scorecard)', 'cgc' );
			} elseif ( ResultService::CONFIRMED === $status ) {
				$text = __( 'confirmed', 'cgc' );
			} elseif ( ResultService::AUTO_CONFIRMED === $status ) {
				$text = __( 'confirmed automatically (no answer in time)', 'cgc' );
			} else {
				$text = __( 'has not confirmed yet', 'cgc' );
			}
			echo '<li data-cgc-team-confirmed="' . esc_attr( (string) $team ) . '">' . esc_html( MatchRepository::team_name( $team ) . ': ' . $text ) . '</li>';
		}
		echo '</ul>';
	}

	/**
	 * A result in words, with the hole by hole record.
	 *
	 * @param array<string, mixed> $fixture Match row with names.
	 * @param array<string, mixed> $result  Result row.
	 */
	public static function summary( array $fixture, array $result ): void {
		$computed = (array) $result['computed'];
		$labels   = array(
			ResultService::SUBMITTED      => __( 'Waiting for confirmation', 'cgc' ),
			ResultService::DISPUTED       => __( 'Disputed', 'cgc' ),
			ResultService::CONFIRMED      => __( 'Confirmed by both teams', 'cgc' ),
			ResultService::AUTO_CONFIRMED => __( 'Confirmed automatically (no answer in time)', 'cgc' ),
		);
		if ( 'admin_override' === (string) ( $computed['method'] ?? '' ) && ResultService::CONFIRMED === (string) $result['status'] ) {
			$labels[ ResultService::CONFIRMED ] = __( 'Decided by an organiser', 'cgc' );
		}
		$method = array(
			ScorecardEngine::SUDDEN_DEATH => __( 'sudden death', 'cgc' ),
			ScorecardEngine::PUTT_OFF     => __( 'putt-off', 'cgc' ),
			'admin_override'              => __( 'organiser ruling', 'cgc' ),
		);
		echo '<p data-cgc-result="' . esc_attr( (string) $result['status'] ) . '"><strong>' . esc_html( MatchRepository::team_name( (int) $result['winner_team_id'] ) ) . '</strong> ' . esc_html(
			/* translators: 1: margin text such as 3&2, 2: how it was decided. */
			sprintf( __( 'won (%1$s)%2$s.', 'cgc' ), (string) $result['margin_text'], isset( $method[ (string) ( $computed['method'] ?? '' ) ] ) ? ', ' . $method[ (string) $computed['method'] ] : '' )
		) . ' <span class="cgc-portal__badge">' . esc_html( $labels[ (string) $result['status'] ] ?? (string) $result['status'] ) . '</span></p>';
		if ( ! empty( $computed['tiebreak']['detail'] ) ) {
			echo '<p class="cgc-portal__help">' . esc_html( (string) $computed['tiebreak']['detail'] ) . '</p>';
		}
		if ( ! empty( $computed['ruling'] ) ) {
			echo '<p class="cgc-portal__help">' . esc_html( (string) $computed['ruling'] ) . '</p>';
		}
		unset( $fixture );
		if ( is_array( $computed['holes'] ?? null ) && array() !== $computed['holes'] ) {
			// The saved scores of every player (P is a pick-up), so the other team can check them before confirming.
			$players = (array) ( $computed['players'] ?? array() );
			echo '<p class="cgc-portal__help">' . esc_html__( 'The scorecard, hole by hole: what each player scored (P is a pick-up), the better net score of each team, and the match.', 'cgc' ) . '</p><div class="cgc-portal__scroll" tabindex="0" role="region" aria-label="' . esc_attr__( 'Scorecard', 'cgc' ) . '"><table class="cgc-portal__scorecard" data-cgc-holes><thead><tr><th>' . esc_html__( 'Hole', 'cgc' ) . '</th>';
			foreach ( $players as $info ) {
				echo '<th>' . esc_html( (string) $info['name'] ) . '</th>';
			}
			echo '<th>' . esc_html__( 'Team A net', 'cgc' ) . '</th><th>' . esc_html__( 'Team B net', 'cgc' ) . '</th><th>' . esc_html__( 'Match', 'cgc' ) . '</th></tr></thead><tbody>';
			foreach ( $computed['holes'] as $hole ) {
				$state = 0 === (int) $hole['lead'] ? 'AS' : abs( (int) $hole['lead'] ) . ' UP ' . ( (int) $hole['lead'] > 0 ? 'A' : 'B' );
				echo '<tr><td>' . esc_html( (string) $hole['hole'] ) . '</td>';
				foreach ( array_keys( $players ) as $player_id ) {
					$mine = (array) ( $result['scores'][ $player_id ] ?? array() );
					// A missing score (a card saved before blanks were refused) stays blank; only a stored null is a pick-up.
					$number = (int) $hole['hole'];
					$text   = array_key_exists( $number, $mine ) ? ( null === $mine[ $number ] ? 'P' : (string) $mine[ $number ] ) : '';
					echo '<td>' . esc_html( $text ) . '</td>';
				}
				echo '<td>' . esc_html( null === $hole['net_a'] ? '-' : (string) $hole['net_a'] ) . '</td><td>' . esc_html( null === $hole['net_b'] ? '-' : (string) $hole['net_b'] ) . '</td><td>' . esc_html( $state ) . '</td></tr>';
			}
			echo '</tbody></table></div>';
		}
	}

	/**
	 * The scorecard form (also the dispute form, which adds a reason).
	 *
	 * @param array<string, mixed> $fixture  Match row with names.
	 * @param string               $action   Handler name.
	 * @param string               $button   Button text.
	 * @param bool                 $dispute  Whether this is the dispute form (a reason, and the scorecard is optional).
	 */
	private static function form( array $fixture, string $action, string $button, bool $dispute ): void {
		$sides = MatchHandicaps::for_match( $fixture, false );
		if ( is_wp_error( $sides ) ) {
			echo '<p class="cgc-portal__help" data-cgc-no-scorecard>' . esc_html( $sides->get_error_message() ) . '</p>';
			if ( ! $dispute ) {
				return;
			}
		}
		PortalMatches::form_open( $action, (int) $fixture['id'] );
		if ( $dispute ) {
			echo '<p><label>' . esc_html__( 'What is wrong?', 'cgc' ) . ' <textarea name="reason" rows="3" required maxlength="1000"></textarea></label></p>';
		}
		if ( ! is_wp_error( $sides ) ) {
			echo '<div class="cgc-portal__scroll" tabindex="0" role="region" aria-label="' . esc_attr__( 'Scorecard', 'cgc' ) . '"><table class="cgc-portal__scorecard" data-cgc-scorecard><thead><tr><th scope="col">' . esc_html__( 'Hole', 'cgc' ) . '</th><th scope="col">' . esc_html__( 'Par', 'cgc' ) . '</th><th scope="col">' . esc_html__( 'SI', 'cgc' ) . '</th>';
			$players = array();
			foreach ( array( 'a', 'b' ) as $key ) {
				foreach ( $sides[ $key ] as $player ) {
					$players[] = $player;
					echo '<th scope="col">' . esc_html( ( 'a' === $key ? (string) $fixture['team_a_name'] : (string) $fixture['team_b_name'] ) . ': ' . $player['name'] ) . ' <span class="cgc-portal__help">' . esc_html(
						/* translators: %d: strokes received in the match. */
						sprintf( __( '(%d strokes)', 'cgc' ), $player['strokes'] )
					) . '</span></th>';
				}
			}
			echo '</tr></thead><tbody>';
			$by_hole = array();
			foreach ( $players as $player ) {
				$by_hole[ $player['player_id'] ] = ScorecardEngine::strokes_by_hole( $sides['tee'], $player['strokes'] );
			}
			for ( $number = 1; $number <= self::LAST_HOLE; $number++ ) {
				$hole = $sides['tee']->hole( $number );
				if ( null === $hole ) {
					continue;
				}
				echo '<tr data-hole="' . esc_attr( (string) $number ) . '"' . ( $number > 18 ? ' class="cgc-portal__extra"' : '' ) . '><th scope="row">' . esc_html( $number > 18 ? sprintf( /* translators: %d: hole number. */ __( '%d (sudden death)', 'cgc' ), $number ) : (string) $number ) . '</th><td>' . esc_html( (string) $hole->par ) . '</td><td>' . esc_html( (string) $hole->si ) . '</td>';
				foreach ( $players as $player ) {
					$strokes = $by_hole[ $player['player_id'] ][ $hole->hole ] ?? 0;
					echo '<td><input type="text" inputmode="numeric" maxlength="2" size="2" pattern="[0-9]{1,2}|[PpXx-]" name="gross[' . esc_attr( (string) $player['player_id'] ) . '][' . esc_attr( (string) $number ) . ']" aria-label="' . esc_attr(
						/* translators: 1: player, 2: hole number. */
						sprintf( __( '%1$s, hole %2$d', 'cgc' ), $player['name'], $number )
					) . '"' . ( $number > 18 ? '' : '' ) . '>' . ( 0 !== $strokes ? ' <span class="cgc-portal__stroke" title="' . esc_attr__( 'Strokes received on this hole', 'cgc' ) . '">' . esc_html( ( $strokes > 0 ? '+' : '' ) . (string) $strokes ) . '</span>' : '' ) . '</td>';
				}
				echo '</tr>';
			}
			echo '</tbody></table></div>';
			wp_enqueue_script( 'cgc-scorecard', plugins_url( 'assets/cgc-scorecard.js', CGC_PLUGIN_FILE ), array(), CGC_VERSION . '.' . (string) filemtime( dirname( CGC_PLUGIN_FILE ) . '/assets/cgc-scorecard.js' ), true );
			echo '<p><button type="button" class="cgc-portal__button cgc-portal__button--secondary" data-cgc-add-hole data-label="' . esc_attr__( 'sudden death', 'cgc' ) . '">' . esc_html__( 'Add another sudden-death hole', 'cgc' ) . '</button></p>';
			echo '<p class="cgc-portal__help">' . esc_html__( 'Holes 19 to 36 are only for a match that is level after 18 and is settled by sudden death. Leave them empty otherwise.', 'cgc' ) . '</p>';
			echo '<fieldset class="cgc-portal__putt"><legend>' . esc_html__( 'Putt-off (only if the match is level and the course does not allow sudden death)', 'cgc' ) . '</legend><p class="cgc-portal__help">' . esc_html__( 'Every player holes one putt from 7 ft. The team that holes most wins. If still level, repeat from 8, 9 and 10 ft (Rule 5.11).', 'cgc' ) . '</p>';
			echo '<label>' . esc_html__( 'Putt-off winner', 'cgc' ) . ' <select name="putt_off_winner"><option value="">' . esc_html__( 'No putt-off', 'cgc' ) . '</option><option value="a">' . esc_html( (string) $fixture['team_a_name'] ) . '</option><option value="b">' . esc_html( (string) $fixture['team_b_name'] ) . '</option></select></label> ';
			echo '<label>' . esc_html__( 'What happened', 'cgc' ) . ' <input type="text" name="putt_off_detail" maxlength="500" placeholder="' . esc_attr__( '7 ft: 2 holed against 1', 'cgc' ) . '"></label></fieldset>';
		}
		if ( ! $dispute ) {
			echo '<p><label>' . esc_html__( 'When did you finish playing? (leave blank if you finished just now)', 'cgc' ) . ' <input type="datetime-local" name="finished_at"></label></p>';
		}
		echo '<button type="submit" class="cgc-portal__button">' . esc_html( $button ) . '</button></form>';
	}
}
