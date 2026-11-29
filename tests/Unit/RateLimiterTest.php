<?php
/**
 * Rate limiter tests.
 *
 * @package CGC\Championship
 */

declare(strict_types=1);

namespace CGC\Championship\Tests\Unit;

use CGC\Championship\Infrastructure\RateLimiter;
use PHPUnit\Framework\TestCase;

/**
 * The limiter allows a set number of attempts per key and then refuses.
 */
final class RateLimiterTest extends TestCase {

	protected function setUp(): void {
		$GLOBALS['cgc_test_transients'] = array();
	}

	public function test_attempts_are_allowed_up_to_the_limit_then_refused(): void {
		$this->assertTrue( RateLimiter::allow( 'invite-user:5', 3, 60 ) );
		$this->assertTrue( RateLimiter::allow( 'invite-user:5', 3, 60 ) );
		$this->assertTrue( RateLimiter::allow( 'invite-user:5', 3, 60 ) );
		$this->assertFalse( RateLimiter::allow( 'invite-user:5', 3, 60 ) );
	}

	public function test_each_key_has_its_own_count(): void {
		$this->assertTrue( RateLimiter::allow( 'invite-user:5', 1, 60 ) );
		$this->assertFalse( RateLimiter::allow( 'invite-user:5', 1, 60 ) );
		$this->assertTrue( RateLimiter::allow( 'invite-user:6', 1, 60 ) );
	}
}
