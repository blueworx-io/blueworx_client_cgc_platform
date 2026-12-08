<?php
/**
 * The notification bell and list in the player portal.
 *
 * @package CGC\Championship
 */

declare(strict_types=1);

namespace CGC\Championship\Http;

use CGC\Championship\Domain\Notification\NotificationTypes;
use CGC\Championship\Infrastructure\NotificationService;

/**
 * Draws the bell (with the number of unread notifications) and the list of the latest notifications, on the
 * server, and handles the two "mark as read" forms. Every handler checks a nonce and that the person is signed in;
 * a person can only mark their own notifications.
 */
final class PortalNotifications {

	private const ACTIONS = array( 'cgc_notification_read', 'cgc_notification_read_all' );

	private const LIST_SIZE = 20;

	/**
	 * Hooks the handlers.
	 */
	public static function register(): void {
		foreach ( self::ACTIONS as $action ) {
			add_action( 'admin_post_' . $action, array( self::class, 'dispatch' ) );
		}
	}

	/**
	 * The bell: a link to the list with the unread count.
	 *
	 * @param int $user_id Signed-in user.
	 */
	public static function bell( int $user_id ): void {
		$unread = NotificationService::unread_count( $user_id );
		$label  = sprintf(
			/* translators: %d: number of unread notifications. */
			_n( 'Notifications, %d unread', 'Notifications, %d unread', $unread, 'cgc' ),
			$unread
		);
		echo '<a class="cgc-portal__bell" href="' . esc_url( Portal::url( array( 'cgc_tab' => 'alerts' ) ) . '#cgc-notifications' ) . '" data-cgc-bell data-unread="' . esc_attr( (string) $unread ) . '" aria-label="' . esc_attr( $label ) . '">';
		echo '<svg class="cgc-portal__bell-icon" xmlns="http://www.w3.org/2000/svg" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M10.268 21a2 2 0 0 0 3.464 0"/><path d="M3.262 15.326A1 1 0 0 0 4 17h16a1 1 0 0 0 .74-1.673C19.41 13.956 18 12.499 18 8A6 6 0 0 0 6 8c0 4.499-1.411 5.956-2.738 7.326"/></svg>';
		if ( $unread > 0 ) {
			echo '<span class="cgc-portal__bell-count" data-cgc-bell-count>' . esc_html( (string) $unread ) . '</span>';
		}
		echo '</a>';
	}

	/**
	 * The list of the latest notifications.
	 *
	 * @param int $user_id Signed-in user.
	 * @param int $limit   How many to show (the Notifications tab shows more than the home tab).
	 */
	public static function list( int $user_id, int $limit = self::LIST_SIZE ): void {
		$rows   = NotificationService::for_user( $user_id, max( 1, $limit ) );
		$unread = NotificationService::unread_count( $user_id );
		echo '<div class="cgc-portal__card" id="cgc-notifications" data-cgc-notifications><h3>' . esc_html__( 'Notifications', 'cgc' ) . '</h3>';
		if ( array() === $rows ) {
			echo '<p class="cgc-portal__help" data-cgc-empty>' . esc_html__( 'Nothing yet. Match news and messages from the organisers appear here.', 'cgc' ) . '</p></div>';
			return;
		}
		if ( $unread > 0 ) {
			self::form_open( 'cgc_notification_read_all' );
			echo '<button type="submit" class="cgc-portal__button cgc-portal__button--secondary" data-cgc-read-all>' . esc_html__( 'Mark all as read', 'cgc' ) . '</button></form>';
		}
		echo '<ul class="cgc-portal__members cgc-portal__notifications">';
		foreach ( $rows as $row ) {
			$payload = json_decode( (string) $row['payload_json'], true );
			$payload = is_array( $payload ) ? $payload : array();
			$is_new  = empty( $row['read_at'] );
			$match   = (int) ( $payload['match_id'] ?? 0 );
			echo '<li class="cgc-portal__notification' . ( $is_new ? ' cgc-portal__notification--unread' : '' ) . '" data-cgc-notification="' . esc_attr( (string) $row['id'] ) . '" data-cgc-type="' . esc_attr( (string) $row['type'] ) . '" data-read="' . ( $is_new ? '0' : '1' ) . '">';
			echo '<strong>' . esc_html( (string) ( $payload['subject'] ?? NotificationTypes::label( (string) $row['type'] ) ) ) . '</strong>';
			if ( $is_new ) {
				echo ' <span class="cgc-portal__badge">' . esc_html__( 'New', 'cgc' ) . '</span>';
			}
			echo '<br><span class="cgc-portal__help">' . esc_html( (string) ( $payload['message'] ?? '' ) ) . '</span><br>';
			echo '<span class="cgc-portal__help">' . esc_html( NotificationTypes::label( (string) $row['type'] ) . ', ' . Admin::date( (string) $row['created_at'] ) ) . '</span>';
			if ( $match > 0 ) {
				echo ' <a href="' . esc_url( Portal::url( array( 'cgc_match' => (string) $match ) ) . '#cgc-match' ) . '">' . esc_html__( 'Open the match', 'cgc' ) . '</a>';
			}
			if ( $is_new ) {
				self::form_open( 'cgc_notification_read' );
				echo '<input type="hidden" name="notification_id" value="' . esc_attr( (string) $row['id'] ) . '"><button type="submit" class="cgc-portal__button cgc-portal__button--link" data-cgc-read>' . esc_html__( 'Mark as read', 'cgc' ) . '</button></form>';
			}
			echo '</li>';
		}
		echo '</ul></div>';
	}

	/**
	 * Runs the handler named by the current admin-post action.
	 */
	public static function dispatch(): void {
		$action = isset( $_POST['action'] ) ? sanitize_key( wp_unslash( (string) $_POST['action'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Checked next, once the action is known.
		if ( ! in_array( $action, self::ACTIONS, true ) ) {
			wp_die( esc_html__( 'Unknown action.', 'cgc' ), '', array( 'response' => 400 ) );
		}
		check_admin_referer( $action, '_cgc_nonce' );
		if ( ! is_user_logged_in() ) {
			self::finish( false, __( 'Sign in first.', 'cgc' ) );
		}
		$user = get_current_user_id();
		if ( 'cgc_notification_read_all' === $action ) {
			self::finish( NotificationService::mark_all_read( $user ), __( 'All notifications are marked as read.', 'cgc' ) );
		}
		$id = isset( $_POST['notification_id'] ) ? absint( $_POST['notification_id'] ) : 0;
		self::finish( $id > 0 && NotificationService::mark_read( $user, $id ), __( 'Marked as read.', 'cgc' ) );
	}

	/**
	 * Opening of a form that posts to one of these handlers.
	 *
	 * @param string $action Handler name.
	 */
	private static function form_open( string $action ): void {
		echo '<form method="post" class="cgc-portal__form" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="' . esc_attr( $action ) . '">';
		wp_nonce_field( $action, '_cgc_nonce', false );
	}

	/**
	 * Goes back to the list with a one-time message. Never returns.
	 *
	 * @param bool   $ok      Whether it worked.
	 * @param string $success Message on success.
	 */
	private static function finish( bool $ok, string $success ): never {
		$flash = $ok ? Portal::flash( 'success', $success ) : Portal::flash( 'error', __( 'That did not work. Try again.', 'cgc' ) );
		wp_safe_redirect( add_query_arg( 'cgc_f', $flash, Portal::url() ) . '#cgc-notifications' );
		exit;
	}
}
