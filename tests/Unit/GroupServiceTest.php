<?php
/**
 * Group service tests, against a scripted database.
 *
 * @package CGC\Championship
 */

declare(strict_types=1);

namespace CGC\Championship\Tests\Unit;

use CGC\Championship\Infrastructure\GroupService;
use CGC\Championship\Tests\Support\FakeWpdb;
use PHPUnit\Framework\TestCase;

/**
 * The guards of the group builder. The real build and move run in tests/e2e/draw-m3.spec.js.
 */
final class GroupServiceTest extends TestCase {

	/**
	 * Scripted database.
	 *
	 * @var FakeWpdb
	 */
	private FakeWpdb $db;

	protected function setUp(): void {
		$this->db        = new FakeWpdb();
		$GLOBALS['wpdb'] = $this->db; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		$this->db->all_innodb( array( 'groups', 'teams', 'matches', 'rounds', 'audit_log' ) )->when( '/GET_LOCK/', '1' );
	}

	public function test_a_failed_team_lookup_stops_the_rebuild_and_keeps_the_old_groups(): void {
		$this->db
			->when( '/SELECT id FROM wp_cgc_stages/', '2' )
			->when(
				'/FROM wp_cgc_groups WHERE stage_id/',
				array(
					array(
						'id'                => '9',
						'draw_published_at' => null,
					),
				)
			)
			->when( '/SELECT t\.id, l\.country, l\.city/', null, true );
		$result = GroupService::build( 1 );

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'cgc_db_error', $result->get_error_code() );
		$this->assertNotNull( $this->db->position( '/^ROLLBACK/' ) );
		$this->assertNull( $this->db->position( '/^COMMIT/' ) );
		$this->assertSame( array(), $this->db->inserts, 'No group and no audit entry were written.' );
	}

	public function test_a_team_cannot_be_moved_into_another_tournaments_group(): void {
		$this->db
			->when(
				'/FROM wp_cgc_teams WHERE id = 7 /',
				array(
					'id'            => '7',
					'name'          => 'Team',
					'group_id'      => null,
					'status'        => 'approved',
					'tournament_id' => '1',
				)
			)
			->when(
				'/FROM wp_cgc_groups WHERE id = 5 /',
				array(
					'id'                => '5',
					'stage_id'          => '30',
					'name'              => 'Other',
					'draw_published_at' => null,
				)
			)
			->when( '/SELECT tournament_id FROM wp_cgc_stages/', '2' );
		$result = GroupService::move_team( 7, 5 );

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'cgc_group_not_found', $result->get_error_code() );
		$this->assertSame( array(), $this->db->matching( '/^UPDATE/' ) );
		$this->assertSame( array(), $this->db->inserts );
	}
}
