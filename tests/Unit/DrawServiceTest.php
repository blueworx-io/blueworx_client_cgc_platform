<?php
/**
 * Draw service tests, against a scripted database.
 *
 * @package CGC\Championship
 */

declare(strict_types=1);

namespace CGC\Championship\Tests\Unit;

use CGC\Championship\Domain\Bracket\BracketEngine;
use CGC\Championship\Infrastructure\DrawService;
use CGC\Championship\Tests\Support\FakeWpdb;
use PHPUnit\Framework\TestCase;

/**
 * The rules that protect a published draw. The real save and read-back runs in tests/e2e/draw-m3.spec.js.
 */
final class DrawServiceTest extends TestCase {

	private const GROUP = 5;

	/**
	 * Scripted database.
	 *
	 * @var FakeWpdb
	 */
	private FakeWpdb $db;

	/**
	 * The fixture rows last scripted by four_team_draw().
	 *
	 * @var list<array<string, mixed>>
	 */
	private array $fixture_rows = array();

	protected function setUp(): void {
		$this->db        = new FakeWpdb();
		$GLOBALS['wpdb'] = $this->db; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		$this->db->all_innodb( array( 'groups', 'teams', 'matches', 'rounds', 'audit_log' ) )->when( '/GET_LOCK/', '1' );
	}

	/**
	 * Scripts the group row.
	 *
	 * @param string|null $published Published time, or null for a draft.
	 */
	private function group( ?string $published ): void {
		$this->db->when(
			'/FROM wp_cgc_groups WHERE id = ' . self::GROUP . ' /',
			array(
				'id'                => self::GROUP,
				'stage_id'          => 2,
				'region_id'         => 3,
				'name'              => 'South West 1',
				'seeding_method'    => 'random',
				'bye_policy'        => 'exact_size',
				'draw_seed'         => 'abc123',
				'draw_published_at' => $published,
			)
		);
	}

	/**
	 * Scripts four seeded teams (ids 11 to 14, seeds 1 to 4) and their fixtures with the given status.
	 *
	 * @param string $status        Status of every fixture except byes.
	 * @param int    $still_entered How many of the four teams are still entered (the rest were refunded since the draw).
	 */
	private function four_team_draw( string $status, int $still_entered = 4 ): void {
		$teams = array();
		foreach ( array( 11, 12, 13, 14 ) as $i => $id ) {
			$teams[] = array(
				'id'             => (string) $id,
				'name'           => 'Team ' . $id,
				'seed'           => (string) ( $i + 1 ),
				'status'         => 'approved',
				'group_id'       => (string) self::GROUP,
				'country'        => 'United Kingdom',
				'city'           => '',
				'combined_index' => null,
			);
		}
		$rows               = array();
		$this->fixture_rows = array();
		foreach ( BracketEngine::build( array( 11, 12, 13, 14 ), 'abc123' ) as $i => $fixture ) {
			$rows[] = array(
				'id'             => (string) ( 100 + $i ),
				'bracket'        => $fixture['bracket'],
				'round_no'       => (string) $fixture['round'],
				'slot'           => (string) $fixture['slot'],
				'status'         => 'bye' === $fixture['status'] ? 'bye' : $status,
				'team_a_id'      => null === $fixture['team_a'] ? null : (string) $fixture['team_a'],
				'team_b_id'      => null === $fixture['team_b'] ? null : (string) $fixture['team_b'],
				'home_team_id'   => null === $fixture['home_team'] ? null : (string) $fixture['home_team'],
				'winner_team_id' => null,
			);
		}
		$this->fixture_rows = $rows;
		$this->db->when( '/FROM wp_cgc_teams t/', array_slice( $teams, 0, $still_entered ) )->when( '/FROM wp_cgc_matches WHERE group_id/', $rows );
	}

	/**
	 * Statements that change data.
	 *
	 * @return list<string>
	 */
	private function writes(): array {
		return array_merge( $this->db->matching( '/^(INSERT|UPDATE|DELETE)/' ), $this->db->matching( '/^COMMIT/' ) );
	}

	public function test_a_published_draw_cannot_be_run_again(): void {
		$this->group( '2027-04-01 10:00:00' );
		$result = DrawService::preview( self::GROUP, 'random', 'exact_size' );

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'cgc_draw_published', $result->get_error_code() );
		$this->assertSame( array(), $this->writes(), 'Nothing is written, and no audit entry either.' );
		$this->assertNotNull( $this->db->position( '/^ROLLBACK/' ) );
		$this->assertNotNull( $this->db->position( '/RELEASE_LOCK/' ), 'The lock is let go.' );
	}

	public function test_a_published_draw_cannot_be_published_twice(): void {
		$this->group( '2027-04-01 10:00:00' );
		$result = DrawService::publish( self::GROUP, 'anything' );

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'cgc_already_published', $result->get_error_code() );
		$this->assertSame( array(), $this->writes() );
	}

	/**
	 * Scripts the group row for the read that has no lock.
	 *
	 * @param array<string, mixed> $row Group row.
	 */
	private function plain_group( array $row ): void {
		$this->db->when( '/FROM wp_cgc_groups g LEFT JOIN/', $row );
	}

	public function test_a_draw_cannot_be_published_after_a_drawn_team_left(): void {
		// Four teams were drawn. One was refunded since, so three remain: the fixture count (4) is the same.
		$this->group( null );
		$this->four_team_draw( 'draft', 3 );
		$result = DrawService::publish( self::GROUP, 'whatever' );

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'cgc_draw_stale', $result->get_error_code() );
		$this->assertSame( array(), $this->writes() );
	}

	public function test_only_the_draft_the_organiser_checked_is_published(): void {
		$row = array(
			'id'                => self::GROUP,
			'stage_id'          => 2,
			'region_id'         => 3,
			'name'              => 'South West 1',
			'seeding_method'    => 'random',
			'bye_policy'        => 'late_entry',
			'draw_seed'         => 'abc123',
			'draw_published_at' => null,
		);
		$this->db->when( '/FROM wp_cgc_groups WHERE id = ' . self::GROUP . ' /', $row );
		$this->plain_group( $row );
		$this->four_team_draw( 'draft' );

		$stale = DrawService::publish( self::GROUP, 'not-the-revision-i-saw' );
		$this->assertInstanceOf( \WP_Error::class, $stale );
		$this->assertSame( 'cgc_draw_changed', $stale->get_error_code() );
		$this->assertSame( array(), $this->db->inserts );

		// The same matchups under another bye policy are a different draft: the old button is refused.
		$other = DrawService::publish( self::GROUP, DrawService::fixtures_revision( $this->fixture_rows, 'abc123', 'exact_size' ) );
		$this->assertInstanceOf( \WP_Error::class, $other );
		$this->assertSame( 'cgc_draw_changed', $other->get_error_code() );

		$revision = DrawService::fixtures_revision( $this->fixture_rows, 'abc123', 'late_entry' );
		$this->assertNotSame( '', $revision );
		$done = DrawService::publish( self::GROUP, $revision );
		$this->assertIsArray( $done );
		$this->assertNotEmpty( $this->db->matching( '/^UPDATE wp_cgc_groups SET draw_published_at/' ) );
		$this->assertNotEmpty( $this->db->matching( '/FROM wp_cgc_teams t.*FOR UPDATE/s' ), 'The teams are locked while the draw is published, so none can be refunded half way.' );
		$this->assertSame( 'draw.publish', $this->db->inserts[0][1]['action'] );
	}

	public function test_an_unknown_seeding_method_is_refused_before_the_database_is_touched(): void {
		$result = DrawService::preview( self::GROUP, 'by_luck', 'exact_size' );

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'cgc_bad_method', $result->get_error_code() );
		$this->assertSame( array(), $this->db->log );
	}

	public function test_a_swap_needs_a_reason(): void {
		$result = DrawService::swap( self::GROUP, 11, 14, '   ' );

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'cgc_reason_needed', $result->get_error_code() );
		$this->assertSame( array(), $this->db->log );
	}

	public function test_a_swap_writes_an_audit_entry_and_moves_the_two_teams(): void {
		$this->group( '2027-04-01 10:00:00' );
		$this->four_team_draw( 'open' );
		$result = DrawService::swap( self::GROUP, 11, 14, 'Friends should not meet' );

		$this->assertIsArray( $result );
		$audit = array_values( array_filter( $this->db->inserts, static fn( array $i ): bool => str_ends_with( $i[0], 'cgc_audit_log' ) ) );
		$this->assertCount( 1, $audit );
		$row = $audit[0][1];
		$this->assertSame( 'draw.swap', $row['action'] );
		$this->assertSame( 'group', $row['entity_type'] );
		$this->assertSame( self::GROUP, $row['entity_id'] );
		$this->assertSame( 'Friends should not meet', $row['reason'] );
		$this->assertSame(
			array(
				'seeds' => array(
					'11' => 1,
					'14' => 4,
				),
			),
			json_decode( $row['before_json'], true )
		);
		$after = json_decode( $row['after_json'], true );
		$this->assertSame(
			array(
				'11' => 4,
				'14' => 1,
			),
			$after['seeds']
		);
		$this->assertTrue( $after['published'] );

		// The two teams' seeds were saved, and the audit row went in before the commit.
		$this->assertNotEmpty( $this->db->matching( '/^UPDATE wp_cgc_teams/' ) );
		$this->assertNotEmpty( $this->db->matching( '/^UPDATE wp_cgc_matches/' ) );
		$this->assertTrue( $this->db->position( '/INSERT INTO wp_cgc_audit_log/' ) < $this->db->position( '/^COMMIT/' ) );
	}

	public function test_a_swap_is_refused_once_a_match_has_been_played(): void {
		$this->group( '2027-04-01 10:00:00' );
		$this->four_team_draw( 'completed' );
		$result = DrawService::swap( self::GROUP, 11, 14, 'Too late' );

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'cgc_draw_played', $result->get_error_code() );
		$this->assertSame( array(), $this->db->inserts, 'No audit entry for a swap that did not happen.' );
		$this->assertSame( array(), $this->db->matching( '/^UPDATE/' ) );
	}

	public function test_a_swap_of_a_stranger_is_refused(): void {
		$this->group( null );
		$this->four_team_draw( 'draft' );
		$result = DrawService::swap( self::GROUP, 11, 999, 'Typo' );

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'cgc_bad_swap', $result->get_error_code() );
		$this->assertSame( array(), $this->db->inserts );
	}

	public function test_a_database_failure_while_saving_a_swap_leaves_nothing_behind(): void {
		$this->group( null );
		$this->four_team_draw( 'draft' );
		$this->db->when( '/^UPDATE wp_cgc_matches/', false, true );
		$result = DrawService::swap( self::GROUP, 11, 14, 'Friends' );

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'cgc_db_error', $result->get_error_code() );
		$this->assertNotNull( $this->db->position( '/^ROLLBACK/' ) );
		$this->assertNull( $this->db->position( '/^COMMIT/' ) );
		$this->assertSame( array(), $this->db->inserts, 'The audit entry is not written for a swap that failed.' );
	}
}
