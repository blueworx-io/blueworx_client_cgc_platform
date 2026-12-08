<?php
/**
 * Entrants and teams: filters, region pickers, reserve approvals, CSV export.
 *
 * @package CGC\Championship
 */

declare(strict_types=1);

namespace CGC\Championship\Http;

use CGC\Championship\Domain\Presentation\Display;
use CGC\Championship\Infrastructure\GroupService;
use CGC\Championship\Infrastructure\RouteStatus;
use CGC\Championship\Infrastructure\TeamRepository;
use WP_Error;

/**
 * The team table of the organiser. Every list pages (50 a page), so 2,500 teams stay usable.
 */
final class EntrantsAdmin {

	private const PER_PAGE = 50;

	/**
	 * Hooks the form handlers.
	 */
	public static function register(): void {
		add_action( 'admin_post_cgc_entrant_region', array( self::class, 'handle_region' ) );
		add_action( 'admin_post_cgc_reserve_approve', array( self::class, 'handle_reserve' ) );
		add_action( 'admin_post_cgc_reserve_decline', array( self::class, 'handle_reserve_decline' ) );
		add_action( 'admin_post_cgc_export_teams', array( self::class, 'handle_export' ) );
	}

	/**
	 * The filters in the address.
	 *
	 * @return array{s: string, status: string, region: int}
	 */
	private static function filters(): array {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Read-only screen filters.
		return array(
			's'      => isset( $_GET['s'] ) ? sanitize_text_field( wp_unslash( (string) $_GET['s'] ) ) : '',
			'status' => isset( $_GET['status'] ) ? sanitize_key( wp_unslash( (string) $_GET['status'] ) ) : '',
			'region' => isset( $_GET['region'] ) ? (int) $_GET['region'] : -1,
		);
		// phpcs:enable
	}

	/**
	 * Teams that match the filters.
	 *
	 * @param list<array<string, mixed>>                    $teams   All teams.
	 * @param array{s: string, status: string, region: int} $filters Filters.
	 * @return list<array<string, mixed>>
	 */
	private static function filtered( array $teams, array $filters ): array {
		return array_values(
			array_filter(
				$teams,
				static function ( array $team ) use ( $filters ): bool {
					if ( '' !== $filters['s'] && false === stripos( (string) $team['name'] . ' ' . (string) $team['captain_name'], $filters['s'] ) ) {
						return false;
					}
					if ( '' !== $filters['status'] && (string) $team['status'] !== $filters['status'] ) {
						return false;
					}
					return $filters['region'] < 0 || (int) $team['region_id'] === $filters['region'];
				}
			)
		);
	}

	/**
	 * The screen.
	 */
	public static function page(): void {
		if ( ! current_user_can( 'cgc_manage_tournament' ) ) {
			wp_die( esc_html__( 'You do not have permission to see this page.', 'cgc' ), '', array( 'response' => 403 ) );
		}
		$tournament = Admin::tournament_id();
		$filters    = self::filters();
		// Newest entrants first: the teams an organiser is looking for are usually the latest ones.
		$teams   = array_reverse( self::filtered( TeamRepository::list_for_admin( $tournament ), $filters ) );
		$regions = array_flip( GroupService::region_ids( $tournament ) );
		$window  = Display::page_window( count( $teams ), isset( $_GET['paged'] ) ? absint( $_GET['paged'] ) : 1, self::PER_PAGE ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only paging.
		$keep    = array_filter(
			array(
				'page'       => Admin::SLUG,
				'tournament' => (string) $tournament,
				's'          => $filters['s'],
				'status'     => $filters['status'],
				'region'     => $filters['region'] >= 0 ? (string) $filters['region'] : '',
			),
			static fn( string $v ): bool => '' !== $v
		);
		// A form on page 2 comes back to page 2. The pager sets its own page number.
		if ( $window['page'] > 1 ) {
			$keep['paged'] = (string) $window['page'];
		}

		Admin::open( __( 'Entrants and teams', 'cgc' ), __( 'Every team: who captains it, where it plays, what it has paid and where it is in the championship. Search, filter and set regions here.', 'cgc' ) );
		Admin::tournament_picker( Admin::SLUG, $tournament );
		ControlRoom::funnel( $tournament );
		self::reserves_card( $tournament, $keep );

		echo '<form method="get" class="bw-toolbar bw-toolbar--card" role="search"><input type="hidden" name="page" value="' . esc_attr( Admin::SLUG ) . '"><input type="hidden" name="tournament" value="' . esc_attr( (string) $tournament ) . '">';
		echo '<label class="screen-reader-text" for="cgc-ent-s">' . esc_html__( 'Search teams', 'cgc' ) . '</label><input id="cgc-ent-s" type="search" class="bw-input bw-input--sm" name="s" value="' . esc_attr( $filters['s'] ) . '" placeholder="' . esc_attr__( 'Team or captain', 'cgc' ) . '"> ';
		echo '<label class="screen-reader-text" for="cgc-ent-status">' . esc_html__( 'Status', 'cgc' ) . '</label><span class="bw-select"><select id="cgc-ent-status" class="bw-select__el" name="status"><option value="">' . esc_html__( 'Any status', 'cgc' ) . '</option>';
		foreach ( array( 'draft', 'paid', 'approved', 'active', 'qualified', 'eliminated', 'withdrawn', 'dq' ) as $status ) {
			echo '<option value="' . esc_attr( $status ) . '"' . selected( $status, $filters['status'], false ) . '>' . esc_html( ucfirst( $status ) ) . '</option>';
		}
		echo '</select></span> <label class="screen-reader-text" for="cgc-ent-region">' . esc_html__( 'Region', 'cgc' ) . '</label><span class="bw-select"><select id="cgc-ent-region" class="bw-select__el" name="region"><option value="-1">' . esc_html__( 'Any region', 'cgc' ) . '</option><option value="0"' . selected( 0, $filters['region'], false ) . '>' . esc_html__( 'No region', 'cgc' ) . '</option>';
		foreach ( $regions as $id => $name ) {
			echo '<option value="' . esc_attr( (string) $id ) . '"' . selected( $id, $filters['region'], false ) . '>' . esc_html( $name ) . '</option>';
		}
		echo '</select></span> <button type="submit" class="bw-btn bw-btn--secondary bw-btn--sm">' . esc_html__( 'Filter', 'cgc' ) . '</button></form>';

		echo '<section class="bw-card bw-card--flush"><div class="bw-card__head"><div class="bw-card__titles"><h2 class="bw-card__title">' . esc_html__( 'Teams', 'cgc' ) . '</h2></div>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="cgc_export_teams"><input type="hidden" name="tournament" value="' . esc_attr( (string) $tournament ) . '">';
		wp_nonce_field( 'cgc_export_teams', '_cgc_nonce' );
		echo '<button type="submit" class="bw-btn bw-btn--secondary bw-btn--sm">' . esc_html__( 'Export CSV', 'cgc' ) . '</button></form></div><div class="bw-card__body">';
		if ( array() === $teams ) {
			Admin::empty_state( __( 'No teams found', 'cgc' ), __( 'Teams appear here as soon as a captain creates one. Clear the filters if you expected some.', 'cgc' ) );
		} else {
			echo '<div class="bw-tablescroll"><table class="bw-table" data-cgc-entrants><thead><tr>';
			foreach ( array( __( 'Team', 'cgc' ), __( 'Captain', 'cgc' ), __( 'Location', 'cgc' ), __( 'Region', 'cgc' ), __( 'Payment', 'cgc' ), __( 'Handicaps', 'cgc' ), __( 'Status', 'cgc' ), __( 'Route', 'cgc' ), '' ) as $heading ) {
				echo '<th>' . esc_html( $heading ) . '</th>';
			}
			echo '</tr></thead><tbody>';
			$shown  = array_slice( $teams, $window['offset'], $window['per_page'] );
			$routes = RouteStatus::for_teams( $shown );
			foreach ( $shown as $team ) {
				self::row( $team, $tournament, $regions, $keep, $routes[ (int) $team['id'] ]['label'] );
			}
			echo '</tbody></table></div>';
			ControlRoom::pager( $window, $keep );
		}
		echo '</div></section>';
		Admin::close();
	}

	/**
	 * One team row.
	 *
	 * @param array<string, mixed>  $team       Row from TeamRepository::list_for_admin().
	 * @param int                   $tournament Tournament.
	 * @param array<int, string>    $regions    Region id to name.
	 * @param array<string, string> $keep       Filters to carry through a form post.
	 * @param string                $route      Where the team is (RouteStatus).
	 */
	private static function row( array $team, int $tournament, array $regions, array $keep, string $route ): void {
		$location = '' === (string) $team['city'] ? (string) $team['country'] : $team['country'] . ' - ' . $team['city'];
		echo '<tr data-team="' . esc_attr( (string) $team['id'] ) . '"><td><span class="bw-person">' . ControlRoom::avatar( (string) $team['name'] ) . ' <span class="bw-table__primary">' . esc_html( (string) $team['name'] ) . '</span></span></td>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in avatar().
		echo '<td>' . esc_html( (string) $team['captain_name'] ) . '</td><td>' . esc_html( $location ) . '</td><td>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="cgc_entrant_region"><input type="hidden" name="team_id" value="' . esc_attr( (string) $team['id'] ) . '"><input type="hidden" name="tournament" value="' . esc_attr( (string) $tournament ) . '"><input type="hidden" name="back" value="' . esc_attr( (string) wp_json_encode( $keep ) ) . '">';
		wp_nonce_field( 'cgc_entrant_region', '_cgc_nonce' );
		echo '<span class="bw-select"><select class="bw-select__el" name="region_id" aria-label="' . esc_attr__( 'Region', 'cgc' ) . '"><option value="0"' . selected( 0, (int) $team['region_id'], false ) . '>' . esc_html__( 'No region', 'cgc' ) . '</option>';
		foreach ( $regions as $id => $name ) {
			echo '<option value="' . esc_attr( (string) $id ) . '"' . selected( $id, (int) $team['region_id'], false ) . '>' . esc_html( $name ) . '</option>';
		}
		echo '</select></span> <button type="submit" class="bw-btn bw-btn--secondary bw-btn--sm">' . esc_html__( 'Save', 'cgc' ) . '</button></form></td><td>';
		// The same badge as the Payments screen, so a demo payment reads "Paid (demo)" here too.
		echo null === $team['payment_status'] ? esc_html__( 'None', 'cgc' ) : wp_kses_post(
			Admin::payment_badge(
				array(
					'status'   => $team['payment_status'],
					'provider' => 'mock',
				)
			)
		);
		/* translators: %d: number of verified players out of 2. */
		echo '</td><td>' . esc_html( sprintf( __( '%d of 2 verified', 'cgc' ), (int) $team['verified_core'] ) ) . '</td><td>' . esc_html( ucfirst( (string) $team['status'] ) ) . '</td><td>' . esc_html( $route ) . '</td><td class="bw-table__actions">';
		if ( TeamRepository::PAID === $team['status'] && (int) $team['verified_core'] >= 2 ) {
			echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="cgc_admin_approve"><input type="hidden" name="team_id" value="' . esc_attr( (string) $team['id'] ) . '"><input type="hidden" name="tournament" value="' . esc_attr( (string) $tournament ) . '">';
			wp_nonce_field( 'cgc_admin_approve', '_cgc_nonce' );
			echo '<button type="submit" class="bw-btn bw-btn--primary bw-btn--sm">' . esc_html__( 'Approve', 'cgc' ) . '</button></form>';
		}
		Admin::captain_form( (int) $team['id'], $tournament );
		echo '</td></tr>';
	}

	/**
	 * Reserves added to a team who an organiser has not approved yet.
	 *
	 * @param int                   $tournament Tournament.
	 * @param array<string, string> $keep       Filters to carry through a form post.
	 */
	private static function reserves_card( int $tournament, array $keep ): void {
		$pending = TeamRepository::pending_reserves( $tournament );
		if ( array() === $pending ) {
			return;
		}
		echo '<section class="bw-card bw-card--flush" data-cgc-reserves><div class="bw-card__head"><div class="bw-card__titles"><h2 class="bw-card__title">' . esc_html__( 'Reserves waiting for approval', 'cgc' ) . '</h2></div></div><div class="bw-card__body"><div class="bw-tablescroll"><table class="bw-table"><thead><tr><th>' . esc_html__( 'Player', 'cgc' ) . '</th><th>' . esc_html__( 'Team', 'cgc' ) . '</th><th></th></tr></thead><tbody>';
		foreach ( array_slice( $pending, 0, 50 ) as $row ) {
			echo '<tr data-reserve="' . esc_attr( (string) $row['member_id'] ) . '"><td>' . ControlRoom::avatar( (string) $row['display_name'] ) . ' ' . esc_html( (string) $row['display_name'] ) . '</td><td>' . esc_html( (string) $row['team_name'] ) . '</td><td class="bw-table__actions">'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in avatar().
			echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="cgc_reserve_approve"><input type="hidden" name="member_id" value="' . esc_attr( (string) $row['member_id'] ) . '"><input type="hidden" name="tournament" value="' . esc_attr( (string) $tournament ) . '"><input type="hidden" name="back" value="' . esc_attr( (string) wp_json_encode( $keep ) ) . '">';
			wp_nonce_field( 'cgc_reserve_approve', '_cgc_nonce' );
			echo '<button type="submit" class="bw-btn bw-btn--primary bw-btn--sm">' . esc_html__( 'Approve reserve', 'cgc' ) . '</button></form>';
			echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="bw-toolbar"><input type="hidden" name="action" value="cgc_reserve_decline"><input type="hidden" name="member_id" value="' . esc_attr( (string) $row['member_id'] ) . '"><input type="hidden" name="tournament" value="' . esc_attr( (string) $tournament ) . '"><input type="hidden" name="back" value="' . esc_attr( (string) wp_json_encode( $keep ) ) . '">';
			wp_nonce_field( 'cgc_reserve_decline', '_cgc_nonce' );
			echo '<label class="screen-reader-text" for="cgc-rsv-' . esc_attr( (string) $row['member_id'] ) . '">' . esc_html__( 'Reason', 'cgc' ) . '</label><input type="text" class="bw-input bw-input--sm" id="cgc-rsv-' . esc_attr( (string) $row['member_id'] ) . '" name="reason" placeholder="' . esc_attr__( 'Reason (shown to the captain)', 'cgc' ) . '" required maxlength="500"> ';
			echo '<button type="submit" class="bw-btn bw-btn--secondary bw-btn--sm">' . esc_html__( 'Decline', 'cgc' ) . '</button></form></td></tr>';
		}
		echo '</tbody></table></div>';
		if ( count( $pending ) > 50 ) {
			/* translators: %d: number of reserves not shown. */
			echo '<p class="bw-field__help">' . esc_html( sprintf( __( '%d more are waiting. Approve these and the next ones appear.', 'cgc' ), count( $pending ) - 50 ) ) . '</p>';
		}
		echo '</div></section>';
	}

	/**
	 * Saves a team's region by hand and goes back to the filtered list.
	 */
	public static function handle_region(): void {
		check_admin_referer( 'cgc_entrant_region', '_cgc_nonce' );
		if ( ! current_user_can( 'cgc_manage_draw' ) ) {
			wp_die( esc_html__( 'You do not have permission to do that.', 'cgc' ), '', array( 'response' => 403 ) );
		}
		$team_id   = isset( $_POST['team_id'] ) ? absint( $_POST['team_id'] ) : 0;
		$region_id = isset( $_POST['region_id'] ) ? absint( $_POST['region_id'] ) : 0;
		Admin::scoped_region_change( $team_id, $region_id, 'cgc_manage_draw' );
		$result = GroupService::set_team_region( $team_id, $region_id );
		self::back( is_wp_error( $result ) ? $result : true, __( 'Region saved. Build the groups again, or move the team, for the change to reach a group.', 'cgc' ) );
	}

	/**
	 * Leaves a message and goes back to the list as it was: the same search, filters and page. Never returns.
	 *
	 * @param bool|WP_Error $result  Outcome.
	 * @param string        $success Message on success.
	 */
	private static function back( bool|WP_Error $result, string $success ): never {
		$flash = is_wp_error( $result ) ? Portal::flash( 'error', $result->get_error_message() ) : Portal::flash( 'success', $success );
		// Nonce checked by the caller.
		$back = isset( $_POST['back'] ) ? json_decode( sanitize_text_field( wp_unslash( (string) $_POST['back'] ) ), true ) : array(); // phpcs:ignore WordPress.Security.NonceVerification.Missing
		$args = array( 'cgc_f' => $flash );
		foreach ( is_array( $back ) ? $back : array() as $key => $value ) {
			if ( in_array( $key, array( 'tournament', 's', 'status', 'region', 'paged' ), true ) && is_scalar( $value ) ) {
				$args[ $key ] = sanitize_text_field( (string) $value );
			}
		}
		$args['page'] = Admin::SLUG;
		wp_safe_redirect( add_query_arg( $args, admin_url( 'admin.php' ) ) );
		exit;
	}

	/**
	 * Approves a reserve.
	 */
	public static function handle_reserve(): void {
		check_admin_referer( 'cgc_reserve_approve', '_cgc_nonce' );
		if ( ! current_user_can( 'cgc_manage_tournament' ) ) {
			wp_die( esc_html__( 'You do not have permission to do that.', 'cgc' ), '', array( 'response' => 403 ) );
		}
		$member = isset( $_POST['member_id'] ) ? absint( $_POST['member_id'] ) : 0;
		Admin::scoped( 'cgc_act_on_member', $member, 'cgc_manage_tournament' );
		$done = TeamRepository::approve_reserve( $member, get_current_user_id() );
		self::back( $done, __( 'Reserve approved. The captain has been told.', 'cgc' ) );
	}

	/**
	 * Declines a reserve with a reason.
	 */
	public static function handle_reserve_decline(): void {
		check_admin_referer( 'cgc_reserve_decline', '_cgc_nonce' );
		if ( ! current_user_can( 'cgc_manage_tournament' ) ) {
			wp_die( esc_html__( 'You do not have permission to do that.', 'cgc' ), '', array( 'response' => 403 ) );
		}
		$member = isset( $_POST['member_id'] ) ? absint( $_POST['member_id'] ) : 0;
		Admin::scoped( 'cgc_act_on_member', $member, 'cgc_manage_tournament' );
		$reason = isset( $_POST['reason'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['reason'] ) ) : '';
		$done   = TeamRepository::decline_reserve( $member, get_current_user_id(), $reason );
		self::back( $done, __( 'Reserve declined and taken off the team. The captain has been told why.', 'cgc' ) );
	}

	/**
	 * Downloads every team of the tournament as CSV.
	 */
	public static function handle_export(): void {
		check_admin_referer( 'cgc_export_teams', '_cgc_nonce' );
		if ( ! current_user_can( 'cgc_manage_tournament' ) ) {
			wp_die( esc_html__( 'You do not have permission to do that.', 'cgc' ), '', array( 'response' => 403 ) );
		}
		$tournament = isset( $_POST['tournament'] ) ? absint( $_POST['tournament'] ) : Admin::tournament_id();
		$regions    = array_flip( GroupService::region_ids( $tournament ) );
		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="cgc-teams.csv"' );
		$out = fopen( 'php://output', 'w' );
		if ( false === $out ) {
			wp_die( esc_html__( 'The export could not start.', 'cgc' ) );
		}
		fputcsv( $out, array( 'Team', 'Captain', 'Country', 'City', 'Region', 'Status', 'Payment', 'Verified core players', 'Route' ) );
		$teams = TeamRepository::list_for_admin( $tournament );
		// Every team's route in a few queries, not several per team (2,500 teams would be about 10,000 queries).
		$routes = RouteStatus::for_teams( $teams );
		foreach ( $teams as $team ) {
			// A leading = + - or @ would run as a formula in a spreadsheet: prefix a quote.
			$safe = static fn( string $v ): string => 1 === preg_match( '/^[=+\-@\t\r]/', $v ) ? "'" . $v : $v;
			fputcsv(
				$out,
				array(
					$safe( (string) $team['name'] ),
					$safe( (string) $team['captain_name'] ),
					$safe( (string) $team['country'] ),
					$safe( (string) $team['city'] ),
					$regions[ (int) $team['region_id'] ] ?? '',
					(string) $team['status'],
					(string) ( $team['payment_status'] ?? '' ),
					(int) $team['verified_core'],
					$routes[ (int) $team['id'] ]['label'],
				)
			);
		}
		fclose( $out ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Stream of the response.
		exit;
	}
}
