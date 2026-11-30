<?php
/**
 * Mock payment gateway.
 *
 * @package CGC\Championship
 */

declare(strict_types=1);

namespace CGC\Championship\Infrastructure;

use CGC\Championship\Domain\Payment\GatewayResult;
use CGC\Championship\Domain\Payment\PaymentGateway;

/**
 * Demo gateway: "Pay (demo)" always works unless the failure switch is on. It has no keys, makes no
 * network calls and keeps no state of its own. PaymentService saves the outcome.
 */
final class MockGateway implements PaymentGateway {

	/**
	 * Creates the gateway.
	 *
	 * @param bool $simulate_failure Report every payment as failed.
	 */
	public function __construct( private readonly bool $simulate_failure = false ) {}

	/**
	 * Pretends to take the fee.
	 *
	 * @param int    $team_id      Team being charged.
	 * @param int    $amount_pence Amount in pence.
	 * @param string $currency     Currency code.
	 */
	public function createCheckout( int $team_id, int $amount_pence, string $currency ): GatewayResult {
		unset( $team_id, $currency );
		if ( $this->simulate_failure || $amount_pence <= 0 ) {
			return new GatewayResult( GatewayResult::FAILED, '', 'Demo payment failure switched on.' );
		}
		return new GatewayResult( GatewayResult::PAID, 'demo_pi_' . bin2hex( random_bytes( 8 ) ), 'Demo payment taken.' );
	}

	/**
	 * Pretends to give the money back.
	 *
	 * @param string $provider_ref Reference of the payment.
	 * @param int    $amount_pence Amount to refund.
	 * @param string $reason       Why.
	 */
	public function refund( string $provider_ref, int $amount_pence, string $reason ): GatewayResult {
		unset( $reason );
		if ( 0 !== strpos( $provider_ref, 'demo_pi_' ) || $amount_pence <= 0 ) {
			return new GatewayResult( GatewayResult::FAILED, $provider_ref, 'Not a demo payment.' );
		}
		return new GatewayResult( GatewayResult::REFUNDED, 'demo_re_' . bin2hex( random_bytes( 8 ) ), 'Demo refund made.' );
	}

	/**
	 * The demo has no provider, so there is nothing to read.
	 *
	 * @param string               $raw_body Raw request body.
	 * @param array<string,string> $headers  Request headers.
	 */
	public function handleWebhook( string $raw_body, array $headers ): GatewayResult {
		unset( $raw_body, $headers );
		return new GatewayResult( GatewayResult::FAILED, '', 'The mock gateway has no webhooks.' );
	}
}
