<?php
/**
 * Admin scope tests: a region or tournament admin can only act inside what they look after.
 *
 * @package CGC\Championship
 */

declare(strict_types=1);

namespace CGC\Championship\Tests\Unit;

use CGC\Championship\Infrastructure\AdminScope;
use CGC\Championship\Tests\Support\FakeWpdb;
use PHPUnit\Framework\TestCase;

/**
 * The scope saved on an admin ("Region: South West", "This tournament") is enforced on the region-specific actions.
 */
final class AdminScopeTest extends TestCase {

	/**
	 * Scripted database.
	 *
	 * @var FakeWpdb
	 */
	private FakeWpdb $db;

	protected function setUp(): void {
		$this->db                      = new FakeWpdb();
		$GLOBALS['wpdb']               = $this->db; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		$GLOBALS['cgc_test_user_meta'] = array();
		$GLOBALS['cgc_test_user_caps'] = array();
		$GLOBALS['cgc_test_options']   = array();
		// Team 30 plays in region 4 of tournament 2; team 31 has no region yet. Group 50 is in region 4.
		$this->db
			->when(
				'/FROM wp_cgc_teams WHERE id = 30/',
				array(
					'tournament_id' => '2',
					'region_id'     => '4',
				)
			)
			->when(
				'/FROM wp_cgc_teams WHERE id = 31/',
				array(
					'tournament_id' => '2',
					'region_id'     => null,
				)
			)
			->when(
				'/FROM wp_cgc_groups g/',
				array(
					'tournament_id' => '2',
					'region_id'     => '4',
				)
			)
			->when(
				'/FROM wp_cgc_regions WHERE id = 6/',
				array(
					'tournament_id' => '2',
					'region_id'     => '6',
				)
			)
			->when( '/template_key/', '2' );
	}

	protected function tearDown(): void {
		$GLOBALS['cgc_test_user_meta'] = array();
		$GLOBALS['cgc_test_user_caps'] = array();
	}

	/**
	 * Gives user 9 a scope.
	 *
	 * @param string $scope Saved scope.
	 */
	private function scope( string $scope ): void {
		$GLOBALS['cgc_test_user_meta'][9] = array( 'cgc_scope' => $scope );
	}

	/**
	 * What map_meta_cap() asks for.
	 *
	 * @param string                 $cap  Meta capability.
	 * @param array<int, int|string> $args Its arguments, the plain capability last.
	 * @return list<string>
	 */
	private function caps( string $cap, array $args ): array {
		return AdminScope::map_meta_cap( array( $cap ), $cap, 9, $args );
	}

	public function test_what_each_scope_covers(): void {
		$this->assertTrue( AdminScope::covers( '', 2, 2, 4 ), 'No scope saved: the whole platform.' );
		$this->assertTrue( AdminScope::covers( 'platform', 2, 3, 0 ) );
		$this->assertTrue( AdminScope::covers( 'tournament:2', 2, 2, 4 ) );
		$this->assertTrue( AdminScope::covers( 'tournament:2', 2, 2, 0 ) );
		$this->assertFalse( AdminScope::covers( 'tournament:2', 2, 3, 0 ) );
		$this->assertTrue( AdminScope::covers( 'tournament', 2, 2, 0 ), 'The old "This tournament" means the default one.' );
		$this->assertFalse( AdminScope::covers( 'tournament', 2, 3, 0 ) );
		$this->assertTrue( AdminScope::covers( 'region:4', 2, 2, 4 ) );
		$this->assertFalse( AdminScope::covers( 'region:4', 2, 2, 6 ) );
		$this->assertFalse( AdminScope::covers( 'region:4', 2, 2, 0 ), 'A whole-tournament action is beyond a region admin.' );
		$this->assertFalse( AdminScope::covers( 'something else', 2, 2, 4 ), 'An unknown scope allows nothing.' );
	}

	public function test_a_region_admin_acts_on_teams_and_groups_of_their_region_only(): void {
		$this->scope( 'region:4' );
		$this->assertSame( array( 'cgc_manage_tournament' ), $this->caps( 'cgc_act_on_team', array( 30, 'cgc_manage_tournament' ) ) );
		$this->assertSame( array( 'do_not_allow' ), $this->caps( 'cgc_act_on_team', array( 31, 'cgc_manage_tournament' ) ) );
		$this->assertSame( array( 'cgc_manage_draw' ), $this->caps( 'cgc_act_on_group', array( 50, 'cgc_manage_draw' ) ) );
		$this->assertSame( array( 'do_not_allow' ), $this->caps( 'cgc_act_on_region', array( 6, 'cgc_manage_draw' ) ) );
		$this->assertSame( array( 'do_not_allow' ), $this->caps( 'cgc_act_on_tournament', array( 2, 'cgc_manage_draw' ) ) );
	}

	public function test_a_tournament_admin_acts_on_the_whole_tournament(): void {
		$this->scope( 'tournament:2' );
		$this->assertSame( array( 'cgc_manage_tournament' ), $this->caps( 'cgc_act_on_team', array( 31, 'cgc_manage_tournament' ) ) );
		$this->assertSame( array( 'cgc_manage_draw' ), $this->caps( 'cgc_act_on_region', array( 6, 'cgc_manage_draw' ) ) );
		$this->assertSame( array( 'cgc_manage_draw' ), $this->caps( 'cgc_act_on_tournament', array( 2, 'cgc_manage_draw' ) ) );
		$this->assertSame( array( 'do_not_allow' ), $this->caps( 'cgc_act_on_tournament', array( 3, 'cgc_manage_draw' ) ) );
	}

	public function test_a_platform_admin_is_never_limited_by_a_saved_scope(): void {
		$this->scope( 'region:4' );
		$GLOBALS['cgc_test_user_caps'][9] = array( 'cgc_manage_platform' => true );
		$this->assertSame( array( 'cgc_manage_tournament' ), $this->caps( 'cgc_act_on_team', array( 31, 'cgc_manage_tournament' ) ) );
	}

	public function test_a_missing_team_is_left_to_the_action_to_refuse(): void {
		$this->scope( 'region:4' );
		$this->assertSame( array( 'cgc_manage_tournament' ), $this->caps( 'cgc_act_on_team', array( 999, 'cgc_manage_tournament' ) ) );
	}

	public function test_other_capabilities_pass_through_untouched(): void {
		$this->scope( 'region:4' );
		$this->assertSame( array( 'edit_posts' ), AdminScope::map_meta_cap( array( 'edit_posts' ), 'edit_posts', 9, array() ) );
		$this->assertSame( array(), $this->db->log );
	}
}
