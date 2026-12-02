<?php
/**
 * Match chat: one thread per match, flagging and moderation.
 *
 * @package CGC\Championship
 */

declare(strict_types=1);

namespace CGC\Championship\Infrastructure;

use CGC\Championship\Clock;
use WP_Error;

// Table names come from Schema::table(), never from input.
// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared

/**
 * BUILD_BRIEF section 5, match chat. The two teams (captain, second player and reserves) and the admins who can
 * moderate chat read and write in the match's thread. Message bodies are plain text (wp_kses with nothing allowed).
 * A member flags a message; an admin hides, restores or dismisses it, and each decision is audited.
 */
final class ChatService {

	public const MAX_LENGTH = 1000;

	/**
	 * Whether a user may read and write in a match's chat: on either team, or an admin who moderates chat.
	 *
	 * @param array<string, mixed> $fixture     Match row.
	 * @param int                  $user_id   User.
	 * @param int                  $tenant_id Tenant.
	 */
	public static function can_use( array $fixture, int $user_id, int $tenant_id = 1 ): bool {
		// A fixture that is still a draft is not public: nobody chats there yet.
		if ( 'draft' === (string) ( $fixture['status'] ?? '' ) ) {
			return false;
		}
		if ( $user_id > 0 && user_can( $user_id, 'cgc_moderate_chat' ) ) {
			return true;
		}
		return empty( $fixture['team_a_id'] ) || empty( $fixture['team_b_id'] ) ? false : MatchRepository::team_of_user( $fixture, $user_id, false, $tenant_id ) > 0;
	}

	/**
	 * Posts a message.
	 *
	 * @param int    $match_id  Match.
	 * @param int    $user_id   Author.
	 * @param string $body      Text.
	 * @param int    $tenant_id Tenant.
	 * @return int|WP_Error Message id.
	 */
	public static function post( int $match_id, int $user_id, string $body, int $tenant_id = 1 ): int|WP_Error {
		// Under the lock the draw uses: a swap either finishes first (and the old teams are refused) or sees this message and closes its thread.
		return MatchTransaction::run(
			$tenant_id,
			function () use ( $match_id, $user_id, $body, $tenant_id ): int|WP_Error {
				return self::post_locked( $match_id, $user_id, $body, $tenant_id );
			}
		);
	}

	/**
	 * Saves a message. Runs inside a MatchTransaction.
	 *
	 * @param int    $match_id  Match.
	 * @param int    $user_id   Author.
	 * @param string $body      Text.
	 * @param int    $tenant_id Tenant.
	 * @return int|WP_Error Message id.
	 */
	private static function post_locked( int $match_id, int $user_id, string $body, int $tenant_id ): int|WP_Error {
		global $wpdb;

		$fixture = MatchRepository::get( $match_id, $tenant_id );
		if ( null === $fixture || ! self::can_use( $fixture, $user_id, $tenant_id ) ) {
			return new WP_Error( 'cgc_chat_forbidden', __( 'Only the two teams and the organisers can use this chat.', 'cgc' ) );
		}
		$body = trim( wp_specialchars_decode( wp_kses( $body, array() ), ENT_QUOTES ) );
		if ( '' === $body ) {
			return new WP_Error( 'cgc_chat_empty', __( 'Write a message first.', 'cgc' ) );
		}
		$body   = mb_substr( $body, 0, self::MAX_LENGTH );
		$thread = self::thread( $match_id, $tenant_id, true, true );
		if ( $thread <= 0 ) {
			return MatchTransaction::db_error();
		}
		// A draw swap between the check above and the thread lookup would give the thread of the new teams to a player of the old ones.
		if ( ! self::same_teams( $fixture, $match_id, $user_id, $tenant_id, $thread ) ) {
			return new WP_Error( 'cgc_chat_forbidden', __( 'Only the two teams and the organisers can use this chat.', 'cgc' ) );
		}
		$ok = $wpdb->insert(
			Schema::table( 'messages' ),
			MatchRepository::base_row( $tenant_id ) + array(
				'thread_id' => $thread,
				'user_id'   => $user_id,
				'body'      => $body,
			)
		);
		if ( false === $ok ) {
			return MatchTransaction::db_error();
		}
		$id = (int) $wpdb->insert_id;
		self::touch( $thread, $user_id, $tenant_id );
		return $id;
	}

	/**
	 * Messages of a match, oldest first. A hidden message shows no text to anyone but a moderator.
	 *
	 * @param int $match_id  Match.
	 * @param int $user_id   Reader.
	 * @param int $after_id  Only messages after this id (for polling).
	 * @param int $tenant_id Tenant.
	 * @return list<array{id: int, user_id: int, author: string, body: string, flagged: bool, hidden: bool, created_at: string, mine: bool}>|WP_Error
	 */
	public static function messages( int $match_id, int $user_id, int $after_id = 0, int $tenant_id = 1 ): array|WP_Error {
		global $wpdb;

		$fixture = MatchRepository::get( $match_id, $tenant_id );
		if ( null === $fixture || ! self::can_use( $fixture, $user_id, $tenant_id ) ) {
			return new WP_Error( 'cgc_chat_forbidden', __( 'Only the two teams and the organisers can use this chat.', 'cgc' ) );
		}
		$thread = self::thread( $match_id, $tenant_id, false );
		if ( $thread <= 0 ) {
			return array();
		}
		$table = Schema::table( 'messages' );
		// Without a starting point: the newest 200 messages, oldest first, so a long chat still shows what was said last.
		$rows = $wpdb->get_results(
			$wpdb->prepare( "SELECT * FROM (SELECT * FROM {$table} WHERE thread_id = %d AND tenant_id = %d AND id > %d ORDER BY id DESC LIMIT 200) newest ORDER BY id ASC", $thread, $tenant_id, $after_id ),
			ARRAY_A
		);
		if ( ! self::same_teams( $fixture, $match_id, $user_id, $tenant_id, $thread ) ) {
			return new WP_Error( 'cgc_chat_forbidden', __( 'Only the two teams and the organisers can use this chat.', 'cgc' ) );
		}
		return self::present( is_array( $rows ) ? $rows : array(), $user_id, user_can( $user_id, 'cgc_moderate_chat' ), $tenant_id );
	}

	/**
	 * Whether the match still has the same two teams and the user may still use its chat.
	 *
	 * @param array<string, mixed> $before    The match as first read.
	 * @param int                  $match_id  Match.
	 * @param int                  $user_id   User.
	 * @param int                  $tenant_id Tenant.
	 * @param int                  $thread    The thread that was read. It must still be the match's current thread: a swap and a swap back leave the same teams but archive it.
	 */
	private static function same_teams( array $before, int $match_id, int $user_id, int $tenant_id, int $thread ): bool {
		$now = MatchRepository::get( $match_id, $tenant_id );
		return null !== $now
			&& self::thread( $match_id, $tenant_id, false ) === $thread
			&& (int) $now['team_a_id'] === (int) $before['team_a_id']
			&& (int) $now['team_b_id'] === (int) $before['team_b_id']
			&& self::can_use( $now, $user_id, $tenant_id );
	}

	/**
	 * Flags a message for the organisers.
	 *
	 * @param int $message_id Message.
	 * @param int $user_id    User flagging it.
	 * @param int $tenant_id  Tenant.
	 * @return bool|WP_Error
	 */
	public static function flag( int $message_id, int $user_id, int $tenant_id = 1 ): bool|WP_Error {
		global $wpdb;

		$message = self::message( $message_id, $tenant_id );
		$fixture = null === $message ? null : self::match_of_thread( (int) $message['thread_id'], $tenant_id );
		if ( null === $fixture || ! self::can_use( $fixture, $user_id, $tenant_id ) ) {
			return new WP_Error( 'cgc_chat_forbidden', __( 'Only the two teams and the organisers can use this chat.', 'cgc' ) );
		}
		if ( (int) $message['flagged'] > 0 ) {
			return true;
		}
		$ok = $wpdb->update(
			Schema::table( 'messages' ),
			array(
				'flagged'    => 1,
				'flagged_by' => $user_id,
				'updated_at' => Clock::mysql(),
			),
			array(
				'id'        => $message_id,
				'tenant_id' => $tenant_id,
			)
		);
		if ( false === $ok ) {
			return MatchTransaction::db_error();
		}
		AuditLogger::log( 'chat.flag', 'message', $message_id, 'Message flagged in the chat of match ' . (string) $fixture['code'] . '.', null, array( 'flagged_by' => $user_id ), $tenant_id );
		return true;
	}

	/**
	 * Messages waiting for moderation (flagged and not yet decided), and recently hidden ones.
	 *
	 * @param int $tenant_id Tenant.
	 * @return list<array<string, mixed>> Message rows with match_code, match_id and author.
	 */
	public static function flagged( int $tenant_id = 1 ): array {
		global $wpdb;

		$table = Schema::table( 'messages' );
		$rows  = $wpdb->get_results(
			$wpdb->prepare( "SELECT * FROM {$table} WHERE tenant_id = %d AND ( flagged = 1 OR hidden = 1 ) ORDER BY id DESC LIMIT 100", $tenant_id ),
			ARRAY_A
		);
		$out   = array();
		foreach ( self::present( is_array( $rows ) ? $rows : array(), get_current_user_id(), true, $tenant_id ) as $i => $shown ) {
			$row                 = $rows[ $i ];
			$fixture             = self::match_of_thread( (int) $row['thread_id'], $tenant_id );
			$shown['match_id']   = null === $fixture ? 0 : (int) $fixture['id'];
			$shown['match_code'] = null === $fixture ? '' : (string) $fixture['code'];
			$out[]               = $shown;
		}
		return $out;
	}

	/**
	 * An organiser decides on a flagged message: hide it, put it back, or clear the flag.
	 *
	 * @param int    $message_id Message.
	 * @param string $action     hide, restore or dismiss.
	 * @param string $reason     Why. Required.
	 * @param int    $tenant_id  Tenant.
	 * @return bool|WP_Error
	 */
	public static function moderate( int $message_id, string $action, string $reason, int $tenant_id = 1 ): bool|WP_Error {
		global $wpdb;

		if ( ! current_user_can( 'cgc_moderate_chat' ) ) {
			return new WP_Error( 'cgc_forbidden', __( 'You cannot moderate chat.', 'cgc' ) );
		}
		$reason  = sanitize_text_field( $reason );
		$message = self::message( $message_id, $tenant_id );
		if ( null === $message || ! in_array( $action, array( 'hide', 'restore', 'dismiss' ), true ) || '' === $reason ) {
			return new WP_Error( 'cgc_bad_moderation', __( 'Choose what to do and give a reason.', 'cgc' ) );
		}
		$change = array(
			'hide'    => array(
				'hidden'  => 1,
				'flagged' => 0,
			),
			'restore' => array(
				'hidden'  => 0,
				'flagged' => 0,
			),
			'dismiss' => array( 'flagged' => 0 ),
		)[ $action ];
		$ok     = $wpdb->update(
			Schema::table( 'messages' ),
			$change + array(
				'moderated_by' => get_current_user_id(),
				'moderated_at' => Clock::mysql(),
				'updated_at'   => Clock::mysql(),
			),
			array(
				'id'        => $message_id,
				'tenant_id' => $tenant_id,
			)
		);
		if ( false === $ok ) {
			return MatchTransaction::db_error();
		}
		$logged = AuditLogger::log(
			'chat.' . $action,
			'message',
			$message_id,
			$reason,
			array(
				'hidden'  => (int) $message['hidden'],
				'flagged' => (int) $message['flagged'],
			),
			$change,
			$tenant_id
		);
		return false === $logged ? MatchTransaction::db_error() : true;
	}

	/**
	 * The thread of a match; made on first use.
	 *
	 * @param int  $match_id  Match.
	 * @param int  $tenant_id Tenant.
	 * @param bool $create    Make it when missing.
	 * @param bool $held      The caller already holds the lock the draw uses (so no second lock is taken).
	 * @return int Thread id, 0 when there is none.
	 */
	public static function thread( int $match_id, int $tenant_id = 1, bool $create = true, bool $held = false ): int {
		global $wpdb;

		$table = Schema::table( 'threads' );
		$find  = static fn(): int => (int) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$table} WHERE context_type = 'match' AND context_id = %d AND tenant_id = %d ORDER BY id ASC LIMIT 1", $match_id, $tenant_id ) );
		$id    = $find();
		if ( $id > 0 || ! $create ) {
			return $id;
		}
		$lock = 'cgc_thread_' . $tenant_id . '_' . $match_id;
		if ( ! $held && ! Db::lock( $lock ) ) {
			return 0;
		}
		try {
			$id = $find();
			if ( $id <= 0 && false !== $wpdb->insert(
				$table,
				MatchRepository::base_row( $tenant_id ) + array(
					'context_type' => 'match',
					'context_id'   => $match_id,
				)
			) ) {
				$id = (int) $wpdb->insert_id;
			}
		} finally {
			if ( ! $held ) {
				Db::unlock( $lock );
			}
		}
		return $id;
	}

	/**
	 * Turns message rows into what a screen shows.
	 *
	 * @param list<array<string, mixed>> $rows      Message rows.
	 * @param int                        $viewer    User looking.
	 * @param bool                       $moderator Whether the viewer moderates chat.
	 * @param int                        $tenant_id Tenant.
	 * @return list<array{id: int, user_id: int, author: string, body: string, flagged: bool, hidden: bool, created_at: string, mine: bool}>
	 */
	private static function present( array $rows, int $viewer, bool $moderator, int $tenant_id ): array {
		$out   = array();
		$names = array();
		foreach ( $rows as $row ) {
			$uid = (int) $row['user_id'];
			if ( ! isset( $names[ $uid ] ) ) {
				$player        = PlayerRepository::get_by_user( $uid, $tenant_id );
				$names[ $uid ] = null !== $player ? (string) $player['display_name'] : __( 'Organiser', 'cgc' );
			}
			$hidden = (int) $row['hidden'] > 0;
			$out[]  = array(
				'id'         => (int) $row['id'],
				'user_id'    => $uid,
				'author'     => $names[ $uid ],
				'body'       => $hidden && ! $moderator ? __( 'This message was removed by an organiser.', 'cgc' ) : (string) $row['body'],
				'flagged'    => (int) $row['flagged'] > 0,
				'hidden'     => $hidden,
				'created_at' => (string) $row['created_at'],
				'mine'       => $uid === $viewer,
			);
		}
		return $out;
	}

	/**
	 * One message row.
	 *
	 * @param int $id        Message.
	 * @param int $tenant_id Tenant.
	 * @return array<string, mixed>|null
	 */
	private static function message( int $id, int $tenant_id ): ?array {
		global $wpdb;

		$table = Schema::table( 'messages' );
		$row   = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d AND tenant_id = %d", $id, $tenant_id ), ARRAY_A );
		return is_array( $row ) ? $row : null;
	}

	/**
	 * The match a thread belongs to.
	 *
	 * @param int $thread_id Thread.
	 * @param int $tenant_id Tenant.
	 * @return array<string, mixed>|null
	 */
	private static function match_of_thread( int $thread_id, int $tenant_id ): ?array {
		global $wpdb;

		$table   = Schema::table( 'threads' );
		$fixture = $wpdb->get_var( $wpdb->prepare( "SELECT context_id FROM {$table} WHERE id = %d AND context_type = 'match' AND tenant_id = %d", $thread_id, $tenant_id ) );
		return null === $fixture ? null : MatchRepository::get( (int) $fixture, $tenant_id );
	}

	/**
	 * Records that a user took part in a thread and read it now.
	 *
	 * @param int $thread_id Thread.
	 * @param int $user_id   User.
	 * @param int $tenant_id Tenant.
	 */
	private static function touch( int $thread_id, int $user_id, int $tenant_id ): void {
		global $wpdb;

		$table = Schema::table( 'thread_participants' );
		$now   = Clock::mysql();
		$id    = $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$table} WHERE thread_id = %d AND user_id = %d AND tenant_id = %d", $thread_id, $user_id, $tenant_id ) );
		if ( null === $id ) {
			$wpdb->insert(
				$table,
				MatchRepository::base_row( $tenant_id ) + array(
					'thread_id'    => $thread_id,
					'user_id'      => $user_id,
					'last_read_at' => $now,
				)
			);
			return;
		}
		$wpdb->update(
			$table,
			array(
				'last_read_at' => $now,
				'updated_at'   => $now,
			),
			array( 'id' => (int) $id )
		);
	}
}
