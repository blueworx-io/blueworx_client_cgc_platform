<?php
/**
 * Tournament Admin control room: Overview, Communications and Venues.
 *
 * @package CGC\Championship
 */

declare(strict_types=1);

namespace CGC\Championship\Http;

// Table names come from Schema::table(), never from input.
// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery

use CGC\Championship\Clock;
use CGC\Championship\Domain\Payment\Money;
use CGC\Championship\Domain\Presentation\Display;
use CGC\Championship\Infrastructure\AuditLogger;
use CGC\Championship\Infrastructure\FunnelReport;
use CGC\Championship\Infrastructure\GroupService;
use CGC\Championship\Infrastructure\HandicapService;
use CGC\Championship\Infrastructure\NotificationService;
use CGC\Championship\Infrastructure\Schema;
use WP_Error;

/**
 * Three screens built from the shared admin design system. Every action posts to admin-post.php with a nonce and a capability check.
 */
final class ControlRoom {

	public const OVERVIEW = 'cgc-overview';
	public const COMMS    = 'cgc-comms';
	public const VENUES   = 'cgc-venues';

	private const OPTION = 'cgc_announcements';

	/**
	 * Hooks the form handlers.
	 */
	public static function register(): void {
		add_action( 'admin_post_cgc_announce', array( self::class, 'handle_announce' ) );
		add_action( 'admin_post_cgc_venue_save', array( self::class, 'handle_venue' ) );
	}

	/**
	 * Adds the screens under the CGC menu. Overview goes first.
	 *
	 * @param string $menu_slug Parent menu slug.
	 */
	public static function add_menu( string $menu_slug ): void {
		Admin::register_screen( (string) add_submenu_page( $menu_slug, __( 'Overview', 'cgc' ), __( 'Overview', 'cgc' ), 'cgc_manage_tournament', self::OVERVIEW, array( self::class, 'page_overview' ), 0 ) );
		Admin::register_screen( (string) add_submenu_page( $menu_slug, __( 'Communications', 'cgc' ), __( 'Communications', 'cgc' ), 'cgc_send_announcements', self::COMMS, array( self::class, 'page_comms' ) ) );
		Admin::register_screen( (string) add_submenu_page( $menu_slug, __( 'Venues', 'cgc' ), __( 'Venues', 'cgc' ), 'cgc_manage_tournament', self::VENUES, array( self::class, 'page_venues' ) ) );
	}

	/**
	 * Stops a visitor without the capability.
	 *
	 * @param string $cap Capability.
	 */
	private static function check( string $cap ): void {
		if ( ! current_user_can( $cap ) ) {
			wp_die( esc_html__( 'You do not have permission to see this page.', 'cgc' ), '', array( 'response' => 403 ) );
		}
	}

	/**
	 * The paging links of a list.
	 *
	 * @param array{page: int, pages: int, from: int, to: int, total: int} $window Display::page_window().
	 * @param array<string, string>                                        $args   Query arguments to keep (page slug, filters).
	 * @param string                                                       $param  Name of the page number argument.
	 */
	public static function pager( array $window, array $args, string $param = 'paged' ): void {
		if ( $window['pages'] < 2 ) {
			return;
		}
		/* translators: 1: first row, 2: last row, 3: total rows. */
		$count = sprintf( __( '%1$s to %2$s of %3$s', 'cgc' ), number_format_i18n( $window['from'] ), number_format_i18n( $window['to'] ), number_format_i18n( $window['total'] ) );
		echo '<nav class="bw-pager" aria-label="' . esc_attr__( 'Pages', 'cgc' ) . '" data-cgc-pager><span class="bw-pager__count">' . esc_html( $count ) . '</span><div class="bw-pager__btns">';
		$show = array_unique( array_filter( array( 1, $window['page'] - 1, $window['page'], $window['page'] + 1, $window['pages'] ), static fn( int $p ): bool => $p >= 1 && $p <= $window['pages'] ) );
		sort( $show );
		$last = 0;
		foreach ( $show as $number ) {
			if ( $number - $last > 1 ) {
				echo '<span class="bw-pager__of">&hellip;</span>';
			}
			$current = $number === $window['page'];
			echo '<a class="bw-pager__btn' . ( $current ? ' is-current' : '' ) . '"' . ( $current ? ' aria-current="page"' : '' ) . ' href="' . esc_url( add_query_arg( array_merge( $args, array( $param => (string) $number ) ), admin_url( 'admin.php' ) ) ) . '">' . esc_html( (string) $number ) . '</a>';
			$last = $number;
		}
		echo '</div></nav>';
	}

	/**
	 * A person's initials in a circle.
	 *
	 * @param string $name Name.
	 */
	public static function avatar( string $name ): string {
		return '<span class="bw-avatar" style="width:28px;height:28px;font-size:11px" aria-hidden="true">' . esc_html( Display::initials( $name ) ) . '</span>';
	}

	/**
	 * Overview: the numbers, how far each group has got, and what just happened.
	 */
	public static function page_overview(): void {
		global $wpdb;

		self::check( 'cgc_manage_tournament' );
		$tournament = Admin::tournament_id();
		$teams      = Schema::table( 'teams' );
		$matches    = Schema::table( 'matches' );
		$payments   = Schema::table( 'payments' );
		$stages     = Schema::table( 'stages' );
		$status     = $wpdb->get_results( $wpdb->prepare( "SELECT status, COUNT(*) AS n FROM {$teams} WHERE tournament_id = %d GROUP BY status", $tournament ), OBJECT_K );
		$status     = is_array( $status ) ? $status : array();
		$entered    = 0;
		foreach ( array( 'paid', 'approved', 'active', 'qualified', 'eliminated' ) as $name ) {
			$entered += isset( $status[ $name ] ) ? (int) $status[ $name ]->n : 0;
		}
		$revenue = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COALESCE( SUM( p.amount_pence ), 0 ) FROM {$payments} p JOIN {$teams} t ON t.id = p.team_id WHERE t.tournament_id = %d AND p.status = 'paid'", $tournament ) );
		$totals  = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT COUNT(*) AS total, SUM( status = 'completed' ) AS done, SUM( status = 'disputed' ) AS disputed FROM {$matches}
				WHERE team_a_id IS NOT NULL AND team_b_id IS NOT NULL AND status NOT IN ( 'draft', 'bye' ) AND stage_id IN ( SELECT id FROM {$stages} WHERE tournament_id = %d )",
				$tournament
			),
			ARRAY_A
		);
		$totals  = is_array( $totals ) ? $totals : array();

		Admin::open( __( 'Overview', 'cgc' ), __( 'The control room: how many teams are in, how far the matches have got, and what just happened.', 'cgc' ) );
		Admin::tournament_picker( self::OVERVIEW, $tournament );

		$cells = array(
			'entered'  => array( __( 'Teams entered', 'cgc' ), (string) $entered ),
			'revenue'  => array( __( 'Entry fees paid', 'cgc' ), Money::format( $revenue ) ),
			'played'   => array( __( 'Matches played', 'cgc' ), (int) ( $totals['done'] ?? 0 ) . ' / ' . (int) ( $totals['total'] ?? 0 ) ),
			'disputes' => array( __( 'Disputes open', 'cgc' ), (string) (int) ( $totals['disputed'] ?? 0 ) ),
			'queue'    => array( __( 'Handicaps waiting', 'cgc' ), (string) count( HandicapService::queue() ) ),
		);
		echo '<div class="bw-summary" data-cgc-kpis>';
		foreach ( $cells as $key => $cell ) {
			echo '<div class="bw-summary__cell"><span class="bw-summary__label">' . esc_html( $cell[0] ) . '</span><span class="bw-summary__value" data-kpi="' . esc_attr( $key ) . '">' . esc_html( $cell[1] ) . '</span></div>';
		}
		echo '</div>';

		$groups = GroupService::all( $tournament );
		$window = Display::page_window( count( $groups ), isset( $_GET['gpage'] ) ? absint( $_GET['gpage'] ) : 1, 20 ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only paging.
		echo '<section class="bw-card bw-card--flush"><div class="bw-card__head"><div class="bw-card__titles"><h2 class="bw-card__title">' . esc_html__( 'Round progress by group', 'cgc' ) . '</h2></div></div><div class="bw-card__body">';
		if ( array() === $groups ) {
			Admin::empty_state( __( 'No groups yet', 'cgc' ), __( 'Build the groups on the Groups screen and they appear here.', 'cgc' ) );
		} else {
			echo '<div class="bw-tablescroll"><table class="bw-table" data-cgc-progress><thead><tr><th>' . esc_html__( 'Group', 'cgc' ) . '</th><th>' . esc_html__( 'Region', 'cgc' ) . '</th><th>' . esc_html__( 'Teams', 'cgc' ) . '</th><th>' . esc_html__( 'Matches played', 'cgc' ) . '</th></tr></thead><tbody>';
			foreach ( array_slice( $groups, $window['offset'], $window['per_page'] ) as $group ) {
				$row   = $wpdb->get_row( $wpdb->prepare( "SELECT COUNT(*) AS total, SUM( status = 'completed' ) AS done FROM {$matches} WHERE group_id = %d AND team_a_id IS NOT NULL AND team_b_id IS NOT NULL AND status NOT IN ( 'draft', 'bye' )", (int) $group['id'] ), ARRAY_A );
				$total = (int) ( $row['total'] ?? 0 );
				$done  = (int) ( $row['done'] ?? 0 );
				$pct   = $total > 0 ? (int) round( 100 * $done / $total ) : 0;
				echo '<tr><td><span class="bw-table__primary">' . esc_html( (string) $group['name'] ) . '</span></td><td>' . esc_html( (string) ( $group['region_name'] ?? '' ) ) . '</td><td class="bw-table__num">' . esc_html( (string) $group['team_count'] ) . '</td><td>';
				echo '<div class="bw-progress bw-progress--sm"><div class="bw-progress__row"><span class="bw-progress__label">' . esc_html( $done . ' / ' . $total ) . '</span><p class="bw-progress__pct">' . esc_html( (string) $pct ) . '%</p></div><div class="bw-progress__track" role="progressbar" aria-valuenow="' . esc_attr( (string) $pct ) . '" aria-valuemin="0" aria-valuemax="100" aria-label="' . esc_attr( (string) $group['name'] ) . '"><div class="bw-progress__bar" style="width:' . esc_attr( (string) $pct ) . '%"></div></div></div></td></tr>';
			}
			echo '</tbody></table></div>';
			self::pager( $window, array( 'page' => self::OVERVIEW ), 'gpage' );
		}
		echo '</div></section>';

		self::activity_card();
		Admin::close();
	}

	/**
	 * The latest audited changes.
	 */
	private static function activity_card(): void {
		global $wpdb;

		$table = Schema::table( 'audit_log' );
		$rows  = $wpdb->get_results( "SELECT a.action, a.entity_type, a.entity_id, a.reason, a.created_at, u.display_name FROM {$table} a LEFT JOIN {$wpdb->users} u ON u.ID = a.actor_user_id ORDER BY a.id DESC LIMIT 15", ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- No input in the query; table names are fixed.
		echo '<section class="bw-card"><div class="bw-card__head"><div class="bw-card__titles"><h2 class="bw-card__title">' . esc_html__( 'Activity', 'cgc' ) . '</h2></div></div><div class="bw-card__body">';
		if ( ! is_array( $rows ) || array() === $rows ) {
			Admin::empty_state( __( 'Nothing yet', 'cgc' ), __( 'Payments, decisions and overrides appear here as they happen.', 'cgc' ) );
		} else {
			echo '<ul class="bw-activity" data-cgc-activity>';
			foreach ( $rows as $row ) {
				$who = '' === (string) $row['display_name'] ? __( 'The system', 'cgc' ) : (string) $row['display_name'];
				echo '<li class="bw-activity__item"><span class="bw-activity__dot">' . self::avatar( $who ) . '</span><span class="bw-activity__body"><p class="bw-activity__text">' . esc_html( $who . ': ' . $row['action'] . ' (' . $row['entity_type'] . ' ' . $row['entity_id'] . ')' ) . '</p><p class="bw-activity__meta">' . esc_html( Admin::date( (string) $row['created_at'] ) . ( '' === (string) $row['reason'] ? '' : ' - ' . mb_substr( (string) $row['reason'], 0, 140 ) ) ) . '</p></span></li>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in avatar().
			}
			echo '</ul>';
		}
		echo '</div></section>';
	}

	/**
	 * The registration funnel, shown on Entrants and Payments.
	 *
	 * @param int $tournament Tournament.
	 */
	public static function funnel( int $tournament ): void {
		$counts = FunnelReport::counts( $tournament );
		echo '<div class="bw-summary" data-cgc-funnel>';
		foreach ( FunnelReport::labels() as $key => $label ) {
			echo '<div class="bw-summary__cell"><span class="bw-summary__label">' . esc_html( $label ) . '</span><span class="bw-summary__value" data-funnel="' . esc_attr( $key ) . '">' . esc_html( (string) $counts[ $key ] ) . '</span></div>';
		}
		echo '</div>';
	}

	/**
	 * Audiences an announcement can go to: key => label.
	 *
	 * @param int $tournament Tournament.
	 * @return array<string, string>
	 */
	public static function audiences( int $tournament ): array {
		$out = array(
			'all'        => __( 'Every team', 'cgc' ),
			'unplayed72' => __( 'Teams with an unplayed match due in less than 72 hours', 'cgc' ),
		);
		foreach ( array_flip( GroupService::region_ids( $tournament ) ) as $id => $name ) {
			/* translators: %s: region name. */
			$out[ 'region:' . $id ] = sprintf( __( 'Region: %s', 'cgc' ), $name );
		}
		foreach ( GroupService::all( $tournament ) as $group ) {
			/* translators: %s: group name. */
			$out[ 'group:' . $group['id'] ] = sprintf( __( 'Group: %s', 'cgc' ), (string) $group['name'] );
		}
		return $out;
	}

	/**
	 * Ids of the teams an audience covers (teams that are out, withdrawn or still drafts are left out).
	 *
	 * @param string $audience   Key from audiences().
	 * @param int    $tournament Tournament.
	 * @return list<int>
	 */
	public static function audience_teams( string $audience, int $tournament ): array {
		global $wpdb;

		$teams = Schema::table( 'teams' );
		$where = "t.tournament_id = %d AND t.status IN ( 'paid', 'approved', 'active', 'qualified' )";
		$args  = array( $tournament );
		if ( str_starts_with( $audience, 'region:' ) ) {
			$where .= ' AND t.region_id = %d';
			$args[] = (int) substr( $audience, 7 );
		} elseif ( str_starts_with( $audience, 'group:' ) ) {
			$where .= ' AND t.group_id = %d';
			$args[] = (int) substr( $audience, 6 );
		} elseif ( 'unplayed72' === $audience ) {
			$matches = Schema::table( 'matches' );
			$where  .= " AND EXISTS ( SELECT 1 FROM {$matches} m WHERE ( m.team_a_id = t.id OR m.team_b_id = t.id ) AND m.status IN ( 'open', 'proposing', 'agreed', 'suspended' ) AND m.deadline_at IS NOT NULL AND m.deadline_at <= %s )";
			$args[]  = Clock::now()->modify( '+72 hours' )->format( 'Y-m-d H:i:s' );
		}
		$ids = $wpdb->get_col( $wpdb->prepare( "SELECT t.id FROM {$teams} t WHERE {$where} ORDER BY t.id ASC", $args ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- $where holds only fixed fragments and placeholders.
		return array_map( 'intval', is_array( $ids ) ? $ids : array() );
	}

	/**
	 * Communications: write an announcement and see who read earlier ones.
	 */
	public static function page_comms(): void {
		global $wpdb;

		self::check( 'cgc_send_announcements' );
		$tournament = Admin::tournament_id();
		Admin::open( __( 'Communications', 'cgc' ), __( 'Send an announcement to a group of teams. It lands in each player\'s notifications and, as an email, in the outbox while demo mode is on.', 'cgc' ) );
		echo '<section class="bw-card"><div class="bw-card__head"><div class="bw-card__titles"><h2 class="bw-card__title">' . esc_html__( 'New announcement', 'cgc' ) . '</h2></div></div><div class="bw-card__body">';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="bw-fields"><input type="hidden" name="action" value="cgc_announce"><input type="hidden" name="tournament" value="' . esc_attr( (string) $tournament ) . '">';
		wp_nonce_field( 'cgc_announce', '_cgc_nonce' );
		echo '<div class="bw-field"><label class="bw-field__label" for="cgc-aud">' . esc_html__( 'Send to', 'cgc' ) . '</label><span class="bw-select"><select id="cgc-aud" class="bw-select__el" name="audience">';
		foreach ( self::audiences( $tournament ) as $key => $label ) {
			echo '<option value="' . esc_attr( $key ) . '">' . esc_html( $label ) . '</option>';
		}
		echo '</select></span></div>';
		echo '<div class="bw-field"><label class="bw-switch bw-switch--bare"><input type="checkbox" name="captains_only" value="1"> <span class="bw-switch__label">' . esc_html__( 'Captains only', 'cgc' ) . '</span></label></div>';
		echo '<div class="bw-field"><label class="bw-field__label" for="cgc-subj">' . esc_html__( 'Subject', 'cgc' ) . '</label><input id="cgc-subj" class="bw-input" type="text" name="subject" maxlength="120" required></div>';
		echo '<div class="bw-field bw-field--wide"><label class="bw-field__label" for="cgc-body">' . esc_html__( 'Message', 'cgc' ) . '</label><textarea id="cgc-body" class="bw-textarea" name="message" rows="5" maxlength="2000" required></textarea></div>';
		echo '<div class="bw-field"><button type="submit" class="bw-btn bw-btn--primary">' . esc_html__( 'Send announcement', 'cgc' ) . '</button></div></form></div></section>';

		$sent   = get_option( self::OPTION, array() );
		$sent   = is_array( $sent ) ? $sent : array();
		$window = Display::page_window( count( $sent ), isset( $_GET['paged'] ) ? absint( $_GET['paged'] ) : 1, 10 ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only paging.
		echo '<section class="bw-card bw-card--flush"><div class="bw-card__head"><div class="bw-card__titles"><h2 class="bw-card__title">' . esc_html__( 'Sent', 'cgc' ) . '</h2></div></div><div class="bw-card__body">';
		if ( array() === $sent ) {
			Admin::empty_state( __( 'Nothing sent yet', 'cgc' ), __( 'Announcements you send appear here with how many people have read them.', 'cgc' ) );
		} else {
			$notes = Schema::table( 'notifications' );
			echo '<div class="bw-tablescroll"><table class="bw-table" data-cgc-sent><thead><tr><th>' . esc_html__( 'Subject', 'cgc' ) . '</th><th>' . esc_html__( 'Sent to', 'cgc' ) . '</th><th>' . esc_html__( 'Sent', 'cgc' ) . '</th><th>' . esc_html__( 'Read', 'cgc' ) . '</th></tr></thead><tbody>';
			foreach ( array_slice( $sent, $window['offset'], $window['per_page'] ) as $item ) {
				$id   = (int) $item['id'];
				$read = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$notes} WHERE type = 'announcement' AND read_at IS NOT NULL AND ( payload_json LIKE %s OR payload_json LIKE %s )", '%"announcement_id":' . $id . ',%', '%"announcement_id":' . $id . '}%' ) );
				echo '<tr><td><span class="bw-table__primary">' . esc_html( (string) $item['subject'] ) . '</span></td><td>' . esc_html( (string) $item['audience'] ) . '</td><td>' . esc_html( Admin::date( (string) $item['at'] ) ) . '</td><td class="bw-table__num">' . esc_html( $read . ' / ' . (int) $item['people'] ) . '</td></tr>';
			}
			echo '</tbody></table></div>';
			self::pager( $window, array( 'page' => self::COMMS ) );
		}
		echo '</div></section>';
		Admin::close();
	}

	/**
	 * Sends an announcement.
	 */
	public static function handle_announce(): void {
		check_admin_referer( 'cgc_announce', '_cgc_nonce' );
		self::check( 'cgc_send_announcements' );
		$tournament = isset( $_POST['tournament'] ) ? absint( $_POST['tournament'] ) : 0;
		$audience   = isset( $_POST['audience'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['audience'] ) ) : '';
		$subject    = isset( $_POST['subject'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['subject'] ) ) : '';
		$message    = isset( $_POST['message'] ) ? sanitize_textarea_field( wp_unslash( (string) $_POST['message'] ) ) : '';
		$captains   = ! empty( $_POST['captains_only'] );
		$audiences  = self::audiences( $tournament );
		if ( '' === $subject || '' === $message || ! isset( $audiences[ $audience ] ) ) {
			Admin::back( self::COMMS, new WP_Error( 'cgc_announce', __( 'Choose who to send to, and write a subject and a message.', 'cgc' ) ), '' );
		}
		$teams = self::audience_teams( $audience, $tournament );
		$sent  = get_option( self::OPTION, array() );
		$sent  = is_array( $sent ) ? $sent : array();
		$id    = 1;
		foreach ( $sent as $item ) {
			$id = max( $id, 1 + (int) $item['id'] );
		}
		$total = 0;
		foreach ( $teams as $team_id ) {
			foreach ( NotificationService::recipients( $team_id ) as $person ) {
				$total += ! $captains || $person['captain'] ? 1 : 0;
			}
			NotificationService::team( $team_id, 'announcement', $subject, $message, 0, array( 'announcement_id' => $id ), 1, $captains );
		}
		NotificationService::flush();
		array_unshift(
			$sent,
			array(
				'id'       => $id,
				'subject'  => $subject,
				'audience' => $audiences[ $audience ] . ( $captains ? ' (' . __( 'captains only', 'cgc' ) . ')' : '' ),
				'at'       => Clock::mysql(),
				'people'   => $total,
			)
		);
		update_option( self::OPTION, array_slice( $sent, 0, 200 ), false );
		AuditLogger::log(
			'announcement.sent',
			'announcement',
			$id,
			$subject,
			null,
			array(
				'audience' => $audience,
				'teams'    => count( $teams ),
				'people'   => $total,
			)
		);
		/* translators: 1: number of people, 2: number of teams. */
		Admin::back( self::COMMS, true, sprintf( __( 'Sent to %1$d people on %2$d teams.', 'cgc' ), $total, count( $teams ) ) );
	}

	/**
	 * Venues: where the Regional and Grand Finals are played, when, and for how many.
	 */
	public static function page_venues(): void {
		global $wpdb;

		self::check( 'cgc_manage_tournament' );
		$venues  = Schema::table( 'venues' );
		$courses = Schema::table( 'courses' );
		$regions = Schema::table( 'regions' );
		$events  = Schema::table( 'final_events' );
		$entries = Schema::table( 'final_entries' );
		$rows    = $wpdb->get_results(
			"SELECT v.id, v.event_date, v.capacity, c.name AS course_name, r.name AS region_name,
				( SELECT COUNT(*) FROM {$entries} e JOIN {$events} ev ON ev.id = e.event_id WHERE ev.venue_id = v.id AND e.status IN ( 'entered', 'qualified', 'eliminated', 'finished' ) ) AS entrants
			FROM {$venues} v JOIN {$courses} c ON c.id = v.course_id LEFT JOIN {$regions} r ON r.id = v.region_id ORDER BY v.event_date ASC, v.id ASC", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table names come from Schema, no input.
			ARRAY_A
		);
		$rows    = is_array( $rows ) ? $rows : array();
		$window  = Display::page_window( count( $rows ), isset( $_GET['paged'] ) ? absint( $_GET['paged'] ) : 1, 25 ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only paging.

		Admin::open( __( 'Venues', 'cgc' ), __( 'The courses that host the Regional Finals and the Grand Final. Set the date and how many teams each can take.', 'cgc' ) );
		echo '<section class="bw-card bw-card--flush"><div class="bw-card__head"><div class="bw-card__titles"><h2 class="bw-card__title">' . esc_html__( 'Venues', 'cgc' ) . '</h2></div></div><div class="bw-card__body">';
		if ( array() === $rows ) {
			Admin::empty_state( __( 'No venues yet', 'cgc' ), __( 'The championship template adds a venue for each Regional Final.', 'cgc' ) );
		} else {
			echo '<div class="bw-tablescroll"><table class="bw-table" data-cgc-venues><thead><tr><th>' . esc_html__( 'Course', 'cgc' ) . '</th><th>' . esc_html__( 'Region', 'cgc' ) . '</th><th>' . esc_html__( 'Teams', 'cgc' ) . '</th><th>' . esc_html__( 'Date and capacity', 'cgc' ) . '</th></tr></thead><tbody>';
			foreach ( array_slice( $rows, $window['offset'], $window['per_page'] ) as $row ) {
				echo '<tr data-venue="' . esc_attr( (string) $row['id'] ) . '"><td><span class="bw-table__primary">' . esc_html( (string) $row['course_name'] ) . '</span></td><td>' . esc_html( (string) $row['region_name'] ) . '</td><td class="bw-table__num">' . esc_html( (string) $row['entrants'] ) . '</td><td>';
				echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="cgc_venue_save"><input type="hidden" name="venue_id" value="' . esc_attr( (string) $row['id'] ) . '">';
				wp_nonce_field( 'cgc_venue_save', '_cgc_nonce' );
				echo '<input type="date" class="bw-input bw-input--sm" name="event_date" value="' . esc_attr( (string) ( $row['event_date'] ?? '' ) ) . '" aria-label="' . esc_attr__( 'Date', 'cgc' ) . '"> <input type="number" class="bw-input bw-input--sm" name="capacity" min="0" max="500" value="' . esc_attr( (string) $row['capacity'] ) . '" aria-label="' . esc_attr__( 'Capacity', 'cgc' ) . '"> ';
				echo '<button type="submit" class="bw-btn bw-btn--secondary bw-btn--sm">' . esc_html__( 'Save', 'cgc' ) . '</button></form></td></tr>';
			}
			echo '</tbody></table></div>';
			self::pager( $window, array( 'page' => self::VENUES ) );
		}
		echo '</div></section>';
		Admin::close();
	}

	/**
	 * Saves a venue's date and capacity.
	 */
	public static function handle_venue(): void {
		global $wpdb;

		check_admin_referer( 'cgc_venue_save', '_cgc_nonce' );
		self::check( 'cgc_manage_tournament' );
		$id       = isset( $_POST['venue_id'] ) ? absint( $_POST['venue_id'] ) : 0;
		$date     = isset( $_POST['event_date'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['event_date'] ) ) : '';
		$capacity = isset( $_POST['capacity'] ) ? absint( $_POST['capacity'] ) : 0;
		$table    = Schema::table( 'venues' );
		$before   = $wpdb->get_row( $wpdb->prepare( "SELECT event_date, capacity FROM {$table} WHERE id = %d AND tenant_id = 1", $id ), ARRAY_A );
		$valid    = '' === $date || ( 1 === preg_match( '/^\d{4}-\d{2}-\d{2}$/', $date ) && false !== strtotime( $date ) );
		if ( ! is_array( $before ) || ! $valid || $capacity > 500 ) {
			Admin::back( self::VENUES, new WP_Error( 'cgc_venue', __( 'Enter a real date (or leave it empty) and a capacity up to 500.', 'cgc' ) ), '' );
		}
		$done = $wpdb->update(
			$table,
			array(
				'event_date' => '' === $date ? null : $date,
				'capacity'   => $capacity,
				'updated_at' => Clock::mysql(),
			),
			array(
				'id'        => $id,
				'tenant_id' => 1,
			)
		);
		if ( false === $done ) {
			Admin::back( self::VENUES, new WP_Error( 'cgc_venue', __( 'The venue could not be saved. Try again.', 'cgc' ) ), '' );
		}
		AuditLogger::log(
			'venue.updated',
			'venue',
			$id,
			__( 'Venue date or capacity changed', 'cgc' ),
			$before,
			array(
				'event_date' => $date,
				'capacity'   => $capacity,
			)
		);
		Admin::back( self::VENUES, true, __( 'Venue saved.', 'cgc' ) );
	}
}
