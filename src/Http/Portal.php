<?php
/**
 * Player portal wiring.
 *
 * @package CGC\Championship
 */

declare(strict_types=1);

namespace CGC\Championship\Http;

use CGC\Championship\Settings;
use WP_Post;

/**
 * Registers the player portal block and its page layout, finds the page that holds it, and keeps
 * one-time messages for the person who just submitted a form.
 *
 * The portal is a section block drawn on the server (blocks/player-portal). It sits on an ordinary
 * WordPress page, which the site's page lock protects like any other page. This plugin does not create
 * or lock pages itself.
 */
final class Portal {

	public const BLOCK = 'cgc/player-portal';

	/**
	 * Hooks everything the portal needs.
	 */
	public static function register(): void {
		add_action( 'init', array( self::class, 'register_block' ) );
		add_action( 'save_post_page', array( self::class, 'remember_page' ), 10, 2 );
		PortalActions::register();
	}

	/**
	 * Registers the block and the page layout that starts with it.
	 */
	public static function register_block(): void {
		$dir = dirname( CGC_PLUGIN_FILE ) . '/blocks/player-portal';
		if ( is_readable( $dir . '/block.json' ) ) {
			register_block_type( $dir );
		}
		if ( function_exists( 'register_block_pattern' ) ) {
			register_block_pattern(
				'cgc/player-portal-page',
				array(
					'title'      => __( 'Player portal page', 'cgc' ),
					'categories' => array( 'cgc' ),
					'postTypes'  => array( 'page' ),
					'content'    => '<!-- wp:cgc/player-portal /-->',
				)
			);
		}
	}

	/**
	 * Remembers which page holds the portal block, so emails can link to it.
	 *
	 * @param int     $post_id Page id.
	 * @param WP_Post $post    Page.
	 */
	public static function remember_page( int $post_id, WP_Post $post ): void {
		if ( wp_is_post_revision( $post_id ) || 'publish' !== $post->post_status ) {
			return;
		}
		if ( has_block( self::BLOCK, $post ) ) {
			Settings::set( 'portal_page_id', $post_id );
		} elseif ( (int) Settings::get( 'portal_page_id', 0 ) === $post_id ) {
			Settings::set( 'portal_page_id', 0 );
		}
	}

	/**
	 * Address of the portal page, with extra query arguments. Falls back to the home page.
	 *
	 * @param array<string, string> $args Query arguments to add.
	 */
	public static function url( array $args = array() ): string {
		$page_id = (int) Settings::get( 'portal_page_id', 0 );
		$base    = $page_id > 0 && 'publish' === get_post_status( $page_id ) ? (string) get_permalink( $page_id ) : home_url( '/' );
		return $args ? add_query_arg( $args, $base ) : $base;
	}

	/**
	 * Keeps a message for the next page view of one person (user id 0 is a visitor who is not signed in).
	 *
	 * @param string                $tone    success or error.
	 * @param string                $message Plain text.
	 * @param array<string, string> $extra  Extra values the view may show, such as an invite link.
	 * @return string Id to put in the redirect address.
	 */
	public static function flash( string $tone, string $message, array $extra = array() ): string {
		$id = bin2hex( random_bytes( 8 ) );
		set_transient(
			'cgc_flash_' . $id,
			array(
				'user'    => get_current_user_id(),
				'tone'    => 'success' === $tone ? 'success' : 'error',
				'message' => $message,
				'extra'   => $extra,
			),
			120
		);
		return $id;
	}

	/**
	 * Takes the message left for this person, once.
	 *
	 * @param string $id Id from the address.
	 * @return array{tone: string, message: string, extra: array<string, string>}|null
	 */
	public static function take_flash( string $id ): ?array {
		if ( 1 !== preg_match( '/^[a-f0-9]{16}$/', $id ) ) {
			return null;
		}
		$data = get_transient( 'cgc_flash_' . $id );
		if ( ! is_array( $data ) || (int) ( $data['user'] ?? -1 ) !== get_current_user_id() ) {
			return null;
		}
		delete_transient( 'cgc_flash_' . $id );
		return array(
			'tone'    => (string) $data['tone'],
			'message' => (string) $data['message'],
			'extra'   => is_array( $data['extra'] ) ? $data['extra'] : array(),
		);
	}
}
