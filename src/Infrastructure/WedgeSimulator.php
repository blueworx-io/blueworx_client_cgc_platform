<?php
/**
 * Demo helper: sends a realistic, signed Wedge result to the real webhook route.
 *
 * @package CGC\Championship
 */

declare(strict_types=1);

namespace CGC\Championship\Infrastructure;

use CGC\Championship\Clock;
use CGC\Championship\DemoMode;
use CGC\Championship\Domain\Scoring\ScorecardEngine;
use CGC\Championship\Domain\Wedge\WedgeSignature;
use CGC\Championship\Settings;
use WP_Error;
use WP_REST_Request;

/**
 * "Simulate Wedge result" (demo mode only). It plays the match on paper (deterministic scores that follow each
 * player's strokes), writes the payload from BUILD_BRIEF section 9, signs it with the real secret and sends it
 * through WordPress's REST dispatcher to POST /cgc/v1/wedge/webhook, so the signature check, the idempotency and
 * the recompute all run exactly as they do for the real Wedge. It dispatches inside this request instead of making
 * an HTTP call to its own site, which hangs on hosts that serve one request at a time.
 */
final class WedgeSimulator {

	/**
	 * Plays a match and sends the result.
	 *
	 * @param int         $match_id     Match.
	 * @param bool        $wrong_margin Claim a margin the scores do not give, so the plugin flags a dispute.
	 * @param string|null $event_id     Event id to use (a new one when null).
	 * @param int         $tenant_id    Tenant.
	 * @param int         $favour_team  Demo script: the team that must win (0 for no one). The scores are nudged until it does.
	 * @param string      $salt         Demo seed: when given, the scores come from it (and the side and place of each player) instead of from database ids.
	 * @return array{status: int, body: array<string, mixed>, event_id: string}|WP_Error
	 */
	public static function simulate( int $match_id, bool $wrong_margin = false, ?string $event_id = null, int $tenant_id = 1, int $favour_team = 0, string $salt = '' ): array|WP_Error {
		if ( ! DemoMode::enabled() ) {
			return new WP_Error( 'cgc_not_demo', __( 'The Wedge simulator only runs in demo mode.', 'cgc' ) );
		}
		if ( 'webhook' === Settings::get( 'wedge_mode', 'simulator' ) ) {
			return new WP_Error( 'cgc_wedge_webhook_mode', __( 'Wedge is set to the real webhook (Super Admin > Platform), so the simulator is off.', 'cgc' ) );
		}
		$fixture = MatchRepository::get( $match_id, $tenant_id );
		if ( null === $fixture || empty( $fixture['team_a_id'] ) || empty( $fixture['team_b_id'] ) ) {
			return new WP_Error( 'cgc_no_match', __( 'That match does not exist yet.', 'cgc' ) );
		}
		if ( ! in_array( (string) $fixture['status'], MatchRepository::ARRANGING, true ) ) {
			return new WP_Error( 'cgc_wrong_status', __( 'That match already has a result or is not ready for one.', 'cgc' ) );
		}
		$sides = MatchHandicaps::for_match( $fixture, true, $tenant_id );
		if ( is_wp_error( $sides ) ) {
			return $sides;
		}
		$played = self::card( $fixture, $sides, $favour_team, $salt );
		if ( is_wp_error( $played ) ) {
			return $played;
		}
		$event_id = null === $event_id || '' === $event_id ? 'evt_sim_' . $match_id . '_' . bin2hex( random_bytes( 4 ) ) : $event_id;
		$payload  = self::payload( $fixture, $sides, $played, $wrong_margin, $event_id );
		$raw      = (string) wp_json_encode( $payload );
		$now      = Clock::now()->getTimestamp();

		$request = new WP_REST_Request( 'POST', '/cgc/v1/wedge/webhook' );
		$request->set_header( 'content-type', 'application/json' );
		$request->set_header( 'x-cgc-timestamp', (string) $now );
		$request->set_header( 'x-cgc-signature', WedgeSignature::sign( WedgeService::secret(), $now, $raw ) );
		$request->set_body( $raw );
		$response = rest_do_request( $request );
		$data     = rest_get_server()->response_to_data( $response, false );
		return array(
			'status'   => $response->get_status(),
			'body'     => $data,
			'event_id' => $event_id,
		);
	}

	/**
	 * Plays the holes of a match on paper. With a favoured team (the demo script), the other side's luck is left alone
	 * and the favoured side is helped one stroke a hole at a time until it wins.
	 *
	 * @param array<string, mixed> $fixture      Match row.
	 * @param array<string, mixed> $sides        From MatchHandicaps::for_match().
	 * @param int                  $favour_team  Team that must win, or 0.
	 * @param string               $salt         Demo seed for the scores (see simulate()).
	 * @return array{gross: array<int, array<int, int>>, computed: array<string, mixed>}|WP_Error
	 */
	public static function card( array $fixture, array $sides, int $favour_team = 0, string $salt = '' ): array|WP_Error {
		$played = self::play( $fixture, $sides, $favour_team, 0, $salt );
		$bias   = 1;
		while ( 0 !== $favour_team && $bias <= 4 && ! is_wp_error( $played ) && (int) $played['computed']['winner_team_id'] !== $favour_team ) {
			$played = self::play( $fixture, $sides, $favour_team, $bias, $salt );
			++$bias;
		}
		return $played;
	}

	/**
	 * Plays the holes: each player scores around par plus their strokes, so the nets stay close.
	 *
	 * @param array<string, mixed> $fixture Match row.
	 * @param array<string, mixed> $sides   From MatchHandicaps::for_match().
	 * @param int                  $favour_team Team that must win, or 0.
	 * @param int                  $bias    Strokes a hole the favoured side is helped.
	 * @param string               $salt    Demo seed for the scores (see simulate()).
	 * @return array{gross: array<int, array<int, int>>, computed: array<string, mixed>}|WP_Error
	 */
	private static function play( array $fixture, array $sides, int $favour_team = 0, int $bias = 0, string $salt = '' ): array|WP_Error {
		$tee     = $sides['tee'];
		$gross   = array();
		$strokes = array();
		foreach ( array( 'a', 'b' ) as $key ) {
			foreach ( array_values( $sides[ $key ] ) as $p_index => $player ) {
				$strokes[ $player['player_id'] ] = ScorecardEngine::strokes_by_hole( $tee, $player['strokes'] );
				for ( $hole = 1; $hole <= 18; $hole++ ) {
					$par                                    = $tee->hole( $hole )?->par ?? 4;
					$roll                                   = hexdec( substr( md5( '' === $salt ? $fixture['id'] . ':' . $player['player_id'] . ':' . $hole : $salt . ':' . $key . $p_index . ':' . $hole ), 0, 4 ) ) % 6;
					$nudge                                  = 0 !== $favour_team && (int) $fixture[ 'a' === $key ? 'team_a_id' : 'team_b_id' ] === $favour_team ? -$bias : 0;
					$gross[ $player['player_id'] ][ $hole ] = max( 1, $par + $strokes[ $player['player_id'] ][ $hole ] + array( -1, 0, 0, 1, 1, 2 )[ $roll ] + $nudge );
				}
			}
		}
		$computed = ResultService::compute( $fixture, $sides, $gross, null );
		if ( is_wp_error( $computed ) ) {
			return $computed;
		}
		if ( ScorecardEngine::TIED === $computed['state'] ) {
			// Sudden death: on hole 19 the first player of side A beats every other net score.
			$par = $tee->hole( 19 )?->par ?? 4;
			foreach ( array( 'a', 'b' ) as $key ) {
				foreach ( $sides[ $key ] as $i => $player ) {
					$on_19                             = ScorecardEngine::strokes_by_hole( $tee, $player['strokes'] )[ $tee->hole( 19 )->hole ?? 1 ] ?? 0;
					$gross[ $player['player_id'] ][19] = max( 1, $par + $on_19 + ( 'a' === $key && 0 === $i ? -1 : 1 ) );
				}
			}
			$computed = ResultService::compute( $fixture, $sides, $gross, null );
			if ( is_wp_error( $computed ) ) {
				return $computed;
			}
		}
		if ( ScorecardEngine::FINAL !== $computed['state'] ) {
			return new WP_Error( 'cgc_sim_failed', __( 'The simulated scores did not decide the match.', 'cgc' ) );
		}
		// Wedge stops scoring when the match is decided.
		foreach ( $gross as $player_id => $holes ) {
			$gross[ $player_id ] = array_slice( $holes, 0, (int) $computed['holes_played'], true );
		}
		return array(
			'gross'    => $gross,
			'computed' => $computed,
		);
	}

	/**
	 * The "match.completed" payload (BUILD_BRIEF section 9).
	 *
	 * @param array<string, mixed> $fixture      Match row.
	 * @param array<string, mixed> $sides        From MatchHandicaps::for_match().
	 * @param array<string, mixed> $played       From play().
	 * @param bool                 $wrong_margin Claim a wrong margin.
	 * @param string               $event_id     Event id.
	 * @return array<string, mixed>
	 */
	private static function payload( array $fixture, array $sides, array $played, bool $wrong_margin, string $event_id ): array {
		$tee      = $sides['tee'];
		$computed = $played['computed'];
		$team_ids = array(
			'a' => (int) $fixture['team_a_id'],
			'b' => (int) $fixture['team_b_id'],
		);
		$course   = empty( $fixture['course_id'] ) ? null : CourseRepository::get_course( (int) $fixture['course_id'] );
		$teams    = array();
		$signed   = array();
		foreach ( array( 'a', 'b' ) as $key ) {
			$players = array();
			foreach ( $sides[ $key ] as $player ) {
				$players[] = array(
					'cgc_player_id' => $player['player_id'],
					'wedge_user_id' => 'u_' . $player['player_id'],
					'strokes'       => $player['strokes'],
				);
				if ( in_array( $player['role'], array( 'captain', 'player2' ), true ) && ! isset( $signed[ $key ] ) ) {
					$signed[ $key ] = array(
						'cgc_player_id' => $player['player_id'],
						'at'            => Clock::now()->format( 'Y-m-d\TH:i:s\Z' ),
					);
				}
			}
			$teams[] = array(
				'cgc_team_id' => $team_ids[ $key ],
				'players'     => $players,
			);
		}
		$holes = array();
		foreach ( $computed['holes'] as $row ) {
			$gross = array();
			foreach ( $played['gross'] as $player_id => $scores ) {
				if ( isset( $scores[ $row['hole'] ] ) ) {
					$gross[ (string) $player_id ] = $scores[ $row['hole'] ];
				}
			}
			$hole    = $tee->hole( $row['hole'] );
			$holes[] = array(
				'hole'        => $row['hole'],
				'par'         => $hole?->par ?? 4,
				'si'          => $hole?->si ?? 0,
				'gross'       => (object) $gross,
				'net_best'    => (object) array(
					(string) $team_ids['a'] => $row['net_a'],
					(string) $team_ids['b'] => $row['net_b'],
				),
				'hole_winner' => 'a' === $row['result'] ? $team_ids['a'] : ( 'b' === $row['result'] ? $team_ids['b'] : null ),
				'match_state' => 0 === $row['lead'] ? 'AS' : abs( $row['lead'] ) . ' UP',
			);
		}
		$margin = (string) $computed['margin_text'];
		if ( $wrong_margin ) {
			$margin = '1 UP' === $margin ? '2&1' : '1 UP';
		}
		return array(
			'event'          => 'match.completed',
			'event_id'       => $event_id,
			'sent_at'        => Clock::now()->format( 'Y-m-d\TH:i:s\Z' ),
			'cgc_match_id'   => (string) $fixture['code'],
			'wedge_round_id' => 'rnd_' . substr( md5( (string) $fixture['id'] ), 0, 4 ),
			'format'         => 'singles_mp' === $sides['format'] ? 'singles_matchplay' : 'fourball_matchplay',
			'course'         => array(
				'name'            => null === $course ? '' : (string) $course['name'],
				'wedge_course_id' => 'c_' . (int) ( $fixture['course_id'] ?? 0 ),
				'tee'             => $tee->name,
				'par'             => $tee->par,
			),
			'teams'          => $teams,
			'holes'          => $holes,
			'result'         => array(
				'winner_team_id' => $computed['winner_team_id'],
				'margin'         => $margin,
				'holes_played'   => $computed['holes_played'],
				'extra_holes'    => max( 0, (int) $computed['holes_played'] - 18 ),
				'tiebreak'       => null,
			),
			'signed_off_by'  => array_values( $signed ),
		);
	}
}
