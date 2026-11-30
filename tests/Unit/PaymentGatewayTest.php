<?php
/**
 * Mock payment gateway tests.
 *
 * @package CGC\Championship
 */

declare(strict_types=1);

namespace CGC\Championship\Tests\Unit;

use CGC\Championship\Domain\Payment\GatewayResult;
use CGC\Championship\Domain\Payment\Money;
use CGC\Championship\Domain\Payment\PaymentGateway;
use CGC\Championship\Infrastructure\MockGateway;
use PHPUnit\Framework\TestCase;

/**
 * The mock gateway fakes a payment with no keys and no network, behind the real interface.
 */
final class PaymentGatewayTest extends TestCase {

	public function test_the_mock_implements_the_gateway_interface(): void {
		$this->assertInstanceOf( PaymentGateway::class, new MockGateway() );
	}

	public function test_a_demo_payment_is_paid_with_a_fake_reference(): void {
		$result = ( new MockGateway() )->createCheckout( 7, 15000, 'GBP' );
		$this->assertSame( GatewayResult::PAID, $result->status );
		$this->assertMatchesRegularExpression( '/^demo_pi_[a-f0-9]{16}$/', $result->provider_ref );
		$this->assertTrue( $result->succeeded() );
	}

	public function test_each_payment_gets_its_own_reference(): void {
		$gateway = new MockGateway();
		$this->assertNotSame( $gateway->createCheckout( 1, 15000, 'GBP' )->provider_ref, $gateway->createCheckout( 1, 15000, 'GBP' )->provider_ref );
	}

	public function test_the_failure_switch_makes_a_payment_fail(): void {
		$result = ( new MockGateway( true ) )->createCheckout( 7, 15000, 'GBP' );
		$this->assertSame( GatewayResult::FAILED, $result->status );
		$this->assertFalse( $result->succeeded() );
		$this->assertSame( '', $result->provider_ref );
	}

	public function test_a_demo_payment_can_be_refunded_but_a_foreign_reference_cannot(): void {
		$gateway = new MockGateway();
		$paid    = $gateway->createCheckout( 7, 15000, 'GBP' );
		$this->assertSame( GatewayResult::REFUNDED, $gateway->refund( $paid->provider_ref, 15000, 'Region cancelled' )->status );
		$this->assertSame( GatewayResult::FAILED, $gateway->refund( 'pi_live_123', 15000, 'x' )->status );
	}

	public function test_money_shows_whole_pounds_without_decimals(): void {
		$this->assertSame( '£150', Money::format( 15000 ) );
		$this->assertSame( '£7.50', Money::format( 750 ) );
		$this->assertSame( '£0.05', Money::format( 5 ) );
	}
}
