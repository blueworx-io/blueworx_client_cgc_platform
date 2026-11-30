<?php
/**
 * Result of a payment gateway call.
 *
 * @package CGC\Championship
 */

declare(strict_types=1);

namespace CGC\Championship\Domain\Payment;

/**
 * What a gateway tells the plugin: the outcome, the provider's reference and a message for logs.
 */
final class GatewayResult {

	public const PAID     = 'paid';
	public const PENDING  = 'pending';
	public const REFUNDED = 'refunded';
	public const FAILED   = 'failed';

	/**
	 * Builds a result.
	 *
	 * @param string $status       One of the status constants.
	 * @param string $provider_ref The provider's reference, such as "demo_pi_ab12cd34".
	 * @param string $message      Plain-words detail for logs.
	 */
	public function __construct(
		public readonly string $status,
		public readonly string $provider_ref = '',
		public readonly string $message = ''
	) {}

	/**
	 * Whether the call did what was asked (paid, or refunded).
	 */
	public function succeeded(): bool {
		return self::PAID === $this->status || self::REFUNDED === $this->status;
	}
}
