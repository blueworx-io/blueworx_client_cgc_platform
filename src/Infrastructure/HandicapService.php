<?php
/**
 * Player profile, handicap evidence and the verification queue.
 *
 * @package CGC\Championship
 */

declare(strict_types=1);

namespace CGC\Championship\Infrastructure;

use CGC\Championship\Clock;
use CGC\Championship\DemoMode;
use CGC\Championship\Domain\Registration\Eligibility;
use CGC\Championship\Domain\Registration\TierBadge;
use WP_Error;

// Table names come from Schema::table(), never from input.
// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared

/**
 * Saves a player's profile, takes handicap screenshots and records admin decisions.
 *
 * The WHS handicap itself is not looked up: the player types it in and an admin checks the screenshot
 * (the ManualProvider of BUILD_BRIEF section 4). It does not check who is asking; the caller does.
 */
final class HandicapService {

	public const MAX_UPLOAD_BYTES = 5242880;
	public const MIN_INDEX        = -10.0;
	public const MAX_INDEX        = 54.0;

	public const PENDING   = 'pending';
	public const APPROVED  = 'approved';
	public const REJECTED  = 'rejected';
	public const ADJUSTED  = 'adjusted';
	public const WITHDRAWN = 'withdrawn';

	/**
	 * Governing bodies a player can pick: key => label.
	 *
	 * @return array<string, string>
	 */
	public static function governing_bodies(): array {
		return array(
			'england_golf'   => __( 'England Golf (MyEG)', 'cgc' ),
			'scottish_golf'  => __( 'Scottish Golf', 'cgc' ),
			'golf_wales'     => __( 'Golf Wales', 'cgc' ),
			'golf_ireland'   => __( 'Golf Ireland', 'cgc' ),
			'golf_australia' => __( 'Golf Australia', 'cgc' ),
			'golf_canada'    => __( 'Golf Canada', 'cgc' ),
			'usga'           => __( 'USGA (GHIN)', 'cgc' ),
			'other'          => __( 'Another governing body', 'cgc' ),
		);
	}

	/**
	 * Checks and saves a profile. Changing the handicap details of a verified or waiting player
	 * cancels the verification, so the screenshot must be sent again.
	 *
	 * @param int                  $player_id Player.
	 * @param array<string, mixed> $input     Raw form values: gender, dob, is_pro, home_club_name, governing_body, whs_id, handicap_index, rounds_12m.
	 * @param int                  $tenant_id Tenant.
	 * @return array<string, mixed>|WP_Error The saved player row.
	 */
	public static function save_profile( int $player_id, array $input, int $tenant_id = 1 ): array|WP_Error {
		$player = PlayerRepository::get( $player_id, $tenant_id );
		if ( null === $player ) {
			return new WP_Error( 'cgc_no_player', __( 'Your player profile could not be found.', 'cgc' ) );
		}

		$gender = (string) ( $input['gender'] ?? '' );
		if ( ! in_array( $gender, array( 'male', 'female' ), true ) ) {
			return new WP_Error( 'cgc_bad_gender', __( 'Choose male or female. It decides which tees you play from.', 'cgc' ) );
		}

		$dob    = (string) ( $input['dob'] ?? '' );
		$team   = self::tournament_start( $player_id, $tenant_id );
		$issues = Eligibility::player_issues( $dob, $team );
		if ( array() !== $issues ) {
			return new WP_Error( 'cgc_' . $issues[0]['code'], $issues[0]['message'] );
		}

		$body = (string) ( $input['governing_body'] ?? '' );
		if ( '' !== $body && ! array_key_exists( $body, self::governing_bodies() ) ) {
			return new WP_Error( 'cgc_bad_body', __( 'Choose a governing body from the list.', 'cgc' ) );
		}

		$whs = trim( (string) ( $input['whs_id'] ?? '' ) );
		if ( '' !== $whs && 1 !== preg_match( '/^[A-Za-z0-9\/\- ]{3,30}$/', $whs ) ) {
			return new WP_Error( 'cgc_bad_whs', __( 'A WHS ID is 3 to 30 letters, numbers, spaces or dashes.', 'cgc' ) );
		}

		$index_raw = trim( (string) ( $input['handicap_index'] ?? '' ) );
		$index     = null;
		if ( '' !== $index_raw ) {
			$index_raw = str_replace( ',', '.', $index_raw );
			if ( ! is_numeric( $index_raw ) || (float) $index_raw < self::MIN_INDEX || (float) $index_raw > self::MAX_INDEX ) {
				return new WP_Error( 'cgc_bad_index', __( 'A handicap index is a number from -10 to 54.', 'cgc' ) );
			}
			$index = round( (float) $index_raw, 1 );
		}

		$rounds_raw = trim( (string) ( $input['rounds_12m'] ?? '' ) );
		$rounds     = 0;
		if ( '' !== $rounds_raw ) {
			if ( 1 !== preg_match( '/^\d{1,3}$/', $rounds_raw ) ) {
				return new WP_Error( 'cgc_bad_rounds', __( 'Rounds in the last 12 months is a whole number from 0 to 999.', 'cgc' ) );
			}
			$rounds = (int) $rounds_raw;
		}

		$is_pro = ! empty( $input['is_pro'] ) ? 1 : 0;
		$tier   = TierBadge::tier_for_rounds( $rounds );
		$club   = mb_substr( sanitize_text_field( (string) ( $input['home_club_name'] ?? '' ) ), 0, 100 );

		$status  = (string) $player['verification_status'];
		$reset   = false;
		$changed = (float) ( $player['handicap_index'] ?? 0 ) !== (float) ( $index ?? 0 )
			|| ( null === $player['handicap_index'] ) !== ( null === $index )
			|| (int) $player['rounds_12m'] !== $rounds
			|| (string) ( $player['whs_id'] ?? '' ) !== $whs
			|| (string) $player['governing_body'] !== $body;
		if ( $changed && in_array( $status, array( PlayerRepository::VERIFIED, PlayerRepository::PENDING ), true ) ) {
			$status = PlayerRepository::UNVERIFIED;
			$reset  = true;
		}

		// Once a team has paid, a profile change must not break the entry rules (pro and under-18 pairing).
		$tournament_id = TournamentRepository::default_id( $tenant_id );
		$team          = TeamRepository::for_player( $player_id, $tournament_id, $tenant_id );
		if ( null !== $team && TeamRepository::DRAFT !== $team['status'] ) {
			$before = TeamRepository::members( (int) $team['id'], true, $tenant_id );
			$after  = array();
			foreach ( $before as $member ) {
				if ( (int) $member['player_id'] === $player_id ) {
					$member['dob']    = $dob;
					$member['is_pro'] = $is_pro;
				}
				$after[] = $member;
			}
			$broken = TeamRepository::new_issue( TeamRepository::roster_issues( (int) $team['id'], $tenant_id, $before ), TeamRepository::roster_issues( (int) $team['id'], $tenant_id, $after ) );
			if ( null !== $broken ) {
				return new WP_Error( 'cgc_profile_breaks_rule', $broken['message'] . ' ' . __( 'Ask an organiser to change this for you.', 'cgc' ) );
			}
		}

		// A match that has already started keeps the handicap the player had at its start (Rule 2.4): freeze it before the change.
		$frozen = MatchHandicaps::freeze_for_player( $player_id, $tenant_id );
		if ( null !== $frozen ) {
			return $frozen;
		}
		// Nothing is changed until every check has passed.
		if ( $reset ) {
			self::withdraw_pending( $player_id, $tenant_id );
		}
		$saved = PlayerRepository::update(
			$player_id,
			array(
				'gender'              => $gender,
				'dob'                 => $dob,
				'is_pro'              => $is_pro,
				'home_club_name'      => '' === $club ? null : $club,
				'governing_body'      => $body,
				'whs_id'              => '' === $whs ? null : $whs,
				'handicap_index'      => $index,
				'rounds_12m'          => $rounds,
				'tier'                => null === $tier ? '' : (string) $tier,
				'verification_status' => $status,
			),
			$tenant_id
		);
		if ( ! $saved ) {
			return new WP_Error( 'cgc_db_error', __( 'The database could not save that.', 'cgc' ) );
		}
		if ( null !== $team ) {
			TeamRepository::recheck_approval( (int) $team['id'], $tenant_id );
		}
		return PlayerRepository::get( $player_id, $tenant_id ) ?? $player;
	}

	/**
	 * Why a player's saved handicap does not allow them to enter: no WHS index, or fewer than 3 rounds in 12 months.
	 *
	 * @param array<string, mixed> $player Player row.
	 * @return list<array{code: string, message: string}> Empty when the player has an eligible WHS handicap.
	 */
	public static function handicap_problems( array $player ): array {
		$index = isset( $player['handicap_index'] ) && '' !== (string) $player['handicap_index'] ? (float) $player['handicap_index'] : null;
		return Eligibility::handicap_issues( $index, (int) ( $player['rounds_12m'] ?? 0 ) );
	}

	/**
	 * Takes a handicap screenshot and puts the player's current figures in the verification queue.
	 *
	 * @param int                  $player_id Player.
	 * @param array<string, mixed> $file      One entry of $_FILES.
	 * @param int                  $tenant_id Tenant.
	 * @return int|WP_Error New verification id.
	 */
	public static function submit_evidence( int $player_id, array $file, int $tenant_id = 1 ): int|WP_Error {
		global $wpdb;

		$player = PlayerRepository::get( $player_id, $tenant_id );
		if ( null === $player ) {
			return new WP_Error( 'cgc_no_player', __( 'Your player profile could not be found.', 'cgc' ) );
		}
		if ( array() !== self::handicap_problems( $player ) ) {
			return new WP_Error( 'cgc_profile_incomplete', __( 'Save your handicap index and at least 3 rounds from the last 12 months before you send a screenshot.', 'cgc' ) );
		}

		$attachment_id = self::store_upload( $file, $player_id );
		if ( is_wp_error( $attachment_id ) ) {
			return $attachment_id;
		}

		self::withdraw_pending( $player_id, $tenant_id );
		$now      = Clock::mysql();
		$inserted = $wpdb->insert(
			Schema::table( 'handicap_verifications' ),
			array(
				'tenant_id'              => $tenant_id,
				'created_at'             => $now,
				'updated_at'             => $now,
				'is_demo'                => DemoMode::enabled() ? 1 : 0,
				'player_id'              => $player_id,
				'claimed_index'          => (float) $player['handicap_index'],
				'claimed_rounds'         => (int) $player['rounds_12m'],
				'evidence_attachment_id' => $attachment_id,
				'provider'               => 'manual',
				'status'                 => self::PENDING,
			)
		);
		if ( false === $inserted ) {
			return new WP_Error( 'cgc_db_error', __( 'The database could not save that.', 'cgc' ) );
		}
		$id = (int) $wpdb->insert_id;
		PlayerRepository::update( $player_id, array( 'verification_status' => PlayerRepository::PENDING ), $tenant_id );
		$team = TeamRepository::for_player( $player_id, TournamentRepository::default_id( $tenant_id ), $tenant_id );
		if ( null !== $team ) {
			TeamRepository::recheck_approval( (int) $team['id'], $tenant_id );
		}
		return $id;
	}

	/**
	 * Verifications waiting for a decision, oldest first.
	 *
	 * @param int $tenant_id Tenant.
	 * @return list<array<string, mixed>> Each row has the verification columns plus display_name, tier, governing_body, whs_id, user_email, evidence_url.
	 */
	public static function queue( int $tenant_id = 1 ): array {
		global $wpdb;

		$verifications = Schema::table( 'handicap_verifications' );
		$players       = Schema::table( 'players' );
		$users         = $wpdb->users;
		$rows          = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT v.*, p.display_name, p.tier, p.governing_body, p.whs_id, p.is_pro, u.user_email
				FROM {$verifications} v INNER JOIN {$players} p ON p.id = v.player_id LEFT JOIN {$users} u ON u.ID = p.user_id
				WHERE v.status = %s AND v.tenant_id = %d ORDER BY v.id ASC",
				self::PENDING,
				$tenant_id
			),
			ARRAY_A
		);
		$rows          = is_array( $rows ) ? array_values( $rows ) : array();
		foreach ( $rows as $i => $row ) {
			$url                        = (int) $row['evidence_attachment_id'] > 0 ? wp_get_attachment_url( (int) $row['evidence_attachment_id'] ) : false;
			$rows[ $i ]['evidence_url'] = false === $url ? '' : $url;
		}
		return $rows;
	}

	/**
	 * The player's latest verification row, or null.
	 *
	 * @param int $player_id Player.
	 * @param int $tenant_id Tenant.
	 * @return array<string, mixed>|null
	 */
	public static function latest_for_player( int $player_id, int $tenant_id = 1 ): ?array {
		global $wpdb;

		$table = Schema::table( 'handicap_verifications' );
		$row   = $wpdb->get_row(
			$wpdb->prepare( "SELECT * FROM {$table} WHERE player_id = %d AND tenant_id = %d AND status <> %s ORDER BY id DESC LIMIT 1", $player_id, $tenant_id, self::WITHDRAWN ),
			ARRAY_A
		);
		return is_array( $row ) ? $row : null;
	}

	/**
	 * Records an admin decision on a waiting verification and writes an audit row.
	 *
	 * @param int        $verification_id Verification.
	 * @param string     $decision        approve, reject or adjust.
	 * @param string     $reason          Why. Required for reject and adjust.
	 * @param float|null $index           Adjusted index (adjust only).
	 * @param int|null   $rounds          Adjusted rounds (adjust only).
	 * @param int        $tenant_id       Tenant.
	 * @return true|WP_Error
	 */
	public static function decide( int $verification_id, string $decision, string $reason, ?float $index = null, ?int $rounds = null, int $tenant_id = 1 ): bool|WP_Error {
		global $wpdb;

		$reason = trim( $reason );
		if ( ! in_array( $decision, array( 'approve', 'reject', 'adjust' ), true ) ) {
			return new WP_Error( 'cgc_bad_decision', __( 'Choose approve, reject or adjust.', 'cgc' ) );
		}
		if ( 'approve' !== $decision && '' === $reason ) {
			return new WP_Error( 'cgc_reason_required', __( 'Give a reason for rejecting or adjusting.', 'cgc' ) );
		}

		$table        = Schema::table( 'handicap_verifications' );
		$verification = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d AND tenant_id = %d", $verification_id, $tenant_id ), ARRAY_A );
		if ( ! is_array( $verification ) || self::PENDING !== $verification['status'] ) {
			return new WP_Error( 'cgc_not_pending', __( 'That verification is no longer waiting.', 'cgc' ) );
		}
		$player = PlayerRepository::get( (int) $verification['player_id'], $tenant_id );
		if ( null === $player ) {
			return new WP_Error( 'cgc_no_player', __( 'That player could not be found.', 'cgc' ) );
		}

		$before        = array(
			'verification_status' => $player['verification_status'],
			'handicap_index'      => null === $player['handicap_index'] ? null : (float) $player['handicap_index'],
			'rounds_12m'          => (int) $player['rounds_12m'],
			'tier'                => $player['tier'],
		);
		$update        = array();
		$status        = self::APPROVED;
		$player_status = PlayerRepository::VERIFIED;

		// A player with no WHS handicap, or fewer than 3 rounds, is not eligible: an organiser cannot approve them as they are.
		// Adjusting sets the figures first (below), and rejecting is always allowed.
		if ( 'approve' === $decision && array() !== self::handicap_problems( $player ) ) {
			return new WP_Error( 'cgc_not_eligible', self::handicap_problems( $player )[0]['message'] . ' ' . __( 'Reject the verification, or adjust the figures to what the screenshot shows.', 'cgc' ) );
		}

		if ( 'reject' === $decision ) {
			$status        = self::REJECTED;
			$player_status = PlayerRepository::REJECTED;
		} elseif ( 'adjust' === $decision ) {
			if ( null === $index || $index < self::MIN_INDEX || $index > self::MAX_INDEX || null === $rounds || $rounds < 0 ) {
				return new WP_Error( 'cgc_bad_index', __( 'Enter an index from -10 to 54 and the number of rounds.', 'cgc' ) );
			}
			$tier = TierBadge::tier_for_rounds( $rounds );
			if ( null === $tier ) {
				return new WP_Error( 'cgc_too_few_rounds', __( 'With fewer than 3 rounds the player has no tier. Reject the verification instead.', 'cgc' ) );
			}
			$status = self::ADJUSTED;
			$update = array(
				'handicap_index' => round( $index, 1 ),
				'rounds_12m'     => $rounds,
				'tier'           => (string) $tier,
			);
		}

		// An adjusted index must not reach a match that has already started: freeze those first (Rule 2.4).
		if ( array() !== $update ) {
			$frozen = MatchHandicaps::freeze_for_player( (int) $player['id'], $tenant_id );
			if ( null !== $frozen ) {
				return $frozen;
			}
		}
		// Decide only a verification that is still waiting, so two admins cannot both act.
		$now     = Clock::mysql();
		$changed = $wpdb->update(
			$table,
			array(
				'status'      => $status,
				'reviewed_by' => get_current_user_id(),
				'reviewed_at' => $now,
				'notes'       => $reason,
				'updated_at'  => $now,
			),
			array(
				'id'        => $verification_id,
				'tenant_id' => $tenant_id,
				'status'    => self::PENDING,
			)
		);
		if ( 1 !== $changed ) {
			return new WP_Error( 'cgc_not_pending', __( 'That verification is no longer waiting.', 'cgc' ) );
		}
		PlayerRepository::update( (int) $player['id'], $update + array( 'verification_status' => $player_status ), $tenant_id );
		$team = TeamRepository::for_player( (int) $player['id'], TournamentRepository::default_id( $tenant_id ), $tenant_id );
		if ( null !== $team ) {
			TeamRepository::recheck_approval( (int) $team['id'], $tenant_id );
		}

		$after = $update + array( 'verification_status' => $player_status );
		AuditLogger::log(
			'handicap.' . $decision,
			'handicap_verification',
			$verification_id,
			'' === $reason ? __( 'Approved after checking the screenshot.', 'cgc' ) : $reason,
			$before,
			$after,
			$tenant_id
		);
		return true;
	}

	/**
	 * Marks a player's waiting verifications as withdrawn.
	 *
	 * @param int $player_id Player.
	 * @param int $tenant_id Tenant.
	 */
	private static function withdraw_pending( int $player_id, int $tenant_id ): void {
		global $wpdb;

		$wpdb->update(
			Schema::table( 'handicap_verifications' ),
			array(
				'status'     => self::WITHDRAWN,
				'updated_at' => Clock::mysql(),
			),
			array(
				'player_id' => $player_id,
				'tenant_id' => $tenant_id,
				'status'    => self::PENDING,
			)
		);
	}

	/**
	 * The start date used for the age check: the default tournament's.
	 *
	 * @param int $player_id Player (unused today; every player enters the default tournament).
	 * @param int $tenant_id Tenant.
	 */
	private static function tournament_start( int $player_id, int $tenant_id ): \DateTimeImmutable {
		unset( $player_id );
		return TournamentRepository::start_date( TournamentRepository::default_id( $tenant_id ), $tenant_id );
	}

	/**
	 * Saves an uploaded screenshot as a media item named with a random prefix.
	 *
	 * @param array<string, mixed> $file      One entry of $_FILES.
	 * @param int                  $player_id Player.
	 * @return int|WP_Error Attachment id.
	 */
	private static function store_upload( array $file, int $player_id ): int|WP_Error {
		if ( ! isset( $file['tmp_name'], $file['size'], $file['error'] ) || UPLOAD_ERR_OK !== (int) $file['error'] || ! is_uploaded_file( (string) $file['tmp_name'] ) ) {
			return new WP_Error( 'cgc_no_file', __( 'Choose a screenshot to upload.', 'cgc' ) );
		}
		if ( (int) $file['size'] > self::MAX_UPLOAD_BYTES ) {
			return new WP_Error( 'cgc_file_too_big', __( 'The screenshot is over 5 MB. Choose a smaller one.', 'cgc' ) );
		}

		require_once ABSPATH . 'wp-admin/includes/file.php';
		require_once ABSPATH . 'wp-admin/includes/image.php';

		// wp_unique_filename passes ( filename, extension with the dot, directory ).
		$rename = static function ( string $filename, string $ext ): string {
			unset( $filename );
			return 'cgc-handicap-' . bin2hex( random_bytes( 8 ) ) . $ext;
		};
		add_filter( 'wp_unique_filename', $rename, 10, 2 );
		$moved = wp_handle_upload(
			$file,
			array(
				'test_form' => false,
				'mimes'     => array(
					'jpg|jpeg|jpe' => 'image/jpeg',
					'png'          => 'image/png',
					'gif'          => 'image/gif',
					'webp'         => 'image/webp',
				),
			)
		);
		remove_filter( 'wp_unique_filename', $rename, 10 );
		if ( ! is_array( $moved ) || isset( $moved['error'] ) ) {
			return new WP_Error( 'cgc_bad_file', __( 'Upload a JPG, PNG, GIF or WebP screenshot.', 'cgc' ) );
		}

		$attachment_id = wp_insert_attachment(
			array(
				'post_mime_type' => (string) $moved['type'],
				'post_title'     => 'Handicap screenshot, player ' . $player_id,
				'post_status'    => 'private',
				'post_author'    => get_current_user_id(),
			),
			(string) $moved['file']
		);
		if ( 0 === $attachment_id ) {
			return new WP_Error( 'cgc_bad_file', __( 'The screenshot could not be saved.', 'cgc' ) );
		}
		return (int) $attachment_id;
	}
}
