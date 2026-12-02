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

	/**
	 * Scripts a tournament whose South West 1 group is published, plus the lookups the group builder makes.
	 *
	 * @param list<array<string, mixed>> $teams Unassigned teams the builder finds.
	 */
	private function published_tournament( array $teams ): void {
		$regions = array();
		foreach ( array( 'South West', 'North West', 'Midlands', 'South East', 'Europe', 'Rest of World' ) as $i => $name ) {
			$regions[] = array(
				'id'   => (string) ( 40 + $i ),
				'name' => $name,
			);
		}
		$this->db
			->when( '/SELECT id FROM wp_cgc_stages/', '2' )
			->when(
				'/FROM wp_cgc_groups WHERE stage_id/',
				array(
					array(
						'id'                => '9',
						'name'              => 'South West 1',
						'draw_published_at' => '2027-04-01 10:00:00',
					),
				)
			)
			->when( '/SELECT id, name FROM wp_cgc_regions/', $regions )
			->when( '/SELECT t\.id, l\.country, l\.city/', $teams );
	}

	public function test_teams_not_in_a_group_can_form_a_new_group_after_a_draw_is_published(): void {
		$this->published_tournament(
			array(
				array(
					'id'      => '21',
					'country' => 'United Kingdom',
					'city'    => '',
				),
				array(
					'id'      => '22',
					'country' => 'United Kingdom',
					'city'    => '',
				),
			)
		);
		$result = GroupService::build_unassigned( 1 );

		$this->assertIsArray( $result );
		$this->assertSame( 1, $result['groups'] );
		$this->assertSame( 2, $result['teams'] );
		$this->assertSame( array(), $this->db->matching( '/^DELETE/' ), 'The published group and its fixtures are not touched.' );
		$groups = array_values( array_filter( $this->db->inserts, static fn( array $i ): bool => str_ends_with( $i[0], 'cgc_groups' ) ) );
		$this->assertCount( 1, $groups );
		$this->assertSame( 'South West 2', $groups[0][1]['name'], 'The name carries on after the existing South West 1.' );
		$moved = array_values( array_filter( $this->db->updates, static fn( array $u ): bool => 'wp_cgc_teams' === $u[0] ) );
		$this->assertSame( array( 21, 22 ), array_map( static fn( array $u ): int => $u[2]['id'], $moved ) );
		$audit = array_values( array_filter( $this->db->inserts, static fn( array $i ): bool => str_ends_with( $i[0], 'cgc_audit_log' ) ) );
		$this->assertSame( 'groups.build_unassigned', $audit[0][1]['action'] );
	}

	public function test_a_single_team_not_in_a_group_cannot_form_one(): void {
		$this->published_tournament(
			array(
				array(
					'id'      => '21',
					'country' => 'United Kingdom',
					'city'    => '',
				),
			)
		);
		$result = GroupService::build_unassigned( 1 );

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'cgc_nothing_to_group', $result->get_error_code() );
		$this->assertSame( array(), $this->db->inserts );
	}

	public function test_the_whole_build_is_still_refused_once_a_draw_is_published(): void {
		$this->published_tournament( array() );
		$result = GroupService::build( 1 );

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'cgc_groups_locked', $result->get_error_code() );
	}
}
