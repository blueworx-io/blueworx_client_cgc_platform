<?php
/**
 * Player portal view.
 *
 * @package CGC\Championship
 */

declare(strict_types=1);

namespace CGC\Championship\Http;

use CGC\Championship\Domain\Payment\Money;
use CGC\Championship\Domain\Registration\Eligibility;
use CGC\Championship\Domain\Registration\TierBadge;
use CGC\Championship\Infrastructure\HandicapService;
use CGC\Championship\Infrastructure\PaymentService;
use CGC\Championship\Infrastructure\PlayerRepository;
use CGC\Championship\Infrastructure\TeamRepository;
use CGC\Championship\Infrastructure\TournamentRepository;

/**
 * Draws the player portal on the server: sign up and sign in, the team, the entry fee and the
 * player's handicap. Every value is escaped as it is printed. The forms post to PortalActions.
 */
final class PortalView {

	/**
	 * Reserve places on a team.
	 */
	private const RESERVES = 2;

	/**
	 * Returns the portal's HTML.
	 *
	 * @param array<string, mixed> $attributes Block attributes: heading and intro.
	 */
	public static function render( array $attributes ): string {
		$heading = isset( $attributes['heading'] ) ? (string) $attributes['heading'] : __( 'Enter your team', 'cgc' );
		$intro   = isset( $attributes['intro'] ) ? (string) $attributes['intro'] : '';

		$flash = isset( $_GET['cgc_f'] ) ? Portal::take_flash( sanitize_key( wp_unslash( (string) $_GET['cgc_f'] ) ) ) : null; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Only reads a one-time message id.

		ob_start();
		FrontViews::enqueue();
		$player = is_user_logged_in() && current_user_can( 'cgc_play' ) ? PlayerRepository::get_by_user( get_current_user_id() ) : null;
		if ( null !== $player ) {
			$tournament_id = TournamentRepository::default_id();
			echo '<section class="cgc-portal">';
			PortalScreens::render(
				TeamRepository::for_player( (int) $player['id'], $tournament_id ),
				$player,
				$tournament_id,
				static function () use ( $flash ): void {
					if ( null !== $flash ) {
						self::notice( $flash );
					}
					self::invite_banner();
				}
			);
			echo '</section>';
			return (string) ob_get_clean();
		}

		// Nobody is signed in (or not with a player account): the entry page, with the public site's navigation.
		echo '<section class="cgc-portal cgc-portal--out">' . AppShell::public_topbar() . AppShell::public_nav( 'enter' ) . AppShell::main( true, 'cgc-enter' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in AppShell.
		echo '<h2 class="cgc-title cgc-portal__title">' . esc_html( $heading ) . '</h2>';
		if ( '' !== $intro ) {
			echo '<p class="cgc-subtitle">' . esc_html( $intro ) . '</p>';
		}
		if ( null !== $flash ) {
			self::notice( $flash );
		}
		if ( is_user_logged_in() ) {
			echo '<p class="cgc-portal__note">' . esc_html__( 'You are signed in with an account that is not a player account. Sign out and create a player account to enter.', 'cgc' ) . ' <a href="' . esc_url( wp_logout_url( Portal::url() ) ) . '">' . esc_html__( 'Sign out', 'cgc' ) . '</a></p>';
		} else {
			self::signed_out_view();
		}
		echo AppShell::main( false ) . '</section>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- A fixed tag.
		return (string) ob_get_clean();
	}

	/**
	 * Prints a one-time message.
	 *
	 * @param array{tone: string, message: string, extra: array<string, string>} $flash Message.
	 */
	private static function notice( array $flash ): void {
		$role = 'error' === $flash['tone'] ? 'alert' : 'status';
		echo '<div class="cgc-flash cgc-portal__notice cgc-portal__notice--' . esc_attr( $flash['tone'] ) . '" role="' . esc_attr( $role ) . '"><p>' . esc_html( $flash['message'] ) . '</p>';
		if ( ! empty( $flash['extra']['invite_link'] ) ) {
			echo '<p><label>' . esc_html__( 'Invite link', 'cgc' ) . ' <input type="text" readonly class="cgc-portal__invite-link" value="' . esc_attr( $flash['extra']['invite_link'] ) . '" onfocus="this.select()"></label></p>';
		}
		echo '</div>';
	}

	/**
	 * Opening of a form that posts to a portal handler.
	 *
	 * @param string $action Handler name, such as "cgc_signup".
	 * @param string $extra_class Extra CSS class.
	 */
	private static function form_open( string $action, string $extra_class = '' ): void {
		$return = Portal::url( self::keep_args() );
		echo '<form method="post" class="cgc-portal__form ' . esc_attr( $extra_class ) . '" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"' . ( 'cgc_handicap_upload' === $action ? ' enctype="multipart/form-data"' : '' ) . '>';
		echo '<input type="hidden" name="action" value="' . esc_attr( $action ) . '">';
		echo '<input type="hidden" name="cgc_return" value="' . esc_url( $return ) . '">';
		wp_nonce_field( $action, '_cgc_nonce', false );
	}

	/**
	 * Query arguments that must survive a form post: a waiting invite or sign-in link.
	 *
	 * @return array<string, string>
	 */
	private static function keep_args(): array {
		$keep = array();
		$inv  = self::query_token( 'cgc_invite' );
		if ( '' !== $inv ) {
			$keep['cgc_invite'] = $inv;
		}
		return $keep;
	}

	/**
	 * A 64-character hex token from the address, or an empty string.
	 *
	 * @param string $name Query argument.
	 */
	private static function query_token( string $name ): string {
		$value = isset( $_GET[ $name ] ) ? sanitize_text_field( wp_unslash( (string) $_GET[ $name ] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only token check.
		return 1 === preg_match( '/^[a-f0-9]{64}$/', $value ) ? $value : '';
	}

	/**
	 * Sign up, sign in and sign-in link forms.
	 */
	private static function signed_out_view(): void {
		$magic = self::query_token( 'cgc_magic' );
		if ( '' !== $magic ) {
			echo '<div class="cgc-card"><h3 class="cgc-card__title">' . esc_html__( 'Sign in', 'cgc' ) . '</h3><p>' . esc_html__( 'Continue to sign in with your link.', 'cgc' ) . '</p>';
			self::form_open( 'cgc_magic_login' );
			echo '<input type="hidden" name="token" value="' . esc_attr( $magic ) . '">';
			echo '<button type="submit" class="cgc-portal__button">' . esc_html__( 'Continue', 'cgc' ) . '</button></form></div>';
			return;
		}

		$invite = self::query_token( 'cgc_invite' );
		if ( '' !== $invite ) {
			$found = TeamRepository::find_invite( $invite );
			if ( null !== $found ) {
				/* translators: %s: team name. */
				echo '<p class="cgc-portal__note">' . esc_html( sprintf( __( 'You have been invited to join the team %s. Create an account or sign in, then accept the invite.', 'cgc' ), (string) $found['team_name'] ) ) . '</p>';
			} else {
				echo '<p class="cgc-portal__note">' . esc_html__( 'That invite is no longer waiting.', 'cgc' ) . '</p>';
			}
		}

		$tournament_id = TournamentRepository::default_id();
		$start         = TournamentRepository::start_date( $tournament_id );

		echo '<ol class="cgc-steps"><li aria-current="step">' . esc_html__( '1 · Your account', 'cgc' ) . '</li><li>' . esc_html__( '2 · Team and payment', 'cgc' ) . '</li></ol><div class="cgc-enter__cards">';
		echo '<div class="cgc-card" id="cgc-signup"><h3 class="cgc-card__title">' . esc_html__( 'Create an account', 'cgc' ) . '</h3>';
		self::form_open( 'cgc_signup', 'cgc-portal__form--grid' );
		self::field( 'cgc-su-name', 'name', __( 'Full name', 'cgc' ), 'text', true, array( 'autocomplete' => 'name' ) );
		self::field( 'cgc-su-email', 'email', __( 'Email', 'cgc' ), 'email', true, array( 'autocomplete' => 'email' ) );
		self::field( 'cgc-su-dob', 'dob', __( 'Date of birth', 'cgc' ), 'date', true, array( 'autocomplete' => 'bday' ) );
		/* translators: %s: tournament start date. */
		echo '<p class="cgc-portal__help">' . esc_html( sprintf( __( 'You must be 16 or over on %s.', 'cgc' ), wp_date( 'j F Y', $start->getTimestamp(), new \DateTimeZone( 'UTC' ) ) ) ) . '</p>';
		self::select(
			'cgc-su-gender',
			'gender',
			__( 'Gender (decides your tees)', 'cgc' ),
			array(
				'male'   => __( 'Male', 'cgc' ),
				'female' => __( 'Female', 'cgc' ),
			),
			'',
			true
		);
		self::field(
			'cgc-su-pass',
			'password',
			__( 'Password (10 or more characters)', 'cgc' ),
			'password',
			false,
			array(
				'autocomplete' => 'new-password',
				'minlength'    => '10',
			)
		);
		echo '<p class="cgc-tick"><label><input type="checkbox" name="passwordless" value="1"> ' . esc_html__( 'No password: email me a sign-in link instead', 'cgc' ) . '</label></p>';
		echo '<button type="submit" class="cgc-portal__button">' . esc_html__( 'Create account', 'cgc' ) . '</button></form></div>';

		echo '<div class="cgc-card" id="cgc-signin"><h3 class="cgc-card__title">' . esc_html__( 'Sign in', 'cgc' ) . '</h3>';
		self::form_open( 'cgc_login' );
		self::field( 'cgc-si-email', 'email', __( 'Email', 'cgc' ), 'email', true, array( 'autocomplete' => 'username' ) );
		self::field( 'cgc-si-pass', 'password', __( 'Password', 'cgc' ), 'password', true, array( 'autocomplete' => 'current-password' ) );
		echo '<button type="submit" class="cgc-portal__button">' . esc_html__( 'Sign in', 'cgc' ) . '</button></form>';

		echo '<h4>' . esc_html__( 'Or get a sign-in link', 'cgc' ) . '</h4>';
		self::form_open( 'cgc_magic_request' );
		self::field( 'cgc-ml-email', 'email', __( 'Email', 'cgc' ), 'email', true, array( 'autocomplete' => 'email' ) );
		echo '<button type="submit" class="cgc-portal__button cgc-portal__button--secondary">' . esc_html__( 'Email me a link', 'cgc' ) . '</button></form></div></div>';
	}

	/**
	 * Accept or decline a waiting invite from the address.
	 */
	private static function invite_banner(): void {
		$token = self::query_token( 'cgc_invite' );
		if ( '' === $token ) {
			return;
		}
		$invite = TeamRepository::find_invite( $token );
		if ( null === $invite ) {
			echo '<p class="cgc-portal__note">' . esc_html__( 'That invite is no longer waiting.', 'cgc' ) . '</p>';
			return;
		}
		$role = Eligibility::ROLE_PLAYER2 === $invite['role'] ? __( 'second player', 'cgc' ) : __( 'reserve', 'cgc' );
		echo '<div class="cgc-card"><h3 class="cgc-card__title">' . esc_html__( 'Team invite', 'cgc' ) . '</h3><p>' . esc_html(
			/* translators: 1: team name, 2: role. */
			sprintf( __( 'You are invited to join %1$s as %2$s.', 'cgc' ), (string) $invite['team_name'], $role )
		) . '</p>';
		// Only name the guardian when accepting would really set them (the same check accept() makes).
		$viewer = is_user_logged_in() ? PlayerRepository::get_by_user( get_current_user_id() ) : null;
		$named  = (int) $invite['intended_guardian_id'] > 0 && TeamRepository::named_guardian_applies( $invite, (int) ( $viewer['guardian_player_id'] ?? 0 ) )
			? PlayerRepository::get( (int) $invite['intended_guardian_id'] )
			: null;
		if ( null !== $named ) {
			echo '<p class="cgc-portal__note">' . esc_html(
				/* translators: %s: name of a player on the team. */
				sprintf( __( 'If you are under 18, accepting says that %s is your parent or guardian. Decline if that is not right.', 'cgc' ), (string) $named['display_name'] )
			) . '</p>';
		}
		foreach ( array(
			'accept'  => __( 'Accept', 'cgc' ),
			'decline' => __( 'Decline', 'cgc' ),
		) as $choice => $label ) {
			self::form_open( 'cgc_invite_respond', 'cgc-portal__inline' );
			echo '<input type="hidden" name="token" value="' . esc_attr( $token ) . '"><input type="hidden" name="choice" value="' . esc_attr( $choice ) . '">';
			echo '<button type="submit" class="cgc-portal__button' . ( 'decline' === $choice ? ' cgc-portal__button--secondary' : '' ) . '">' . esc_html( $label ) . '</button></form>';
		}
		echo '</div>';
	}

	/**
	 * Team name and location form.
	 *
	 * @param int $tournament_id Tournament.
	 */
	public static function create_team_card( int $tournament_id ): void {
		echo '<div class="cgc-card" id="cgc-team"><h3 class="cgc-card__title">' . esc_html__( 'Enter a team', 'cgc' ) . '</h3><p>' . esc_html__( 'Pick where you will play and name your team. You will be the captain.', 'cgc' ) . '</p>';
		self::form_open( 'cgc_team_create' );
		$options = array();
		foreach ( TournamentRepository::locations( $tournament_id ) as $location ) {
			$options[ (string) $location['id'] ] = $location['label'];
		}
		self::select( 'cgc-tc-location', 'location_id', __( 'Playing location', 'cgc' ), $options, '', true );
		self::field( 'cgc-tc-name', 'team_name', __( 'Team name', 'cgc' ), 'text', true, array( 'maxlength' => '60' ) );
		echo '<button type="submit" class="cgc-portal__button">' . esc_html__( 'Create team', 'cgc' ) . '</button></form></div>';
	}

	/**
	 * Team, entry fee and members.
	 *
	 * @param array<string, mixed> $team          Team row.
	 * @param array<string, mixed> $player        Signed-in player.
	 * @param int                  $tournament_id Tournament.
	 */
	public static function team_card( array $team, array $player, int $tournament_id ): void {
		$team_id    = (int) $team['id'];
		$is_captain = (int) $team['captain_player_id'] === (int) $player['id'];
		$tournament = TournamentRepository::get( $tournament_id );
		$fee        = Money::format( TournamentRepository::entry_fee_pence(), (string) ( $tournament['currency'] ?? 'GBP' ) );
		$members    = TeamRepository::members( $team_id );
		$issues     = TeamRepository::roster_issues( $team_id );

		// While there is still something to pay the entry comes first; after that the players do.
		$draft = TeamRepository::DRAFT === $team['status'];
		echo '<div id="cgc-team" class="cgc-col">';
		if ( $draft ) {
			self::entry_card( $team, $is_captain, $fee, $issues );
		}

		echo '<section class="cgc-card"><h3 class="cgc-card__title">' . esc_html__( 'Primary players', 'cgc' ) . '</h3><ul class="cgc-portal__members cgc-members">';
		$minors   = array();
		$reserves = 0;
		foreach ( $members as $member ) {
			$name    = (string) ( $member['display_name'] ?? '' );
			$name    = '' === $name ? (string) $member['invite_email'] : $name;
			$invited = TeamRepository::INVITED === $member['invite_status'];
			$place   = PortalScreens::place( (string) $member['role'] );
			if ( Eligibility::ROLE_RESERVE === $member['role'] ) {
				++$reserves;
				$place .= ' ' . $reserves;
				// The list is sorted, so the first reserve ends the primary players.
				echo 1 === $reserves ? self::reserves_head() : ''; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in reserves_head().
			}
			echo '<li><p class="cgc-label">' . esc_html( (int) $member['player_id'] === (int) $player['id'] ? $place . ' · ' . __( 'you', 'cgc' ) : $place ) . '</p>';
			if ( $invited ) {
				echo '<div class="cgc-person cgc-person--big"><span class="cgc-avatar cgc-avatar--lg cgc-avatar--place" aria-hidden="true">+</span><span class="cgc-people__text"><strong>' . esc_html( $name ) . '</strong><span>' . esc_html__( 'Waiting for an answer', 'cgc' ) . '</span></span><span class="cgc-portal__badge">' . esc_html__( 'invited', 'cgc' ) . '</span></div>';
			} else {
				echo PortalScreens::person( $member, Eligibility::ROLE_RESERVE === $member['role'] ? 'sand' : ( Eligibility::ROLE_CAPTAIN === $member['role'] ? 'dark' : 'light' ), array( __( 'Email', 'cgc' ) => (string) ( $member['user_email'] ?? '' ) ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in PortalScreens::person().
			}
			// Everyone on the team can see who an under-18 has named as their parent or guardian.
			if ( TeamRepository::ACCEPTED === $member['invite_status'] && (int) $member['guardian_player_id'] > 0 && ( Eligibility::age_on( (string) $member['dob'], TournamentRepository::start_date( $tournament_id ) ) ?? 99 ) < Eligibility::ADULT_AGE ) {
				foreach ( $members as $other ) {
					if ( (int) $other['player_id'] === (int) $member['guardian_player_id'] ) {
						echo ' <span class="cgc-portal__help">' . esc_html(
							/* translators: %s: name of the parent or guardian. */
							sprintf( __( 'Parent or guardian: %s', 'cgc' ), (string) $other['display_name'] )
						) . '</span>';
					}
				}
			}
			if ( $is_captain && Eligibility::ROLE_CAPTAIN !== $member['role'] && TeamRepository::ACCEPTED === $member['invite_status'] && ! in_array( $team['status'], array( TeamRepository::WITHDRAWN, 'dq' ), true ) ) {
				self::form_open( 'cgc_captain_change', 'cgc-portal__inline' );
				echo '<input type="hidden" name="member_id" value="' . esc_attr( (string) $member['id'] ) . '">';
				echo '<button type="submit" class="cgc-portal__button cgc-portal__button--link" data-cgc-make-captain>' . esc_html__( 'Make captain', 'cgc' ) . '</button></form>';
			}
			if ( $is_captain && Eligibility::ROLE_CAPTAIN !== $member['role'] && ! in_array( $team['status'], array( TeamRepository::WITHDRAWN, 'dq' ), true ) ) {
				self::form_open( 'cgc_member_remove', 'cgc-portal__inline' );
				echo '<input type="hidden" name="member_id" value="' . esc_attr( (string) $member['id'] ) . '">';
				echo '<button type="submit" class="cgc-portal__button cgc-portal__button--link">' . esc_html( TeamRepository::INVITED === $member['invite_status'] ? __( 'Cancel invite', 'cgc' ) : __( 'Remove', 'cgc' ) ) . '</button></form>';
			}
			echo '</li>';
			if ( TeamRepository::ACCEPTED === $member['invite_status'] && null !== Eligibility::age_on( (string) $member['dob'], TournamentRepository::start_date( $tournament_id ) )
				&& Eligibility::age_on( (string) $member['dob'], TournamentRepository::start_date( $tournament_id ) ) < Eligibility::ADULT_AGE ) {
				$minors[ (string) $member['player_id'] ] = $name;
			}
		}
		$can_invite = $is_captain && ! in_array( $team['status'], array( TeamRepository::WITHDRAWN, 'dq' ), true );
		if ( 0 === $reserves ) {
			echo self::reserves_head(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in reserves_head().
		}
		echo '</ul>';
		self::empty_places( $reserves, $can_invite );

		// A captain who is 18 or over can say they are the parent or guardian of an under-18 player without one.
		$start         = TournamentRepository::start_date( $tournament_id );
		$captain_adult = ( Eligibility::age_on( (string) ( $player['dob'] ?? '' ), $start ) ?? 0 ) >= Eligibility::ADULT_AGE;
		if ( $is_captain && $captain_adult && in_array( $team['status'], array( TeamRepository::DRAFT, TeamRepository::PAID ), true ) ) {
			foreach ( $issues as $issue ) {
				if ( 'guardian_missing' === $issue['code'] && isset( $minors[ (string) $issue['player_id'] ] ) && (int) $issue['player_id'] !== (int) $player['id'] ) {
					self::form_open( 'cgc_guardian_claim', 'cgc-portal__inline' );
					echo '<input type="hidden" name="team_id" value="' . esc_attr( (string) $team_id ) . '"><input type="hidden" name="minor_player" value="' . esc_attr( (string) $issue['player_id'] ) . '">';
					echo '<button type="submit" class="cgc-portal__button cgc-portal__button--secondary">' . esc_html(
						/* translators: %s: name of a player under 18. */
						sprintf( __( 'I am the parent or guardian of %s', 'cgc' ), $minors[ (string) $issue['player_id'] ] )
					) . '</button></form>';
				}
			}
		}

		if ( $can_invite ) {
			echo '</section><section class="cgc-card" id="cgc-invite"><h3 class="cgc-card__title">' . esc_html__( 'Invite a player', 'cgc' ) . '</h3>';
			self::form_open( 'cgc_invite_send', 'cgc-portal__form--grid' );
			echo '<input type="hidden" name="team_id" value="' . esc_attr( (string) $team_id ) . '">';
			self::field( 'cgc-iv-email', 'email', __( 'Email', 'cgc' ), 'email', true );
			self::select(
				'cgc-iv-role',
				'role',
				__( 'Place on the team', 'cgc' ),
				array(
					'player2' => __( 'Second player', 'cgc' ),
					'reserve' => __( 'Reserve (up to 2)', 'cgc' ),
				),
				'',
				true
			);
			if ( array() !== $minors ) {
				self::select( 'cgc-iv-guardian', 'guardian_of', __( 'Parent or guardian of', 'cgc' ), array( '0' => __( 'Not a parent or guardian', 'cgc' ) ) + $minors, '0', false );
			}
			// An invitee who is under 18 can name the adult already on the team who is their parent or guardian.
			$adults = array();
			foreach ( $members as $member ) {
				if ( TeamRepository::ACCEPTED === $member['invite_status'] && ( Eligibility::age_on( (string) $member['dob'], $start ) ?? 0 ) >= Eligibility::ADULT_AGE ) {
					$adults[ (string) $member['player_id'] ] = (string) $member['display_name'];
				}
			}
			if ( array() !== $adults ) {
				self::select( 'cgc-iv-guardian-is', 'guardian_is', __( 'If they are under 18: their parent or guardian on this team', 'cgc' ), array( '0' => __( 'Not needed', 'cgc' ) ) + $adults, '0', false );
			}
			echo '<button type="submit" class="cgc-portal__button">' . esc_html__( 'Send invite', 'cgc' ) . '</button></form>';
			echo '<p class="cgc-portal__help">' . esc_html__( 'Players under 18 need a parent or guardian on the team. A pro needs an amateur partner.', 'cgc' ) . '</p>';
		}
		echo '</section>';
		self::home_club_card( $members, $is_captain );
		if ( ! $draft ) {
			self::entry_card( $team, $is_captain, $fee, $issues );
		}
		echo '</div>';
	}

	/**
	 * Ends the primary players and starts the reserves. Returns safe HTML.
	 */
	private static function reserves_head(): string {
		return '</ul></section><section class="cgc-card"><h3 class="cgc-card__title">' . esc_html__( 'Reserve players', 'cgc' ) . '</h3><ul class="cgc-portal__members cgc-members">';
	}

	/**
	 * The reserve places nobody has yet.
	 *
	 * @param int  $taken      Reserves on the team, invited ones included.
	 * @param bool $can_invite Whether this player can fill a place.
	 */
	private static function empty_places( int $taken, bool $can_invite ): void {
		if ( $taken >= self::RESERVES ) {
			return;
		}
		echo '<div class="cgc-members">';
		for ( $place = $taken + 1; $place <= self::RESERVES; $place++ ) {
			echo '<div><p class="cgc-label">' . esc_html( PortalScreens::place( Eligibility::ROLE_RESERVE ) . ' ' . $place ) . '</p><div class="cgc-person"><span class="cgc-avatar cgc-avatar--lg cgc-avatar--place" aria-hidden="true">+</span><span class="cgc-people__text cgc-people__none">' . esc_html__( 'Not assigned', 'cgc' ) . '</span>';
			echo $can_invite && $place === $taken + 1 ? '<a class="cgc-chip" href="#cgc-invite">' . esc_html__( 'Invite player', 'cgc' ) . '</a></div></div>' : '</div></div>';
		}
		echo '</div>';
	}

	/**
	 * The captain's home club.
	 *
	 * @param list<array<string, mixed>> $members    Members.
	 * @param bool                       $is_captain Whether the captain is looking.
	 */
	private static function home_club_card( array $members, bool $is_captain ): void {
		$club = '';
		foreach ( $members as $member ) {
			if ( Eligibility::ROLE_CAPTAIN === $member['role'] ) {
				$club = (string) ( $member['home_club_name'] ?? '' );
			}
		}
		echo '<section class="cgc-card"><h3 class="cgc-card__title">' . esc_html__( 'Captain’s home club', 'cgc' ) . '</h3><p class="cgc-club">';
		echo '' === $club ? esc_html__( 'The captain’s club is not set.', 'cgc' ) : '<strong>' . esc_html( $club ) . '</strong>';
		if ( $is_captain ) {
			echo ' <a href="' . esc_url( Portal::url( array( 'cgc_tab' => 'profile' ) ) . '#cgc-profile' ) . '">' . esc_html( '' === $club ? __( 'Set home club', 'cgc' ) : __( 'Change', 'cgc' ) ) . '</a>';
		}
		echo '</p></section>';
	}

	/**
	 * The entry: its state, the payment button while it is a draft, and the ticket after that.
	 *
	 * @param array<string, mixed>       $team       Team.
	 * @param bool                       $is_captain Whether the captain is looking.
	 * @param string                     $fee        Entry fee, such as £150.
	 * @param list<array<string, mixed>> $issues     What still stops the team from paying.
	 */
	private static function entry_card( array $team, bool $is_captain, string $fee, array $issues ): void {
		$team_id = (int) $team['id'];
		$payment = PaymentService::latest_for_team( $team_id );

		echo '<section class="cgc-card"><div class="cgc-card__head"><h3 class="cgc-card__title">' . esc_html( (string) $team['name'] ) . '</h3><span class="cgc-pill">' . esc_html( self::team_status_label( (string) $team['status'] ) ) . '</span></div>';
		echo '<p class="cgc-portal__meta">' . esc_html( TournamentRepository::location_label( (int) $team['location_id'] ) ) . '</p>';

		if ( TeamRepository::DRAFT === $team['status'] ) {
			if ( $is_captain ) {
				if ( array() !== $issues ) {
					echo '<div class="cgc-portal__notice cgc-portal__notice--error" role="alert"><p>' . esc_html__( 'You cannot pay yet:', 'cgc' ) . '</p><ul>';
					foreach ( array_unique( array_column( $issues, 'message' ) ) as $message ) {
						echo '<li>' . esc_html( $message ) . '</li>';
					}
					echo '</ul></div>';
				}
				self::form_open( 'cgc_team_pay' );
				echo '<input type="hidden" name="team_id" value="' . esc_attr( (string) $team_id ) . '">';
				echo '<button type="submit" class="cgc-portal__button"' . ( array() !== $issues ? ' disabled' : '' ) . '>' . esc_html(
					/* translators: %s: entry fee such as £150. */
					sprintf( __( 'Pay %s (demo)', 'cgc' ), $fee )
				) . '</button></form>';
				echo '<p class="cgc-portal__help">' . esc_html__( 'Demo payment: no card is charged.', 'cgc' ) . '</p>';
			} else {
				echo '<p>' . esc_html__( 'The captain pays the entry fee.', 'cgc' ) . '</p>';
			}
		} elseif ( null !== $payment && 'paid' === $payment['status'] ) {
			echo '<div class="cgc-portal__ticket"><h4>' . esc_html__( 'Your ticket', 'cgc' ) . '</h4><p>' . esc_html(
				/* translators: 1: team name, 2: payment reference. */
				sprintf( __( '%1$s is entered. Payment reference %2$s.', 'cgc' ), (string) $team['name'], (string) $payment['provider_ref'] )
			) . '</p><p><span class="cgc-portal__badge">' . esc_html( PaymentService::status_label( $payment ) ) . '</span> ' . esc_html( Money::format( (int) $payment['amount_pence'], (string) $payment['currency'] ) ) . '</p></div>';
		}
		echo '</section>';
	}

	/**
	 * Profile and handicap forms.
	 *
	 * @param array<string, mixed> $player        Player row.
	 * @param int                  $tournament_id Tournament.
	 */
	public static function profile_card( array $player, int $tournament_id ): void {
		unset( $tournament_id );
		$status = (string) $player['verification_status'];
		$rounds = (int) $player['rounds_12m'];

		echo '<div class="cgc-card" id="cgc-profile"><h3 class="cgc-card__title">' . esc_html__( 'Your handicap', 'cgc' ) . '</h3>';
		echo '<p class="cgc-portal__meta">' . esc_html__( 'Tier', 'cgc' ) . ': <span class="cgc-portal__badge" data-cgc-tier-badge data-t1="' . esc_attr( (string) TierBadge::min_rounds( 1 ) ) . '" data-t2="' . esc_attr( (string) TierBadge::min_rounds( 2 ) ) . '" data-none="' . esc_attr( __( 'No tier', 'cgc' ) ) . '">' . esc_html( TierBadge::label( $rounds ) ) . '</span> &middot; ' . esc_html( self::verification_label( $status ) ) . '</p>';
		echo '<p class="cgc-portal__help">' . esc_html__( 'Tier 1 is 12 or more rounds in the last 12 months. Tier 2 is 3 to 11. With fewer than 3 you cannot be verified. An index above 28 plays as 28.', 'cgc' ) . '</p>';
		$cap_note = Eligibility::cap_note( null === $player['handicap_index'] ? null : (float) $player['handicap_index'] );
		if ( '' !== $cap_note ) {
			echo '<p class="cgc-portal__notice" role="status" data-cgc-cap-note>' . esc_html( $cap_note ) . '</p>';
		}

		self::form_open( 'cgc_profile_save', 'cgc-portal__form--grid' );
		self::select(
			'cgc-pf-gender',
			'gender',
			__( 'Gender', 'cgc' ),
			array(
				'male'   => __( 'Male', 'cgc' ),
				'female' => __( 'Female', 'cgc' ),
			),
			(string) $player['gender'],
			true
		);
		self::field( 'cgc-pf-dob', 'dob', __( 'Date of birth', 'cgc' ), 'date', true, array(), (string) $player['dob'] );
		echo '<p class="cgc-tick"><label><input type="checkbox" name="is_pro" value="1"' . checked( ! empty( $player['is_pro'] ), true, false ) . '> ' . esc_html__( 'I am a professional', 'cgc' ) . '</label></p>';
		self::field( 'cgc-pf-club', 'home_club_name', __( 'Home club', 'cgc' ), 'text', false, array( 'maxlength' => '100' ), (string) ( $player['home_club_name'] ?? '' ) );
		self::select( 'cgc-pf-body', 'governing_body', __( 'Governing body', 'cgc' ), array( '' => __( 'Choose one', 'cgc' ) ) + HandicapService::governing_bodies(), (string) $player['governing_body'], false );
		self::field( 'cgc-pf-whs', 'whs_id', __( 'WHS ID', 'cgc' ), 'text', false, array( 'maxlength' => '30' ), (string) ( $player['whs_id'] ?? '' ) );
		self::field( 'cgc-pf-index', 'handicap_index', __( 'Handicap index', 'cgc' ), 'text', false, array( 'inputmode' => 'decimal' ), null === $player['handicap_index'] ? '' : (string) $player['handicap_index'] );
		self::field(
			'cgc-pf-rounds',
			'rounds_12m',
			__( 'Rounds in the last 12 months', 'cgc' ),
			'number',
			false,
			array(
				'min' => '0',
				'max' => '999',
			),
			(string) $rounds
		);
		echo '<button type="submit" class="cgc-portal__button">' . esc_html__( 'Save profile', 'cgc' ) . '</button></form>';

		echo '<h4>' . esc_html__( 'Handicap screenshot', 'cgc' ) . '</h4><p class="cgc-portal__help">' . esc_html__( 'Upload a screenshot from MyEG, Golf Ireland, GHIN or your club app showing your index and rounds. Save your profile first. JPG, PNG, GIF or WebP, up to 5 MB.', 'cgc' ) . '</p>';
		self::form_open( 'cgc_handicap_upload' );
		echo '<p><label for="cgc-hu-file">' . esc_html__( 'Screenshot', 'cgc' ) . '</label> <input type="file" id="cgc-hu-file" name="screenshot" accept="image/jpeg,image/png,image/gif,image/webp" required></p>';
		echo '<button type="submit" class="cgc-portal__button">' . esc_html__( 'Upload screenshot', 'cgc' ) . '</button></form></div>';
	}

	/**
	 * A labelled input.
	 *
	 * @param string               $id       Element id.
	 * @param string               $name     Field name.
	 * @param string               $label    Visible label.
	 * @param string               $type     Input type.
	 * @param bool                 $required Whether required.
	 * @param array<string,string> $attrs    Extra attributes.
	 * @param string               $value    Current value.
	 */
	private static function field( string $id, string $name, string $label, string $type, bool $required, array $attrs = array(), string $value = '' ): void {
		echo '<p><label for="' . esc_attr( $id ) . '">' . esc_html( $label ) . '</label> <input type="' . esc_attr( $type ) . '" id="' . esc_attr( $id ) . '" name="' . esc_attr( $name ) . '"';
		if ( '' !== $value ) {
			echo ' value="' . esc_attr( $value ) . '"';
		}
		foreach ( $attrs as $key => $attr_value ) {
			echo ' ' . esc_attr( $key ) . '="' . esc_attr( $attr_value ) . '"';
		}
		echo $required ? ' required' : '', '></p>';
	}

	/**
	 * A labelled drop-down.
	 *
	 * @param string               $id       Element id.
	 * @param string               $name     Field name.
	 * @param string               $label    Visible label.
	 * @param array<string,string> $options  Value => label.
	 * @param string               $selected Selected value.
	 * @param bool                 $required Whether required.
	 */
	private static function select( string $id, string $name, string $label, array $options, string $selected, bool $required ): void {
		echo '<p><label for="' . esc_attr( $id ) . '">' . esc_html( $label ) . '</label> <select id="' . esc_attr( $id ) . '" name="' . esc_attr( $name ) . '"' . ( $required ? ' required' : '' ) . '>';
		if ( $required && '' === $selected ) {
			echo '<option value="">' . esc_html__( 'Choose one', 'cgc' ) . '</option>';
		}
		foreach ( $options as $value => $text ) {
			echo '<option value="' . esc_attr( (string) $value ) . '"' . selected( $selected, (string) $value, false ) . '>' . esc_html( $text ) . '</option>';
		}
		echo '</select></p>';
	}

	/**
	 * Words for a team status.
	 *
	 * @param string $status Status key.
	 */
	private static function team_status_label( string $status ): string {
		$labels = array(
			TeamRepository::DRAFT     => __( 'Not paid yet', 'cgc' ),
			TeamRepository::PAID      => __( 'Entered', 'cgc' ),
			TeamRepository::APPROVED  => __( 'Approved', 'cgc' ),
			TeamRepository::WITHDRAWN => __( 'Withdrawn', 'cgc' ),
		);
		return $labels[ $status ] ?? $status;
	}

	/**
	 * Words for a verification status.
	 *
	 * @param string $status Status key.
	 */
	private static function verification_label( string $status ): string {
		$labels = array(
			PlayerRepository::UNVERIFIED => __( 'Not verified', 'cgc' ),
			PlayerRepository::PENDING    => __( 'Waiting for an organiser', 'cgc' ),
			PlayerRepository::VERIFIED   => __( 'Verified', 'cgc' ),
			PlayerRepository::REJECTED   => __( 'Rejected: upload a new screenshot', 'cgc' ),
		);
		return $labels[ $status ] ?? $status;
	}
}
