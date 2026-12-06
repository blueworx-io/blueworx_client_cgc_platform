<?php
/**
 * What an organiser's override changes further down the bracket, against a scripted database.
 *
 * @package CGC\Championship
 */

declare(strict_types=1);

namespace CGC\Championship\Tests\Unit;

use CGC\Championship\Infrastructure\MatchTransaction;
use CGC\Championship\Infrastructure\ProgressionService;
use CGC\Championship\Tests\Support\FakeWpdb;
use PHPUnit\Framework\TestCase;

/**
 * BUILD_BRIEF section 6, manual override: only unplayed later matches are changed, and keeping the winner changes
 * nothing downstream. Main Round 1 match 1 (teams 11 and 12) feeds Main Round 2 match 3 (slot 1) with its winner
 * and 2nd Chance Round 1 match 4 (slot 1) with its loser.
 */
final class OverrideCascadeTest extends TestCase {

	/**
	 * Scripted database.
	 *
	 * @var FakeWpdb
	 */
	private FakeWpdb $db;

	/**
	 * Match rows by id, as the scripted database returns them.
	 *
	 * @var array<int, array<string, mixed>>
	 */
	private array $matches = array();

	protected function setUp(): void {
		$this->db        = new FakeWpdb();
		$GLOBALS['wpdb'] = $this->db; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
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
	 * Scripts match 1 and its two later matches.
	 *
	 * @param array<string, mixed> $first  Match 1 columns.
	 * @param array<string, mixed> $main   Match 3 columns (Main Round 2).
	 * @param array<string, mixed> $second Match 4 columns (2nd Chance Round 1).
	 */
	private function bracket( array $first, array $main, array $second ): void {
		$this->matches = array(
			1 => self::row(
				1,
				array_merge(
					array(
						'status'              => 'completed',
						'team_a_id'           => 11,
						'team_b_id'           => 12,
						'next_match_id'       => 3,
						'next_slot'           => 1,
						'loser_next_match_id' => 4,
						'loser_next_slot'     => 1,
					),
					$first
				)
			),
			3 => self::row( 3, array_merge( array( 'round_no' => 2 ), $main ) ),
			4 => self::row( 4, array_merge( array( 'bracket' => 'second_chance' ), $second ) ),
		);
	}

	/**
	 * Updates written to one match.
	 *
	 * @param int $id Match id.
	 * @return list<array<string, mixed>> The values of each update.
	 */
	private function updates_to( int $id ): array {
		$out = array();
		foreach ( $this->db->updates as $update ) {
			if ( 'wp_cgc_matches' === $update[0] && (int) ( $update[2]['id'] ?? 0 ) === $id ) {
				$out[] = $update[1];
			}
		}
		return $out;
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

	public function test_an_override_never_puts_a_team_into_a_match_that_is_already_finished(): void {
		// Match 1 was a double forfeit, so match 3 gave its other team (15) a walkover and is finished.
		$this->bracket(
			array( 'result_method' => 'double_forfeit' ),
			array(
				'status'         => 'completed',
				'team_b_id'      => 15,
				'winner_team_id' => 15,
				'result_method'  => 'walkover',
			),
			array(
				'status'    => 'pending_opponent',
				'team_b_id' => 13,
			)
		);

		$result = ProgressionService::override( 1, 'walkover', 11, 'Team 12 never contacted Team 11.', 3 );

		$this->assertIsArray( $result );
		foreach ( $this->updates_to( 3 ) as $values ) {
			$this->assertArrayNotHasKey( 'team_a_id', $values, 'The finished match 3 must not get a team.' );
			$this->assertArrayNotHasKey( 'team_b_id', $values, 'The finished match 3 must not get a team.' );
		}
		$this->assertSame( array( 3 ), $result['flagged'], 'The finished match is flagged for the organiser.' );
		$this->assertContains( 'override_flag', $this->events()[3] ?? array() );
	}

	public function test_an_override_that_keeps_the_winner_leaves_the_later_matches_alone(): void {
		// Team 11 beat team 12; team 11 is arranging match 3 and team 12 has an open 2nd Chance match.
		$this->bracket(
			array(
				'winner_team_id' => 11,
				'loser_team_id'  => 12,
				'result_method'  => 'regulation',
			),
			array(
				'status'       => 'proposing',
				'team_a_id'    => 11,
				'team_b_id'    => 15,
				'home_team_id' => 15,
			),
			array(
				'status'    => 'open',
				'team_a_id' => 12,
				'team_b_id' => 13,
			)
		);

		$result = ProgressionService::override( 1, 'admin_decision', 11, 'Scorecard lost; result confirmed by the referee.', 3 );

		$this->assertIsArray( $result );
		$this->assertSame( array(), $this->updates_to( 3 ), 'Match 3 is not reset.' );
		$this->assertSame( array(), $this->updates_to( 4 ), 'The 2nd Chance match is not reset.' );
		$this->assertSame( array(), $this->db->matching( '/UPDATE wp_cgc_match_proposals .* match_id = 3 /' ), 'The proposals of match 3 stay open.' );
		$this->assertArrayNotHasKey( 3, $this->events() );
		$this->assertSame( array(), $result['flagged'] );
		$this->assertSame( 'admin_override', $this->updates_to( 1 )[0]['result_method'] ?? null, 'The new method is saved.' );
	}

	public function test_keeping_the_winner_but_ending_as_a_walkover_only_takes_the_loser_out_of_2nd_chance(): void {
		// A played match becomes a walkover: the loser did not play, so it leaves 2nd Chance; the winner's match stays.
		$this->bracket(
			array(
				'winner_team_id' => 11,
				'loser_team_id'  => 12,
				'result_method'  => 'regulation',
			),
			array(
				'status'       => 'proposing',
				'team_a_id'    => 11,
				'team_b_id'    => 15,
				'home_team_id' => 15,
			),
			array(
				'status'    => 'open',
				'team_a_id' => 12,
				'team_b_id' => 13,
			)
		);

		$result = ProgressionService::override( 1, 'walkover', 11, 'Team 12 did not turn up; the card was entered by mistake.', 3 );

		$this->assertIsArray( $result );
		$this->assertSame( array(), $this->updates_to( 3 ), 'Match 3 is not reset.' );
		$vacated = array_filter( $this->updates_to( 4 ), static fn( array $values ): bool => array_key_exists( 'team_a_id', $values ) && null === $values['team_a_id'] );
		$this->assertNotEmpty( $vacated, 'Team 12 is taken out of its 2nd Chance place.' );
	}
}
