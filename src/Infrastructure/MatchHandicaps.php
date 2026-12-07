<?php
/**
 * Who plays a match, on which tee, and how many strokes each player gets.
 *
 * @package CGC\Championship
 */

declare(strict_types=1);

namespace CGC\Championship\Infrastructure;

use CGC\Championship\Clock;
use CGC\Championship\Domain\Course\Tee;
use CGC\Championship\Domain\Course\TeeHole;
use CGC\Championship\Domain\Handicap\HandicapEngine;
use CGC\Championship\Domain\Handicap\HandicapProfile;
use CGC\Championship\Domain\Handicap\PlayerHandicapInput;
use CGC\Championship\Settings;
use InvalidArgumentException;
use WP_Error;

// Table names come from Schema::table(), never from input.
// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared

/**
 * The scorecard needs each player's strokes. They come from the handicap snapshot kept with the match
 * (cgc_match_lineups), so a later change to a player's index cannot change a result. The snapshot holds the handicaps
 * at the freeze time (the match start by default, Rule 2.4): a handicap change after that time first freezes the match
 * with the values from before the change (freeze_for_player), and otherwise the first accepted scorecard (or Wedge
 * result) stores the snapshot it was scored with, in the same transaction as the result. It is built from the lineup
 * each team chose (the captain and the second player when none was chosen), the course of the match and the stage's
 * handicap profile.
 */
final class MatchHandicaps {

	/**
	 * Sides of a match with each player's strokes.
	 *
	 * @param array<string, mixed> $fixture   Match row.
	 * @param bool                 $store     Store the snapshots when the match has none. Never call this with true inside a MatchTransaction.
	 * @param int                  $tenant_id Tenant.
	 * @return array{tee: Tee, format: string, a: list<array{player_id: int, name: string, strokes: int, role: string}>, b: list<array{player_id: int, name: string, strokes: int, role: string}>, stored: bool, built?: array{inputs: list<PlayerHandicapInput>, profile: HandicapProfile}}|WP_Error
	 */
	public static function for_match( array $fixture, bool $store, int $tenant_id = 1 ): array|WP_Error {
		$match_id = (int) $fixture['id'];
		$team_a   = (int) $fixture['team_a_id'];
		$team_b   = (int) $fixture['team_b_id'];
		$kept     = LineupSnapshotRepository::get_for_match( $match_id, $tenant_id );
		$has_a    = false;
		$has_b    = false;
		foreach ( $kept as $row ) {
			$has_a = $has_a || $row['team_id'] === $team_a;
			$has_b = $has_b || $row['team_id'] === $team_b;
		}
		if ( $has_a && $has_b ) {
			return self::from_snapshots( $kept, $team_a, $team_b, $tenant_id );
		}

		$built = self::build( $fixture, $tenant_id );
		if ( is_wp_error( $built ) ) {
			return $built;
		}
		$stored = false;
		if ( $store ) {
			$saved = LineupSnapshotRepository::snapshot_match( $match_id, $built['inputs'], $built['profile'], $built['format'], '', $tenant_id );
			if ( is_wp_error( $saved ) ) {
				return $saved;
			}
			$stored = true;
		}
		$sides = array(
			'a' => array(),
			'b' => array(),
		);
		foreach ( HandicapEngine::calculate( $built['inputs'], $built['profile'], $built['format'] ) as $result ) {
			$side             = (int) $result->input->team === $team_a ? 'a' : 'b';
			$sides[ $side ][] = array(
				'player_id' => $result->input->player_id,
				'name'      => (string) ( $built['names'][ $result->input->player_id ] ?? '' ),
				'strokes'   => $result->strokes,
				'role'      => (string) ( $built['roles'][ $result->input->player_id ] ?? '' ),
			);
		}
		return array(
			'tee'    => $built['tee'],
			'format' => $built['format'],
			'a'      => $sides['a'],
			'b'      => $sides['b'],
			'stored' => $stored,
			'built'  => array(
				'inputs'  => $built['inputs'],
				'profile' => $built['profile'],
			),
		);
	}

	/**
	 * Keeps the handicaps a scorecard was just scored with, inside the caller's MatchTransaction. Sides read from stored
	 * snapshots need nothing. Sides worked out live are stored exactly as they were used, and only if the caller's change
	 * commits: a card that is refused leaves no snapshot behind, and the saved strokes and tee are the ones that scored it.
	 *
	 * @param array<string, mixed> $fixture   Match row.
	 * @param array<string, mixed> $sides     From for_match( ..., false ).
	 * @param int                  $tenant_id Tenant.
	 * @return bool|WP_Error
	 */
	public static function keep( array $fixture, array $sides, int $tenant_id = 1 ): bool|WP_Error {
		if ( ! empty( $sides['stored'] ) || ! is_array( $sides['built'] ?? null ) ) {
			return true;
		}
		$saved = LineupSnapshotRepository::snapshot_in_transaction( (int) $fixture['id'], $sides['built']['inputs'], $sides['built']['profile'], (string) $sides['format'], $tenant_id );
		return is_wp_error( $saved ) ? $saved : true;
	}

	/**
	 * The handicap rules used when a stage has none of its own: the "handicap_method" setting (CGC or WHS), with a pro's
	 * playing handicap and the 2nd Chance penalty taken from their settings (CGC: +2 and one stroke per player).
	 *
	 * @throws InvalidArgumentException When a setting is not a value the engine allows.
	 */
	public static function default_profile(): HandicapProfile {
		return HandicapProfile::from_setting( (string) Settings::get( 'handicap_method', 'cgc' ) )->with(
			array(
				'pro_playing_handicap' => (int) Settings::get( 'pro_playing_handicap', HandicapProfile::DEFAULT_PRO_PLAYING_HANDICAP ),
				'penalty_shots'        => (int) Settings::get( 'second_chance_penalty', 1 ),
				'penalty_scope'        => HandicapProfile::PENALTY_PER_PLAYER,
			)
		);
	}

	/**
	 * Whether the handicaps of a match are past the moment they freeze: the stage's freeze_at, which is the match start
	 * by default (Rule 2.4), or the stage start, or a date.
	 *
	 * @param array<string, mixed> $fixture   Match row.
	 * @param int                  $tenant_id Tenant.
	 */
	public static function freeze_due( array $fixture, int $tenant_id = 1 ): bool {
		global $wpdb;

		$stages = Schema::table( 'stages' );
		$stage  = $wpdb->get_row( $wpdb->prepare( "SELECT handicap_profile_json, starts_at FROM {$stages} WHERE id = %d AND tenant_id = %d", (int) $fixture['stage_id'], $tenant_id ), ARRAY_A );
		$stage  = is_array( $stage ) ? $stage : array();
		$json   = (string) ( $stage['handicap_profile_json'] ?? '' );
		try {
			$data    = '' !== $json ? json_decode( $json, true ) : null;
			$profile = is_array( $data ) && array() !== $data ? HandicapProfile::from_array( $data ) : self::default_profile();
		} catch ( InvalidArgumentException $e ) {
			unset( $e );
			return false;
		}
		$now   = Clock::now();
		$start = MatchRepository::time( (string) ( $fixture['scheduled_at'] ?? '' ) );
		$opens = MatchRepository::time( (string) ( $stage['starts_at'] ?? '' ) );
		if ( ( HandicapProfile::FREEZE_MATCH_START === $profile->freeze_at && null === $start ) || ( HandicapProfile::FREEZE_STAGE_START === $profile->freeze_at && null === $opens ) ) {
			return false;
		}
		return HandicapEngine::freeze_instant( $profile, $start ?? $now, $opens ?? $now ) <= $now;
	}

	/**
	 * Freezes the handicaps of a player's matches that are past their freeze time and have no snapshot yet. Called just
	 * before the player's handicap changes, so the change never reaches a match that has already started: that match
	 * keeps the handicaps the player had at the freeze time. A match that cannot be scored yet (no course or lineup) has
	 * nothing to freeze and is skipped.
	 *
	 * @param int $player_id Player.
	 * @param int $tenant_id Tenant.
	 * @return WP_Error|null An error worth retrying (the change must wait for it), else null.
	 */
	public static function freeze_for_player( int $player_id, int $tenant_id = 1 ): ?WP_Error {
		global $wpdb;

		$matches = Schema::table( 'matches' );
		$members = Schema::table( 'team_members' );
		$lineups = Schema::table( 'match_lineups' );
		$rows    = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT DISTINCT m.* FROM {$matches} m JOIN {$members} tm ON tm.team_id IN ( m.team_a_id, m.team_b_id ) AND tm.player_id = %d
				WHERE m.tenant_id = %d AND m.status IN ( 'open', 'proposing', 'agreed', 'suspended' )
				AND NOT EXISTS ( SELECT 1 FROM {$lineups} l WHERE l.match_id = m.id AND l.tenant_id = m.tenant_id ) ORDER BY m.id ASC",
				$player_id,
				$tenant_id
			),
			ARRAY_A
		);
		if ( ! is_array( $rows ) || Db::last_query_failed() ) {
			return new WP_Error( 'cgc_db_error', __( 'The database did not answer, so nothing was changed. Try again.', 'cgc' ) );
		}
		foreach ( $rows as $fixture ) {
			if ( empty( $fixture['team_a_id'] ) || empty( $fixture['team_b_id'] ) || ! self::freeze_due( $fixture, $tenant_id ) ) {
				continue;
			}
			$frozen = self::for_match( $fixture, true, $tenant_id );
			if ( is_wp_error( $frozen ) && in_array( $frozen->get_error_code(), array( 'cgc_busy', 'cgc_lock_failed', 'cgc_db_error' ), true ) ) {
				return $frozen;
			}
		}
		return null;
	}

	/**
	 * The sides from stored snapshots.
	 *
	 * @param list<array{team_id: int, player_id: int, snapshot: array<string, mixed>}> $kept      Snapshots.
	 * @param int                                                                       $team_a    Team A.
	 * @param int                                                                       $team_b    Team B.
	 * @param int                                                                       $tenant_id Tenant.
	 * @return array{tee: Tee, format: string, a: list<array{player_id: int, name: string, strokes: int, role: string}>, b: list<array{player_id: int, name: string, strokes: int, role: string}>, stored: bool, built?: array{inputs: list<PlayerHandicapInput>, profile: HandicapProfile}}|WP_Error
	 */
	private static function from_snapshots( array $kept, int $team_a, int $team_b, int $tenant_id ): array|WP_Error {
		$sides  = array(
			'a' => array(),
			'b' => array(),
		);
		$tee    = null;
		$format = HandicapEngine::FORMAT_FOURBALL_MP;
		foreach ( $kept as $row ) {
			if ( $row['team_id'] !== $team_a && $row['team_id'] !== $team_b ) {
				continue;
			}
			$player = PlayerRepository::get( $row['player_id'], $tenant_id );
			$roles  = ScheduleService::roles( $row['team_id'], $tenant_id );
			$side   = $row['team_id'] === $team_a ? 'a' : 'b';

			$sides[ $side ][] = array(
				'player_id' => $row['player_id'],
				'name'      => null === $player ? '' : (string) $player['display_name'],
				'strokes'   => (int) ( $row['snapshot']['strokes'] ?? 0 ),
				'role'      => (string) ( $roles[ $row['player_id'] ] ?? '' ),
			);
			$format           = (string) ( $row['snapshot']['format'] ?? $format );
			if ( null === $tee && is_array( $row['snapshot']['tee'] ?? null ) ) {
				$tee = self::tee_from_snapshot( $row['snapshot']['tee'] );
			}
		}
		if ( null === $tee ) {
			return new WP_Error( 'cgc_no_tee', __( 'The handicap snapshot of this match has no tee, so it cannot be scored.', 'cgc' ) );
		}
		return array(
			'tee'    => $tee,
			'format' => $format,
			'a'      => $sides['a'],
			'b'      => $sides['b'],
			'stored' => true,
		);
	}

	/**
	 * Builds the handicap inputs for both lineups.
	 *
	 * @param array<string, mixed> $fixture   Match row.
	 * @param int                  $tenant_id Tenant.
	 * @return array{inputs: list<PlayerHandicapInput>, profile: HandicapProfile, format: string, tee: Tee, names: array<int, string>, roles: array<int, string>}|WP_Error
	 */
	private static function build( array $fixture, int $tenant_id ): array|WP_Error {
		global $wpdb;

		if ( empty( $fixture['course_id'] ) ) {
			return new WP_Error( 'cgc_no_course', __( 'This match has no course yet, so strokes cannot be worked out. Agree the date and course first, or ask the organiser to set the course.', 'cgc' ) );
		}
		$tees = CourseRepository::tees_for_course( (int) $fixture['course_id'], $tenant_id );
		if ( array() === $tees ) {
			return new WP_Error( 'cgc_no_tee', __( 'The course of this match has no tee with a scorecard yet, so strokes cannot be worked out.', 'cgc' ) );
		}
		$stages  = Schema::table( 'stages' );
		$profile = null;
		$json    = $wpdb->get_var( $wpdb->prepare( "SELECT handicap_profile_json FROM {$stages} WHERE id = %d AND tenant_id = %d", (int) $fixture['stage_id'], $tenant_id ) );
		try {
			$data    = is_string( $json ) && '' !== $json ? json_decode( $json, true ) : null;
			$profile = is_array( $data ) && array() !== $data ? HandicapProfile::from_array( $data ) : self::default_profile();
		} catch ( InvalidArgumentException $e ) {
			return new WP_Error( 'cgc_bad_profile', $e->getMessage() );
		}

		$inputs = array();
		$names  = array();
		$roles  = array();
		$tee    = null;
		foreach ( array(
			'a' => (int) $fixture['team_a_id'],
			'b' => (int) $fixture['team_b_id'],
		) as $side => $team_id ) {
			$team_roles = ScheduleService::roles( $team_id, $tenant_id );
			$chosen     = ScheduleService::lineup( (int) $fixture['id'], $team_id, $tenant_id );
			if ( array() === $chosen ) {
				$chosen = array_slice( array_keys( array_filter( $team_roles, static fn( string $role ): bool => in_array( $role, array( 'captain', 'player2' ), true ) ) ), 0, 2 );
			}
			if ( array() === $chosen ) {
				return new WP_Error( 'cgc_no_lineup', __( 'A team in this match has no players to score.', 'cgc' ) );
			}
			foreach ( $chosen as $player_id ) {
				$player = PlayerRepository::get( (int) $player_id, $tenant_id );
				if ( null === $player || null === $player['handicap_index'] || '' === (string) $player['handicap_index'] ) {
					return new WP_Error( 'cgc_no_index', __( 'A player in this match has no handicap index, so strokes cannot be worked out.', 'cgc' ) );
				}
				$player_tee = self::tee_for( $tees, (string) ( $player['gender'] ?? '' ) );
				$tee        = $tee ?? $player_tee;
				try {
					$inputs[] = new PlayerHandicapInput(
						(int) $player_id,
						(float) $player['handicap_index'],
						(int) ( $player['rounds_12m'] ?? 0 ),
						$player_tee,
						! empty( $player['is_pro'] ),
						isset( $player['esr_pct'] ) && '' !== (string) $player['esr_pct'] ? (float) $player['esr_pct'] : null,
						isset( $player['tier_override'] ) && '' !== (string) $player['tier_override'] ? (int) $player['tier_override'] : null,
						false,
						$team_id,
						$side
					);
				} catch ( InvalidArgumentException $e ) {
					return new WP_Error( 'cgc_bad_input', $e->getMessage() );
				}
				$names[ (int) $player_id ] = (string) $player['display_name'];
				$roles[ (int) $player_id ] = (string) ( $team_roles[ (int) $player_id ] ?? '' );
			}
		}
		$per_side = array();
		foreach ( $inputs as $input ) {
			$per_side[ $input->team ] = ( $per_side[ $input->team ] ?? 0 ) + 1;
		}
		$format = max( $per_side ) > 1 ? HandicapEngine::FORMAT_FOURBALL_MP : HandicapEngine::FORMAT_SINGLES_MP;
		try {
			HandicapEngine::calculate( $inputs, $profile, $format );
		} catch ( InvalidArgumentException $e ) {
			return new WP_Error( 'cgc_handicap', $e->getMessage() );
		}
		return array(
			'inputs'  => $inputs,
			'profile' => $profile,
			'format'  => $format,
			'tee'     => $tee,
			'names'   => $names,
			'roles'   => $roles,
		);
	}

	/**
	 * The tee a player plays from: the one for their gender, else the first.
	 *
	 * @param array<int, Tee> $tees Tees of the course.
	 * @param string          $gender Player gender.
	 */
	private static function tee_for( array $tees, string $gender ): Tee {
		foreach ( $tees as $tee ) {
			if ( '' !== $gender && strtolower( $tee->gender ) === strtolower( $gender ) ) {
				return $tee;
			}
		}
		return $tees[0];
	}

	/**
	 * A tee from the copy frozen in a snapshot.
	 *
	 * @param array<string, mixed> $data Snapshot "tee".
	 */
	private static function tee_from_snapshot( array $data ): ?Tee {
		$holes = array();
		foreach ( is_array( $data['holes'] ?? null ) ? $data['holes'] : array() as $hole ) {
			$holes[] = new TeeHole( (int) $hole['hole'], (int) $hole['par'], (int) $hole['si'] );
		}
		if ( array() === $holes ) {
			return null;
		}
		return new Tee( (int) ( $data['id'] ?? 0 ), (string) ( $data['name'] ?? '' ), (string) ( $data['gender'] ?? '' ), (int) ( $data['par'] ?? 72 ), (float) ( $data['course_rating'] ?? 72 ), (int) ( $data['slope'] ?? 113 ), $holes );
	}
}
