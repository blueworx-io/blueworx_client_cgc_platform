<?php
/**
 * An override whose old winner had moved on through automatic walkovers, against a scripted database that keeps
 * the changes made to matches. Also the audit of the "Auto-advance winners" setting.
 *
 * @package CGC\Championship
 */

declare(strict_types=1);

namespace CGC\Championship\Tests\Unit;

use CGC\Championship\Infrastructure\MatchTransaction;
use CGC\Championship\Infrastructure\ProgressionService;
use CGC\Championship\Settings;
use CGC\Championship\Tests\Support\FakeWpdb;
use PHPUnit\Framework\TestCase;
use WP_Error;

/**
 * Main Round 1 match 1 (teams 11 and 12) feeds Main Round 2 match 3 (slot 1) and 2nd Chance match 4 (slot 1).
 * Match 2 ended as a double forfeit, so its place in match 3 is dead and team 11 got match 3 as a walkover. In the
 * same way match 6 left match 5 (Main Round 3) without an opponent, so team 11 walked over again into match 7.
 */
final class AutomaticWalkoverOverrideTest extends TestCase {

	/**
	 * Scripted database that applies updates to the match rows.
	 *
	 * @var FakeWpdb&object{on_update: \Closure|null}
	 */
	private FakeWpdb $db;

	/**
	 * Match rows by id.
	 *
	 * @var array<int, array<string, mixed>>
	 */
	private array $matches = array();

	protected function setUp(): void {
		$GLOBALS['cgc_test_options'] = array();
		$this->db                    = new class() extends FakeWpdb {
			/**
			 * Called after each update.
			 *
			 * @var \Closure|null
			 */
			public ?\Closure $on_update = null;

			/**
			 * Like wpdb::update(), and keeps the change.
			 *
			 * @param string               $table Table.
			 * @param array<string, mixed> $data  Values.
			 * @param array<string, mixed> $where Where.
			 */
			public function update( string $table, array $data, array $where ): int|false {
				$done = parent::update( $table, $data, $where );
				if ( false !== $done && null !== $this->on_update ) {
					( $this->on_update )( $table, $data, $where );
				}
				return $done;
			}
		};
		$this->db->on_update         = function ( string $table, array $data, array $where ): void {
			$id = (int) ( $where['id'] ?? 0 );
			if ( 'wp_cgc_matches' === $table && isset( $this->matches[ $id ] ) ) {
				$this->matches[ $id ] = array_merge( $this->matches[ $id ], $data );
			}
		};
		$GLOBALS['wpdb']             = $this->db; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		$this->db->all_innodb( MatchTransaction::TABLES )
			->when( '/GET_LOCK/', '1' )
			->when(
				'/FROM wp_cgc_matches WHERE id = (\d+) AND tenant_id/',
				function ( string $sql ): ?array {
					preg_match( '/WHERE id = (\d+)/', $sql, $m );
					return $this->matches[ (int) $m[1] ] ?? null;
				}
			)
			->when(
				'/SELECT \* FROM wp_cgc_matches WHERE tenant_id = \d+ AND \( \( next_match_id = (\d+) AND next_slot = (\d+) \)/',
				function ( string $sql ): array {
					preg_match( '/next_match_id = (\d+) AND next_slot = (\d+)/', $sql, $m );
					return array_values(
						array_filter(
							$this->matches,
							static fn( array $row ): bool => ( (int) $row['next_match_id'] === (int) $m[1] && (int) $row['next_slot'] === (int) $m[2] )
								|| ( (int) $row['loser_next_match_id'] === (int) $m[1] && (int) $row['loser_next_slot'] === (int) $m[2] )
						)
					);
				}
			)
			->when(
				'/FROM wp_cgc_teams WHERE id = (\d+)/',
				static function ( string $sql ): array {
					preg_match( '/WHERE id = (\d+)/', $sql, $m );
					return array(
						'id'     => (int) $m[1],
						'name'   => 'Team ' . $m[1],
						'status' => 'approved',
					);
				}
			);
	}

	/**
	 * A match row.
	 *
	 * @param int                  $id     Match id.
	 * @param array<string, mixed> $values Columns that differ from an empty Main Round 1 match.
	 * @return array<string, mixed>
	 */
	private static function row( int $id, array $values ): array {
		return array_merge(
			array(
				'id'                  => $id,
				'tenant_id'           => 1,
				'group_id'            => 5,
				'code'                => 'M' . $id,
				'bracket'             => 'main',
				'round_no'            => 1,
				'status'              => 'pending_opponent',
				'team_a_id'           => null,
				'team_b_id'           => null,
				'home_team_id'        => null,
				'winner_team_id'      => null,
				'loser_team_id'       => null,
				'result_method'       => null,
				'completed_at'        => null,
				'advance_state'       => '',
				'next_match_id'       => null,
				'next_slot'           => null,
				'loser_next_match_id' => null,
				'loser_next_slot'     => null,
			),
			$values
		);
	}

	/**
	 * Scripts the bracket.
	 *
	 * @param array<string, mixed> $third Match 3 columns that differ from an automatic walkover for team 11.
	 */
	private function bracket( array $third = array() ): void {
		$walkover      = array(
			'status'         => 'completed',
			'team_a_id'      => 11,
			'winner_team_id' => 11,
			'result_method'  => 'walkover',
			'completed_at'   => '2027-03-01 10:00:00',
		);
		$forfeit       = array(
			'status'        => 'completed',
			'team_a_id'     => 90,
			'team_b_id'     => 91,
			'result_method' => 'double_forfeit',
		);
		$this->matches = array(
			1 => self::row(
				1,
				array(
					'status'              => 'completed',
					'team_a_id'           => 11,
					'team_b_id'           => 12,
					'winner_team_id'      => 11,
					'loser_team_id'       => 12,
					'result_method'       => 'regulation',
					'next_match_id'       => 3,
					'next_slot'           => 1,
					'loser_next_match_id' => 4,
					'loser_next_slot'     => 1,
				)
			),
			2 => self::row(
				2,
				$forfeit + array(
					'next_match_id' => 3,
					'next_slot'     => 2,
				)
			),
			3 => self::row(
				3,
				array_merge(
					$walkover,
					array(
						'round_no'      => 2,
						'next_match_id' => 5,
						'next_slot'     => 1,
					),
					$third
				)
			),
			4 => self::row(
				4,
				array(
					'bracket'   => 'second_chance',
					'status'    => 'open',
					'team_a_id' => 12,
					'team_b_id' => 16,
				)
			),
			5 => self::row(
				5,
				$walkover + array(
					'round_no'      => 3,
					'next_match_id' => 7,
					'next_slot'     => 1,
				)
			),
			6 => self::row(
				6,
				$forfeit + array(
					'round_no'      => 2,
					'next_match_id' => 5,
					'next_slot'     => 2,
				)
			),
			7 => self::row(
				7,
				array(
					'round_no'     => 4,
					'status'       => 'proposing',
					'team_a_id'    => 11,
					'team_b_id'    => 17,
					'home_team_id' => 17,
				)
			),
		);
	}

	/**
	 * Match events written, as match id => kinds.
	 *
	 * @return array<int, list<string>>
	 */
	private function events(): array {
		$out = array();
		foreach ( $this->db->inserts as $insert ) {
			if ( 'wp_cgc_match_events' === $insert[0] ) {
				$out[ (int) $insert[1]['match_id'] ][] = (string) $insert[1]['kind'];
			}
		}
		return $out;
	}

	/**
	 * Audit rows written.
	 *
	 * @return list<array<string, mixed>>
	 */
	private function audits(): array {
		$out = array();
		foreach ( $this->db->inserts as $insert ) {
			if ( 'wp_cgc_audit_log' === $insert[0] ) {
				$out[] = $insert[1];
			}
		}
		return $out;
	}

	public function test_the_new_winner_takes_over_the_automatic_walkovers_and_the_old_winner_leaves(): void {
		$this->bracket();

		$result = ProgressionService::override( 1, 'admin_decision', 12, 'Scorecard re-checked: team 12 won.', 3 );

		$this->assertIsArray( $result );
		$this->assertSame( array(), $result['flagged'], 'Nobody played the automatic walkovers, so nothing is flagged.' );
		foreach ( array( 3, 5 ) as $id ) {
			$this->assertSame( 'completed', $this->matches[ $id ]['status'] );
			$this->assertSame( 'walkover', $this->matches[ $id ]['result_method'] );
			$this->assertSame( 12, $this->matches[ $id ]['winner_team_id'], "Team 12 now walks over in match {$id}." );
			$this->assertSame( 12, $this->matches[ $id ]['team_a_id'] );
			$this->assertNull( $this->matches[ $id ]['loser_team_id'] );
			$this->assertContains( 'walkover_reopened', $this->events()[ $id ] ?? array() );
			$this->assertNotContains( 'override_flag', $this->events()[ $id ] ?? array() );
		}
		$this->assertSame( 12, $this->matches[7]['team_a_id'], 'Team 12 moved on into match 7 in place of team 11.' );
		$this->assertSame( 17, $this->matches[7]['team_b_id'] );
		$this->assertSame( 11, $this->matches[4]['team_a_id'], 'Team 11 lost a played match, so it drops to 2nd Chance.' );
		$override = array_values( array_filter( $this->audits(), static fn( array $row ): bool => 'match.override' === $row['action'] ) );
		$this->assertCount( 1, $override );
		$this->assertSame( array( 5, 3 ), json_decode( (string) $override[0]['after_json'], true )['reopened_match_ids'] );
	}

	public function test_a_walkover_between_two_real_teams_is_flagged_and_left_alone(): void {
		// Team 15 missed the scheduling deadline in match 3: a real result, not an automatic walkover.
		$this->bracket(
			array(
				'team_b_id'     => 15,
				'loser_team_id' => 15,
			)
		);

		$result = ProgressionService::override( 1, 'admin_decision', 12, 'Scorecard re-checked: team 12 won.', 3 );

		$this->assertIsArray( $result );
		$this->assertSame( array( 3 ), $result['flagged'] );
		$this->assertSame( 11, $this->matches[3]['winner_team_id'], 'The real walkover keeps its result.' );
		$this->assertSame( 11, $this->matches[3]['team_a_id'] );
		$this->assertSame( 11, $this->matches[7]['team_a_id'], 'Nothing after it changes.' );
		$this->assertContains( 'override_flag', $this->events()[3] ?? array() );
		$this->assertNotContains( 'walkover_reopened', $this->events()[3] ?? array() );
	}

	public function test_only_a_lone_team_with_no_loser_counts_as_an_automatic_walkover(): void {
		$base = array(
			'status'         => 'completed',
			'result_method'  => 'walkover',
			'team_a_id'      => 11,
			'team_b_id'      => null,
			'winner_team_id' => 11,
			'loser_team_id'  => null,
		);
		$this->assertTrue( ProgressionService::automatic_walkover( $base, 11 ) );
		$this->assertTrue(
			ProgressionService::automatic_walkover(
				array_merge(
					$base,
					array(
						'team_a_id' => null,
						'team_b_id' => 11,
					)
				),
				11
			)
		);
		$this->assertFalse(
			ProgressionService::automatic_walkover(
				array_merge(
					$base,
					array(
						'team_b_id'     => 15,
						'loser_team_id' => 15,
					)
				),
				11
			),
			'Two real teams.'
		);
		$this->assertFalse( ProgressionService::automatic_walkover( array_merge( $base, array( 'result_method' => 'forfeit' ) ), 11 ) );
		$this->assertFalse( ProgressionService::automatic_walkover( array_merge( $base, array( 'status' => 'open' ) ), 11 ) );
		$this->assertFalse( ProgressionService::automatic_walkover( $base, 12 ), 'Another team won it.' );
	}

	public function test_changing_auto_advance_is_audited_with_the_values_before_and_after(): void {
		$this->assertTrue( ProgressionService::set_auto_advance( false ) );
		$this->assertFalse( Settings::get( 'auto_advance' ) );
		$rows = $this->audits();
		$this->assertCount( 1, $rows );
		$this->assertSame( 'settings.auto_advance', $rows[0]['action'] );
		$this->assertSame( array( 'auto_advance' => true ), json_decode( (string) $rows[0]['before_json'], true ) );
		$this->assertSame( array( 'auto_advance' => false ), json_decode( (string) $rows[0]['after_json'], true ) );

		$this->assertTrue( ProgressionService::set_auto_advance( false ) );
		$this->assertCount( 1, $this->audits(), 'Saving the same value again writes nothing.' );
	}

	public function test_a_saved_setting_whose_audit_entry_fails_is_reported(): void {
		$this->db->when( '/INSERT INTO wp_cgc_audit_log/', null, true );

		$result = ProgressionService::set_auto_advance( false );

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'cgc_setting_not_audited', $result->get_error_code() );
		$this->assertFalse( Settings::get( 'auto_advance' ), 'The setting itself was saved.' );
	}
}
