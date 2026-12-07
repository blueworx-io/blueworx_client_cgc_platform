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
	 * Statuses of a fixture nobody has finished: a team that leaves gives its opponent a walkover in each of them,
	 * including the ones the teams are arranging (dates proposed or agreed, suspended, waiting for the organiser).
	 *
	 * @var list<string>
	 */
	private const UNPLAYED = array( self::DRAFT, self::OPEN, self::PENDING, 'proposing', 'agreed', 'suspended', 'awaiting_admin' );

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
							'place'          => (string) $t['country'] . '|' . (string) $t['city'],
						),
						$teams
					),
					$method,
					$seed,
					$manual
				);
				$fixtures = BracketEngine::build( $order, $seed, $policy );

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
				if ( ! self::draw_matches_teams( $rows, $teams, (string) $group['bye_policy'] ) ) {
					return new WP_Error( 'cgc_draw_stale', __( 'The teams in this group changed after the draw (a team left or was moved), so two teams cannot be swapped now. Run the draw again if it is not published; for a published draw, use the Update the draw button.', 'cgc' ) );
				}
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
				if ( ! self::save_seeds( $swapped, $tenant_id ) || ! self::update_fixtures( $rows, BracketEngine::build( $swapped, (string) $group['draw_seed'], (string) $group['bye_policy'] ), $tenant_id ) ) {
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
		$published = StructureTransaction::run(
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
				// Locked: a team cannot be refunded or withdrawn until the draw is published and the transaction ends.
				// The ids come first, from a locking read with no subquery (the team list below has a plain-read subquery over members and players).
				$team_ids = GroupService::locked_team_ids( $group_id, $tenant_id );
				// The members and players the entry rules read are locked too, before any plain read starts this transaction's snapshot.
				if ( null === $team_ids || ! TeamRepository::lock_roster( $team_ids, $tenant_id ) ) {
					return StructureTransaction::db_error();
				}
				$teams = GroupService::teams( $group_id, $tenant_id, true );
				$rows  = self::match_rows( $group_id, $tenant_id );
				if ( array() === $rows || count( $teams ) < 2 ) {
					return new WP_Error( 'cgc_no_draw', __( 'Draw the group and check the preview before publishing.', 'cgc' ) );
				}
				if ( ! self::draw_matches_teams( $rows, $teams, (string) $group['bye_policy'] ) ) {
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
					return new WP_Error( 'cgc_cannot_publish', __( 'This group cannot be published as it is: the default bye policy needs a group of 2 to 64 teams.', 'cgc' ) );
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
		if ( ! is_wp_error( $published ) ) {
			// The match jobs (round opening, reminders, deadlines) are scheduled once the draw is saved.
			do_action( 'cgc_draw_published', $group_id, $tenant_id );
		}
		return $published;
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
	 * @param string                     $policy   The group's bye policy.
	 */
	public static function draw_matches_teams( array $fixtures, array $teams, string $policy = BracketEngine::POLICY_EXACT_SIZE ): bool {
		return count( BracketEngine::structure( max( 2, count( $teams ) ), $policy ) ) === count( $fixtures ) && self::drawn_team_ids( $fixtures ) === self::team_ids( $teams );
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
	 * Handles a team that has left the championship (a refund withdrew it). A draft draw that holds it is
	 * removed, because its teams changed: it must be drawn again. A draw that never held it is kept. In a
	 * published draw each unplayed fixture of the team ends as a walkover for its opponent, who moves on to
	 * the next round. Two opponents that both left are a double forfeit: nobody wins, and the next-round
	 * opponent gets a walkover in turn. A team waiting alone in a later fixture is taken out of it, so that
	 * fixture waits for its opponent. A team that would have dropped into 2nd Chance never gets there: its
	 * loser slot stays empty. Everything is audited. Safe to run again, and nothing is done for a failed read.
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
				if ( null === $team ) {
					return Db::last_query_failed() ? StructureTransaction::db_error() : $none;
				}
				if ( empty( $team['group_id'] ) || ! in_array( (string) $team['status'], array( TeamRepository::WITHDRAWN, 'dq' ), true ) ) {
					return $none; // Still entered, or never in a group: the draw stands.
				}
				$group_id = (int) $team['group_id'];
				$group    = GroupService::get_locked( $group_id, $tenant_id );
				if ( null === $group ) {
					return Db::last_query_failed() ? StructureTransaction::db_error() : $none;
				}
				$rows = self::match_rows( $group_id, $tenant_id );
				if ( Db::last_query_failed() ) {
					return StructureTransaction::db_error();
				}
				if ( ! in_array( $team_id, self::drawn_team_ids( $rows ), true ) ) {
					return $none; // The draw never held this team, so it is not touched.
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
				if ( array() === $done['walkovers'] && array() === $done['forfeits'] && array() === $done['cleared'] ) {
					return $none;
				}
				$logged = AuditLogger::log(
					'draw.withdrawal',
					'team',
					$team_id,
					$text . ' The opponent in each unplayed fixture won by walkover.',
					array( 'group_id' => $group_id ),
					array(
						'walkover_match_ids'       => $done['walkovers'],
						'double_forfeit_match_ids' => $done['forfeits'],
						'cleared_match_ids'        => $done['cleared'],
					),
					$tenant_id
				);
				return false === $logged ? StructureTransaction::db_error() : array(
					'walkovers' => count( $done['walkovers'] ) + count( $done['forfeits'] ),
					'reset'     => false,
				);
			}
		);
	}

	/**
	 * Teams of a group that have left but are still in a fixture that has not been played: they need
	 * resolve_withdrawal(), for example because it failed when the refund was made.
	 *
	 * @param int $group_id  Group id.
	 * @param int $tenant_id Tenant.
	 * @return array<int, string> Team id => name. Empty when nothing is pending or a read failed.
	 */
	public static function withdrawn_in_draw( int $group_id, int $tenant_id = 1 ): array {
		return self::pending_withdrawals( $group_id, $tenant_id ) ?? array();
	}

	/**
	 * Runs resolve_withdrawal() for every team of a group that has left but is still in an unplayed fixture.
	 * It does not touch any payment, so it can be used when the update after a refund failed.
	 *
	 * @param int $group_id  Group id.
	 * @param int $tenant_id Tenant.
	 * @return array{teams: int}|WP_Error teams is how many teams were settled: 0 means there was nothing to do.
	 */
	public static function repair_withdrawals( int $group_id, int $tenant_id = 1 ): array|WP_Error {
		$pending = self::pending_withdrawals( $group_id, $tenant_id );
		if ( null === $pending ) {
			return StructureTransaction::db_error();
		}
		foreach ( array_keys( $pending ) as $team_id ) {
			$done = self::resolve_withdrawal( $team_id, $tenant_id );
			if ( is_wp_error( $done ) ) {
				return $done;
			}
		}
		return array( 'teams' => count( $pending ) );
	}

	/**
	 * The teams that have left and are still in an unplayed fixture of a group.
	 *
	 * @param int $group_id  Group id.
	 * @param int $tenant_id Tenant.
	 * @return array<int, string>|null Team id => name, or null when a read failed.
	 */
	private static function pending_withdrawals( int $group_id, int $tenant_id ): ?array {
		global $wpdb;

		$teams = Schema::table( 'teams' );
		$left  = $wpdb->get_results(
			$wpdb->prepare( "SELECT id, name FROM {$teams} WHERE group_id = %d AND tenant_id = %d AND status IN ( 'withdrawn', 'dq' )", $group_id, $tenant_id ),
			ARRAY_A
		);
		if ( ! is_array( $left ) || Db::last_query_failed() ) {
			return null;
		}
		if ( array() === $left ) {
			return array();
		}
		$rows = self::match_rows( $group_id, $tenant_id );
		if ( Db::last_query_failed() ) {
			return null;
		}
		$still_in = array();
		foreach ( $rows as $row ) {
			if ( in_array( (string) $row['status'], self::UNPLAYED, true ) ) {
				foreach ( array( 'team_a_id', 'team_b_id' ) as $column ) {
					$still_in[ (int) $row[ $column ] ] = true;
				}
			}
		}
		$out = array();
		foreach ( $left as $team ) {
			if ( isset( $still_in[ (int) $team['id'] ] ) ) {
				$out[ (int) $team['id'] ] = (string) $team['name'];
			}
		}
		return $out;
	}
	/**
	 * Ids of the teams in these fixtures that have left the championship, with the one just withdrawn.
	 *
	 * @param list<array<string, mixed>> $rows      Every match row of the group.
	 * @param int                        $team_id   Team that just left.
	 * @param int                        $tenant_id Tenant.
	 * @return array<int, true>|null Null when the read failed.
	 */
	private static function gone_team_ids( array $rows, int $team_id, int $tenant_id ): ?array {
		global $wpdb;

		$gone = array( $team_id => true );
		$ids  = self::drawn_team_ids( $rows );
		if ( array() === $ids ) {
			return $gone;
		}
		$teams = Schema::table( 'teams' );
		$list  = implode( ',', array_map( 'intval', $ids ) );
		$found = $wpdb->get_results( $wpdb->prepare( "SELECT id, status FROM {$teams} WHERE tenant_id = %d AND id IN ( {$list} )", $tenant_id ), ARRAY_A );
		if ( ! is_array( $found ) || Db::last_query_failed() ) {
			return null;
		}
		foreach ( $found as $row ) {
			if ( in_array( (string) $row['status'], array( TeamRepository::WITHDRAWN, 'dq' ), true ) ) {
				$gone[ (int) $row['id'] ] = true;
			}
		}
		return $gone;
	}

	/**
	 * Whether nobody can still arrive in an empty place. A winner feeder is finished (a bye, or a played
	 * match) and its winner is not coming: no winner, or a winner that has left and was taken out of the
	 * place. A loser feeder (Main Round 1 into 2nd Chance) ended by a walkover or a double forfeit: its loser
	 * left, or there was none.
	 *
	 * @param list<array<string, mixed>> $rows     Match rows.
	 * @param int                        $match_id Match with the empty place.
	 * @param int                        $slot     1 for team A, 2 for team B.
	 * @param array<int, true>           $gone     Teams that have left.
	 */
	private static function feeder_is_dead( array $rows, int $match_id, int $slot, array $gone ): bool {
		foreach ( $rows as $row ) {
			if ( (int) $row['next_match_id'] === $match_id && (int) $row['next_slot'] === $slot ) {
				$winner = (int) ( $row['winner_team_id'] ?? 0 );
				return in_array( (string) $row['status'], array( 'completed', self::BYE ), true ) && ( 0 === $winner || isset( $gone[ $winner ] ) );
			}
			if ( (int) ( $row['loser_next_match_id'] ?? 0 ) === $match_id && (int) ( $row['loser_next_slot'] ?? 0 ) === $slot ) {
				// Dead when the loser feeder ended without a loser coming, or its loser has since left (a played match whose loser withdrew).
				$loser = (int) ( $row['loser_team_id'] ?? 0 );
				return 'completed' === (string) $row['status'] && ( in_array( (string) ( $row['result_method'] ?? '' ), array( 'walkover', 'double_forfeit', 'coin_toss' ), true ) || ( $loser > 0 && isset( $gone[ $loser ] ) ) );
			}
		}
		return false;
	}
	/**
	 * Settles every unplayed fixture that holds a team that left, until nothing more changes: the opponent
	 * of a team that left wins by walkover and moves on, two teams that left are a double forfeit (and the
	 * next opponent then gets a walkover), and a team that left while waiting alone is taken out of its place.
	 * A fixture that was played is never changed. The team that finished first is home in the next fixture;
	 * the draw seed picks when they finished together.
	 *
	 * @param list<array<string, mixed>> $rows      Every match row of the group.
	 * @param int                        $team_id   Team that left.
	 * @param string                     $draw_seed The group's draw seed.
	 * @param int                        $tenant_id Tenant.
	 * @return array{walkovers: list<int>, forfeits: list<int>, cleared: list<int>}|null Null when the database failed.
	 */
	private static function walk_over( array $rows, int $team_id, string $draw_seed, int $tenant_id ): ?array {
		global $wpdb;

		$gone = self::gone_team_ids( $rows, $team_id, $tenant_id );
		if ( null === $gone ) {
			return null;
		}
		$table    = Schema::table( 'matches' );
		$result   = array(
			'walkovers' => array(),
			'forfeits'  => array(),
			'cleared'   => array(),
		);
		$unplayed = self::UNPLAYED;
		$by_id    = array();
		foreach ( $rows as $i => $row ) {
			$by_id[ (int) $row['id'] ] = $i;
		}
		do {
			$changed = false;
			foreach ( array_keys( $rows ) as $i ) {
				$row = $rows[ $i ];
				if ( ! in_array( (string) $row['status'], $unplayed, true ) ) {
					continue;
				}
				$id    = (int) $row['id'];
				$a     = (int) $row['team_a_id'];
				$b     = (int) $row['team_b_id'];
				$in_a  = $a > 0 && ! isset( $gone[ $a ] );
				$in_b  = $b > 0 && ! isset( $gone[ $b ] );
				$out_a = $a > 0 ? isset( $gone[ $a ] ) : self::feeder_is_dead( $rows, $id, 1, $gone );
				$out_b = $b > 0 ? isset( $gone[ $b ] ) : self::feeder_is_dead( $rows, $id, 2, $gone );
				$now   = Clock::mysql();
				$where = array(
					'id'        => $id,
					'tenant_id' => $tenant_id,
				);

				if ( ( $in_a && $out_b ) || ( $in_b && $out_a ) ) {
					$winner = $in_a ? $a : $b;
					$loser  = $in_a ? $b : $a;
					$set    = array(
						'status'         => 'completed',
						'winner_team_id' => $winner,
						'loser_team_id'  => $loser > 0 ? $loser : null,
						'result_method'  => 'walkover',
						'completed_at'   => $now,
						'updated_at'     => $now,
					);
					if ( false === $wpdb->update( $table, $set, $where ) ) {
						return null;
					}
					$rows[ $i ]            = array_merge( $row, $set );
					$result['walkovers'][] = $id;
					$changed               = true;

					$next = (int) $row['next_match_id'];
					if ( $next > 0 && isset( $by_id[ $next ] ) ) {
						$target = $rows[ $by_id[ $next ] ];
						$column = 1 === (int) $row['next_slot'] ? 'team_a_id' : 'team_b_id';
						$other  = (int) ( 'team_a_id' === $column ? $target['team_b_id'] : $target['team_a_id'] );
						$change = array(
							$column      => $winner,
							'updated_at' => $now,
						);
						if ( $other > 0 ) {
							// Both teams are known: the fixture opens. The earlier finisher is home; a tie is a random pick from the draw seed.
							$change['status']       = self::OPEN;
							$change['home_team_id'] = self::home_after_walkover( $rows, $next, $id, $winner, $other, $now, $draw_seed, $target );
						}
						if ( false === $wpdb->update(
							$table,
							$change,
							array(
								'id'        => $next,
								'tenant_id' => $tenant_id,
							)
						) ) {
							return null;
						}
						$rows[ $by_id[ $next ] ] = array_merge( $target, $change );
					}
					continue;
				}
				if ( $out_a && $out_b ) {
					$set = array(
						'status'         => 'completed',
						'winner_team_id' => null,
						'loser_team_id'  => null,
						'result_method'  => 'double_forfeit',
						'completed_at'   => $now,
						'updated_at'     => $now,
					);
					if ( false === $wpdb->update( $table, $set, $where ) ) {
						return null;
					}
					$rows[ $i ]           = array_merge( $row, $set );
					$result['forfeits'][] = $id;
					$changed              = true;
					continue;
				}
				// A team that left, alone in a later fixture: its place is emptied until the opponent is known.
				foreach ( array(
					'team_a_id' => $a,
					'team_b_id' => $b,
				) as $column => $placed ) {
					if ( $placed > 0 && isset( $gone[ $placed ] ) ) {
						$set = array(
							$column        => null,
							'home_team_id' => null,
							'updated_at'   => $now,
						);
						if ( false === $wpdb->update( $table, $set, $where ) ) {
							return null;
						}
						$rows[ $i ]          = array_merge( $row, $set );
						$result['cleared'][] = $id;
						$changed             = true;
					}
				}
			}
		} while ( $changed );
		// A result settled here is a finished match like any other: tell the finals, which send the winners on.
		foreach ( array_merge( $result['walkovers'], $result['forfeits'] ) as $settled ) {
			do_action( 'cgc_match_changed', (int) $settled, $tenant_id );
		}
		return $result;
	}

	/**
	 * Home team of a fixture that has just received its second team from a walkover.
	 *
	 * @param list<array<string, mixed>> $rows      Match rows.
	 * @param int                        $target_id The fixture that is filled.
	 * @param int                        $from_id   The fixture whose winner just arrived.
	 * @param int                        $arrived   The team that just arrived.
	 * @param int                        $waiting   The team that was there already.
	 * @param string                     $now       When the walkover was recorded.
	 * @param string                     $draw_seed The group's draw seed.
	 * @param array<string, mixed>       $target    The fixture that is filled.
	 */
	private static function home_after_walkover( array $rows, int $target_id, int $from_id, int $arrived, int $waiting, string $now, string $draw_seed, array $target ): int {
		foreach ( $rows as $row ) {
			if ( (int) $row['next_match_id'] === $target_id && (int) $row['id'] !== $from_id && ! empty( $row['completed_at'] ) ) {
				// The team that finished first is home. A bye finishes when its round opens, which can still be ahead.
				if ( (string) $row['completed_at'] < $now ) {
					return $waiting;
				}
				if ( (string) $row['completed_at'] > $now ) {
					return $arrived;
				}
				break; // The same second: random.
			}
		}
		$key  = BracketEngine::key( (string) $target['bracket'], (int) $target['round_no'], (int) $target['slot'] );
		$side = ( new SeededRandom( $draw_seed . ':home:' . $key ) )->between( 0, 1 );
		return 0 === $side ? $arrived : $waiting;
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
					m.deadline_at, m.winner_team_id, m.result_method, tw.name AS winner_name, ta.name AS team_a_name, ta.seed AS team_a_seed, tb.name AS team_b_name, tb.seed AS team_b_seed
				FROM {$matches} m LEFT JOIN {$teams} ta ON ta.id = m.team_a_id LEFT JOIN {$teams} tb ON tb.id = m.team_b_id LEFT JOIN {$teams} tw ON tw.id = m.winner_team_id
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
			// Chat written for the old teams stays with them: the thread is closed to this fixture, and the new teams start a fresh one.
			$archived = $wpdb->update(
				Schema::table( 'threads' ),
				array(
					'context_type' => 'match_old',
					'updated_at'   => $wanted['updated_at'],
				),
				array(
					'context_type' => 'match',
					'context_id'   => (int) $row['id'],
					'tenant_id'    => $tenant_id,
				)
			);
			if ( false === $archived ) {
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
