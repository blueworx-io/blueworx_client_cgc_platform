<?php
/**
 * Tier badge tests.
 *
 * @package CGC\Championship
 */

declare(strict_types=1);

namespace CGC\Championship\Tests\Unit;

use CGC\Championship\Domain\Registration\TierBadge;
use PHPUnit\Framework\TestCase;

/**
 * Tier 1 is 12 or more rounds, Tier 2 is 3 to 11 (Rules 2.2 to 2.5).
 */
final class TierBadgeTest extends TestCase {

	public function test_rounds_map_to_tiers(): void {
		$this->assertNull( TierBadge::tier_for_rounds( 0 ) );
		$this->assertNull( TierBadge::tier_for_rounds( 2 ) );
		$this->assertSame( 2, TierBadge::tier_for_rounds( 3 ) );
		$this->assertSame( 2, TierBadge::tier_for_rounds( 11 ) );
		$this->assertSame( 1, TierBadge::tier_for_rounds( 12 ) );
		$this->assertSame( 1, TierBadge::tier_for_rounds( 80 ) );
		$this->assertNull( TierBadge::tier_for_rounds( -1 ) );
	}

	public function test_labels(): void {
		$this->assertSame( 'T1', TierBadge::label( 12 ) );
		$this->assertSame( 'T2', TierBadge::label( 5 ) );
		$this->assertSame( 'No tier', TierBadge::label( 1 ) );
	}

	public function test_thresholds_for_the_live_badge(): void {
		$this->assertSame( 12, TierBadge::min_rounds( 1 ) );
		$this->assertSame( 3, TierBadge::min_rounds( 2 ) );
	}
}
