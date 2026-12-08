<?php
/**
 * Upgrade step tests, against a scripted database.
 *
 * @package CGC\Championship
 */

declare(strict_types=1);

namespace CGC\Championship\Tests\Unit;

use CGC\Championship\Infrastructure\Migrations;
use CGC\Championship\Tests\Support\FakeWpdb;
use PHPUnit\Framework\TestCase;

/**
 * The steps that run before dbDelta on a site upgraded from an earlier version.
 */
final class MigrationsTest extends TestCase {

	/**
	 * Scripted database.
	 *
	 * @var FakeWpdb
	 */
	private FakeWpdb $db;

	protected function setUp(): void {
		$this->db        = new FakeWpdb();
		$GLOBALS['wpdb'] = $this->db; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
	}

	/**
	 * A tenant 1, match 5, player 101 duplicate group.
	 *
	 * @param array<int, string> $ids Row ids, newest first.
	 */
	private function with_duplicates( array $ids ): void {
		$rows = array();
		foreach ( $ids as $id ) {
			$rows[] = array(
				'id'            => $id,
				'snapshot_json' => '{"strokes":' . $id . '}',
			);
		}
		$this->db->all_innodb()
			->when( '/SHOW TABLES/', 'wp_cgc_match_lineups' )
			->when(
				'/GROUP BY/',
				array(
					array(
						'tenant_id' => '1',
						'match_id'  => '5',
						'player_id' => '101',
					),
				)
			)
			->when( '/FOR UPDATE/', $rows );
	}

	public function test_a_myisam_table_is_converted_to_innodb(): void {
		$this->db->when(
			'/information_schema/',
			array(
				array(
					'name'   => 'wp_cgc_match_lineups',
					'engine' => 'MyISAM',
				),
				array(
					'name'   => 'wp_cgc_audit_log',
					'engine' => 'InnoDB',
				),
			)
		);
		$this->assertTrue( Migrations::convert_to_innodb() );
		$this->assertSame( array( 'ALTER TABLE `wp_cgc_match_lineups` ENGINE=InnoDB' ), $this->db->matching( '/^ALTER/' ) );
	}

	public function test_the_upgrade_fails_when_a_table_cannot_be_converted(): void {
		$this->db->when( '/^ALTER/', false, true )->when(
			'/information_schema/',
			array(
				array(
					'name'   => 'wp_cgc_match_lineups',
					'engine' => 'MyISAM',
				),
			)
		);
		$this->assertFalse( Migrations::convert_to_innodb() );
	}

	public function test_the_upgrade_fails_when_the_engines_cannot_be_read(): void {
		$this->db->when( '/information_schema/', null, true );
		$this->assertFalse( Migrations::convert_to_innodb() );
	}

	public function test_a_first_install_has_no_duplicates_to_fix(): void {
		$this->db->when( '/SHOW TABLES/', null );
		$this->assertTrue( Migrations::remove_duplicate_snapshots() );
		$this->assertSame( array(), $this->db->matching( '/DELETE|START TRANSACTION/' ) );
	}

	public function test_duplicate_snapshots_are_audited_then_removed_keeping_the_newest(): void {
		$this->with_duplicates( array( '9', '7', '4' ) );

		$this->assertTrue( Migrations::remove_duplicate_snapshots() );
		$deletes = $this->db->matching( '/^DELETE FROM/' );
		$this->assertCount( 2, $deletes );
		$this->assertStringContainsString( 'id = 7', $deletes[0] );
		$this->assertStringContainsString( 'id = 4', $deletes[1] );
		$this->assertCount( 2, $this->db->matching( '/^INSERT INTO wp_cgc_audit_log/' ), 'One audit row per removed row.' );
		$this->assertNotNull( $this->db->position( '/^COMMIT/' ) );
	}

	public function test_nothing_is_deleted_when_the_audit_row_cannot_be_written(): void {
		$this->db->when( '/^INSERT INTO wp_cgc_audit_log/', false, true );
		$this->with_duplicates( array( '9', '7' ) );

		$this->assertFalse( Migrations::remove_duplicate_snapshots() );
		$this->assertSame( array(), $this->db->matching( '/^DELETE FROM/' ) );
		$this->assertNotNull( $this->db->position( '/^ROLLBACK/' ) );
	}

	public function test_each_delete_only_works_when_its_audit_row_exists(): void {
		// If the connection dropped and WordPress retried the delete outside the transaction, the audit
		// row would be gone. The delete itself must then match nothing.
		$this->with_duplicates( array( '9', '7' ) );
		$this->assertTrue( Migrations::remove_duplicate_snapshots() );

		$delete = $this->db->matching( '/^DELETE FROM/' )[0];
		$this->assertStringContainsString( 'EXISTS', $delete );
		$this->assertStringContainsString( 'wp_cgc_audit_log', $delete );
		$this->assertStringContainsString( 'handicap.snapshot_duplicate_removed', $delete );
	}

	public function test_a_delete_that_removes_nothing_undoes_the_step(): void {
		$this->db->when( '/^DELETE FROM/', 0 );
		$this->with_duplicates( array( '9', '7' ) );

		$this->assertFalse( Migrations::remove_duplicate_snapshots() );
		$this->assertNotNull( $this->db->position( '/^ROLLBACK/' ) );
		$this->assertNull( $this->db->position( '/^COMMIT/' ) );
	}

	public function test_nothing_is_deleted_after_the_connection_changes(): void {
		$this->with_duplicates( array( '9', '7' ) );
		$this->db->connection_ids( array( '10', '10', '11' ) ); // Changes after the audit row was written.

		$this->assertFalse( Migrations::remove_duplicate_snapshots() );
		$this->assertSame( array(), $this->db->matching( '/^DELETE FROM/' ) );
	}

	public function test_each_delete_is_tied_to_its_own_audit_row(): void {
		// An audit row from an earlier, aborted attempt must not let a later delete through.
		$this->with_duplicates( array( '9', '7', '4' ) );
		$this->assertTrue( Migrations::remove_duplicate_snapshots() );

		$deletes = $this->db->matching( '/^DELETE FROM/' );
		$this->assertMatchesRegularExpression( '/wp_cgc_audit_log` WHERE id = 1 AND/', $deletes[0] );
		$this->assertMatchesRegularExpression( '/wp_cgc_audit_log` WHERE id = 2 AND/', $deletes[1] );
	}

	public function test_reserves_accepted_before_version_14_count_as_approved_on_entered_teams(): void {
		// Before database version 14 there was no approval step: a reserve on an entered team was simply on it.
		$this->assertTrue( Migrations::after_schema( '13' ) );

		$updates = $this->db->matching( '/^UPDATE wp_cgc_team_members SET reserve_approved_at/' );
		$this->assertCount( 1, $updates );
		$this->assertStringContainsString( "role = 'reserve'", $updates[0] );
		$this->assertStringContainsString( "invite_status = 'accepted'", $updates[0] );
		$this->assertStringContainsString( 'left_at IS NULL', $updates[0] );
		$this->assertStringContainsString( 'reserve_approved_at IS NULL', $updates[0] );
		$this->assertStringContainsString( "SELECT id FROM wp_cgc_teams WHERE status <> 'draft'", $updates[0] );
	}

	public function test_the_reserve_step_runs_only_on_an_upgrade_from_before_version_14(): void {
		// A fresh install has no reserves, and from version 14 on an empty approval means the reserve is waiting.
		foreach ( array( '', '14', '15' ) as $from ) {
			$this->assertTrue( Migrations::after_schema( $from ) );
		}
		$this->assertSame( array(), $this->db->matching( '/reserve_approved_at/' ) );
	}

	public function test_a_failed_reserve_step_fails_the_upgrade_so_it_runs_again(): void {
		$this->db->when( '/reserve_approved_at/', false, true );
		$this->assertFalse( Migrations::after_schema( '9' ) );
	}
}
