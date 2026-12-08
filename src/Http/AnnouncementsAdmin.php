<?php
/**
 * Admin screen: send an announcement to a cohort and see who has read it.
 *
 * @package CGC\Championship
 */

declare(strict_types=1);

namespace CGC\Championship\Http;

use CGC\Championship\Domain\Notification\Audience;
use CGC\Championship\Domain\Presentation\Display;
use CGC\Championship\Infrastructure\AnnouncementService;
use CGC\Championship\Infrastructure\GroupService;
use CGC\Championship\Infrastructure\Schema;

/**
 * Built from the shared blueworx-admin-design system. Step one picks the audience and shows how many people it
 * reaches; step two writes the message. Sending posts to admin-post.php with a nonce and a capability check.
 */
final class AnnouncementsAdmin {

	public const PAGE = 'cgc-announcements';

	private const ROUNDS = 7;

	private const PER_PAGE = 25;

	private const RECEIPTS_PER_PAGE = 50;

	/**
	 * Hooks the form handler.
	 */
	public static function register(): void {
		add_action( 'admin_post_cgc_announcement_send', array( self::class, 'handle_send' ) );
	}

	/**
	 * Adds the screen under the CGC menu.
	 *
	 * @param string $menu_slug Slug of the parent menu.
	 */
	public static function add_menu( string $menu_slug ): void {
		Admin::register_screen( (string) add_submenu_page( $menu_slug, __( 'Announcements', 'cgc' ), __( 'Announcements', 'cgc' ), 'cgc_send_announcements', self::PAGE, array( self::class, 'page' ) ) );
	}

	/**
	 * The screen.
	 */
	public static function page(): void {
		if ( ! current_user_can( 'cgc_send_announcements' ) ) {
			wp_die( esc_html__( 'You do not have permission to see this page.', 'cgc' ), '', array( 'response' => 403 ) );
		}
		Admin::open( __( 'Announcements', 'cgc' ), __( 'Send a message to a cohort of players. It appears in their portal and can also go by email.', 'cgc' ) );
		$wanted = isset( $_GET['announcement'] ) ? absint( $_GET['announcement'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only screen filter.
		if ( $wanted > 0 ) {
			self::receipts_card( $wanted );
		} else {
			$tournament = Admin::tournament_id();
			Admin::tournament_picker( self::PAGE, $tournament );
			$audience = self::audience_from( $_GET ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only screen filter, cleaned by Audience::normalise().
			self::audience_card( $tournament, $audience );
			self::message_card( $tournament, $audience );
			self::sent_card();
		}
		Admin::close();
	}

	/**
	 * Step one: who it goes to.
	 *
	 * @param int                  $tournament Tournament.
	 * @param array<string, mixed> $audience   Chosen audience.
	 */
	private static function audience_card( int $tournament, array $audience ): void {
		$people = AnnouncementService::recipients( $audience );
		$teams  = count( array_unique( array_column( $people, 'team_id' ) ) );
		echo '<section class="bw-card"><div class="bw-card__head"><div class="bw-card__titles"><h2 class="bw-card__title">' . esc_html__( '1. Choose who it goes to', 'cgc' ) . '</h2></div></div><div class="bw-card__body">';
		echo '<p class="bw-field__help">' . esc_html__( 'Every filter you tick narrows the audience. Leave them all empty to reach everyone entered.', 'cgc' ) . '</p>';
		echo '<form method="get" action="' . esc_url( admin_url( 'admin.php' ) ) . '" data-cgc-audience><input type="hidden" name="page" value="' . esc_attr( self::PAGE ) . '"><input type="hidden" name="tournament" value="' . esc_attr( (string) $tournament ) . '">';
		echo '<div class="bw-fields">';

		self::check_group( __( 'Region', 'cgc' ), 'regions', AnnouncementService::regions( $tournament ), $audience['regions'] );
		$groups = array();
		foreach ( GroupService::all( $tournament ) as $group ) {
			$groups[ (int) $group['id'] ] = (string) $group['name'];
		}
		self::check_group( __( 'Group', 'cgc' ), 'groups', $groups, $audience['groups'] );
		self::check_group(
			__( 'Bracket', 'cgc' ),
			'brackets',
			array(
				'main'          => Audience::bracket_label( 'main' ),
				'second_chance' => Audience::bracket_label( 'second_chance' ),
			),
			$audience['brackets']
		);
		$rounds = array();
		for ( $round = 1; $round <= self::ROUNDS; $round++ ) {
			$rounds[ $round ] = (string) $round;
		}
		self::check_group( __( 'Round', 'cgc' ), 'rounds', $rounds, $audience['rounds'] );

		echo '<div class="bw-field"><span class="bw-field__label">' . esc_html__( 'Unplayed matches', 'cgc' ) . '</span>';
		echo '<label class="bw-check"><input type="checkbox" name="unplayed" value="1"' . checked( $audience['unplayed_hours'] > 0, true, false ) . '><span class="bw-check__text"><span>' . esc_html__( 'Only teams with an unplayed match close to its deadline', 'cgc' ) . '</span></span></label>';
		echo '<label class="bw-field__label" for="cgc-aud-hours">' . esc_html__( 'Hours to the deadline', 'cgc' ) . '</label><input type="number" id="cgc-aud-hours" class="bw-input" name="hours" min="1" max="' . esc_attr( (string) Audience::MAX_HOURS ) . '" value="' . esc_attr( (string) ( $audience['unplayed_hours'] > 0 ? $audience['unplayed_hours'] : Audience::DEFAULT_HOURS ) ) . '"></div>';

		echo '<div class="bw-field"><span class="bw-field__label">' . esc_html__( 'Who in the team', 'cgc' ) . '</span>';
		echo '<label class="bw-check"><input type="checkbox" name="captains_only" value="1"' . checked( $audience['captains_only'], true, false ) . '><span class="bw-check__text"><span>' . esc_html__( 'Captains only', 'cgc' ) . '</span></span></label></div>';
		echo '</div><p><button type="submit" class="bw-btn bw-btn--secondary">' . esc_html__( 'Check who this reaches', 'cgc' ) . '</button></p></form>';

		echo '<div class="bw-notice bw-notice--info" role="status" data-cgc-audience-count="' . esc_attr( (string) count( $people ) ) . '"><i class="bw-icon bw-notice__icon" data-lucide="users"></i><div class="bw-notice__body"><p class="bw-notice__text">' . esc_html(
			sprintf(
				/* translators: 1: number of people, 2: number of teams, 3: the audience in words. */
				_n( '%3$s: this reaches %1$d person on %2$d team.', '%3$s: this reaches %1$d people on %2$d teams.', count( $people ), 'cgc' ),
				count( $people ),
				$teams,
				Audience::describe( $audience, AnnouncementService::regions( $tournament ), $groups )
			)
		) . '</p></div></div>';
		echo '</div></section>';
	}

	/**
	 * Step two: the message.
	 *
	 * @param int                  $tournament Tournament.
	 * @param array<string, mixed> $audience   Chosen audience.
	 */
	private static function message_card( int $tournament, array $audience ): void {
		echo '<section class="bw-card"><div class="bw-card__head"><div class="bw-card__titles"><h2 class="bw-card__title">' . esc_html__( '2. Write the message', 'cgc' ) . '</h2></div></div><div class="bw-card__body">';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" data-cgc-announcement><input type="hidden" name="action" value="cgc_announcement_send"><input type="hidden" name="tournament" value="' . esc_attr( (string) $tournament ) . '">';
		wp_nonce_field( 'cgc_announcement_send', '_cgc_nonce', false );
		foreach ( array( 'regions', 'groups', 'brackets', 'rounds' ) as $key ) {
			foreach ( $audience[ $key ] as $value ) {
				echo '<input type="hidden" name="' . esc_attr( $key ) . '[]" value="' . esc_attr( (string) $value ) . '">';
			}
		}
		if ( $audience['unplayed_hours'] > 0 ) {
			echo '<input type="hidden" name="unplayed" value="1"><input type="hidden" name="hours" value="' . esc_attr( (string) $audience['unplayed_hours'] ) . '">';
		}
		if ( $audience['captains_only'] ) {
			echo '<input type="hidden" name="captains_only" value="1">';
		}
		echo '<div class="bw-fields bw-fields--single">';
		echo '<div class="bw-field"><label class="bw-field__label" for="cgc-ann-subject">' . esc_html__( 'Subject', 'cgc' ) . '</label><input type="text" id="cgc-ann-subject" class="bw-input" name="subject" maxlength="190" required></div>';
		echo '<div class="bw-field"><label class="bw-field__label" for="cgc-ann-body">' . esc_html__( 'Message', 'cgc' ) . '</label><textarea id="cgc-ann-body" class="bw-textarea" name="body" rows="6" maxlength="5000" required></textarea></div>';
		echo '<div class="bw-field"><label class="bw-check"><input type="checkbox" name="email" value="1" checked><span class="bw-check__text"><span>' . esc_html__( 'Also send it by email to each captain and second player', 'cgc' ) . '</span><span class="bw-check__help">' . esc_html__( 'In demo mode the email is kept in the Email outbox and nothing is sent.', 'cgc' ) . '</span></span></label></div>';
		echo '</div><p><button type="submit" class="bw-btn bw-btn--primary">' . esc_html__( 'Send announcement', 'cgc' ) . '</button></p></form>';
		echo '</div></section>';
	}

	/**
	 * Announcements already sent.
	 */
	private static function sent_card(): void {
		$window = Display::page_window( AnnouncementService::count_sent(), isset( $_GET['paged'] ) ? absint( $_GET['paged'] ) : 1, self::PER_PAGE ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only paging.
		$rows   = AnnouncementService::recent( self::PER_PAGE, 1, $window['offset'] );
		echo '<section class="bw-card bw-card--flush"><div class="bw-card__head"><div class="bw-card__titles"><h2 class="bw-card__title">' . esc_html__( 'Sent announcements', 'cgc' ) . '</h2></div></div><div class="bw-card__body">';
		if ( array() === $rows ) {
			Admin::empty_state( __( 'Nothing sent yet', 'cgc' ), __( 'Announcements you send appear here with their read receipts.', 'cgc' ) );
		} else {
			echo '<div class="bw-tablescroll"><table class="bw-table" data-cgc-announcements><thead><tr>';
			foreach ( array( __( 'Sent', 'cgc' ), __( 'Subject', 'cgc' ), __( 'Audience', 'cgc' ), __( 'Channels', 'cgc' ), __( 'Read', 'cgc' ), '' ) as $heading ) {
				echo '<th>' . esc_html( $heading ) . '</th>';
			}
			echo '</tr></thead><tbody>';
			foreach ( $rows as $row ) {
				$url = add_query_arg(
					array(
						'page'         => self::PAGE,
						'announcement' => (int) $row['id'],
					),
					admin_url( 'admin.php' )
				);
				echo '<tr><td>' . esc_html( Admin::date( (string) $row['sent_at'] ) ) . '</td><td>' . esc_html( (string) $row['subject'] ) . '</td><td>' . esc_html( Audience::describe( Audience::from_json( (string) $row['audience_json'] ) ) ) . '</td><td>' . esc_html( false !== strpos( (string) $row['channels'], 'email' ) ? __( 'In-app and email', 'cgc' ) : __( 'In-app', 'cgc' ) ) . '</td><td>' . esc_html(
					sprintf(
						/* translators: 1: people who read it, 2: people it went to. */
						__( '%1$d of %2$d', 'cgc' ),
						(int) $row['read_count'],
						(int) $row['recipient_count']
					)
				) . '</td><td><a class="bw-btn bw-btn--link bw-btn--sm" href="' . esc_url( $url ) . '">' . esc_html__( 'Read receipts', 'cgc' ) . '</a></td></tr>';
			}
			echo '</tbody></table></div>';
			ControlRoom::pager( $window, array( 'page' => self::PAGE ) );
		}
		echo '</div></section>';
	}

	/**
	 * Read receipts of one announcement.
	 *
	 * @param int $id Announcement.
	 */
	private static function receipts_card( int $id ): void {
		$announcement = AnnouncementService::get( $id );
		$back         = add_query_arg( array( 'page' => self::PAGE ), admin_url( 'admin.php' ) );
		if ( null === $announcement ) {
			Admin::empty_state( __( 'Announcement not found', 'cgc' ), __( 'It may belong to another tournament or have been removed.', 'cgc' ) );
			echo '<p><a class="bw-btn bw-btn--secondary" href="' . esc_url( $back ) . '">' . esc_html__( 'Back to announcements', 'cgc' ) . '</a></p>';
			return;
		}
		$receipts = AnnouncementService::receipts( $id );
		$read     = count( array_filter( $receipts, static fn( array $receipt ): bool => null !== $receipt['read_at'] ) );
		echo '<section class="bw-card bw-card--flush"><div class="bw-card__head"><div class="bw-card__titles"><h2 class="bw-card__title">' . esc_html( (string) $announcement['subject'] ) . '</h2></div></div><div class="bw-card__body">';
		echo '<p>' . esc_html( (string) $announcement['body'] ) . '</p>';
		echo '<p class="bw-field__help" data-cgc-receipt-summary>' . esc_html(
			sprintf(
				/* translators: 1: people who read it, 2: people it went to. */
				__( '%1$d of %2$d have read it.', 'cgc' ),
				$read,
				count( $receipts )
			)
		) . '</p>';
		echo '<div class="bw-tablescroll"><table class="bw-table" data-cgc-receipts><thead><tr>';
		foreach ( array( __( 'Person', 'cgc' ), __( 'Emailed', 'cgc' ), __( 'Read', 'cgc' ) ) as $heading ) {
			echo '<th>' . esc_html( $heading ) . '</th>';
		}
		echo '</tr></thead><tbody>';
		$window = Display::page_window( count( $receipts ), isset( $_GET['paged'] ) ? absint( $_GET['paged'] ) : 1, self::RECEIPTS_PER_PAGE ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only paging.
		foreach ( array_slice( $receipts, $window['offset'], $window['per_page'] ) as $receipt ) {
			echo '<tr><td>' . esc_html( '' === $receipt['name'] ? '#' . $receipt['user_id'] : $receipt['name'] ) . '</td><td>' . esc_html( null === $receipt['emailed_at'] ? __( 'No', 'cgc' ) : Admin::date( $receipt['emailed_at'] ) ) . '</td><td>' . ( null === $receipt['read_at'] ? '<span class="bw-badge bw-badge--neutral">' . esc_html__( 'Not read', 'cgc' ) . '</span>' : '<span class="bw-badge bw-badge--success">' . esc_html( Admin::date( $receipt['read_at'] ) ) . '</span>' ) . '</td></tr>';
		}
		echo '</tbody></table></div>';
		ControlRoom::pager(
			$window,
			array(
				'page'         => self::PAGE,
				'announcement' => (string) $id,
			)
		);
		echo '<p><a class="bw-btn bw-btn--secondary" href="' . esc_url( $back ) . '">' . esc_html__( 'Back to announcements', 'cgc' ) . '</a></p>';
		echo '</div></section>';
	}

	/**
	 * Sends the announcement.
	 */
	public static function handle_send(): void {
		check_admin_referer( 'cgc_announcement_send', '_cgc_nonce' );
		if ( ! current_user_can( 'cgc_send_announcements' ) ) {
			wp_die( esc_html__( 'You do not have permission to do that.', 'cgc' ), '', array( 'response' => 403 ) );
		}
		$audience = self::audience_from( $_POST ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Checked above; cleaned by Audience::normalise().
		$done     = AnnouncementService::send(
			$audience,
			isset( $_POST['subject'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['subject'] ) ) : '',
			isset( $_POST['body'] ) ? sanitize_textarea_field( wp_unslash( (string) $_POST['body'] ) ) : '',
			! empty( $_POST['email'] ),
			get_current_user_id()
		);
		$back     = is_wp_error( $done ) ? $done : true;
		Admin::back(
			self::PAGE,
			$back,
			is_wp_error( $done ) ? '' : sprintf(
				/* translators: %d: number of people. */
				_n( 'Announcement sent to %d person.', 'Announcement sent to %d people.', $done['recipients'], 'cgc' ),
				$done['recipients']
			)
		);
	}

	/**
	 * Cleans an audience out of a request.
	 *
	 * @param array<string, mixed> $source $_GET or $_POST.
	 * @return array{regions: list<int>, groups: list<int>, brackets: list<string>, rounds: list<int>, unplayed_hours: int, captains_only: bool}
	 */
	private static function audience_from( array $source ): array {
		return Audience::normalise( wp_unslash( $source ) );
	}

	/**
	 * A labelled list of checkboxes.
	 *
	 * @param string                    $label   Label.
	 * @param string                    $name    Field name (without the []).
	 * @param array<int|string, string> $options Value => label.
	 * @param array<int, int|string>    $chosen  Ticked values.
	 */
	private static function check_group( string $label, string $name, array $options, array $chosen ): void {
		echo '<div class="bw-field"><span class="bw-field__label">' . esc_html( $label ) . '</span>';
		if ( array() === $options ) {
			echo '<p class="bw-field__help">' . esc_html__( 'None set up yet.', 'cgc' ) . '</p>';
		}
		foreach ( $options as $value => $text ) {
			echo '<label class="bw-check"><input type="checkbox" name="' . esc_attr( $name ) . '[]" value="' . esc_attr( (string) $value ) . '"' . checked( in_array( $value, $chosen, true ), true, false ) . '><span class="bw-check__text"><span>' . esc_html( $text ) . '</span></span></label>';
		}
		echo '</div>';
	}
}
