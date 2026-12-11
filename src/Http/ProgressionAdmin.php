<?php
/**
 * Admin screen for how the brackets move: approvals, 2nd Chance overflow decisions, result overrides and disqualification.
 *
 * @package CGC\Championship
 */

declare(strict_types=1);

namespace CGC\Championship\Http;

use CGC\Championship\Domain\Bracket\ResultOverride;
use CGC\Championship\Domain\Presentation\Display;
use CGC\Championship\Infrastructure\MatchQueries;
use CGC\Championship\Infrastructure\MatchRepository;
use CGC\Championship\Infrastructure\ProgressionService;
use CGC\Championship\Infrastructure\TeamRepository;
use CGC\Championship\Settings;

/**
 * Built from the shared blueworx-admin-design system. Every action posts to admin-post.php with a nonce and a
 * capability check; ProgressionService writes the audit entries.
 */
final class ProgressionAdmin {

	private const PAGE = 'cgc-progression';

	/**
	 * Hooks the form handlers.
	 */
	public static function register(): void {
		add_action( 'admin_post_cgc_progression_setting', array( self::class, 'handle_setting' ) );
		add_action( 'admin_post_cgc_progression_approve', array( self::class, 'handle_approve' ) );
		add_action( 'admin_post_cgc_progression_overflow', array( self::class, 'handle_overflow' ) );
		add_action( 'admin_post_cgc_progression_override', array( self::class, 'handle_override' ) );
		add_action( 'admin_post_cgc_progression_flag', array( self::class, 'handle_flag' ) );
		add_action( 'admin_post_cgc_progression_dq', array( self::class, 'handle_dq' ) );
	}

	/**
	 * Adds the screen under the CGC menu.
	 *
	 * @param string $menu_slug Slug of the parent menu.
	 */
	public static function add_menu( string $menu_slug ): void {
		Admin::register_screen( (string) add_submenu_page( $menu_slug, __( 'Progression', 'cgc' ), __( 'Progression', 'cgc' ), 'cgc_override_results', self::PAGE, array( self::class, 'page' ) ) );
	}

	/**
	 * Loads the drawer script on this screen.
	 *
	 * @param string $hook Hook suffix.
	 */
	public static function enqueue( string $hook ): void {
		if ( false === strpos( $hook, self::PAGE ) ) {
			return;
		}
		wp_enqueue_script( 'cgc-progression', plugins_url( 'assets/cgc-progression.js', CGC_PLUGIN_FILE ), array(), CGC_VERSION . '.' . (string) filemtime( dirname( CGC_PLUGIN_FILE ) . '/assets/cgc-progression.js' ), true );
	}

	/**
	 * The screen.
	 */
	public static function page(): void {
		if ( ! current_user_can( 'cgc_override_results' ) ) {
			wp_die( esc_html__( 'You do not have permission to see this page.', 'cgc' ), '', array( 'response' => 403 ) );
		}
		Admin::open( __( 'Progression', 'cgc' ), __( 'How winners and losers move through the brackets, and where an organiser steps in.', 'cgc' ) );

		foreach ( ProgressionService::guarantee_misses() as $miss ) {
			echo '<div class="bw-notice bw-notice--warning" role="status" data-cgc-guarantee-miss><i class="bw-icon bw-notice__icon" data-lucide="triangle-alert"></i><div class="bw-notice__body"><p class="bw-notice__text">' . esc_html(
				sprintf(
					/* translators: 1: group name, 2: number of teams. */
					_n( '%1$s: the two-match guarantee is not met for %2$d team (a team with a bye lost its first match and this group only sends Round 1 losers to 2nd Chance).', '%1$s: the two-match guarantee is not met for %2$d teams (teams with a bye lost their first match and this group only sends Round 1 losers to 2nd Chance).', $miss['teams'], 'cgc' ),
					$miss['name'],
					$miss['teams']
				)
			) . '</p></div></div>';
		}

		self::settings_card();
		self::overflow_card();
		self::held_card();
		self::flags_card();
		self::matches_card();
		self::dq_card();
		self::drawer();
		Admin::close();
	}

	/**
	 * The "Auto-advance winners" setting.
	 */
	private static function settings_card(): void {
		$on = (bool) Settings::get( 'auto_advance', true );
		echo '<section class="bw-card"><div class="bw-card__head"><div class="bw-card__titles"><h2 class="bw-card__title">' . esc_html__( 'Auto-advance winners', 'cgc' ) . '</h2></div></div><div class="bw-card__body">';
		echo '<p class="bw-field__help">' . esc_html__( 'On: a final result moves the winner into the next match at once, and the loser of a team\'s first played match drops to the 2nd Chance Bracket. Off: every advance waits here until you approve it.', 'cgc' ) . '</p>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" data-cgc-setting><input type="hidden" name="action" value="cgc_progression_setting">';
		wp_nonce_field( 'cgc_progression_setting', '_cgc_nonce', false );
		echo '<div class="bw-fields"><div class="bw-field"><label class="bw-field__label" for="cgc-auto-advance">' . esc_html__( 'Move winners on', 'cgc' ) . '</label><span class="bw-select"><select id="cgc-auto-advance" class="bw-select__el" name="auto_advance">';
		echo '<option value="1"' . selected( $on, true, false ) . '>' . esc_html__( 'Automatically', 'cgc' ) . '</option>';
		echo '<option value="0"' . selected( $on, false, false ) . '>' . esc_html__( 'After an organiser approves', 'cgc' ) . '</option>';
		echo '</select></span></div></div><p><button type="submit" class="bw-btn bw-btn--primary">' . esc_html__( 'Save', 'cgc' ) . '</button></p></form>';
		echo '</div></section>';
	}

	/**
	 * Matches that are blocked because 2nd Chance Round 2 is full.
	 */
	private static function overflow_card(): void {
		$rows = ProgressionService::overflows();
		echo '<section class="bw-card bw-card--flush" data-cgc-overflow><div class="bw-card__head"><div class="bw-card__titles"><h2 class="bw-card__title">' . esc_html__( 'Needs a 2nd Chance decision', 'cgc' ) . '</h2></div></div><div class="bw-card__body">';
		if ( array() === $rows ) {
			Admin::empty_state( __( 'Nothing waiting', 'cgc' ), __( 'When a team with a bye loses in Round 2 and 2nd Chance Round 2 has no free place, the match waits here and nothing advances until you decide.', 'cgc' ) );
		}
		foreach ( $rows as $row ) {
			$id = (int) $row['id'];
			echo '<div class="bw-card__body" data-overflow="' . esc_attr( (string) $id ) . '"><p><strong>' . esc_html( (string) $row['code'] ) . '</strong> ' . esc_html( (string) $row['team_a_name'] . ' v ' . (string) $row['team_b_name'] ) . '</p>';
			echo '<p>' . esc_html(
				sprintf(
					/* translators: %s: team name. */
					__( '%s had a bye and lost its first match, so it should drop to 2nd Chance Round 2, but every reserved place there is taken. Nothing in this match has moved on. Choose what happens.', 'cgc' ),
					(string) $row['loser_name']
				)
			) . '</p>';
			echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="cgc_progression_overflow"><input type="hidden" name="match_id" value="' . esc_attr( (string) $id ) . '">';
			wp_nonce_field( 'cgc_progression_overflow', '_cgc_nonce', false );
			echo '<div class="bw-fields">';
			echo '<div class="bw-field"><label class="bw-field__label" for="cgc-ov-decision-' . esc_attr( (string) $id ) . '">' . esc_html__( 'Decision', 'cgc' ) . '</label><span class="bw-select"><select id="cgc-ov-decision-' . esc_attr( (string) $id ) . '" class="bw-select__el" name="decision">';
			echo '<option value="play_in">' . esc_html__( 'Add a 2nd Chance play-in inside the Round 2 window', 'cgc' ) . '</option>';
			echo '<option value="guarantee">' . esc_html__( 'Award a non-qualifying guarantee match', 'cgc' ) . '</option>';
			echo '<option value="eliminate">' . esc_html__( 'No extra match: the guarantee is missed', 'cgc' ) . '</option>';
			echo '</select></span></div>';
			echo '<div class="bw-field"><label class="bw-field__label" for="cgc-ov-playin-' . esc_attr( (string) $id ) . '">' . esc_html__( 'Play-in: plays the team in 2nd Chance Round 2', 'cgc' ) . '</label><span class="bw-select"><select id="cgc-ov-playin-' . esc_attr( (string) $id ) . '" class="bw-select__el" name="play_in_opponent"><option value="">' . esc_html__( 'Choose a team', 'cgc' ) . '</option>';
			foreach ( $row['play_in_teams'] as $team_id => $name ) {
				echo '<option value="' . esc_attr( (string) $team_id ) . '">' . esc_html( (string) $name ) . '</option>';
			}
			echo '</select></span></div>';
			echo '<div class="bw-field"><label class="bw-field__label" for="cgc-ov-guarantee-' . esc_attr( (string) $id ) . '">' . esc_html__( 'Guarantee match: plays', 'cgc' ) . '</label><span class="bw-select"><select id="cgc-ov-guarantee-' . esc_attr( (string) $id ) . '" class="bw-select__el" name="guarantee_opponent"><option value="">' . esc_html__( 'Choose a team', 'cgc' ) . '</option>';
			foreach ( $row['group_teams'] as $team_id => $name ) {
				echo '<option value="' . esc_attr( (string) $team_id ) . '">' . esc_html( (string) $name ) . '</option>';
			}
			echo '</select></span></div>';
			echo '<div class="bw-field"><label class="bw-field__label" for="cgc-ov-reason-' . esc_attr( (string) $id ) . '">' . esc_html__( 'Reason', 'cgc' ) . '</label><input type="text" class="bw-input" id="cgc-ov-reason-' . esc_attr( (string) $id ) . '" name="reason" required maxlength="500"></div>';
			echo '</div><p><button type="submit" class="bw-btn bw-btn--primary">' . esc_html__( 'Save decision and move the winner on', 'cgc' ) . '</button></p></form></div>';
		}
		echo '</div></section>';
	}

	/**
	 * Matches whose advance waits for approval.
	 */
	private static function held_card(): void {
		$rows = ProgressionService::held();
		echo '<section class="bw-card bw-card--flush" data-cgc-held><div class="bw-card__head"><div class="bw-card__titles"><h2 class="bw-card__title">' . esc_html__( 'Waiting for approval', 'cgc' ) . '</h2></div></div><div class="bw-card__body">';
		if ( array() === $rows ) {
			Admin::empty_state( __( 'Nothing waiting', 'cgc' ), __( 'With Auto-advance winners off, finished matches wait here until you approve their advance.', 'cgc' ) );
		} else {
			echo '<div class="bw-tablescroll"><table class="bw-table"><thead><tr><th>' . esc_html__( 'Match', 'cgc' ) . '</th><th>' . esc_html__( 'Winner', 'cgc' ) . '</th><th></th></tr></thead><tbody>';
			foreach ( $rows as $row ) {
				echo '<tr data-held="' . esc_attr( (string) $row['id'] ) . '"><td><strong>' . esc_html( (string) $row['code'] ) . '</strong><span class="bw-table__sub">' . esc_html( (string) $row['team_a_name'] . ' v ' . (string) $row['team_b_name'] ) . '</span></td><td>' . esc_html( empty( $row['winner_team_id'] ) ? __( 'No winner', 'cgc' ) : MatchRepository::team_name( (int) $row['winner_team_id'] ) ) . '</td><td>';
				echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="bw-toolbar"><input type="hidden" name="action" value="cgc_progression_approve"><input type="hidden" name="match_id" value="' . esc_attr( (string) $row['id'] ) . '">';
				wp_nonce_field( 'cgc_progression_approve', '_cgc_nonce', false );
				echo '<button type="submit" class="bw-btn bw-btn--primary bw-btn--sm">' . esc_html__( 'Approve advance', 'cgc' ) . '</button></form></td></tr>';
			}
			echo '</tbody></table></div>';
			echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="cgc_progression_approve"><input type="hidden" name="match_id" value="0">';
			wp_nonce_field( 'cgc_progression_approve', '_cgc_nonce', false );
			echo '<p><button type="submit" class="bw-btn bw-btn--secondary">' . esc_html__( 'Approve all', 'cgc' ) . '</button></p></form>';
		}
		echo '</div></section>';
	}

	/**
	 * Played matches an override could not rewrite.
	 */
	private static function flags_card(): void {
		$rows = ProgressionService::flags();
		if ( array() === $rows ) {
			return;
		}
		echo '<section class="bw-card bw-card--flush" data-cgc-flags><div class="bw-card__head"><div class="bw-card__titles"><h2 class="bw-card__title">' . esc_html__( 'Played matches to look at', 'cgc' ) . '</h2></div></div><div class="bw-card__body"><p class="bw-field__help">' . esc_html__( 'A result you overrode feeds these matches, but they had already been played, so they were left as they are.', 'cgc' ) . '</p>';
		echo '<div class="bw-tablescroll"><table class="bw-table"><thead><tr><th>' . esc_html__( 'Match', 'cgc' ) . '</th><th>' . esc_html__( 'Why', 'cgc' ) . '</th><th></th></tr></thead><tbody>';
		foreach ( $rows as $row ) {
			echo '<tr data-flag="' . esc_attr( (string) $row['id'] ) . '"><td><strong>' . esc_html( (string) $row['code'] ) . '</strong><span class="bw-table__sub">' . esc_html( (string) $row['team_a_name'] . ' v ' . (string) $row['team_b_name'] ) . '</span></td><td>' . esc_html( (string) $row['reason'] ) . '</td><td>';
			echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="bw-toolbar"><input type="hidden" name="action" value="cgc_progression_flag"><input type="hidden" name="match_id" value="' . esc_attr( (string) $row['id'] ) . '">';
			wp_nonce_field( 'cgc_progression_flag', '_cgc_nonce', false );
			echo '<label class="screen-reader-text" for="cgc-flag-' . esc_attr( (string) $row['id'] ) . '">' . esc_html__( 'What you did about it', 'cgc' ) . '</label><input type="text" class="bw-input bw-input--sm" id="cgc-flag-' . esc_attr( (string) $row['id'] ) . '" name="reason" placeholder="' . esc_attr__( 'What you did about it', 'cgc' ) . '" required maxlength="500"> <button type="submit" class="bw-btn bw-btn--secondary bw-btn--sm">' . esc_html__( 'Mark as looked at', 'cgc' ) . '</button></form></td></tr>';
		}
		echo '</tbody></table></div></div></section>';
	}

	/**
	 * Every match that can take a result, each with a button that opens the override drawer.
	 */
	private static function matches_card(): void {
		$window = Display::page_window( MatchQueries::count_for_admin(), isset( $_GET['paged'] ) ? absint( $_GET['paged'] ) : 1, 200 ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only paging.
		$rows   = MatchQueries::for_admin( $window['per_page'], 1, $window['offset'] );
		echo '<section class="bw-card bw-card--flush"><div class="bw-card__head"><div class="bw-card__titles"><h2 class="bw-card__title">' . esc_html__( 'Override a result', 'cgc' ) . '</h2></div></div><div class="bw-card__body">';
		if ( array() === $rows ) {
			Admin::empty_state( __( 'No matches yet', 'cgc' ), __( 'Matches appear here when a draw is published and both teams are known.', 'cgc' ) );
		} else {
			echo '<div class="bw-tablescroll"><table class="bw-table" data-cgc-override-list><thead><tr><th>' . esc_html__( 'Match', 'cgc' ) . '</th><th>' . esc_html__( 'Teams', 'cgc' ) . '</th><th>' . esc_html__( 'Status', 'cgc' ) . '</th><th>' . esc_html__( 'Result', 'cgc' ) . '</th><th></th></tr></thead><tbody>';
			foreach ( $rows as $row ) {
				if ( 'pending_opponent' === (string) $row['status'] ) {
					continue;
				}
				$fixture = MatchRepository::with_names( $row );
				$result  = empty( $fixture['result_method'] ) ? '-' : str_replace( '_', ' ', (string) $fixture['result_method'] ) . ( empty( $fixture['winner_team_id'] ) ? '' : ': ' . MatchRepository::team_name( (int) $fixture['winner_team_id'] ) );
				echo '<tr data-match="' . esc_attr( (string) $fixture['id'] ) . '"><td>' . esc_html( (string) $fixture['code'] ) . '</td><td>' . esc_html( (string) $fixture['team_a_name'] . ' v ' . (string) $fixture['team_b_name'] ) . '</td><td><span class="bw-badge bw-badge--neutral">' . esc_html( MatchAdmin::status_label( $fixture ) ) . '</span></td><td>' . esc_html( $result ) . '</td><td>';
				echo '<button type="button" class="bw-btn bw-btn--secondary bw-btn--sm" data-cgc-override data-match="' . esc_attr( (string) $fixture['id'] ) . '" data-code="' . esc_attr( (string) $fixture['code'] ) . '" data-team-a="' . esc_attr( (string) $fixture['team_a_id'] ) . '" data-name-a="' . esc_attr( (string) $fixture['team_a_name'] ) . '" data-team-b="' . esc_attr( (string) $fixture['team_b_id'] ) . '" data-name-b="' . esc_attr( (string) $fixture['team_b_name'] ) . '">' . esc_html__( 'Override', 'cgc' ) . '</button></td></tr>';
			}
			echo '</tbody></table></div>';
			ControlRoom::pager( $window, array( 'page' => self::PAGE ) );
		}
		echo '</div></section>';
	}

	/**
	 * Disqualify a team.
	 */
	private static function dq_card(): void {
		$teams = TeamRepository::list_for_admin( Admin::tournament_id() );
		echo '<section class="bw-card" data-cgc-dq><div class="bw-card__head"><div class="bw-card__titles"><h2 class="bw-card__title">' . esc_html__( 'Disqualify a team', 'cgc' ) . '</h2></div></div><div class="bw-card__body">';
		echo '<p class="bw-field__help">' . esc_html__( 'Each unplayed match of the team ends as a forfeit for its opponent, who moves on. Played results are not changed.', 'cgc' ) . '</p>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="cgc_progression_dq">';
		wp_nonce_field( 'cgc_progression_dq', '_cgc_nonce', false );
		echo '<div class="bw-fields"><div class="bw-field"><label class="bw-field__label" for="cgc-dq-team">' . esc_html__( 'Team', 'cgc' ) . '</label><span class="bw-select"><select id="cgc-dq-team" class="bw-select__el" name="team_id" required><option value="">' . esc_html__( 'Choose a team', 'cgc' ) . '</option>';
		foreach ( $teams as $team ) {
			if ( in_array( (string) $team['status'], array( 'withdrawn', 'dq', 'draft' ), true ) ) {
				continue;
			}
			echo '<option value="' . esc_attr( (string) $team['id'] ) . '">' . esc_html( (string) $team['name'] ) . '</option>';
		}
		echo '</select></span></div><div class="bw-field"><label class="bw-field__label" for="cgc-dq-reason">' . esc_html__( 'Reason', 'cgc' ) . '</label><input type="text" class="bw-input" id="cgc-dq-reason" name="reason" required maxlength="500"></div></div>';
		echo '<p><button type="submit" class="bw-btn bw-btn--danger">' . esc_html__( 'Disqualify the team', 'cgc' ) . '</button></p></form></div></section>';
	}

	/**
	 * The override panel, the design system's Modal. One panel for the page: the script fills in the match when a row's
	 * button is pressed. While closed, it sits in a plain hidden wrapper, so nothing of it is drawn. The panel is inside
	 * its cover, so no theme can put the cover on top of it. The form stays outside and the fields join it with the form
	 * attribute, so the panel's head, body and foot keep the design system's own layout.
	 */
	private static function drawer(): void {
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" id="cgc-override-form"><input type="hidden" name="action" value="cgc_progression_override"><input type="hidden" name="match_id" value="" data-cgc-drawer-match>';
		wp_nonce_field( 'cgc_progression_override', '_cgc_nonce', false );
		echo '</form>';
		echo '<div data-cgc-drawer-wrap hidden><div class="bw-scrim" data-cgc-scrim>';
		echo '<div class="bw-modal" role="dialog" aria-modal="true" aria-label="' . esc_attr__( 'Override a result', 'cgc' ) . '" data-cgc-drawer>';
		echo '<div class="bw-modal__head"><div><h2 class="bw-modal__title">' . esc_html__( 'Override a result', 'cgc' ) . '</h2><p class="bw-modal__sub" data-cgc-drawer-title></p></div>';
		echo '<button type="button" class="bw-iconbtn" aria-label="' . esc_attr__( 'Close', 'cgc' ) . '" title="' . esc_attr__( 'Close', 'cgc' ) . '" data-cgc-drawer-close><i class="bw-icon" data-lucide="x"></i></button></div>';
		echo '<div class="bw-modal__body"><div class="bw-fields">';
		echo '<div class="bw-field"><label class="bw-field__label" for="cgc-drawer-method">' . esc_html__( 'How the match ended', 'cgc' ) . '</label><span class="bw-select"><select id="cgc-drawer-method" class="bw-select__el" name="method" form="cgc-override-form" data-cgc-drawer-method>';
		$labels = array(
			'walkover'       => __( 'Walkover', 'cgc' ),
			'forfeit'        => __( 'Forfeit', 'cgc' ),
			'double_forfeit' => __( 'Double forfeit (no winner)', 'cgc' ),
			'coin_toss'      => __( 'Coin toss', 'cgc' ),
			'putt_off'       => __( 'Putt-off', 'cgc' ),
			'admin_decision' => __( 'Admin decision', 'cgc' ),
		);
		foreach ( ResultOverride::methods() as $method ) {
			echo '<option value="' . esc_attr( $method ) . '">' . esc_html( $labels[ $method ] ?? $method ) . '</option>';
		}
		echo '</select></span></div>';
		// The winner field goes away for a double forfeit: the plain wrapper is what is hidden, so the field keeps its own layout.
		echo '<div data-cgc-drawer-winner-field><div class="bw-field"><label class="bw-field__label" for="cgc-drawer-winner">' . esc_html__( 'Winner', 'cgc' ) . '</label><span class="bw-select"><select id="cgc-drawer-winner" class="bw-select__el" name="winner" form="cgc-override-form" data-cgc-drawer-winner></select></span></div></div>';
		echo '<div class="bw-field"><label class="bw-field__label" for="cgc-drawer-reason">' . esc_html__( 'Reason (kept in the audit log)', 'cgc' ) . '</label><textarea class="bw-textarea" id="cgc-drawer-reason" name="reason" form="cgc-override-form" required maxlength="500"></textarea></div>';
		echo '</div><p class="bw-field__help">' . esc_html__( 'Matches that follow and have not been played are changed to match. A later match that has been played is flagged and left as it is.', 'cgc' ) . '</p></div>';
		echo '<div class="bw-modal__foot"><button type="button" class="bw-btn bw-btn--secondary" data-cgc-drawer-close>' . esc_html__( 'Cancel', 'cgc' ) . '</button><button type="submit" class="bw-btn bw-btn--primary" form="cgc-override-form">' . esc_html__( 'Save the override', 'cgc' ) . '</button></div>';
		echo '</div></div></div>';
	}

	/**
	 * Saves the auto-advance setting.
	 */
	public static function handle_setting(): void {
		self::guard( 'cgc_progression_setting', 'cgc_manage_tournament' );
		Admin::back( self::PAGE, ProgressionService::set_auto_advance( '1' === self::post_text( 'auto_advance' ) ), __( 'Saved.', 'cgc' ) );
	}

	/**
	 * Approves one held advance, or all of them (match id 0).
	 */
	public static function handle_approve(): void {
		self::guard( 'cgc_progression_approve', 'cgc_override_results' );
		$match_id = self::post_int( 'match_id' );
		if ( 0 === $match_id ) {
			$count = ProgressionService::approve_all( get_current_user_id() );
			Admin::back(
				self::PAGE,
				is_wp_error( $count ) ? $count : true,
				is_wp_error( $count ) ? '' : sprintf(
					/* translators: %d: number of matches. */
					_n( '%d advance approved.', '%d advances approved.', $count, 'cgc' ),
					$count
				)
			);
		}
		Admin::back( self::PAGE, ProgressionService::approve( $match_id, '', get_current_user_id() ), __( 'Advance approved.', 'cgc' ) );
	}

	/**
	 * Saves a 2nd Chance overflow decision.
	 */
	public static function handle_overflow(): void {
		self::guard( 'cgc_progression_overflow', 'cgc_override_results' );
		$decision = self::post_text( 'decision' );
		$opponent = 'play_in' === $decision ? self::post_int( 'play_in_opponent' ) : self::post_int( 'guarantee_opponent' );
		$result   = ProgressionService::decide_overflow( self::post_int( 'match_id' ), $decision, $opponent, self::post_text( 'reason' ), get_current_user_id() );
		Admin::back( self::PAGE, is_wp_error( $result ) ? $result : true, __( 'Decision saved. The winner has moved on.', 'cgc' ) );
	}

	/**
	 * Overrides a result.
	 */
	public static function handle_override(): void {
		self::guard( 'cgc_progression_override', 'cgc_override_results' );
		$result = ProgressionService::override( self::post_int( 'match_id' ), self::post_text( 'method' ), self::post_int( 'winner' ), self::post_text( 'reason' ), get_current_user_id() );
		$text   = __( 'Result changed. Matches that follow were updated.', 'cgc' );
		if ( ! is_wp_error( $result ) && array() !== $result['flagged'] ) {
			$text = __( 'Result changed. A later match had already been played, so it was left as it is and flagged below.', 'cgc' );
		}
		Admin::back( self::PAGE, is_wp_error( $result ) ? $result : true, $text );
	}

	/**
	 * Marks a flag as looked at.
	 */
	public static function handle_flag(): void {
		self::guard( 'cgc_progression_flag', 'cgc_override_results' );
		Admin::back( self::PAGE, ProgressionService::clear_flag( self::post_int( 'match_id' ), self::post_text( 'reason' ), get_current_user_id() ), __( 'Marked as looked at.', 'cgc' ) );
	}

	/**
	 * Disqualifies a team.
	 */
	public static function handle_dq(): void {
		self::guard( 'cgc_progression_dq', 'cgc_override_results' );
		$result = ProgressionService::disqualify( self::post_int( 'team_id' ), self::post_text( 'reason' ), get_current_user_id() );
		$text   = '';
		if ( ! is_wp_error( $result ) ) {
			$text = sprintf(
				/* translators: %d: number of matches. */
				_n( 'Team disqualified. %d match ended as a forfeit.', 'Team disqualified. %d matches ended as forfeits.', $result['forfeits'], 'cgc' ),
				$result['forfeits']
			);
			if ( array() !== $result['needs_ruling'] ) {
				$text .= ' ' . __( 'A match with a result waiting still needs a ruling in CGC > Results.', 'cgc' );
			}
		}
		Admin::back( self::PAGE, is_wp_error( $result ) ? $result : true, $text );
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
