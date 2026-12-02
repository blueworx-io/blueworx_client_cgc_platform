<?php
/**
 * The draw: preview, swap and publish.
 *
 * @package CGC\Championship
 */

declare(strict_types=1);

namespace CGC\Championship\Infrastructure;

use CGC\Championship\Clock;
use CGC\Championship\DemoMode;
use CGC\Championship\Domain\Bracket\BracketEngine;
use CGC\Championship\Domain\Bracket\SeededRandom;
use CGC\Championship\Domain\Championship\ChampionshipTemplate;
use WP_Error;

// Table names come from Schema::table(), never from input.
// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared

/**
 * Turns a group's teams into seeded, pre-linked Main and 2nd Chance fixtures (BUILD_BRIEF section 6).
 *
 * A draft draw can be re-run as often as the organiser likes. Once it is published it cannot be
 * re-run: only swaps remain, and each swap is audited. A swap is refused when a match of the group
 * has been played.
 */
final class DrawService {

	public const DRAFT   = 'draft';
	public const BYE     = 'bye';
	public const OPEN    = 'open';
	public const PENDING = 'pending_opponent';

	/**
	 * Match statuses a swap may change: nothing has been played in them.
	 *
	 * @var list<string>
	 */
	private const SWAPPABLE = array( self::DRAFT, self::BYE, self::OPEN, self::PENDING );

	/**
	 * Draws a group and saves it as a draft, replacing any earlier draft.
	 *
	 * @param int             $group_id Group id.
	 * @param string          $method   random, combined_index or manual.
	 * @param string          $policy   Bye policy: exact_size, late_entry or r1_losers_only.
	 * @param array<int, int> $manual   Team ids in the organiser's order (manual method).
	 * @param string|null     $seed     Seed text to reproduce an earlier draw. A new one is made when empty.
	 * @param int             $tenant_id Tenant.
	 * @return array{seed: string, method: string, teams: int, fixtures: int, byes: int}|WP_Error
	 */
	public static function preview( int $group_id, string $method, string $policy, array $manual = array(), ?string $seed = null, int $tenant_id = 1 ): array|WP_Error {
		if ( ! in_array( $method, array( BracketEngine::SEED_RANDOM, BracketEngine::SEED_COMBINED_INDEX, BracketEngine::SEED_MANUAL ), true ) ) {
			return new WP_Error( 'cgc_bad_method', __( 'Choose random, combined index or manual seeding.', 'cgc' ) );
		}
		if ( ! in_array( $policy, array( BracketEngine::POLICY_EXACT_SIZE, BracketEngine::POLICY_LATE_ENTRY, BracketEngine::POLICY_R1_ONLY ), true ) ) {
			return new WP_Error( 'cgc_bad_policy', __( 'Choose one of the three bye policies.', 'cgc' ) );
		}
		$seed = null === $seed || '' === trim( $seed ) ? bin2hex( random_bytes( 8 ) ) : trim( $seed );

		return StructureTransaction::run(
			$tenant_id,
			static function () use ( $group_id, $method, $policy, $manual, $seed, $tenant_id ): array|WP_Error {
				$group = GroupService::get_locked( $group_id, $tenant_id );
				if ( null === $group ) {
					return new WP_Error( 'cgc_group_not_found', __( 'That group does not exist.', 'cgc' ) );
				}
				if ( ! empty( $group['draw_published_at'] ) ) {
					return self::published_error();
				}
				$teams = GroupService::teams( $group_id, $tenant_id );
				$count = count( $teams );
				if ( $count < 2 || $count > BracketEngine::MAX_SIZE ) {
					return new WP_Error( 'cgc_group_size', __( 'A group needs between 2 and 64 teams to be drawn.', 'cgc' ) );
				}

				$order    = BracketEngine::order_teams(
					array_map(
						static fn( array $t ): array => array(
							'id'             => (int) $t['id'],
							'combined_index' => $t['combined_index'],
						),
						$teams
					),
					$method,
					$seed,
					$manual
				);
				$fixtures = BracketEngine::build( $order, $seed );

				if ( ! GroupService::reset_drafts( array( $group_id ), $tenant_id ) || ! self::insert_fixtures( $group, $order, $fixtures, $tenant_id ) ) {
					return StructureTransaction::db_error();
				}
				global $wpdb;
				$saved  = $wpdb->update(
					Schema::table( 'groups' ),
					array(
						'seeding_method' => $method,
						'bye_policy'     => $policy,
						'draw_seed'      => $seed,
						'bracket_size'   => BracketEngine::sizes( $count )['bracket_size'],
						'updated_at'     => Clock::mysql(),
					),
					array(
						'id'        => $group_id,
						'tenant_id' => $tenant_id,
					)
				);
				$logged = AuditLogger::log(
					'draw.preview',
					'group',
					$group_id,
					sprintf( 'Draft draw made with %s seeding.', $method ),
					array(
						'seeding_method' => $group['seeding_method'],
						'draw_seed'      => $group['draw_seed'],
					),
					array(
						'seeding_method' => $method,
						'draw_seed'      => $seed,
						'bye_policy'     => $policy,
						'teams'          => $count,
					),
					$tenant_id
				);
				if ( false === $saved || false === $logged ) {
					return StructureTransaction::db_error();
				}
				return array(
					'seed'     => $seed,
					'method'   => $method,
					'teams'    => $count,
					'fixtures' => count( $fixtures ),
					'byes'     => BracketEngine::sizes( $count )['byes'],
				);
			}
		);
	}

	/**
	 * Swaps the seeds of two teams in a group's draw, and writes an audit entry. Allowed on a draft
	 * and on a published draw, as long as no match of the group has been played.
	 *
	 * @param int    $group_id  Group id.
	 * @param int    $team_a    First team.
	 * @param int    $team_b    Second team.
	 * @param string $reason    Why. Required.
	 * @param int    $tenant_id Tenant.
	 * @return array{audit_id: int}|WP_Error
	 */
	public static function swap( int $group_id, int $team_a, int $team_b, string $reason, int $tenant_id = 1 ): array|WP_Error {
		if ( '' === trim( $reason ) ) {
			return new WP_Error( 'cgc_reason_needed', __( 'Give a reason for the swap. It is written to the audit log.', 'cgc' ) );
		}
		return StructureTransaction::run(
			$tenant_id,
			static function () use ( $group_id, $team_a, $team_b, $reason, $tenant_id ): array|WP_Error {
				$group = GroupService::get_locked( $group_id, $tenant_id );
				if ( null === $group ) {
					return new WP_Error( 'cgc_group_not_found', __( 'That group does not exist.', 'cgc' ) );
				}
				$teams = GroupService::teams( $group_id, $tenant_id );
				$order = array();
				foreach ( $teams as $team ) {
					if ( null !== $team['seed'] ) {
						$order[ (int) $team['seed'] - 1 ] = (int) $team['id'];
					}
				}
				ksort( $order );
				$order = array_values( $order );
				if ( array() === $order || count( $order ) !== count( $teams ) ) {
					return new WP_Error( 'cgc_no_draw', __( 'This group has no draw to change yet. Draw it first.', 'cgc' ) );
				}
				$rows = self::match_rows( $group_id, $tenant_id );
				foreach ( $rows as $row ) {
					if ( ! in_array( (string) $row['status'], self::SWAPPABLE, true ) ) {
						return new WP_Error( 'cgc_draw_played', __( 'A match in this group has been played, so its draw can no longer be changed.', 'cgc' ) );
					}
				}
				$swapped = BracketEngine::swap( $order, $team_a, $team_b );
				if ( null === $swapped ) {
					return new WP_Error( 'cgc_bad_swap', __( 'Choose two different teams from this draw.', 'cgc' ) );
				}

				$seed_a = (int) array_search( $team_a, $order, true ) + 1;
				$seed_b = (int) array_search( $team_b, $order, true ) + 1;
				if ( ! self::save_seeds( $swapped, $tenant_id ) || ! self::update_fixtures( $rows, BracketEngine::build( $swapped, (string) $group['draw_seed'] ), $tenant_id ) ) {
					return StructureTransaction::db_error();
				}
				$logged = AuditLogger::log(
					'draw.swap',
					'group',
					$group_id,
					trim( $reason ),
					array(
						'seeds' => array(
							(string) $team_a => $seed_a,
							(string) $team_b => $seed_b,
						),
					),
					array(
						'seeds'     => array(
							(string) $team_a => $seed_b,
							(string) $team_b => $seed_a,
						),
						'published' => ! empty( $group['draw_published_at'] ),
					),
					$tenant_id
				);
				if ( false === $logged ) {
					return StructureTransaction::db_error();
				}
				return array( 'audit_id' => $logged );
			}
		);
	}

	/**
	 * Publishes a draft draw: fixtures open, and the draw can no longer be re-run.
	 *
	 * @param int    $group_id  Group id.
	 * @param string $revision  The draft the organiser checked, from fixtures_revision() of the fixtures shown. A draft changed since then is refused.
	 * @param int    $tenant_id Tenant.
	 * @return array{matches: int}|WP_Error
	 */
	public static function publish( int $group_id, string $revision, int $tenant_id = 1 ): array|WP_Error {
		return StructureTransaction::run(
			$tenant_id,
			static function () use ( $group_id, $revision, $tenant_id ): array|WP_Error {
				global $wpdb;

				$group = GroupService::get_locked( $group_id, $tenant_id );
				if ( null === $group ) {
					return new WP_Error( 'cgc_group_not_found', __( 'That group does not exist.', 'cgc' ) );
				}
				if ( ! empty( $group['draw_published_at'] ) ) {
					return new WP_Error( 'cgc_already_published', __( 'This draw is already published.', 'cgc' ) );
				}
				$rows = self::match_rows( $group_id, $tenant_id );
				// Locked: a team cannot be refunded or withdrawn until the draw is published and the transaction ends.
				$teams = GroupService::teams( $group_id, $tenant_id, true );
				if ( array() === $rows || count( $teams ) < 2 ) {
					return new WP_Error( 'cgc_no_draw', __( 'Draw the group and check the preview before publishing.', 'cgc' ) );
				}
				if ( ! self::draw_matches_teams( $rows, $teams ) ) {
					return new WP_Error( 'cgc_draw_stale', __( 'The teams in this group changed after the draw (a team left or was moved). Draw it again before publishing.', 'cgc' ) );
				}
				$ineligible = self::ineligible_teams( $teams, $tenant_id );
				if ( array() !== $ineligible ) {
					return new WP_Error(
						'cgc_team_ineligible',
						sprintf(
							/* translators: %s: team names. */
							__( 'These teams no longer meet the entry rules (both players need a verified handicap and the roster must follow the rules): %s. Fix them, or move them out of the group and draw again, before publishing.', 'cgc' ),
							implode( ', ', $ineligible )
						)
					);
				}
				if ( '' === $revision || ! hash_equals( self::fixtures_revision( $rows, (string) $group['draw_seed'], (string) $group['bye_policy'] ), $revision ) ) {
					return new WP_Error( 'cgc_draw_changed', __( 'This draw was changed after you opened it, perhaps in another window. Check the draw as it is now, then publish it.', 'cgc' ) );
				}
				if ( ! BracketEngine::can_publish( count( $teams ), (string) $group['bye_policy'] ) ) {
					return new WP_Error( 'cgc_cannot_publish', __( 'This group cannot be published as it is: the default bye policy needs a group of 64, 32 or 16 teams. Move teams between groups, or choose another bye policy and draw again.', 'cgc' ) );
				}

				$now    = Clock::mysql();
				$groups = Schema::table( 'groups' );
				$done   = $wpdb->query(
					$wpdb->prepare( "UPDATE {$groups} SET draw_published_at = %s, updated_at = %s WHERE id = %d AND tenant_id = %d AND draw_published_at IS NULL", $now, $now, $group_id, $tenant_id )
				);
				if ( 1 !== $done ) {
					return new WP_Error( 'cgc_already_published', __( 'This draw is already published.', 'cgc' ) );
				}
				foreach ( $rows as $row ) {
					if ( self::DRAFT !== $row['status'] ) {
						continue;
					}
					$status = ! empty( $row['team_a_id'] ) && ! empty( $row['team_b_id'] ) ? self::OPEN : self::PENDING;
					$saved  = $wpdb->update(
						Schema::table( 'matches' ),
						array(
							'status'     => $status,
							'updated_at' => $now,
						),
						array(
							'id'        => (int) $row['id'],
							'tenant_id' => $tenant_id,
						)
					);
					if ( false === $saved ) {
						return StructureTransaction::db_error();
					}
				}
				$logged = AuditLogger::log(
					'draw.publish',
					'group',
					$group_id,
					'Draw published.',
					array( 'draw_published_at' => null ),
					array(
						'draw_published_at' => $now,
						'draw_seed'         => $group['draw_seed'],
						'seeding_method'    => $group['seeding_method'],
						'bye_policy'        => $group['bye_policy'],
						'matches'           => count( $rows ),
					),
					$tenant_id
				);
				if ( false === $logged ) {
					return StructureTransaction::db_error();
				}
				return array( 'matches' => count( $rows ) );
			}
		);
	}

	/**
	 * Names of the teams that no longer meet the entry rules (a verified captain and second player, and a
	 * roster that follows the rules). A draw with such a team cannot be published.
	 *
	 * @param list<array<string, mixed>> $teams     Teams of the group.
	 * @param int                        $tenant_id Tenant.
	 * @return list<string>
	 */
	public static function ineligible_teams( array $teams, int $tenant_id = 1 ): array {
		$names = array();
		foreach ( $teams as $team ) {
			if ( ! TeamRepository::meets_entry_rules( (int) $team['id'], $tenant_id ) ) {
				$names[] = (string) $team['name'];
			}
		}
		return $names;
	}

	/**
	 * Whether a draw's fixtures were made for exactly the teams that are in the group now.
	 *
	 * @param list<array<string, mixed>> $fixtures Match rows of the draw.
	 * @param list<array<string, mixed>> $teams    Entered teams of the group.
	 */
	public static function draw_matches_teams( array $fixtures, array $teams ): bool {
		return count( BracketEngine::structure( max( 2, count( $teams ) ) ) ) === count( $fixtures ) && self::drawn_team_ids( $fixtures ) === self::team_ids( $teams );
	}

	/**
	 * Number of teams placed in a set of fixtures: the size of the draw as it will be published.
	 *
	 * @param list<array<string, mixed>> $fixtures Rows with team_a_id and team_b_id.
	 */
	public static function drawn_team_count( array $fixtures ): int {
		return count( self::drawn_team_ids( $fixtures ) );
	}

	/**
	 * Handles a team that has left the championship (a refund withdrew it). A draft draw it was in is
	 * removed, because its teams changed: it must be drawn again. In a published draw the opponent of the
	 * team in each unplayed fixture wins by walkover and moves on to the next round. A team that waits alone
	 * in a later fixture is taken out of it, so that fixture waits for its opponent. A team that would have
	 * dropped into 2nd Chance never gets there: its loser slot stays empty. Everything is audited. Safe to
	 * run again.
	 *
	 * @param int $team_id   Team that left.
	 * @param int $tenant_id Tenant.
	 * @return array{walkovers: int, reset: bool}|WP_Error
	 */
	public static function resolve_withdrawal( int $team_id, int $tenant_id = 1 ): array|WP_Error {
		return StructureTransaction::run(
			$tenant_id,
			static function () use ( $team_id, $tenant_id ): array|WP_Error {
				$none = array(
					'walkovers' => 0,
					'reset'     => false,
				);
				$team = TeamRepository::get( $team_id, $tenant_id );
				if ( null === $team || empty( $team['group_id'] ) || ! in_array( (string) $team['status'], array( TeamRepository::WITHDRAWN, 'dq' ), true ) ) {
					return $none; // Still entered, or never in a group: the draw stands.
				}
				$group_id = (int) $team['group_id'];
				$group    = GroupService::get_locked( $group_id, $tenant_id );
				if ( null === $group ) {
					return $none;
				}
				$rows = self::match_rows( $group_id, $tenant_id );
				if ( array() === $rows ) {
					return $none;
				}
				$text = sprintf( '%s left the championship.', (string) $team['name'] );

				if ( empty( $group['draw_published_at'] ) ) {
					if ( ! GroupService::reset_drafts( array( $group_id ), $tenant_id ) || ! GroupService::refresh_bracket_size( $group_id, $tenant_id ) ) {
						return StructureTransaction::db_error();
					}
					$logged = AuditLogger::log( 'draw.reset', 'group', $group_id, $text . ' Its draft draw was removed.', array( 'fixtures' => count( $rows ) ), array( 'fixtures' => 0 ), $tenant_id );
					return false === $logged ? StructureTransaction::db_error() : array(
						'walkovers' => 0,
						'reset'     => true,
					);
				}

				$done = self::walk_over( $rows, $team_id, (string) $group['draw_seed'], $tenant_id );
				if ( null === $done ) {
					return StructureTransaction::db_error();
				}
				if ( array() === $done['walkovers'] && array() === $done['cleared'] ) {
					return $none;
				}
				$logged = AuditLogger::log(
					'draw.withdrawal',
					'team',
					$team_id,
					$text . ' The opponent in each unplayed fixture won by walkover.',
					array( 'group_id' => $group_id ),
					array(
						'walkover_match_ids' => $done['walkovers'],
						'cleared_match_ids'  => $done['cleared'],
					),
					$tenant_id
				);
				return false === $logged ? StructureTransaction::db_error() : array(
					'walkovers' => count( $done['walkovers'] ),
					'reset'     => false,
				);
			}
		);
	}

	/**
	 * Gives the opponent of a team that left a walkover in each unplayed fixture of a published draw.
	 *
	 * @param list<array<string, mixed>> $rows      Every match row of the group.
	 * @param int                        $team_id   Team that left.
	 * @param string                     $draw_seed The group's draw seed (home team of a fixture that becomes ready).
	 * @param int                        $tenant_id Tenant.
	 * @return array{walkovers: list<int>, cleared: list<int>}|null Null when the database failed.
	 */
	private static function walk_over( array $rows, int $team_id, string $draw_seed, int $tenant_id ): ?array {
		global $wpdb;

		$table    = Schema::table( 'matches' );
		$by_id    = array();
		$result   = array(
			'walkovers' => array(),
			'cleared'   => array(),
		);
		$unplayed = array( self::OPEN, self::PENDING, self::DRAFT );
		foreach ( $rows as $row ) {
			$by_id[ (int) $row['id'] ] = $row;
		}
		foreach ( $rows as $row ) {
			$in_a = (int) $row['team_a_id'] === $team_id;
			$in_b = (int) $row['team_b_id'] === $team_id;
			if ( ! ( $in_a || $in_b ) || ! in_array( (string) $row['status'], $unplayed, true ) ) {
				continue;
			}
			$rival = (int) ( $in_a ? $row['team_b_id'] : $row['team_a_id'] );
			$now   = Clock::mysql();
			if ( 0 === $rival ) {
				// Alone in a later round: the place is left empty until the opponent is known.
				$saved = $wpdb->update(
					$table,
					array(
						$in_a ? 'team_a_id' : 'team_b_id' => null,
						'home_team_id'                    => null,
						'updated_at'                      => $now,
					),
					array(
						'id'        => (int) $row['id'],
						'tenant_id' => $tenant_id,
					)
				);
				if ( false === $saved ) {
					return null;
				}
				$result['cleared'][] = (int) $row['id'];
				continue;
			}
			$saved = $wpdb->update(
				$table,
				array(
					'status'         => 'completed',
					'winner_team_id' => $rival,
					'loser_team_id'  => $team_id,
					'result_method'  => 'walkover',
					'completed_at'   => $now,
					'updated_at'     => $now,
				),
				array(
					'id'        => (int) $row['id'],
					'tenant_id' => $tenant_id,
				)
			);
			if ( false === $saved ) {
				return null;
			}
			$result['walkovers'][] = (int) $row['id'];
			$next                  = (int) $row['next_match_id'];
			if ( 0 === $next || ! isset( $by_id[ $next ] ) ) {
				continue;
			}
			$column  = 1 === (int) $row['next_slot'] ? 'team_a_id' : 'team_b_id';
			$target  = $by_id[ $next ];
			$changes = array(
				$column      => $rival,
				'updated_at' => $now,
			);
			$other   = (int) ( 'team_a_id' === $column ? $target['team_b_id'] : $target['team_a_id'] );
			if ( $other > 0 ) {
				// Both teams are known now: the fixture opens, with a random home team that comes from the draw seed.
				$key                     = BracketEngine::key( (string) $target['bracket'], (int) $target['round_no'], (int) $target['slot'] );
				$side                    = ( new SeededRandom( $draw_seed . ':home:' . $key ) )->between( 0, 1 );
				$changes['status']       = self::OPEN;
				$changes['home_team_id'] = 0 === $side ? ( 'team_a_id' === $column ? $rival : $other ) : ( 'team_a_id' === $column ? $other : $rival );
			}
			if ( false === $wpdb->update(
				$table,
				$changes,
				array(
					'id'        => $next,
					'tenant_id' => $tenant_id,
				)
			) ) {
				return null;
			}
			$by_id[ $next ] = array_merge( $target, $changes );
		}
		return $result;
	}

	/**
	 * The home team of a fixture after a swap. A draw keeps the home side it already has: a draw made
	 * before home teams came from the seed must not have its home teams changed by an unrelated swap.
	 *
	 * @param array<string, mixed> $row     The stored match row.
	 * @param array<string, mixed> $fixture The rebuilt fixture.
	 */
	private static function kept_home( array $row, array $fixture ): ?int {
		$home = (int) ( $row['home_team_id'] ?? 0 );
		if ( 0 === $home ) {
			return $fixture['home_team'];
		}
		if ( (int) $row['team_a_id'] === $home ) {
			return $fixture['team_a'];
		}
		if ( (int) $row['team_b_id'] === $home ) {
			return $fixture['team_b'];
		}
		return $fixture['home_team'];
	}

	/**
	 * A short code for a set of fixtures: it changes when the draw is run again or two teams are
	 * swapped. The screen works it out from the very fixtures it shows, and the publish form carries
	 * it, so only the draft the organiser looked at is published.
	 *
	 * @param list<array<string, mixed>> $fixtures Rows with bracket, round_no, slot, team_a_id, team_b_id and home_team_id.
	 * @param string                     $seed     The group's stored draw seed.
	 * @param string                     $policy   The group's bye policy: publishing under another policy needs a fresh look.
	 */
	public static function fixtures_revision( array $fixtures, string $seed, string $policy ): string {
		$lines = array();
		foreach ( $fixtures as $fixture ) {
			$lines[] = implode(
				':',
				array(
					(string) $fixture['bracket'],
					(int) $fixture['round_no'],
					(int) $fixture['slot'],
					(int) $fixture['team_a_id'],
					(int) $fixture['team_b_id'],
					(int) $fixture['home_team_id'],
				)
			);
		}
		sort( $lines );
		return substr( hash( 'sha256', $seed . '#' . $policy . '#' . implode( '|', $lines ) ), 0, 20 );
	}

	/**
	 * Sorted ids of every team placed in the fixtures.
	 *
	 * @param list<array<string, mixed>> $rows Match rows.
	 * @return array<int, int>
	 */
	private static function drawn_team_ids( array $rows ): array {
		$ids = array();
		foreach ( $rows as $row ) {
			foreach ( array( 'team_a_id', 'team_b_id' ) as $column ) {
				if ( ! empty( $row[ $column ] ) ) {
					$ids[ (int) $row[ $column ] ] = (int) $row[ $column ];
				}
			}
		}
		sort( $ids );
		return $ids;
	}

	/**
	 * Sorted ids of some teams.
	 *
	 * @param list<array<string, mixed>> $teams Teams.
	 * @return array<int, int>
	 */
	private static function team_ids( array $teams ): array {
		$ids = array_map( static fn( array $team ): int => (int) $team['id'], $teams );
		sort( $ids );
		return $ids;
	}

	/**
	 * A group's fixtures with team names, Main first, for the screen.
	 *
	 * @param int $group_id  Group id.
	 * @param int $tenant_id Tenant.
	 * @return list<array<string, mixed>>
	 */
	public static function fixtures( int $group_id, int $tenant_id = 1 ): array {
		global $wpdb;

		$matches = Schema::table( 'matches' );
		$teams   = Schema::table( 'teams' );
		$rows    = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT m.id, m.bracket, m.round_no, m.slot, m.code, m.status, m.team_a_id, m.team_b_id, m.home_team_id, m.next_match_id, m.loser_next_match_id,
					m.deadline_at, ta.name AS team_a_name, ta.seed AS team_a_seed, tb.name AS team_b_name, tb.seed AS team_b_seed
				FROM {$matches} m LEFT JOIN {$teams} ta ON ta.id = m.team_a_id LEFT JOIN {$teams} tb ON tb.id = m.team_b_id
				WHERE m.group_id = %d AND m.tenant_id = %d
				ORDER BY CASE WHEN m.bracket = 'main' THEN 0 ELSE 1 END, m.round_no ASC, m.slot ASC",
				$group_id,
				$tenant_id
			),
			ARRAY_A
		);
		return is_array( $rows ) ? array_values( $rows ) : array();
	}

	/**
	 * The error for a draw that is already published.
	 */
	private static function published_error(): WP_Error {
		return new WP_Error( 'cgc_draw_published', __( 'This draw is published, so it can no longer be run again. You can still swap two teams, and each swap is audited.', 'cgc' ) );
	}

	/**
	 * Every match row of a group.
	 *
	 * @param int $group_id  Group id.
	 * @param int $tenant_id Tenant.
	 * @return list<array<string, mixed>>
	 */
	private static function match_rows( int $group_id, int $tenant_id ): array {
		global $wpdb;

		$table = Schema::table( 'matches' );
		$rows  = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} WHERE group_id = %d AND tenant_id = %d ORDER BY id ASC", $group_id, $tenant_id ), ARRAY_A );
		return is_array( $rows ) ? array_values( $rows ) : array();
	}

	/**
	 * Saves team seeds: the first team in the list is seed 1.
	 *
	 * @param array<int, int> $order     Team ids by seed.
	 * @param int             $tenant_id Tenant.
	 */
	private static function save_seeds( array $order, int $tenant_id ): bool {
		global $wpdb;

		foreach ( $order as $i => $team_id ) {
			$done = $wpdb->update(
				Schema::table( 'teams' ),
				array(
					'seed'       => $i + 1,
					'updated_at' => Clock::mysql(),
				),
				array(
					'id'        => $team_id,
					'tenant_id' => $tenant_id,
				)
			);
			if ( false === $done ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Saves seeds, rounds and fixtures of a fresh draft draw, then links the fixtures to each other.
	 *
	 * @param array<string, mixed>       $group     Group row.
	 * @param array<int, int>            $order     Team ids by seed.
	 * @param list<array<string, mixed>> $fixtures  Fixtures from BracketEngine::build().
	 * @param int                        $tenant_id Tenant.
	 */
	private static function insert_fixtures( array $group, array $order, array $fixtures, int $tenant_id ): bool {
		global $wpdb;

		if ( ! self::save_seeds( $order, $tenant_id ) ) {
			return false;
		}
		$sizes   = BracketEngine::sizes( count( $order ) );
		$windows = self::windows( $group, $sizes, $tenant_id );
		$prefix  = self::code_prefix( $group, $tenant_id );
		$now     = Clock::mysql();

		foreach ( array(
			'main'          => $sizes['main_rounds'],
			'second_chance' => $sizes['second_chance_rounds'],
		) as $bracket => $rounds ) {
			for ( $round = 1; $round <= $rounds; $round++ ) {
				$window = $windows[ $bracket ][ $round ] ?? array( null, null );
				$ok     = $wpdb->insert(
					Schema::table( 'rounds' ),
					self::base_row( $tenant_id ) + array(
						'stage_id'  => (int) $group['stage_id'],
						'group_id'  => (int) $group['id'],
						'bracket'   => $bracket,
						'round_no'  => $round,
						'opens_at'  => $window[0],
						'closes_at' => $window[1],
					)
				);
				if ( false === $ok ) {
					return false;
				}
			}
		}

		$ids = array();
		foreach ( $fixtures as $fixture ) {
			$window = $windows[ $fixture['bracket'] ][ $fixture['round'] ] ?? array( null, null );
			$is_bye = 'bye' === $fixture['status'];
			$ok     = $wpdb->insert(
				Schema::table( 'matches' ),
				self::base_row( $tenant_id ) + array(
					'stage_id'       => (int) $group['stage_id'],
					'group_id'       => (int) $group['id'],
					'bracket'        => (string) $fixture['bracket'],
					'round_no'       => (int) $fixture['round'],
					'slot'           => (int) $fixture['slot'],
					'code'           => $prefix . '-' . ( 'main' === $fixture['bracket'] ? 'M' : 'S' ) . '-R' . $fixture['round'] . '-' . sprintf( '%02d', $fixture['slot'] ),
					'team_a_id'      => $fixture['team_a'],
					'team_b_id'      => $fixture['team_b'],
					'home_team_id'   => $fixture['home_team'],
					'status'         => $is_bye ? self::BYE : self::DRAFT,
					'deadline_at'    => $window[1],
					'winner_team_id' => $is_bye ? $fixture['team_a'] : null,
					'result_method'  => $is_bye ? 'bye' : null,
					'completed_at'   => $is_bye ? $window[0] : null, // A bye finishes when its round opens [OPEN].
					'source'         => 'admin',
				)
			);
			if ( false === $ok ) {
				return false;
			}
			$ids[ $fixture['key'] ] = (int) $wpdb->insert_id;
		}

		foreach ( $fixtures as $fixture ) {
			$next  = $fixture['next'];
			$loser = $fixture['loser_next'];
			if ( null === $next && null === $loser ) {
				continue;
			}
			$done = $wpdb->update(
				Schema::table( 'matches' ),
				array(
					'next_match_id'       => null === $next ? null : $ids[ BracketEngine::key( $next['bracket'], $next['round'], $next['slot'] ) ],
					'next_slot'           => null === $next ? null : ( 'a' === $next['side'] ? 1 : 2 ),
					'loser_next_match_id' => null === $loser ? null : $ids[ BracketEngine::key( $loser['bracket'], $loser['round'], $loser['slot'] ) ],
					'loser_next_slot'     => null === $loser ? null : ( 'a' === $loser['side'] ? 1 : 2 ),
				),
				array( 'id' => $ids[ $fixture['key'] ] )
			);
			if ( false === $done ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Updates the teams in existing fixtures after a swap. Statuses and links are not touched.
	 *
	 * @param list<array<string, mixed>> $rows      Existing match rows.
	 * @param list<array<string, mixed>> $fixtures  Fixtures rebuilt from the new order.
	 * @param int                        $tenant_id Tenant.
	 */
	private static function update_fixtures( array $rows, array $fixtures, int $tenant_id ): bool {
		global $wpdb;

		$by_key = array();
		foreach ( $rows as $row ) {
			$by_key[ BracketEngine::key( (string) $row['bracket'], (int) $row['round_no'], (int) $row['slot'] ) ] = $row;
		}
		foreach ( $fixtures as $fixture ) {
			$row = $by_key[ $fixture['key'] ] ?? null;
			if ( null === $row ) {
				return false;
			}
			$is_bye = 'bye' === $fixture['status'];
			$wanted = array(
				'team_a_id'      => $fixture['team_a'],
				'team_b_id'      => $fixture['team_b'],
				'home_team_id'   => self::kept_home( $row, $fixture ),
				'winner_team_id' => $is_bye ? $fixture['team_a'] : null,
			);
			$same   = true;
			foreach ( $wanted as $column => $value ) {
				if ( ( null === $row[ $column ] ? null : (int) $row[ $column ] ) !== $value ) {
					$same = false;
				}
			}
			if ( $same ) {
				continue;
			}
			// A fixture whose two teams are now both known is open on a published draw.
			$wanted['updated_at'] = Clock::mysql();
			if ( self::PENDING === $row['status'] && null !== $fixture['team_a'] && null !== $fixture['team_b'] ) {
				$wanted['status'] = self::OPEN;
			}
			$done = $wpdb->update(
				Schema::table( 'matches' ),
				$wanted,
				array(
					'id'        => (int) $row['id'],
					'tenant_id' => $tenant_id,
				)
			);
			if ( false === $done ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Opening and closing time of each round, in UTC, from the date grid.
	 *
	 * @param array<string, mixed> $group     Group row.
	 * @param array<string, int>   $sizes     From BracketEngine::sizes().
	 * @param int                  $tenant_id Tenant.
	 * @return array<string, array<int, array{0: string, 1: string}>>
	 */
	private static function windows( array $group, array $sizes, int $tenant_id ): array {
		$tournament = GroupService::tournament_of_stage( (int) $group['stage_id'], $tenant_id );
		$start      = TournamentRepository::start_date( $tournament, $tenant_id )->format( 'Y-m-d' );
		$shift      = ChampionshipTemplate::shift_days( $start );
		$out        = array();
		foreach ( array(
			'main'          => $sizes['main_rounds'],
			'second_chance' => $sizes['second_chance_rounds'],
		) as $bracket => $rounds ) {
			for ( $round = 1; $round <= $rounds; $round++ ) {
				$window = ChampionshipTemplate::round_window( $bracket, $round, $rounds, $shift );
				if ( null !== $window ) {
					$out[ $bracket ][ $round ] = array( ChampionshipTemplate::utc( $window['start'], false ), ChampionshipTemplate::utc( $window['end'], true ) );
				}
			}
		}
		return $out;
	}

	/**
	 * Match code start, such as CGC27-NW-G2: season, region and the group's number in its region.
	 *
	 * @param array<string, mixed> $group     Group row.
	 * @param int                  $tenant_id Tenant.
	 */
	private static function code_prefix( array $group, int $tenant_id ): string {
		global $wpdb;

		$tournament = GroupService::tournament_of_stage( (int) $group['stage_id'], $tenant_id );
		$row        = TournamentRepository::get( $tournament, $tenant_id );
		$year       = null === $row ? 0 : (int) $row['season_year'];
		$region     = GroupService::get( (int) $group['id'], $tenant_id );
		$code       = 'XX';
		foreach ( ChampionshipTemplate::regions() as $candidate ) {
			if ( null !== $region && ( $region['region_name'] ?? '' ) === $candidate['name'] ) {
				$code = $candidate['code'];
			}
		}
		$groups  = Schema::table( 'groups' );
		$ordinal = (int) $wpdb->get_var(
			$wpdb->prepare( "SELECT COUNT(*) FROM {$groups} WHERE stage_id = %d AND tenant_id = %d AND region_id = %d AND id <= %d", (int) $group['stage_id'], $tenant_id, (int) $group['region_id'], (int) $group['id'] )
		);
		return 'CGC' . sprintf( '%02d', $year % 100 ) . '-' . $code . '-G' . max( 1, $ordinal );
	}

	/**
	 * Columns every row shares.
	 *
	 * @param int $tenant_id Tenant.
	 * @return array<string, mixed>
	 */
	private static function base_row( int $tenant_id ): array {
		$now = Clock::mysql();
		return array(
			'tenant_id'  => $tenant_id,
			'created_at' => $now,
			'updated_at' => $now,
			'is_demo'    => DemoMode::enabled() ? 1 : 0,
		);
	}
}
