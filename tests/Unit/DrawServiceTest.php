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
	 * @param string        $status        Status of every fixture except byes.
	 * @param int           $still_entered How many of the four teams are still entered (the rest were refunded since the draw).
	 * @param bool          $older_homes   Whether every Round 1 home team is on the other side from the one the engine picks.
	 * @param callable|null $tweak  Changes the scripted rows before they are used.
	 */
	private function four_team_draw( string $status, int $still_entered = 4, bool $older_homes = false, ?callable $tweak = null ): void {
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
		$built              = BracketEngine::build( array( 11, 12, 13, 14 ), 'abc123' );
		$ids                = array();
		foreach ( $built as $i => $fixture ) {
			$ids[ $fixture['key'] ] = 100 + $i;
		}
		foreach ( $built as $i => $fixture ) {
			$next = $fixture['next'];
			if ( $older_homes && null !== $fixture['home_team'] ) {
				$fixture['home_team'] = $fixture['home_team'] === $fixture['team_a'] ? $fixture['team_b'] : $fixture['team_a'];
			}
			$rows[] = array(
				'id'                  => (string) ( 100 + $i ),
				'bracket'             => $fixture['bracket'],
				'round_no'            => (string) $fixture['round'],
				'slot'                => (string) $fixture['slot'],
				'status'              => 'bye' === $fixture['status'] ? 'bye' : $status,
				'team_a_id'           => null === $fixture['team_a'] ? null : (string) $fixture['team_a'],
				'team_b_id'           => null === $fixture['team_b'] ? null : (string) $fixture['team_b'],
				'home_team_id'        => null === $fixture['home_team'] ? null : (string) $fixture['home_team'],
				'winner_team_id'      => null,
				'completed_at'        => null,
				'next_match_id'       => null === $next ? null : (string) $ids[ BracketEngine::key( $next['bracket'], $next['round'], $next['slot'] ) ],
				'next_slot'           => null === $next ? null : ( 'a' === $next['side'] ? '1' : '2' ),
				'loser_next_match_id' => null === $fixture['loser_next'] ? null : (string) $ids[ BracketEngine::key( $fixture['loser_next']['bracket'], $fixture['loser_next']['round'], $fixture['loser_next']['slot'] ) ],
				'loser_next_slot'     => null === $fixture['loser_next'] ? null : ( 'a' === $fixture['loser_next']['side'] ? '1' : '2' ),
				'result_method'       => null,
			);
		}
		if ( null !== $tweak ) {
			$rows = $tweak( $rows );
		}
		$this->fixture_rows = $rows;
		// Every team has a verified captain and second player unless a test scripted its roster first.
		$this->db
			->when( '/FROM wp_cgc_team_members m\s+LEFT JOIN/', $this->roster( 2 ) )
			->when( '/SELECT id FROM wp_cgc_teams WHERE group_id/', array_map( static fn( array $t ): array => array( 'id' => $t['id'] ), array_slice( $teams, 0, $still_entered ) ) )
			->when( '/FROM wp_cgc_teams t/', array_slice( $teams, 0, $still_entered ) )
			->when( '/FROM wp_cgc_matches WHERE group_id/', $rows );
	}

	/**
	 * A roster of a captain and a second player.
	 *
	 * @param int $verified How many of the two have a verified handicap.
	 * @return list<array<string, mixed>>
	 */
	private function roster( int $verified ): array {
		return array(
			array(
				'id'                  => '1',
				'player_id'           => '1',
				'role'                => 'captain',
				'verification_status' => $verified >= 1 ? 'verified' : 'unverified',
			),
			array(
				'id'                  => '2',
				'player_id'           => '2',
				'role'                => 'player2',
				'verification_status' => $verified >= 2 ? 'verified' : 'unverified',
			),
		);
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

	public function test_a_draw_cannot_be_published_while_a_team_no_longer_meets_the_entry_rules(): void {
		// Team 12 has lost a verified handicap since it was approved.
		$this->group( null );
		$this->db->when( '/m\.team_id = 12 /', $this->roster( 1 ) );
		$this->four_team_draw( 'draft' );
		$result = DrawService::publish( self::GROUP, DrawService::fixtures_revision( $this->fixture_rows, 'abc123', 'exact_size' ) );

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'cgc_team_ineligible', $result->get_error_code() );
		$this->assertStringContainsString( 'Team 12', $result->get_error_message() );
		$this->assertSame( array(), $this->writes() );
	}

	public function test_a_swap_keeps_the_home_teams_of_an_older_draw(): void {
		// The draw was made before home teams came from the seed: every stored home team is the other side.
		$this->group( null );
		$this->four_team_draw( 'draft', 4, true );
		$this->assertIsArray( DrawService::swap( self::GROUP, 11, 12, 'Same club' ) );

		$checked = 0;
		foreach ( $this->db->updates as $update ) {
			if ( 'wp_cgc_matches' !== $update[0] || ! isset( $update[1]['home_team_id'] ) ) {
				continue;
			}
			foreach ( $this->fixture_rows as $row ) {
				if ( (string) $row['id'] !== (string) $update[2]['id'] ) {
					continue;
				}
				$was_a = $row['home_team_id'] === $row['team_a_id'];
				$this->assertSame( $was_a ? $update[1]['team_a_id'] : $update[1]['team_b_id'], $update[1]['home_team_id'], 'The home side stays where it was.' );
				++$checked;
			}
		}
		$this->assertGreaterThan( 0, $checked, 'The swap changed a fixture that has a home team.' );
	}

	public function test_a_withdrawn_teams_opponent_wins_and_moves_on(): void {
		$this->group( '2027-04-01 10:00:00' );
		$this->db->when(
			'/SELECT \* FROM wp_cgc_teams WHERE id = 11 /',
			array(
				'id'       => '11',
				'name'     => 'Team 11',
				'status'   => 'withdrawn',
				'group_id' => (string) self::GROUP,
			)
		);
		$this->four_team_draw( 'open', 3 );
		$result = DrawService::resolve_withdrawal( 11 );

		$this->assertIsArray( $result );
		$this->assertSame( 1, $result['walkovers'] );
		$this->assertFalse( $result['reset'] );
		$matches = array_values( array_filter( $this->db->updates, static fn( array $u ): bool => 'wp_cgc_matches' === $u[0] ) );
		$this->assertSame( 100, $matches[0][2]['id'] );
		$this->assertSame( 'completed', $matches[0][1]['status'] );
		$this->assertSame( 14, $matches[0][1]['winner_team_id'] );
		$this->assertSame( 11, $matches[0][1]['loser_team_id'] );
		$this->assertSame( 'walkover', $matches[0][1]['result_method'] );
		$this->assertSame( 102, $matches[1][2]['id'], 'The winner moves into the next round.' );
		$this->assertSame( 14, $matches[1][1]['team_a_id'] );
		$audit = array_values( array_filter( $this->db->inserts, static fn( array $i ): bool => str_ends_with( $i[0], 'cgc_audit_log' ) ) );
		$this->assertSame( 'draw.withdrawal', $audit[0][1]['action'] );
	}

	public function test_a_draft_draw_is_cleared_when_a_drawn_team_withdraws(): void {
		$this->group( null );
		$this->db->when(
			'/SELECT \* FROM wp_cgc_teams WHERE id = 11 /',
			array(
				'id'       => '11',
				'name'     => 'Team 11',
				'status'   => 'withdrawn',
				'group_id' => (string) self::GROUP,
			)
		);
		$this->db->when( '/^DELETE/', 1 );
		$this->four_team_draw( 'draft', 3 );
		$result = DrawService::resolve_withdrawal( 11 );

		$this->assertIsArray( $result );
		$this->assertTrue( $result['reset'] );
		$this->assertNotNull( $this->db->position( '/^DELETE FROM wp_cgc_matches/' ), 'The draft fixtures are removed: the draw must be made again.' );
		$this->assertSame( array(), array_filter( $this->db->updates, static fn( array $u ): bool => isset( $u[1]['result_method'] ) ) );
	}

	public function test_a_team_that_is_still_entered_leaves_the_draw_alone(): void {
		$this->group( '2027-04-01 10:00:00' );
		$this->db->when(
			'/SELECT \* FROM wp_cgc_teams WHERE id = 11 /',
			array(
				'id'       => '11',
				'name'     => 'Team 11',
				'status'   => 'approved',
				'group_id' => (string) self::GROUP,
			)
		);
		$this->four_team_draw( 'open' );
		$result = DrawService::resolve_withdrawal( 11 );

		$this->assertIsArray( $result );
		$this->assertSame( 0, $result['walkovers'] );
		$this->assertSame( array(), $this->db->matching( '/^(INSERT|UPDATE|DELETE)/' ) );
		$this->assertSame( array(), $this->db->updates );
	}

	public function test_a_swap_is_refused_when_the_roster_no_longer_matches_the_draw(): void {
		// A bye team left while waiting for its next opponent: no match is completed, but the draw no longer fits the group.
		$this->group( '2027-04-01 10:00:00' );
		$this->four_team_draw( 'open', 3 );
		$result = DrawService::swap( self::GROUP, 12, 13, 'Friends' );

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'cgc_draw_stale', $result->get_error_code() );
		$this->assertSame( array(), $this->db->inserts );
		$this->assertSame( array(), $this->db->updates );
	}

	public function test_publishing_locks_the_roster_records_the_entry_rules_are_read_from(): void {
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
		$this->four_team_draw( 'draft' );
		$this->assertIsArray( DrawService::publish( self::GROUP, DrawService::fixtures_revision( $this->fixture_rows, 'abc123', 'late_entry' ) ) );

		$lock = $this->db->position( '/SELECT m\.id, p\.id AS player .*FOR UPDATE/s' );
		$this->assertNotNull( $lock, 'The members and players are locked until the draw is saved.' );
		$this->assertLessThan( $this->db->position( '/^UPDATE wp_cgc_groups SET draw_published_at/' ), $lock );
	}

	public function test_a_failed_read_while_resolving_a_withdrawal_is_reported(): void {
		$this->group( '2027-04-01 10:00:00' );
		$this->db->when( '/SELECT \* FROM wp_cgc_teams WHERE id = 11 /', null, true );
		$result = DrawService::resolve_withdrawal( 11 );

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'cgc_db_error', $result->get_error_code() );
	}

	public function test_a_failed_fixture_read_while_resolving_a_withdrawal_is_reported(): void {
		$this->group( '2027-04-01 10:00:00' );
		$this->db->when(
			'/SELECT \* FROM wp_cgc_teams WHERE id = 11 /',
			array(
				'id'       => '11',
				'name'     => 'Team 11',
				'status'   => 'withdrawn',
				'group_id' => (string) self::GROUP,
			)
		)->when( '/FROM wp_cgc_matches WHERE group_id/', null, true );
		$result = DrawService::resolve_withdrawal( 11 );

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'cgc_db_error', $result->get_error_code() );
	}

	public function test_a_draft_that_never_included_the_withdrawn_team_is_kept(): void {
		$this->group( null );
		$this->db->when(
			'/SELECT \* FROM wp_cgc_teams WHERE id = 99 /',
			array(
				'id'       => '99',
				'name'     => 'Team 99',
				'status'   => 'withdrawn',
				'group_id' => (string) self::GROUP,
			)
		);
		$this->four_team_draw( 'draft' );
		$result = DrawService::resolve_withdrawal( 99 );

		$this->assertIsArray( $result );
		$this->assertFalse( $result['reset'] );
		$this->assertSame( array(), $this->db->matching( '/^DELETE/' ) );
	}

	public function test_two_withdrawn_opponents_are_a_double_forfeit_and_nobody_advances(): void {
		$this->group( '2027-04-01 10:00:00' );
		$this->db->when(
			'/SELECT \* FROM wp_cgc_teams WHERE id = 11 /',
			array(
				'id'       => '11',
				'name'     => 'Team 11',
				'status'   => 'withdrawn',
				'group_id' => (string) self::GROUP,
			)
		)->when(
			'/SELECT id, status FROM wp_cgc_teams WHERE/',
			array(
				array(
					'id'     => '11',
					'status' => 'withdrawn',
				),
				array(
					'id'     => '14',
					'status' => 'withdrawn',
				),
			)
		);
		$this->four_team_draw( 'open', 2 );
		$result = DrawService::resolve_withdrawal( 11 );

		$this->assertIsArray( $result );
		$matches = array_values( array_filter( $this->db->updates, static fn( array $u ): bool => 'wp_cgc_matches' === $u[0] ) );
		$this->assertSame( 100, $matches[0][2]['id'] );
		$this->assertSame( 'double_forfeit', $matches[0][1]['result_method'] );
		$this->assertNull( $matches[0][1]['winner_team_id'], 'Nobody wins a double forfeit.' );
		foreach ( $matches as $update ) {
			$this->assertNotSame( 14, $update[1]['team_a_id'] ?? null, 'The withdrawn team does not move on.' );
			$this->assertNotSame( 14, $update[1]['team_b_id'] ?? null );
			$this->assertNotSame( 14, $update[1]['winner_team_id'] ?? null );
		}
	}

	public function test_the_team_that_finished_first_is_home_after_a_walkover(): void {
		$this->group( '2027-04-01 10:00:00' );
		$this->db->when(
			'/SELECT \* FROM wp_cgc_teams WHERE id = 11 /',
			array(
				'id'       => '11',
				'name'     => 'Team 11',
				'status'   => 'withdrawn',
				'group_id' => (string) self::GROUP,
			)
		);
		// Team 12 won the other Round 1 match long ago and already waits in the final.
		$this->four_team_draw(
			'open',
			3,
			false,
			static function ( array $rows ): array {
				$rows[1]['status']         = 'completed';
				$rows[1]['winner_team_id'] = '12';
				$rows[1]['completed_at']   = '2000-01-01 10:00:00';
				$rows[2]['team_b_id']      = '12';
				return $rows;
			}
		);
		$this->assertIsArray( DrawService::resolve_withdrawal( 11 ) );

		$final = array_values( array_filter( $this->db->updates, static fn( array $u ): bool => 'wp_cgc_matches' === $u[0] && 102 === $u[2]['id'] ) );
		$this->assertSame( 14, $final[0][1]['team_a_id'] );
		$this->assertSame( 12, $final[0][1]['home_team_id'], 'The earlier finisher has home advantage, not a random pick.' );
		$this->assertSame( 'open', $final[0][1]['status'] );
	}

	public function test_a_withdrawn_team_still_in_unplayed_fixtures_can_be_found_and_repaired(): void {
		$this->group( '2027-04-01 10:00:00' );
		$this->db->when(
			'/SELECT id, name FROM wp_cgc_teams WHERE group_id/',
			array(
				array(
					'id'   => '11',
					'name' => 'Team 11',
				),
				array(
					'id'   => '99',
					'name' => 'Team 99',
				),
			)
		);
		$this->four_team_draw( 'open', 3 );

		$this->assertSame( array( 11 => 'Team 11' ), DrawService::withdrawn_in_draw( self::GROUP ) );
	}

	public function test_an_empty_place_whose_feeder_winner_left_counts_as_forfeited(): void {
		// Team 14 won match 1 and then left, so its place in the final was emptied. Team 13 now leaves from match 2.
		$this->group( '2027-04-01 10:00:00' );
		$this->db->when(
			'/SELECT \* FROM wp_cgc_teams WHERE id = 13 /',
			array(
				'id'       => '13',
				'name'     => 'Team 13',
				'status'   => 'withdrawn',
				'group_id' => (string) self::GROUP,
			)
		)->when(
			'/SELECT id, status FROM wp_cgc_teams WHERE/',
			array(
				array(
					'id'     => '13',
					'status' => 'withdrawn',
				),
				array(
					'id'     => '14',
					'status' => 'withdrawn',
				),
			)
		);
		$this->four_team_draw(
			'open',
			2,
			false,
			static function ( array $rows ): array {
				$rows[0]['status']         = 'completed';
				$rows[0]['winner_team_id'] = '14';
				$rows[2]['team_a_id']      = null;
				return $rows;
			}
		);
		$result = DrawService::resolve_withdrawal( 13 );

		$this->assertIsArray( $result );
		$this->assertSame( 2, $result['walkovers'], 'Team 12 wins match 2 and then the final, as nobody can arrive in the other place.' );
		$final = array_values( array_filter( $this->db->updates, static fn( array $u ): bool => 'wp_cgc_matches' === $u[0] && 102 === $u[2]['id'] && isset( $u[1]['result_method'] ) ) );
		$this->assertSame( 12, $final[0][1]['winner_team_id'] );
	}

	public function test_a_second_chance_place_whose_main_loser_never_arrives_is_forfeited(): void {
		// Team 11 left its Round 1 match by walkover, so its 2nd Chance place stays empty. Team 13 lost match 2 and waits there.
		$this->group( '2027-04-01 10:00:00' );
		$this->db->when(
			'/SELECT \* FROM wp_cgc_teams WHERE id = 11 /',
			array(
				'id'       => '11',
				'name'     => 'Team 11',
				'status'   => 'withdrawn',
				'group_id' => (string) self::GROUP,
			)
		);
		$this->four_team_draw(
			'open',
			3,
			false,
			static function ( array $rows ): array {
				$rows[0]['status']         = 'completed';
				$rows[0]['winner_team_id'] = '14';
				$rows[0]['result_method']  = 'walkover';
				$rows[3]['team_b_id']      = '13';
				return $rows;
			}
		);
		$result = DrawService::resolve_withdrawal( 11 );

		$this->assertIsArray( $result );
		$second = array_values( array_filter( $this->db->updates, static fn( array $u ): bool => 'wp_cgc_matches' === $u[0] && 103 === $u[2]['id'] ) );
		$this->assertSame( 13, $second[0][1]['winner_team_id'] );
		$this->assertSame( 'walkover', $second[0][1]['result_method'] );
	}

	public function test_a_second_chance_place_whose_played_loser_has_left_is_forfeited(): void {
		// Team 11 lost its Round 1 match (played) and then left, so nobody arrives in its 2nd Chance place. Team 13 waits there.
		$this->group( '2027-04-01 10:00:00' );
		$this->db->when(
			'/SELECT \* FROM wp_cgc_teams WHERE id = 11 /',
			array(
				'id'       => '11',
				'name'     => 'Team 11',
				'status'   => 'withdrawn',
				'group_id' => (string) self::GROUP,
			)
		);
		$this->four_team_draw(
			'open',
			3,
			false,
			static function ( array $rows ): array {
				$rows[0]['status']         = 'completed';
				$rows[0]['winner_team_id'] = '14';
				$rows[0]['loser_team_id']  = '11';
				$rows[0]['result_method']  = 'regulation';
				$rows[3]['team_b_id']      = '13';
				return $rows;
			}
		);
		$result = DrawService::resolve_withdrawal( 11 );

		$this->assertIsArray( $result );
		$second = array_values( array_filter( $this->db->updates, static fn( array $u ): bool => 'wp_cgc_matches' === $u[0] && 103 === $u[2]['id'] ) );
		$this->assertSame( 13, $second[0][1]['winner_team_id'] );
		$this->assertSame( 'walkover', $second[0][1]['result_method'] );
	}

	public function test_the_roster_is_locked_before_the_first_plain_read_of_a_publish(): void {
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
		$this->four_team_draw( 'draft' );
		$this->assertIsArray( DrawService::publish( self::GROUP, DrawService::fixtures_revision( $this->fixture_rows, 'abc123', 'late_entry' ) ) );

		$lock = $this->db->position( '/SELECT m\.id, p\.id AS player .*FOR UPDATE/s' );
		$this->assertLessThan( $this->db->position( '/FROM wp_cgc_matches WHERE group_id/' ), $lock, 'The snapshot of a plain read must start after the lock.' );
	}

	public function test_no_plain_read_of_the_roster_comes_before_the_roster_lock_in_a_publish(): void {
		// The team list has a combined-index subquery over members and players: a FOR UPDATE on the outer query does not lock it, so it is a plain read.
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
		$this->four_team_draw( 'draft' );
		$this->assertIsArray( DrawService::publish( self::GROUP, DrawService::fixtures_revision( $this->fixture_rows, 'abc123', 'late_entry' ) ) );

		$ids  = $this->db->position( '/SELECT id FROM wp_cgc_teams WHERE group_id.*FOR UPDATE/s' );
		$lock = $this->db->position( '/SELECT m\\.id, p\\.id AS player .*FOR UPDATE/s' );
		$list = $this->db->position( '/FROM wp_cgc_teams t/' );
		$this->assertNotNull( $ids );
		$this->assertLessThan( $lock, $ids, 'The team ids are read with a locking read that has no subquery.' );
		$this->assertLessThan( $list, $lock, 'The members and players are locked before the team list (with its subquery) is read.' );
	}

	public function test_the_team_that_arrived_first_is_home_when_the_waiting_team_finished_later(): void {
		// The waiting team is a bye team whose round has not opened yet, so its finish time is still ahead.
		$this->group( '2027-04-01 10:00:00' );
		$this->db->when(
			'/SELECT \* FROM wp_cgc_teams WHERE id = 11 /',
			array(
				'id'       => '11',
				'name'     => 'Team 11',
				'status'   => 'withdrawn',
				'group_id' => (string) self::GROUP,
			)
		);
		$this->four_team_draw(
			'open',
			3,
			false,
			static function ( array $rows ): array {
				$rows[1]['status']         = 'completed';
				$rows[1]['winner_team_id'] = '12';
				$rows[1]['completed_at']   = '2999-01-01 10:00:00';
				$rows[2]['team_b_id']      = '12';
				return $rows;
			}
		);
		$this->assertIsArray( DrawService::resolve_withdrawal( 11 ) );

		$final = array_values( array_filter( $this->db->updates, static fn( array $u ): bool => 'wp_cgc_matches' === $u[0] && 102 === $u[2]['id'] ) );
		$this->assertSame( 14, $final[0][1]['home_team_id'] );
	}

	public function test_update_the_draw_reports_a_failed_read_and_an_empty_result(): void {
		$this->group( '2027-04-01 10:00:00' );
		$this->db->when( '/SELECT id, name FROM wp_cgc_teams WHERE group_id/', null, true );
		$failed = DrawService::repair_withdrawals( self::GROUP );
		$this->assertInstanceOf( \WP_Error::class, $failed );
		$this->assertSame( 'cgc_db_error', $failed->get_error_code() );

		$this->setUp();
		$this->group( '2027-04-01 10:00:00' );
		$this->db->when( '/SELECT id, name FROM wp_cgc_teams WHERE group_id/', array() );
		$this->assertSame( array( 'teams' => 0 ), DrawService::repair_withdrawals( self::GROUP ) );
	}

	public function test_update_the_draw_reports_a_failed_fixture_read(): void {
		$this->group( '2027-04-01 10:00:00' );
		$this->db->when(
			'/SELECT id, name FROM wp_cgc_teams WHERE group_id/',
			array(
				array(
					'id'   => '11',
					'name' => 'Team 11',
				),
			)
		)->when( '/FROM wp_cgc_matches WHERE group_id/', null, true );
		$failed = DrawService::repair_withdrawals( self::GROUP );

		$this->assertInstanceOf( \WP_Error::class, $failed );
		$this->assertSame( 'cgc_db_error', $failed->get_error_code() );
	}
}
