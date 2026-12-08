<?php
/**
 * Admin screens: the group builder and the draw.
 *
 * @package CGC\Championship
 */

declare(strict_types=1);

namespace CGC\Championship\Http;

use CGC\Championship\Domain\Bracket\BracketEngine;
use CGC\Championship\Infrastructure\DrawService;
use CGC\Championship\Infrastructure\GroupService;
use CGC\Championship\Infrastructure\TournamentRepository;
use WP_Error;

/**
 * Built from the shared blueworx-admin-design system. Every action posts to admin-post.php with a
 * nonce and a capability check, and the services it calls write the audit entries.
 */
final class DrawAdmin {

	private const GROUPS = 'cgc-groups';
	private const DRAW   = 'cgc-draw';
	private const CAP    = 'cgc_manage_draw';

	/**
	 * Hook suffix of the groups screen, filled in by add_menu().
	 *
	 * @var string
	 */
	private static string $groups_hook = '';

	/**
	 * Hooks the form handlers and the drag-and-drop script.
	 */
	public static function register(): void {
		add_action( 'admin_enqueue_scripts', array( self::class, 'enqueue' ) );
		add_action( 'admin_post_cgc_groups_build', array( self::class, 'handle_build' ) );
		add_action( 'admin_post_cgc_groups_move', array( self::class, 'handle_move' ) );
		add_action( 'admin_post_cgc_groups_unassigned', array( self::class, 'handle_unassigned' ) );
		add_action( 'admin_post_cgc_team_region', array( self::class, 'handle_team_region' ) );
		add_action( 'admin_post_cgc_draw_preview', array( self::class, 'handle_preview' ) );
		add_action( 'admin_post_cgc_draw_swap', array( self::class, 'handle_swap' ) );
		add_action( 'admin_post_cgc_draw_resolve', array( self::class, 'handle_resolve' ) );
		add_action( 'admin_post_cgc_draw_publish', array( self::class, 'handle_publish' ) );
	}

	/**
	 * Adds the two screens under the CGC menu.
	 *
	 * @param string $menu_slug Slug of the parent menu.
	 */
	public static function add_menu( string $menu_slug ): void {
		self::$groups_hook = (string) add_submenu_page( $menu_slug, __( 'Groups', 'cgc' ), __( 'Groups', 'cgc' ), self::CAP, self::GROUPS, array( self::class, 'page_groups' ) );
		Admin::register_screen( self::$groups_hook );
		Admin::register_screen( (string) add_submenu_page( $menu_slug, __( 'Draw', 'cgc' ), __( 'Draw', 'cgc' ), self::CAP, self::DRAW, array( self::class, 'page_draw' ) ) );
	}

	/**
	 * Loads the drag-and-drop script on the groups screen only.
	 *
	 * @param string $hook Hook suffix of the screen being shown.
	 */
	public static function enqueue( string $hook ): void {
		if ( '' === self::$groups_hook || $hook !== self::$groups_hook ) {
			return;
		}
		wp_enqueue_script( 'cgc-groups', plugins_url( 'assets/cgc-groups.js', CGC_PLUGIN_FILE ), array(), CGC_VERSION, true );
	}

	/**
	 * Groups: every group with its teams. Teams can be dragged between groups.
	 */
	public static function page_groups(): void {
		self::guard();
		$tournament_id = Admin::tournament_id();
		$groups        = GroupService::all( $tournament_id );
		$unassigned    = GroupService::unassigned( $tournament_id );
		$in_groups     = array_sum( array_map( static fn( array $g ): int => (int) $g['team_count'], $groups ) );
		$published     = count( array_filter( $groups, static fn( array $g ): bool => (bool) $g['published'] ) );

		Admin::open( __( 'Groups', 'cgc' ), __( 'Teams are grouped by the region you set for each team, up to 64 to a group. A smaller group is never filled up: it plays with byes. Drag a team to another group to move it. Each change is audited.', 'cgc' ) );
		Admin::tournament_picker( self::GROUPS, $tournament_id );

		echo '<div class="bw-summary" data-cgc-groups-summary>';
		foreach ( array(
			'groups'     => array( __( 'Groups', 'cgc' ), count( $groups ) ),
			'teams'      => array( __( 'Teams in groups', 'cgc' ), $in_groups ),
			'unassigned' => array( __( 'Not in a group', 'cgc' ), count( $unassigned ) ),
			'published'  => array( __( 'Draws published', 'cgc' ), $published ),
		) as $key => $cell ) {
			echo '<div class="bw-summary__cell"><span class="bw-summary__label">' . esc_html( $cell[0] ) . '</span><span class="bw-summary__value" data-summary="' . esc_attr( $key ) . '">' . esc_html( (string) $cell[1] ) . '</span></div>';
		}
		echo '</div>';

		if ( array() !== $unassigned ) {
			echo '<div class="bw-notice bw-notice--warning" role="status" data-cgc-unassigned-notice><i class="bw-icon bw-notice__icon" data-lucide="triangle-alert"></i><div class="bw-notice__body"><p class="bw-notice__text">' . esc_html(
				sprintf(
					/* translators: %d: number of teams without a group. */
					_n( '%d team is not in a group. Drag it into a group that is not yet published, or wait for another team to join it.', '%d teams are not in a group. Drag them into groups that are not yet published, or let them form a new group.', count( $unassigned ), 'cgc' ),
					count( $unassigned )
				)
			) . '</p></div></div>';
		}

		// Build.
		echo '<section class="bw-card"><div class="bw-card__head"><div class="bw-card__titles"><h2 class="bw-card__title">' . esc_html__( 'Build groups', 'cgc' ) . '</h2></div></div><div class="bw-card__body">';
		echo '<p>' . esc_html__( 'Puts every approved team into a group by its region, set in the Team regions table at the bottom of this page. Teams without a region are left out. Building again replaces the groups and any draft draw, so moves you made by hand are lost.', 'cgc' ) . '</p>';
		self::form_open( 'cgc_groups_build', $tournament_id );
		echo '<button type="submit" class="bw-btn bw-btn--primary" data-cgc-build' . ( $published > 0 ? ' disabled' : '' ) . '>' . esc_html__( 'Build groups', 'cgc' ) . '</button>';
		if ( $published > 0 ) {
			echo ' <span class="bw-table__sub">' . esc_html__( 'A draw is published, so the groups are locked.', 'cgc' ) . '</span>';
		}
		echo '</form>';
		if ( count( $unassigned ) >= 2 ) {
			echo '<p>' . esc_html__( 'Teams that are not in a group and have a region can form a new group. Existing groups and published draws are not touched, and no group is topped up.', 'cgc' ) . '</p>';
			self::form_open( 'cgc_groups_unassigned', $tournament_id );
			echo '<button type="submit" class="bw-btn bw-btn--secondary" data-cgc-group-unassigned>' . esc_html__( 'Group the teams that are not in a group', 'cgc' ) . '</button></form>';
		}
		echo '</div></section>';

		if ( array() === $groups && array() === $unassigned ) {
			Admin::empty_state( __( 'No groups yet', 'cgc' ), __( 'Approve some teams, set their regions, then build the groups.', 'cgc' ) );
		}

		$choices = array();
		foreach ( $groups as $group ) {
			if ( ! $group['published'] ) {
				$choices[ (int) $group['id'] ] = (string) $group['name'];
			}
		}
		foreach ( $groups as $group ) {
			self::group_card( $group, $choices, $tournament_id );
		}
		if ( array() !== $unassigned ) {
			echo '<section class="bw-card bw-card--flush" data-cgc-unassigned><div class="bw-card__head"><div class="bw-card__titles"><h2 class="bw-card__title">' . esc_html__( 'Not in a group', 'cgc' ) . '</h2></div></div><div class="bw-card__body">';
			self::team_table( $unassigned, 0, false, $choices, $tournament_id );
			echo '</div></section>';
		}

		self::regions_card( $tournament_id );

		// One shared form for drag and drop: the script fills it in and sends it.
		self::form_open( 'cgc_groups_move', $tournament_id, 'cgc-drag-form' );
		echo '<input type="hidden" name="team_id" value=""><input type="hidden" name="to_group" value=""></form>';
		Admin::close();
	}

	/**
	 * The table where an organiser gives each entered team its region by hand.
	 *
	 * @param int $tournament_id Tournament.
	 */
	private static function regions_card( int $tournament_id ): void {
		$teams = GroupService::team_regions( $tournament_id );
		if ( array() === $teams ) {
			return;
		}
		$regions = array_flip( GroupService::region_ids( $tournament_id ) );
		$missing = count( array_filter( $teams, static fn( array $team ): bool => 0 === $team['region_id'] ) );
		echo '<section class="bw-card bw-card--flush" data-cgc-team-regions><div class="bw-card__head"><div class="bw-card__titles"><h2 class="bw-card__title">' . esc_html__( 'Team regions', 'cgc' ) . '</h2></div></div><div class="bw-card__body">';
		echo '<p>' . esc_html(
			0 === $missing
				? __( 'Every team has a region. Choose another one to change it.', 'cgc' )
				: sprintf(
					/* translators: %d: number of teams without a region. */
					_n( '%d team has no region yet, so it is left out when the groups are built.', '%d teams have no region yet, so they are left out when the groups are built.', $missing, 'cgc' ),
					$missing
				)
		) . '</p>';
		echo '<div class="bw-tablescroll"><table class="bw-table"><thead><tr><th>' . esc_html__( 'Team', 'cgc' ) . '</th><th>' . esc_html__( 'Location', 'cgc' ) . '</th><th>' . esc_html__( 'Region', 'cgc' ) . '</th></tr></thead><tbody>';
		foreach ( $teams as $team ) {
			$location = '' === $team['city'] ? $team['country'] : $team['country'] . ' - ' . $team['city'];
			echo '<tr data-cgc-team-region="' . esc_attr( (string) $team['id'] ) . '"><td><span class="bw-table__primary">' . esc_html( $team['name'] ) . '</span></td><td>' . esc_html( $location ) . '</td><td>';
			self::form_open( 'cgc_team_region', $tournament_id );
			echo '<input type="hidden" name="team_id" value="' . esc_attr( (string) $team['id'] ) . '"><span class="bw-select"><select class="bw-select__el" name="region_id" aria-label="' . esc_attr__( 'Region', 'cgc' ) . '">';
			echo '<option value="0"' . selected( 0, $team['region_id'], false ) . '>' . esc_html__( 'No region', 'cgc' ) . '</option>';
			foreach ( $regions as $id => $name ) {
				echo '<option value="' . esc_attr( (string) $id ) . '"' . selected( $id, $team['region_id'], false ) . '>' . esc_html( $name ) . '</option>';
			}
			echo '</select></span> <button type="submit" class="bw-btn bw-btn--secondary bw-btn--sm">' . esc_html__( 'Save region', 'cgc' ) . '</button></form></td></tr>';
		}
		echo '</tbody></table></div></div></section>';
	}

	/**
	 * Draw: run, check, swap and publish one group's draw.
	 */
	public static function page_draw(): void {
		self::guard();
		$tournament_id = Admin::tournament_id();
		$groups        = GroupService::all( $tournament_id );

		Admin::open( __( 'Draw', 'cgc' ), __( 'Run the draw for one group, check the preview, swap teams if you need to, then publish it. A published draw cannot be run again.', 'cgc' ) );
		Admin::tournament_picker( self::DRAW, $tournament_id );

		if ( array() === $groups ) {
			Admin::empty_state( __( 'No groups yet', 'cgc' ), __( 'Build the groups first.', 'cgc' ) );
			Admin::close();
			return;
		}
		$group_id = isset( $_GET['group'] ) ? absint( $_GET['group'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only screen filter.
		$group    = null;
		foreach ( $groups as $candidate ) {
			if ( (int) $candidate['id'] === $group_id ) {
				$group = $candidate;
			}
		}
		$group    = $group ?? $groups[0];
		$group_id = (int) $group['id'];

		echo '<form method="get" class="bw-toolbar"><input type="hidden" name="page" value="' . esc_attr( self::DRAW ) . '"><input type="hidden" name="tournament" value="' . esc_attr( (string) $tournament_id ) . '"><label for="cgc-draw-group" class="bw-field__label">' . esc_html__( 'Group', 'cgc' ) . '</label> <span class="bw-select"><select id="cgc-draw-group" class="bw-select__el" name="group">';
		foreach ( $groups as $option ) {
			echo '<option value="' . esc_attr( (string) $option['id'] ) . '"' . selected( (int) $option['id'], $group_id, false ) . '>' . esc_html( $option['name'] . ' (' . $option['team_count'] . ')' ) . '</option>';
		}
		echo '</select></span> <button type="submit" class="bw-btn bw-btn--secondary bw-btn--sm">' . esc_html__( 'Show', 'cgc' ) . '</button></form>';

		$teams = GroupService::teams( $group_id );
		$count = count( $teams );
		// The group row is read straight before the fixtures, and the Publish button is tied to both.
		$current  = GroupService::get( $group_id ) ?? $group;
		$fixtures = DrawService::fixtures( $group_id );
		$revision = DrawService::fixtures_revision( $fixtures, (string) $current['draw_seed'], (string) $current['bye_policy'] );
		// Everything shown below (policy, warnings, seed, status) comes from that same read, so the page matches what Publish will check.
		$group     = array_merge( $group, array_intersect_key( $current, array_flip( array( 'draw_seed', 'seeding_method', 'bye_policy', 'draw_published_at' ) ) ) );
		$published = ! empty( $current['draw_published_at'] );
		$drawn     = array() !== $fixtures;
		// Bracket size, byes and the bye warnings describe the draw that will be published (the teams placed in its fixtures),
		// not the group as it is now: after a team leaves, the two differ and the draw must be run again.
		$draw_size = $drawn ? DrawService::drawn_team_count( $fixtures ) : $count;
		$stale     = $drawn && ! $published && ! DrawService::draw_matches_teams( $fixtures, $teams, (string) $current['bye_policy'] );
		$sizes     = BracketEngine::sizes( max( 2, $draw_size ) );
		$policy    = (string) $group['bye_policy'];
		$status    = $published ? __( 'Published', 'cgc' ) : ( $drawn ? __( 'Draft', 'cgc' ) : __( 'Not drawn', 'cgc' ) );

		echo '<div class="bw-summary" data-cgc-draw-summary>';
		foreach ( array(
			'teams'    => array( __( 'Teams', 'cgc' ), (string) $count ),
			'bracket'  => array( __( 'Bracket size', 'cgc' ), (string) $sizes['bracket_size'] ),
			'byes'     => array( __( 'Byes', 'cgc' ), (string) $sizes['byes'] ),
			'fixtures' => array( __( 'Fixtures', 'cgc' ), (string) count( $fixtures ) ),
			'status'   => array( __( 'Draw', 'cgc' ), $status ),
		) as $key => $cell ) {
			echo '<div class="bw-summary__cell"><span class="bw-summary__label">' . esc_html( $cell[0] ) . '</span><span class="bw-summary__value" data-summary="' . esc_attr( $key ) . '">' . esc_html( $cell[1] ) . '</span></div>';
		}
		echo '</div>';

		foreach ( BracketEngine::warnings( $draw_size, $policy ) as $warning ) {
			echo '<div class="bw-notice bw-notice--warning" role="status" data-cgc-warning="' . esc_attr( $warning['code'] ) . '"><i class="bw-icon bw-notice__icon" data-lucide="triangle-alert"></i><div class="bw-notice__body"><p class="bw-notice__text">' . esc_html( self::warning_text( $warning ) ) . '</p></div></div>';
		}
		if ( $stale ) {
			echo '<div class="bw-notice bw-notice--warning" role="status" data-cgc-stale><i class="bw-icon bw-notice__icon" data-lucide="triangle-alert"></i><div class="bw-notice__body"><p class="bw-notice__text">' . esc_html(
				sprintf(
					/* translators: 1: teams in the draw, 2: teams in the group now. */
					__( 'The teams in this group changed after the draw: it was made for %1$d teams and the group has %2$d now. Run the draw again before publishing.', 'cgc' ),
					$draw_size,
					$count
				)
			) . '</p></div></div>';
		}
		if ( $drawn && ! $published ) {
			$ineligible = DrawService::ineligible_teams( $teams );
			if ( array() !== $ineligible ) {
				echo '<div class="bw-notice bw-notice--warning" role="status" data-cgc-ineligible><i class="bw-icon bw-notice__icon" data-lucide="triangle-alert"></i><div class="bw-notice__body"><p class="bw-notice__text">' . esc_html(
					sprintf(
						/* translators: %s: team names. */
						__( 'These teams no longer meet the entry rules, so the draw cannot be published: %s.', 'cgc' ),
						implode( ', ', $ineligible )
					)
				) . '</p></div></div>';
			}
		}
		// A team that left but is still in an unplayed fixture (the update after its refund failed): one button puts it right, with no payment involved.
		$left = $drawn ? DrawService::withdrawn_in_draw( $group_id ) : array();
		if ( array() !== $left ) {
			echo '<div class="bw-notice bw-notice--warning" role="status" data-cgc-left><i class="bw-icon bw-notice__icon" data-lucide="triangle-alert"></i><div class="bw-notice__body"><p class="bw-notice__text">' . esc_html(
				sprintf(
					/* translators: %s: team names. */
					__( 'These teams have left but are still in the draw: %s. Update the draw to settle their fixtures.', 'cgc' ),
					implode( ', ', $left )
				)
			) . '</p>';
			self::form_open( 'cgc_draw_resolve', $tournament_id );
			echo '<input type="hidden" name="group" value="' . esc_attr( (string) $group_id ) . '"><button type="submit" class="bw-btn bw-btn--secondary bw-btn--sm" data-cgc-resolve>' . esc_html__( 'Update the draw', 'cgc' ) . '</button></form></div></div>';
		}
		if ( '' !== (string) $group['draw_seed'] && null !== $group['draw_seed'] ) {
			echo '<p class="bw-table__sub" data-cgc-draw-seed>' . esc_html(
				/* translators: 1: seeding method, 2: stored random seed. */
				sprintf( __( 'Seeding: %1$s. Stored random seed: %2$s. The same seed gives the same draw.', 'cgc' ), self::method_label( (string) $group['seeding_method'] ), (string) $group['draw_seed'] )
			) . '</p>';
		}

		self::run_card( $group, $teams, $fixtures, $revision, $published, $tournament_id );
		if ( $drawn ) {
			self::swap_card( $group_id, $teams, $tournament_id );
			self::fixture_tables( $fixtures );
		}
		Admin::close();
	}

	/**
	 * Builds the groups.
	 */
	public static function handle_build(): void {
		self::guard_post( 'cgc_groups_build' );
		Admin::scoped( 'cgc_act_on_tournament', self::post_int( 'tournament' ), self::CAP );
		$result = GroupService::build( self::post_int( 'tournament' ) );
		$text   = is_wp_error( $result ) ? '' : sprintf(
			/* translators: 1: number of groups, 2: number of teams. */
			__( 'Built %1$d groups from %2$d teams.', 'cgc' ),
			$result['groups'],
			$result['teams']
		);
		Admin::back( self::GROUPS, is_wp_error( $result ) ? $result : true, $text );
	}

	/**
	 * Forms new groups from the teams that are in no group. Works after a draw is published.
	 */
	public static function handle_unassigned(): void {
		self::guard_post( 'cgc_groups_unassigned' );
		Admin::scoped( 'cgc_act_on_tournament', self::post_int( 'tournament' ), self::CAP );
		$result = GroupService::build_unassigned( self::post_int( 'tournament' ) );
		$text   = is_wp_error( $result ) ? '' : sprintf(
			/* translators: 1: number of new groups, 2: number of teams. */
			__( 'Formed %1$d new groups from %2$d teams. Their draws are not run yet.', 'cgc' ),
			$result['groups'],
			$result['teams']
		);
		Admin::back( self::GROUPS, is_wp_error( $result ) ? $result : true, $text );
	}

	/**
	 * Sets the region of a team by hand.
	 */
	public static function handle_team_region(): void {
		self::guard_post( 'cgc_team_region' );
		Admin::scoped_region_change( self::post_int( 'team_id' ), self::post_int( 'region_id' ), self::CAP );
		$result = GroupService::set_team_region( self::post_int( 'team_id' ), self::post_int( 'region_id' ) );
		Admin::back( self::GROUPS, is_wp_error( $result ) ? $result : true, __( 'Region saved. Build the groups again, or move the team, for the change to reach a group.', 'cgc' ) );
	}

	/**
	 * Moves a team to another group.
	 */
	public static function handle_move(): void {
		self::guard_post( 'cgc_groups_move' );
		Admin::scoped( 'cgc_act_on_team', self::post_int( 'team_id' ), self::CAP );
		Admin::scoped( 'cgc_act_on_group', self::post_int( 'to_group' ), self::CAP );
		$result = GroupService::move_team(
			self::post_int( 'team_id' ),
			self::post_int( 'to_group' ),
			isset( $_POST['reason'] ) ? mb_substr( sanitize_textarea_field( wp_unslash( (string) $_POST['reason'] ) ), 0, 500 ) : '' // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Checked in guard_post().
		);
		Admin::back( self::GROUPS, is_wp_error( $result ) ? $result : true, __( 'Team moved. The draft draw of both groups was cleared, so draw them again.', 'cgc' ) );
	}

	/**
	 * Runs the draw and keeps it as a draft.
	 */
	public static function handle_preview(): void {
		self::guard_post( 'cgc_draw_preview' );
		Admin::scoped( 'cgc_act_on_group', self::post_int( 'group' ), self::CAP );
		$manual = array();
		// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Checked in guard_post(); every value is cast to a whole number below.
		$posted = isset( $_POST['manual_seed'] ) && is_array( $_POST['manual_seed'] ) ? wp_unslash( $_POST['manual_seed'] ) : array();
		foreach ( $posted as $team_id => $position ) {
			if ( is_scalar( $position ) && '' !== trim( (string) $position ) && ctype_digit( trim( (string) $position ) ) ) {
				$manual[ absint( $team_id ) ] = (int) trim( (string) $position );
			}
		}
		asort( $manual );
		$result = DrawService::preview(
			self::post_int( 'group' ),
			isset( $_POST['method'] ) ? sanitize_key( wp_unslash( (string) $_POST['method'] ) ) : '', // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Checked in guard_post().
			isset( $_POST['bye_policy'] ) ? sanitize_key( wp_unslash( (string) $_POST['bye_policy'] ) ) : '', // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Checked in guard_post().
			array_keys( $manual )
		);
		$text   = is_wp_error( $result ) ? '' : sprintf(
			/* translators: 1: number of fixtures, 2: stored random seed. */
			__( 'Draft draw made: %1$d fixtures (seed %2$s). Check it, swap teams if you need to, then publish.', 'cgc' ),
			$result['fixtures'],
			$result['seed']
		);
		Admin::back( self::DRAW, is_wp_error( $result ) ? $result : true, $text );
	}

	/**
	 * Swaps two teams in the draw.
	 */
	public static function handle_swap(): void {
		self::guard_post( 'cgc_draw_swap' );
		Admin::scoped( 'cgc_act_on_group', self::post_int( 'group' ), self::CAP );
		$result = DrawService::swap(
			self::post_int( 'group' ),
			self::post_int( 'team_a' ),
			self::post_int( 'team_b' ),
			isset( $_POST['reason'] ) ? mb_substr( sanitize_textarea_field( wp_unslash( (string) $_POST['reason'] ) ), 0, 500 ) : '' // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Checked in guard_post().
		);
		Admin::back( self::DRAW, is_wp_error( $result ) ? $result : true, __( 'Teams swapped. The swap is in the audit log.', 'cgc' ) );
	}

	/**
	 * Settles the fixtures of teams that left: a draft draw is removed, a published one gets walkovers.
	 */
	public static function handle_resolve(): void {
		self::guard_post( 'cgc_draw_resolve' );
		Admin::scoped( 'cgc_act_on_group', self::post_int( 'group' ), self::CAP );
		$result = DrawService::repair_withdrawals( self::post_int( 'group' ) );
		$text   = is_wp_error( $result ) || 0 === $result['teams']
			? __( 'No team that left is still in an unplayed fixture of this draw, so nothing was changed.', 'cgc' )
			: __( 'The draw was updated for the teams that left. It is in the audit log.', 'cgc' );
		Admin::back( self::DRAW, is_wp_error( $result ) ? $result : true, $text );
	}

	/**
	 * Publishes the draw.
	 */
	public static function handle_publish(): void {
		self::guard_post( 'cgc_draw_publish' );
		Admin::scoped( 'cgc_act_on_group', self::post_int( 'group' ), self::CAP );
		$result = DrawService::publish(
			self::post_int( 'group' ),
			isset( $_POST['revision'] ) ? sanitize_key( wp_unslash( (string) $_POST['revision'] ) ) : '' // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Checked in guard_post().
		);
		Admin::back( self::DRAW, is_wp_error( $result ) ? $result : true, __( 'Draw published. The first round is open.', 'cgc' ) );
	}

	/**
	 * One group's card with its teams.
	 *
	 * @param array<string, mixed> $group          Group row from GroupService::all().
	 * @param array<int, string>   $choices        Group id => name of every unpublished group.
	 * @param int                  $tournament_id  Tournament.
	 */
	private static function group_card( array $group, array $choices, int $tournament_id ): void {
		$teams     = GroupService::teams( (int) $group['id'] );
		$published = (bool) $group['published'];
		echo '<section class="bw-card bw-card--flush" data-group-card="' . esc_attr( (string) $group['id'] ) . '"><div class="bw-card__head"><div class="bw-card__titles"><p class="bw-card__eyebrow">' . esc_html( (string) $group['region_name'] ) . '</p><h2 class="bw-card__title">' . esc_html( (string) $group['name'] ) . '</h2></div><div>';
		echo '<span class="bw-badge bw-badge--neutral" data-group-count>' . esc_html(
			/* translators: %d: number of teams in the group. */
			sprintf( _n( '%d team', '%d teams', count( $teams ), 'cgc' ), count( $teams ) )
		) . '</span> ';
		echo '<span class="bw-badge ' . ( $published ? 'bw-badge--success' : 'bw-badge--accent' ) . '">' . esc_html( $published ? __( 'Draw published', 'cgc' ) : __( 'Draft', 'cgc' ) ) . '</span> ';
		echo '<a class="bw-btn bw-btn--secondary bw-btn--sm" href="' . esc_url(
			add_query_arg(
				array(
					'page'       => self::DRAW,
					'group'      => (int) $group['id'],
					'tournament' => $tournament_id,
				),
				admin_url( 'admin.php' )
			)
		) . '">' . esc_html__( 'Open draw', 'cgc' ) . '</a></div></div><div class="bw-card__body">';
		echo '<p class="bw-table__sub" data-cgc-venue>' . esc_html( self::venue_text( $group ) ) . '</p>';
		foreach ( BracketEngine::warnings( count( $teams ), (string) $group['bye_policy'] ) as $warning ) {
			if ( 'byes' === $warning['code'] || 'too_large' === $warning['code'] || 'too_small' === $warning['code'] ) {
				echo '<div class="bw-notice bw-notice--warning" role="status" data-cgc-warning="' . esc_attr( $warning['code'] ) . '"><i class="bw-icon bw-notice__icon" data-lucide="triangle-alert"></i><div class="bw-notice__body"><p class="bw-notice__text">' . esc_html( self::warning_text( $warning ) ) . '</p></div></div>';
			}
		}
		self::team_table( $teams, (int) $group['id'], ! $published, $choices, $tournament_id );
		echo '</div></section>';
	}

	/**
	 * Where this group's winners go next.
	 *
	 * @param array<string, mixed> $group Group row from GroupService::all().
	 */
	private static function venue_text( array $group ): string {
		if ( 'row' === (string) $group['region_kind'] ) {
			return __( 'No Regional Final: the Main and 2nd Chance winners play the Group Final.', 'cgc' );
		}
		if ( empty( $group['venue_name'] ) ) {
			return __( 'Regional Final venue: not assigned yet.', 'cgc' );
		}
		return sprintf(
			/* translators: 1: venue name, 2: date. */
			__( 'Regional Final: %1$s, %2$s', 'cgc' ),
			(string) $group['venue_name'],
			empty( $group['venue_date'] ) ? __( 'date not set', 'cgc' ) : wp_date( 'j M Y', (int) strtotime( (string) $group['venue_date'] . ' 12:00:00 UTC' ), new \DateTimeZone( 'UTC' ) )
		);
	}

	/**
	 * A table of teams. Rows are draggable when the group can still change.
	 *
	 * @param list<array<string, mixed>> $teams         Teams.
	 * @param int                        $group_id      Group the table is for, or 0.
	 * @param bool                       $droppable     Whether teams can be dropped here.
	 * @param array<int, string>         $choices       Groups a team can move to.
	 * @param int                        $tournament_id Tournament.
	 */
	private static function team_table( array $teams, int $group_id, bool $droppable, array $choices, int $tournament_id ): void {
		$movable = 0 === $group_id || $droppable;
		echo '<div class="bw-tablescroll bw-repeater"' . ( $droppable ? ' data-cgc-group="' . esc_attr( (string) $group_id ) . '"' : '' ) . '><table class="bw-table"><thead><tr><th></th><th>' . esc_html__( 'Team', 'cgc' ) . '</th><th>' . esc_html__( 'Location', 'cgc' ) . '</th><th>' . esc_html__( 'Combined index', 'cgc' ) . '</th><th>' . esc_html__( 'Move to', 'cgc' ) . '</th></tr></thead><tbody>';
		if ( array() === $teams ) {
			echo '<tr><td colspan="5"><span class="bw-table__sub">' . esc_html__( 'No teams', 'cgc' ) . '</span></td></tr>';
		}
		foreach ( $teams as $team ) {
			$location = '' === (string) $team['city'] ? (string) $team['country'] : $team['country'] . ' - ' . $team['city'];
			echo '<tr data-cgc-team="' . esc_attr( (string) $team['id'] ) . '"' . ( $movable ? ' draggable="true"' : '' ) . '><td><i class="bw-icon bw-repeater__grip" data-lucide="grip-vertical"></i></td>';
			echo '<td><span class="bw-table__primary">' . esc_html( (string) $team['name'] ) . '</span></td><td>' . esc_html( $location ) . '</td>';
			echo '<td>' . esc_html( null === $team['combined_index'] ? '-' : number_format( (float) $team['combined_index'], 1 ) ) . '</td><td>';
			if ( $movable ) {
				self::form_open( 'cgc_groups_move', $tournament_id );
				echo '<input type="hidden" name="team_id" value="' . esc_attr( (string) $team['id'] ) . '"><span class="bw-select"><select class="bw-select__el" name="to_group" aria-label="' . esc_attr__( 'Move to group', 'cgc' ) . '">';
				foreach ( $choices as $id => $name ) {
					if ( $id !== $group_id ) {
						echo '<option value="' . esc_attr( (string) $id ) . '">' . esc_html( $name ) . '</option>';
					}
				}
				echo '</select></span> <button type="submit" class="bw-btn bw-btn--secondary bw-btn--sm">' . esc_html__( 'Move', 'cgc' ) . '</button></form>';
			}
			echo '</td></tr>';
		}
		echo '</tbody></table></div>';
	}

	/**
	 * The card that runs, re-runs and publishes the draw.
	 *
	 * @param array<string, mixed>       $group         Group row.
	 * @param list<array<string, mixed>> $teams         Teams of the group.
	 * @param list<array<string, mixed>> $fixtures      The fixtures shown on this screen.
	 * @param string                     $revision      Code of those fixtures and the policy, for the Publish button.
	 * @param bool                       $published     Whether the draw is published.
	 * @param int                        $tournament_id Tournament.
	 */
	private static function run_card( array $group, array $teams, array $fixtures, string $revision, bool $published, int $tournament_id ): void {
		$group_id = (int) $group['id'];
		$drawn    = array() !== $fixtures;
		echo '<section class="bw-card"><div class="bw-card__head"><div class="bw-card__titles"><h2 class="bw-card__title">' . esc_html__( 'Run the draw', 'cgc' ) . '</h2></div></div><div class="bw-card__body">';
		if ( $published ) {
			echo '<div class="bw-notice bw-notice--info" role="status" data-cgc-published><i class="bw-icon bw-notice__icon" data-lucide="info"></i><div class="bw-notice__body"><p class="bw-notice__text">' . esc_html__( 'This draw is published, so it can no longer be run again. You can still swap two teams, and each swap is audited.', 'cgc' ) . '</p></div></div>';
		}
		self::form_open( 'cgc_draw_preview', $tournament_id );
		echo '<input type="hidden" name="group" value="' . esc_attr( (string) $group_id ) . '">';
		echo '<div class="bw-fields"><div class="bw-field"><label class="bw-field__label" for="cgc-method">' . esc_html__( 'Seeding', 'cgc' ) . '</label><span class="bw-select"><select id="cgc-method" class="bw-select__el" name="method"' . ( $published ? ' disabled' : '' ) . '>';
		foreach ( self::methods() as $value => $label ) {
			echo '<option value="' . esc_attr( $value ) . '"' . selected( (string) $group['seeding_method'], $value, false ) . '>' . esc_html( $label ) . '</option>';
		}
		echo '</select></span></div><div class="bw-field"><label class="bw-field__label" for="cgc-policy">' . esc_html__( 'Bye policy', 'cgc' ) . '</label><span class="bw-select"><select id="cgc-policy" class="bw-select__el" name="bye_policy"' . ( $published ? ' disabled' : '' ) . '>';
		foreach ( self::policies() as $value => $label ) {
			echo '<option value="' . esc_attr( $value ) . '"' . selected( (string) $group['bye_policy'], $value, false ) . '>' . esc_html( $label ) . '</option>';
		}
		echo '</select></span></div></div>';

		if ( ! $published && array() !== $teams ) {
			echo '<details class="bw-accordion"><summary>' . esc_html__( 'Manual seeds', 'cgc' ) . '</summary><p class="bw-table__sub">' . esc_html__( 'Used only with manual seeding. Type 1 for the top seed, 2 for the next, and so on. Teams left blank go last.', 'cgc' ) . '</p><div class="bw-tablescroll"><table class="bw-table"><tbody>';
			foreach ( $teams as $team ) {
				echo '<tr><td>' . esc_html( (string) $team['name'] ) . '</td><td><input type="number" class="bw-input bw-input--sm" min="1" max="64" name="manual_seed[' . esc_attr( (string) $team['id'] ) . ']" value="' . esc_attr( null === $team['seed'] ? '' : (string) $team['seed'] ) . '" aria-label="' . esc_attr( (string) $team['name'] ) . '"></td></tr>';
			}
			echo '</tbody></table></div></details>';
		}
		echo '<p><button type="submit" class="bw-btn bw-btn--primary" data-cgc-preview' . ( $published || array() === $teams ? ' disabled' : '' ) . '>' . esc_html( $drawn ? __( 'Run the draw again', 'cgc' ) : __( 'Preview draw', 'cgc' ) ) . '</button></p></form>';

		if ( $drawn && ! $published ) {
			self::form_open( 'cgc_draw_publish', $tournament_id );
			echo '<input type="hidden" name="group" value="' . esc_attr( (string) $group_id ) . '"><input type="hidden" name="revision" value="' . esc_attr( $revision ) . '">';
			echo '<button type="submit" class="bw-btn bw-btn--primary" data-cgc-publish>' . esc_html__( 'Publish draw', 'cgc' ) . '</button> <span class="bw-table__sub">' . esc_html__( 'Opens the first round. You cannot run the draw again afterwards.', 'cgc' ) . '</span></form>';
		}
		echo '</div></section>';
	}

	/**
	 * The card that swaps two teams.
	 *
	 * @param int                        $group_id      Group id.
	 * @param list<array<string, mixed>> $teams         Teams of the group.
	 * @param int                        $tournament_id Tournament.
	 */
	private static function swap_card( int $group_id, array $teams, int $tournament_id ): void {
		echo '<section class="bw-card"><div class="bw-card__head"><div class="bw-card__titles"><h2 class="bw-card__title">' . esc_html__( 'Swap two teams', 'cgc' ) . '</h2></div></div><div class="bw-card__body">';
		self::form_open( 'cgc_draw_swap', $tournament_id );
		echo '<input type="hidden" name="group" value="' . esc_attr( (string) $group_id ) . '"><div class="bw-fields">';
		foreach ( array(
			'team_a' => __( 'First team', 'cgc' ),
			'team_b' => __( 'Second team', 'cgc' ),
		) as $name => $label ) {
			echo '<div class="bw-field"><label class="bw-field__label" for="cgc-' . esc_attr( $name ) . '">' . esc_html( $label ) . '</label><span class="bw-select"><select id="cgc-' . esc_attr( $name ) . '" class="bw-select__el" name="' . esc_attr( $name ) . '">';
			foreach ( $teams as $team ) {
				echo '<option value="' . esc_attr( (string) $team['id'] ) . '">' . esc_html( ( null === $team['seed'] ? '' : '#' . $team['seed'] . ' ' ) . $team['name'] ) . '</option>';
			}
			echo '</select></span></div>';
		}
		echo '<div class="bw-field"><label class="bw-field__label" for="cgc-swap-reason">' . esc_html__( 'Reason', 'cgc' ) . '</label><input type="text" id="cgc-swap-reason" class="bw-input" name="reason" required maxlength="500"></div></div>';
		echo '<p><button type="submit" class="bw-btn bw-btn--secondary" data-cgc-swap>' . esc_html__( 'Swap teams', 'cgc' ) . '</button></p></form></div></section>';
	}

	/**
	 * Main and 2nd Chance fixtures, round by round.
	 *
	 * @param list<array<string, mixed>> $fixtures Fixtures with team names.
	 */
	private static function fixture_tables( array $fixtures ): void {
		foreach ( array(
			'main'          => __( 'Main Bracket', 'cgc' ),
			'second_chance' => __( '2nd Chance Bracket', 'cgc' ),
		) as $bracket => $title ) {
			$rows = array_filter( $fixtures, static fn( array $f ): bool => $bracket === $f['bracket'] );
			echo '<section class="bw-card bw-card--flush" data-cgc-bracket="' . esc_attr( $bracket ) . '"><div class="bw-card__head"><div class="bw-card__titles"><h2 class="bw-card__title">' . esc_html( $title ) . '</h2></div><span class="bw-badge bw-badge--neutral" data-cgc-fixture-count>' . esc_html(
				/* translators: %d: number of fixtures. */
				sprintf( _n( '%d fixture', '%d fixtures', count( $rows ), 'cgc' ), count( $rows ) )
			) . '</span></div><div class="bw-card__body">';
			if ( array() === $rows ) {
				echo '<p class="bw-table__sub">' . esc_html__( 'No fixtures in this bracket.', 'cgc' ) . '</p></div></section>';
				continue;
			}
			echo '<div class="bw-tablescroll"><table class="bw-table"><thead><tr>';
			foreach ( array( __( 'Fixture', 'cgc' ), __( 'Round', 'cgc' ), __( 'Team A', 'cgc' ), __( 'Team B', 'cgc' ), __( 'Home', 'cgc' ), __( 'Status', 'cgc' ), __( 'Deadline', 'cgc' ) ) as $heading ) {
				echo '<th>' . esc_html( $heading ) . '</th>';
			}
			echo '</tr></thead><tbody>';
			foreach ( $rows as $row ) {
				$home = (int) $row['home_team_id'];
				echo '<tr data-fixture="' . esc_attr( (string) $row['code'] ) . '"><td><code>' . esc_html( (string) $row['code'] ) . '</code></td><td>' . esc_html( (string) $row['round_no'] ) . '</td>';
				echo '<td>' . esc_html( self::team_label( $row['team_a_name'], $row['team_a_seed'], 'bye' === $row['status'] ? '' : null ) ) . '</td>';
				echo '<td>' . esc_html( self::team_label( $row['team_b_name'], $row['team_b_seed'], 'bye' === $row['status'] ? __( 'Bye', 'cgc' ) : null ) ) . '</td>';
				echo '<td>' . esc_html( $home > 0 ? ( $home === (int) $row['team_a_id'] ? (string) $row['team_a_name'] : (string) $row['team_b_name'] ) : '-' ) . '</td>';
				echo '<td><span class="bw-badge bw-badge--neutral">' . esc_html( self::status_label( (string) $row['status'] ) ) . '</span>';
				$result = self::result_text( $row );
				if ( '' !== $result ) {
					echo '<br><span class="bw-table__sub" data-cgc-result>' . esc_html( $result ) . '</span>';
				}
				echo '</td>';
				echo '<td>' . esc_html( empty( $row['deadline_at'] ) ? '-' : Admin::date( (string) $row['deadline_at'] ) ) . '</td></tr>';
			}
			echo '</tbody></table></div></div></section>';
		}
	}

	/**
	 * "(#3) Team name", "Bye" or "To be decided".
	 *
	 * @param mixed       $name    Team name, or null.
	 * @param mixed       $seed    Team seed, or null.
	 * @param string|null $missing Text when there is no team: null means "To be decided".
	 */
	private static function team_label( mixed $name, mixed $seed, ?string $missing ): string {
		if ( null === $name || '' === (string) $name ) {
			return null === $missing ? __( 'To be decided', 'cgc' ) : $missing;
		}
		return ( null === $seed ? '' : '#' . $seed . ' ' ) . (string) $name;
	}

	/**
	 * Who won a finished fixture and how, so a walkover in a final can be read without a next match.
	 *
	 * @param array<string, mixed> $row Fixture row from DrawService::fixtures().
	 */
	private static function result_text( array $row ): string {
		if ( 'completed' !== (string) $row['status'] ) {
			return '';
		}
		if ( 'double_forfeit' === (string) ( $row['result_method'] ?? '' ) ) {
			return __( 'Double forfeit: nobody advances.', 'cgc' );
		}
		if ( empty( $row['winner_name'] ) ) {
			return '';
		}
		if ( 'walkover' === (string) ( $row['result_method'] ?? '' ) ) {
			/* translators: %s: team name. */
			return sprintf( __( 'Walkover: %s won', 'cgc' ), (string) $row['winner_name'] );
		}
		/* translators: %s: team name. */
		return sprintf( __( 'Won by %s', 'cgc' ), (string) $row['winner_name'] );
	}

	/**
	 * Plain label for a match status.
	 *
	 * @param string $status Status.
	 */
	private static function status_label( string $status ): string {
		$labels = array(
			DrawService::DRAFT   => __( 'Draft', 'cgc' ),
			DrawService::BYE     => __( 'Bye', 'cgc' ),
			DrawService::OPEN    => __( 'Open', 'cgc' ),
			DrawService::PENDING => __( 'Waiting for teams', 'cgc' ),
		);
		return $labels[ $status ] ?? ucfirst( str_replace( '_', ' ', $status ) );
	}

	/**
	 * A sentence for a size warning.
	 *
	 * @param array{code: string, byes: int, reserved: int} $warning From BracketEngine::warnings().
	 */
	private static function warning_text( array $warning ): string {
		return match ( $warning['code'] ) {
			'too_small' => __( 'A group needs at least 2 teams to be drawn.', 'cgc' ),
			'too_large' => __( 'A group of more than 64 teams does not fit the 6-round date grid. Move teams to another group.', 'cgc' ),
			'byes' => 1 === $warning['byes']
				? __( '1 bye: seed 1 skips Round 1.', 'cgc' )
				: sprintf(
					/* translators: %d: number of byes, and the last seed that has one. */
					__( '%1$d byes: seeds 1 to %1$d skip Round 1.', 'cgc' ),
					$warning['byes']
				),
			'overflow' => 0 === $warning['reserved']
				? sprintf(
					/* translators: %d: number of bye teams. */
					_n( 'Up to %d bye team could lose in Round 2, and this group size leaves no 2nd Chance place reserved for it.', 'Up to %d bye teams could lose in Round 2, and this group size leaves no 2nd Chance place reserved for them.', $warning['byes'], 'cgc' ),
					$warning['byes']
				)
				: sprintf(
					/* translators: 1: number of bye teams, 2: number of reserved places. */
					_n(
						'Up to %1$d bye teams could lose in Round 2 and need a 2nd Chance place. %2$d place is reserved for them in 2nd Chance Round 2. If more bye teams than that lose, an organiser chooses a play-in or a guarantee match for each extra one in CGC > Progression.',
						'Up to %1$d bye teams could lose in Round 2 and need a 2nd Chance place. %2$d places are reserved for them in 2nd Chance Round 2. If more bye teams than that lose, an organiser chooses a play-in or a guarantee match for each extra one in CGC > Progression.',
						$warning['reserved'],
						'cgc'
					),
					$warning['byes'],
					$warning['reserved']
				),
			default => sprintf(
				/* translators: %d: number of teams. */
				__( 'Two-match guarantee not met for %d teams: a bye team that loses in Round 2 plays only once.', 'cgc' ),
				$warning['byes']
			),
		};
	}

	/**
	 * Seeding methods.
	 *
	 * @return array<string, string>
	 */
	private static function methods(): array {
		return array(
			BracketEngine::SEED_RANDOM         => __( 'Random, keeping nearby teams together', 'cgc' ),
			BracketEngine::SEED_COMBINED_INDEX => __( 'Combined handicap index', 'cgc' ),
			BracketEngine::SEED_MANUAL         => __( 'Manual', 'cgc' ),
		);
	}

	/**
	 * A seeding method's label.
	 *
	 * @param string $method Method key.
	 */
	private static function method_label( string $method ): string {
		return self::methods()[ $method ] ?? $method;
	}

	/**
	 * Bye policies.
	 *
	 * @return array<string, string>
	 */
	private static function policies(): array {
		return array(
			BracketEngine::POLICY_EXACT_SIZE => __( 'Standard: any group size from 2 to 64 is published, with byes when it is under 64', 'cgc' ),
			BracketEngine::POLICY_LATE_ENTRY => __( 'Late entry: reserves 2nd Chance Round 2 places for bye teams that lose in Round 2', 'cgc' ),
			BracketEngine::POLICY_R1_ONLY    => __( 'Round 1 losers only: warn about the two-match guarantee', 'cgc' ),
		);
	}

	/**
	 * Opens a POST form to admin-post.php with its nonce.
	 *
	 * @param string $action        Action and nonce name.
	 * @param int    $tournament_id Tournament.
	 * @param string $id            Optional form id.
	 */
	private static function form_open( string $action, int $tournament_id, string $id = '' ): void {
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"' . ( '' === $id ? '' : ' id="' . esc_attr( $id ) . '"' ) . '>';
		echo '<input type="hidden" name="action" value="' . esc_attr( $action ) . '"><input type="hidden" name="tournament" value="' . esc_attr( (string) $tournament_id ) . '">';
		echo '<input type="hidden" name="_cgc_nonce" value="' . esc_attr( wp_create_nonce( $action ) ) . '">';
	}

	/**
	 * Stops the request unless the user may manage the draw.
	 */
	private static function guard(): void {
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( esc_html__( 'You do not have permission to see this page.', 'cgc' ), '', array( 'response' => 403 ) );
		}
	}

	/**
	 * Checks the nonce and the capability of a form post.
	 *
	 * @param string $action Nonce name.
	 */
	private static function guard_post( string $action ): void {
		check_admin_referer( $action, '_cgc_nonce' );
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
		return isset( $_POST[ $key ] ) ? absint( $_POST[ $key ] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Checked in guard_post().
	}
}
