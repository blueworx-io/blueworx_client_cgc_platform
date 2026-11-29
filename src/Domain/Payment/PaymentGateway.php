<?php
/**
 * Payment gateway interface.
 *
 * @package CGC\Championship
 */

declare(strict_types=1);

namespace CGC\Championship\Domain\Payment;

// The method names are fixed by BUILD_BRIEF section 4 (createCheckout, refund, handleWebhook).
// phpcs:disable WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid

/**
 * The interface a real payment provider (Stripe and so on) must implement. The demo uses MockGateway.
 * Business code never talks to a provider directly: PaymentService calls this and saves the outcome.
 */
interface PaymentGateway {

	/**
	 * Takes the team's entry fee.
	 *
	 * @param int    $team_id      Team being charged.
	 * @param int    $amount_pence Amount in pence.
	 * @param string $currency     Three-letter currency code.
	 */
	public function createCheckout( int $team_id, int $amount_pence, string $currency ): GatewayResult;

	/**
	 * Gives money back.
	 *
	 * @param string $provider_ref Reference returned by createCheckout.
	 * @param int    $amount_pence Amount to refund in pence.
	 * @param string $reason       Why. Kept in the audit log by the caller.
	 */
	public function refund( string $provider_ref, int $amount_pence, string $reason ): GatewayResult;

	/**
	 * Reads a notification the provider sent to the site.
	 *
	 * @param string               $raw_body Raw request body, exactly as received.
	 * @param array<string,string> $headers  Request headers.
	 */
	public function handleWebhook( string $raw_body, array $headers ): GatewayResult;
}
