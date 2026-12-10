<?php
/**
 * Personal data exporter and eraser.
 *
 * @package CGC\Championship
 */

declare(strict_types=1);

namespace CGC\Championship\Infrastructure;

use CGC\Championship\Clock;

/**
 * WordPress's Tools > Export / Erase Personal Data hooks (BUILD_BRIEF section 5, GDPR).
 *
 * The exporter lists what the plugin holds about a person, including what is shared with opponents (CGC's terms
 * 2.1). The eraser anonymises, it does not delete: the player becomes "Deleted player #<id>", their contact details,
 * date of birth, handicap evidence and messages go, and every team, match, result and bracket stays, so a bracket
 * still draws. The WordPress account itself is left for the administrator to delete.
 */
final class Privacy {

	/**
	 * Hooks the exporter and eraser.
	 */
	public static function register(): void {
		add_filter( 'wp_privacy_personal_data_exporters', array( self::class, 'exporters' ) );
		add_filter( 'wp_privacy_personal_data_erasers', array( self::class, 'erasers' ) );
	}

	/**
	 * Adds the exporter.
	 *
	 * @param array<string, mixed> $exporters Exporters.
	 * @return array<string, mixed>
	 */
	public static function exporters( array $exporters ): array {
		$exporters['cgc-championship'] = array(
			'exporter_friendly_name' => __( 'CGC Championship', 'cgc' ),
			'callback'               => array( self::class, 'export' ),
		);
		return $exporters;
	}

	/**
	 * Adds the eraser.
	 *
	 * @param array<string, mixed> $erasers Erasers.
	 * @return array<string, mixed>
	 */
	public static function erasers( array $erasers ): array {
		$erasers['cgc-championship'] = array(
			'eraser_friendly_name' => __( 'CGC Championship', 'cgc' ),
			'callback'             => array( self::class, 'erase' ),
		);
		return $erasers;
	}

	/**
	 * The player and WordPress user for an email address.
	 *
	 * @param string $email Email address.
	 * @return array{user_id: int, player: array<string, mixed>|null}
	 */
	private static function person( string $email ): array {
		$user    = get_user_by( 'email', $email );
		$user_id = $user instanceof \WP_User ? (int) $user->ID : 0;
		return array(
			'user_id' => $user_id,
			'player'  => $user_id > 0 ? PlayerRepository::get_by_user( $user_id ) : null,
		);
	}

	/**
	 * Exports what the plugin holds about a person.
	 *
	 * @param string $email Email address.
	 * @param int    $page  Page (everything is returned on page 1).
	 * @return array{data: list<array<string, mixed>>, done: bool}
	 */
	public static function export( string $email, int $page = 1 ): array {
		global $wpdb;

		$person = self::person( $email );
		$player = $person['player'];
		if ( $page > 1 || null === $player ) {
			return array(
				'data' => array(),
				'done' => true,
			);
		}
		$id   = (int) $player['id'];
		$data = array();
		$item = static function ( array $pairs ): array {
			$out = array();
			foreach ( $pairs as $name => $value ) {
				$out[] = array(
					'name'  => (string) $name,
					'value' => (string) $value,
				);
			}
			return $out;
		};

		$data[] = array(
			'group_id'    => 'cgc-player',
			'group_label' => __( 'CGC player profile', 'cgc' ),
			'item_id'     => 'cgc-player-' . $id,
			'data'        => $item(
				array(
					__( 'Name', 'cgc' )                => $player['display_name'],
					__( 'Gender', 'cgc' )              => $player['gender'],
					__( 'Date of birth', 'cgc' )       => $player['dob'],
					__( 'Phone', 'cgc' )               => $player['phone'],
					__( 'Home club', 'cgc' )           => $player['home_club_name'],
					__( 'Governing body', 'cgc' )      => $player['governing_body'],
					__( 'WHS ID', 'cgc' )              => $player['whs_id'],
					__( 'Handicap index', 'cgc' )      => $player['handicap_index'],
					__( 'Rounds in 12 months', 'cgc' ) => $player['rounds_12m'],
					__( 'Handicap status', 'cgc' )     => $player['verification_status'],
				)
			),
		);

		$teams = (array) $wpdb->get_results( $wpdb->prepare( 'SELECT t.id, t.name, t.status, m.role, m.invite_email FROM ' . Schema::table( 'team_members' ) . ' m JOIN ' . Schema::table( 'teams' ) . ' t ON t.id = m.team_id WHERE m.player_id = %d ORDER BY t.id ASC', $id ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		foreach ( $teams as $team ) {
			$data[] = array(
				'group_id'    => 'cgc-teams',
				'group_label' => __( 'CGC teams', 'cgc' ),
				'item_id'     => 'cgc-team-' . $team['id'],
				'data'        => $item(
					array(
						__( 'Team', 'cgc' )   => $team['name'],
						__( 'Role', 'cgc' )   => $team['role'],
						__( 'Status', 'cgc' ) => $team['status'],
					)
				),
			);
		}

		$payments = (array) $wpdb->get_results( $wpdb->prepare( 'SELECT id, amount_pence, currency, status, provider_ref, created_at FROM ' . Schema::table( 'payments' ) . ' WHERE player_id = %d ORDER BY id ASC', $id ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		foreach ( $payments as $payment ) {
			$data[] = array(
				'group_id'    => 'cgc-payments',
				'group_label' => __( 'CGC entry payments', 'cgc' ),
				'item_id'     => 'cgc-payment-' . $payment['id'],
				'data'        => $item(
					array(
						__( 'Amount', 'cgc' )    => number_format( (int) $payment['amount_pence'] / 100, 2 ) . ' ' . $payment['currency'],
						__( 'Status', 'cgc' )    => $payment['status'],
						__( 'Reference', 'cgc' ) => $payment['provider_ref'],
						__( 'Date', 'cgc' )      => $payment['created_at'],
					)
				),
			);
		}

		$claims = (array) $wpdb->get_results( $wpdb->prepare( 'SELECT id, claimed_index, claimed_rounds, status, notes FROM ' . Schema::table( 'handicap_verifications' ) . ' WHERE player_id = %d ORDER BY id ASC', $id ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		foreach ( $claims as $claim ) {
			$data[] = array(
				'group_id'    => 'cgc-handicaps',
				'group_label' => __( 'CGC handicap checks', 'cgc' ),
				'item_id'     => 'cgc-handicap-' . $claim['id'],
				'data'        => $item(
					array(
						__( 'Index you gave', 'cgc' )  => $claim['claimed_index'],
						__( 'Rounds you gave', 'cgc' ) => $claim['claimed_rounds'],
						__( 'Decision', 'cgc' )        => $claim['status'],
						__( 'Notes', 'cgc' )           => $claim['notes'],
					)
				),
			);
		}

		$messages = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . Schema::table( 'messages' ) . ' WHERE user_id = %d', $person['user_id'] ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		$notices  = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . Schema::table( 'notifications' ) . ' WHERE user_id = %d', $person['user_id'] ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		$data[]   = array(
			'group_id'    => 'cgc-activity',
			'group_label' => __( 'CGC activity', 'cgc' ),
			'item_id'     => 'cgc-activity-' . $id,
			'data'        => $item(
				array(
					__( 'Match chat messages', 'cgc' )   => $messages,
					__( 'Notifications', 'cgc' )         => $notices,
					__( 'Shared with opponents', 'cgc' ) => __( 'Your name and phone number are shown to the teams you are drawn against, so you can arrange your match (CGC terms 2.1).', 'cgc' ),
				)
			),
		);
		return array(
			'data' => $data,
			'done' => true,
		);
	}

	/**
	 * Anonymises a person's data. Brackets, results and team names are kept.
	 *
	 * @param string $email Email address.
	 * @param int    $page  Page (everything is done on page 1).
	 * @return array{items_removed: bool, items_retained: bool, messages: list<string>, done: bool}
	 */
	public static function erase( string $email, int $page = 1 ): array {
		global $wpdb;

		unset( $page );
		$out    = array(
			'items_removed'  => false,
			'items_retained' => false,
			'messages'       => array(),
			'done'           => true,
		);
		$person = self::person( $email );
		$player = $person['player'];
		$mail   = $wpdb->prepare( '%s', $email ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared

		// Emails the plugin kept for this address (the demo outbox), and invites sent to it.
		$logged = $wpdb->query( 'DELETE FROM ' . Schema::table( 'email_log' ) . ' WHERE to_email = ' . $mail ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		$wpdb->query( 'UPDATE ' . Schema::table( 'team_members' ) . ' SET invite_email = NULL, invite_token_hash = NULL WHERE invite_email = ' . $mail ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		$out['items_removed'] = is_int( $logged ) && $logged > 0;
		if ( null === $player ) {
			return $out;
		}

		$id      = (int) $player['id'];
		$user_id = $person['user_id'];
		$now     = Clock::mysql();
		$wpdb->update(
			Schema::table( 'players' ),
			array(
				'display_name'   => sprintf( 'Deleted player #%d', $id ),
				'dob'            => null,
				'phone'          => '',
				'home_club_name' => null,
				'whs_id'         => null,
				'updated_at'     => $now,
			),
			array( 'id' => $id )
		);
		// Handicap evidence: the screenshot and the notes go. The decision and the index stay, because results rest on them.
		$claims = (array) $wpdb->get_results( $wpdb->prepare( 'SELECT id, evidence_attachment_id FROM ' . Schema::table( 'handicap_verifications' ) . ' WHERE player_id = %d', $id ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		foreach ( $claims as $claim ) {
			if ( ! empty( $claim['evidence_attachment_id'] ) ) {
				wp_delete_attachment( (int) $claim['evidence_attachment_id'], true );
			}
		}
		$wpdb->query( $wpdb->prepare( 'UPDATE ' . Schema::table( 'handicap_verifications' ) . ' SET evidence_attachment_id = NULL, notes = NULL WHERE player_id = %d', $id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		if ( $user_id > 0 ) {
			$wpdb->query( $wpdb->prepare( 'UPDATE ' . Schema::table( 'messages' ) . " SET body = '[removed]' WHERE user_id = %d", $user_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
			$wpdb->query( $wpdb->prepare( 'DELETE FROM ' . Schema::table( 'notifications' ) . ' WHERE user_id = %d', $user_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
			$wpdb->query( $wpdb->prepare( 'DELETE FROM ' . Schema::table( 'magic_tokens' ) . ' WHERE user_id = %d', $user_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		}
		$out['items_removed']  = true;
		$out['items_retained'] = true;
		$out['messages'][]     = __( 'The player is now "Deleted player" and their contact details, date of birth, handicap evidence and messages are removed. Their team, matches and results are kept so brackets stay complete. The WordPress account is not deleted here.', 'cgc' );
		AuditLogger::log( 'privacy.erase', 'player', $id, __( 'Personal data erased on request (anonymised).', 'cgc' ), null, array( 'display_name' => sprintf( 'Deleted player #%d', $id ) ) );
		return $out;
	}
}
