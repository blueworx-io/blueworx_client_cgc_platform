<?php
/**
 * REST route for the Wedge webhook.
 *
 * @package CGC\Championship
 */

declare(strict_types=1);

namespace CGC\Championship\Http;

use CGC\Championship\Infrastructure\WedgeService;
use WP_REST_Controller;
use WP_REST_Request;
use WP_REST_Response;

/**
 * POST /wp-json/cgc/v1/wedge/webhook. The route is public because Wedge is not a WordPress user; instead every
 * request must carry a valid HMAC signature and a fresh timestamp, which WedgeService checks before it reads
 * anything else. The raw body is read untouched, because the signature covers its exact bytes.
 */
final class WedgeController extends WP_REST_Controller {

	/**
	 * Sets the route namespace and base.
	 */
	public function __construct() {
		$this->namespace = 'cgc/v1';
		$this->rest_base = 'wedge';
	}

	/**
	 * Hooks the route.
	 */
	public static function register(): void {
		add_action(
			'rest_api_init',
			static function (): void {
				( new self() )->register_routes();
			}
		);
	}

	/**
	 * Registers POST /cgc/v1/wedge/webhook.
	 */
	public function register_routes(): void {
		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/webhook',
			array(
				array(
					'methods'             => 'POST',
					'callback'            => array( $this, 'receive' ),
					// Public on purpose: the signature check in WedgeService is the access control.
					'permission_callback' => '__return_true',
				),
			)
		);
	}

	/**
	 * Receives one event.
	 *
	 * @param WP_REST_Request $request Request.
	 */
	public function receive( $request ): WP_REST_Response {
		$result   = WedgeService::handle(
			(string) $request->get_body(),
			(string) $request->get_header( 'x_cgc_timestamp' ),
			(string) $request->get_header( 'x_cgc_signature' )
		);
		$response = new WP_REST_Response( $result['body'], $result['status'] );
		$response->header( 'Cache-Control', 'no-store' );
		return $response;
	}
}
