<?php
/**
 * The Wedge webhook: checks the signature, keeps each event once, and turns a finished match into a result.
 *
 * @package CGC\Championship
 */

declare(strict_types=1);

namespace CGC\Championship\Infrastructure;

use CGC\Championship\Clock;
use CGC\Championship\Domain\Scoring\ScorecardEngine;
use CGC\Championship\Domain\Wedge\WedgePayload;
use CGC\Championship\Domain\Wedge\WedgeSignature;
use InvalidArgumentException;
use WP_Error;

// Table names come from Schema::table(), never from input.
// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared

/**
 * BUILD_BRIEF sections 5 and 9. The plugin never trusts Wedge's margin: it recomputes the result from Wedge's gross
 * scores with its own snapshot of each player's strokes, and a difference becomes a dispute for the organisers.
 * The result is only confirmed on the spot when a captain (or second player) of both teams signed off in Wedge.
 * Processing runs inside the request (the demo has no queue to wait for); the event row is saved first, so a
 * repeated event_id is acknowledged and never processed twice.
 */
final class WedgeService {

	public const SECRET_OPTION = 'cgc_wedge_secret';
	public const MAX_BODY      = 262144;

	/**
	 * Seconds after which an event that was saved but never finished is processed again when Wedge repeats it.
	 */
	public const CLAIM_SECONDS = 60;

	/**
	 * Error codes that mean "try again", not "this card is wrong".
	 *
	 * @var list<string>
	 */
	private const TRANSIENT = array( 'cgc_busy', 'cgc_lock_failed', 'cgc_db_error' );

	/**
	 * The shared secret. A constant in wp-config.php wins; otherwise one is made on first use and kept in an option.
	 */
	public static function secret(): string {
		if ( defined( 'CGC_WEDGE_SECRET' ) && is_string( constant( 'CGC_WEDGE_SECRET' ) ) && '' !== constant( 'CGC_WEDGE_SECRET' ) ) {
			return (string) constant( 'CGC_WEDGE_SECRET' );
		}
		$stored = get_option( self::SECRET_OPTION, '' );
		if ( is_string( $stored ) && strlen( $stored ) >= 32 ) {
			return $stored;
		}
		add_option( self::SECRET_OPTION, bin2hex( random_bytes( 32 ) ), '', false );
		$stored = get_option( self::SECRET_OPTION, '' );
		return is_string( $stored ) ? $stored : '';
	}

	/**
	 * Handles one webhook request.
	 *
	 * @param string $raw       The raw body, exactly as received.
	 * @param string $timestamp X-CGC-Timestamp header.
	 * @param string $signature X-CGC-Signature header.
	 * @param int    $tenant_id Tenant.
	 * @return array{status: int, body: array<string, mixed>}
	 */
	public static function handle( string $raw, string $timestamp, string $signature, int $tenant_id = 1 ): array {
		if ( strlen( $raw ) > self::MAX_BODY ) {
			return self::reply( 413, 'cgc_too_large', 'The request is too large.' );
		}
		if ( ! WedgeSignature::verify( self::secret(), $timestamp, $signature, $raw, Clock::now()->getTimestamp() ) ) {
			// One generic answer for a wrong signature, a stale timestamp and a missing header, so nothing is learned from it.
			return self::reply( 401, 'cgc_unauthorized', 'Unauthorized.' );
		}
		$data = json_decode( $raw, true );
		try {
			$payload = WedgePayload::parse( $data );
		} catch ( InvalidArgumentException $e ) {
			return self::reply( 400, 'cgc_bad_payload', $e->getMessage() );
		}

		$event = self::keep_event( $payload, $raw, $tenant_id );
		if ( null === $event ) {
			return self::reply( 500, 'cgc_db_error', 'The event could not be saved.' );
		}
		// An event that failed earlier (an error, never processed) or was cut off part way (saved over a minute ago, no outcome) may be tried again; every other repeat is only acknowledged. Processing is safe to repeat: it runs under the match lock and only acts on a match that is still open.
		$received      = MatchRepository::time( (string) ( $event['row']['received_at'] ?? '' ) );
		$stale         = null !== $received && Clock::now() >= $received->modify( '+' . self::CLAIM_SECONDS . ' seconds' );
		$failed_before = ! $event['new'] && empty( $event['row']['processed_at'] ) && ( '' !== (string) ( $event['row']['error'] ?? '' ) || $stale );
		if ( ! $event['new'] && ! $failed_before ) {
			return array(
				'status' => 200,
				'body'   => array(
					'status'   => 'duplicate',
					'event_id' => $payload['event_id'],
				),
			);
		}

		$outcome = self::run_event( (int) $event['row']['id'], $payload, $tenant_id );
		if ( is_wp_error( $outcome ) ) {
			$data   = $outcome->get_error_data();
			$status = in_array( $outcome->get_error_code(), self::TRANSIENT, true ) ? 503 : ( is_array( $data ) && isset( $data['status'] ) ? (int) $data['status'] : 422 );
			return self::reply( $status, $outcome->get_error_code(), $outcome->get_error_message() );
		}
		return array(
			'status' => 200,
			'body'   => $outcome + array( 'event_id' => $payload['event_id'] ),
		);
	}

	/**
	 * Processes a saved event and records the outcome. A success is never overwritten by a later error (two overlapping
	 * deliveries of the same event: the second finds the match already closed).
	 *
	 * @param int                  $row_id    webhook_events id.
	 * @param array<string, mixed> $payload   Parsed payload.
	 * @param int                  $tenant_id Tenant.
	 * @return array<string, mixed>|WP_Error
	 */
	private static function run_event( int $row_id, array $payload, int $tenant_id ): array|WP_Error {
		global $wpdb;

		$outcome = self::process( $payload, $tenant_id );
		$table   = Schema::table( 'webhook_events' );
		$now     = Clock::mysql();
		if ( is_wp_error( $outcome ) && in_array( $outcome->get_error_code(), self::TRANSIENT, true ) ) {
			// A lock that was busy or a database that did not answer is not a verdict on the card: no error is kept, so the next sweep tries again.
			return $outcome;
		}
		if ( is_wp_error( $outcome ) ) {
			// An overlapping attempt may have saved this very card a moment ago: then it is a success, not a failure.
			$fixture  = MatchRepository::by_code( (string) $payload['match_code'], $tenant_id );
			$unread   = null === $fixture && Db::last_query_failed();
			$recorded = null === $fixture ? null : self::recorded( $fixture, $payload, $tenant_id );
			$unread   = $unread || ( null === $recorded && null !== $fixture && Db::last_query_failed() );
			if ( null !== $recorded ) {
				$wpdb->query( $wpdb->prepare( "UPDATE {$table} SET processed_at = %s, error = '', updated_at = %s WHERE id = %d", $now, $now, $row_id ) );
				return $recorded;
			}
			if ( $unread ) {
				// The check itself could not be read, so the card may already be saved: keep no error, and the next sweep looks again.
				return $outcome;
			}
			$wpdb->query( $wpdb->prepare( "UPDATE {$table} SET error = %s, updated_at = %s WHERE id = %d AND processed_at IS NULL", mb_substr( $outcome->get_error_message(), 0, 1000 ), $now, $row_id ) );
		} else {
			$wpdb->query( $wpdb->prepare( "UPDATE {$table} SET processed_at = %s, error = '', updated_at = %s WHERE id = %d", $now, $now, $row_id ) );
		}
		return $outcome;
	}

	/**
	 * Finishes events that were saved but never got an outcome (the request stopped part way), without waiting for Wedge
	 * to send them again. Runs from the sweeper. Processing is safe to repeat.
	 *
	 * @param int $tenant_id Tenant.
	 * @return int How many events were picked up.
	 */
	public static function recover_stuck( int $tenant_id = 1 ): int {
		global $wpdb;

		$table = Schema::table( 'webhook_events' );
		$cut   = Clock::now()->modify( '-' . self::CLAIM_SECONDS . ' seconds' )->format( 'Y-m-d H:i:s' );
		$rows  = $wpdb->get_results( $wpdb->prepare( "SELECT id, payload_json FROM {$table} WHERE tenant_id = %d AND processed_at IS NULL AND ( error IS NULL OR error = '' ) AND received_at <= %s ORDER BY id ASC LIMIT 50", $tenant_id, $cut ), ARRAY_A );
		$count = 0;
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			try {
				$payload = WedgePayload::parse( json_decode( (string) $row['payload_json'], true ) );
			} catch ( InvalidArgumentException $e ) {
				$wpdb->query( $wpdb->prepare( "UPDATE {$table} SET error = %s, updated_at = %s WHERE id = %d", mb_substr( $e->getMessage(), 0, 1000 ), Clock::mysql(), (int) $row['id'] ) );
				continue;
			}
			self::run_event( (int) $row['id'], $payload, $tenant_id );
			++$count;
		}
		return $count;
	}

	/**
	 * Webhook events, newest first.
	 *
	 * @param int $limit     Rows.
	 * @param int $tenant_id Tenant.
	 * @return list<array<string, mixed>>
	 */
	public static function recent( int $limit = 20, int $tenant_id = 1 ): array {
		global $wpdb;

		$table = Schema::table( 'webhook_events' );
		$rows  = $wpdb->get_results( $wpdb->prepare( "SELECT id, event_id, signature_valid, received_at, processed_at, error FROM {$table} WHERE tenant_id = %d ORDER BY id DESC LIMIT %d", $tenant_id, $limit ), ARRAY_A );
		return is_array( $rows ) ? array_values( $rows ) : array();
	}

	/**
	 * Saves the event once. A second request with the same event_id finds the first row.
	 *
	 * @param array<string, mixed> $payload   Parsed payload.
	 * @param string               $raw       Raw body.
	 * @param int                  $tenant_id Tenant.
	 * @return array{new: bool, row: array<string, mixed>}|null Null when the database failed.
	 */
	private static function keep_event( array $payload, string $raw, int $tenant_id ): ?array {
		global $wpdb;

		$table  = Schema::table( 'webhook_events' );
		$lookup = static function () use ( $wpdb, $table, $payload, $tenant_id ): ?array {
			$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE event_id = %s AND tenant_id = %d", $payload['event_id'], $tenant_id ), ARRAY_A );
			return is_array( $row ) ? $row : null;
		};
		$found  = $lookup();
		if ( null !== $found ) {
			return array(
				'new' => false,
				'row' => $found,
			);
		}
		// The unique key on event_id settles a race between two requests: the loser's insert fails and it reads the winner's row.
		$was = $wpdb->suppress_errors( true );
		$ok  = $wpdb->insert(
			$table,
			MatchRepository::base_row( $tenant_id ) + array(
				'source'          => 'wedge',
				'event_id'        => $payload['event_id'],
				'signature_valid' => 1,
				'payload_json'    => $raw,
				'received_at'     => Clock::mysql(),
			)
		);
		$wpdb->suppress_errors( $was );
		$found = $lookup();
		if ( null === $found ) {
			return null;
		}
		return array(
			'new' => false !== $ok,
			'row' => $found,
		);
	}

	/**
	 * Acts on a parsed event.
	 *
	 * @param array<string, mixed> $payload   Parsed payload.
	 * @param int                  $tenant_id Tenant.
	 * @return array<string, mixed>|WP_Error
	 */
	private static function process( array $payload, int $tenant_id ): array|WP_Error {
		if ( WedgePayload::COMPLETED !== $payload['event'] ) {
			return array( 'status' => 'recorded' );
		}
		$fixture = MatchRepository::by_code( (string) $payload['match_code'], $tenant_id );
		if ( null === $fixture && Db::last_query_failed() ) {
			// The lookup itself failed: that says nothing about the match, so the card is tried again.
			return new WP_Error( 'cgc_db_error', __( 'The database did not answer, so the card will be tried again.', 'cgc' ), array( 'status' => 503 ) );
		}
		if ( null === $fixture || empty( $fixture['team_a_id'] ) || empty( $fixture['team_b_id'] ) ) {
			return new WP_Error( 'cgc_unknown_match', __( 'No match with that code has both teams yet.', 'cgc' ), array( 'status' => 404 ) );
		}
		$teams = array( (int) $fixture['team_a_id'], (int) $fixture['team_b_id'] );
		$sent  = array( (int) $payload['teams'][0]['team_id'], (int) $payload['teams'][1]['team_id'] );
		sort( $teams );
		sort( $sent );
		if ( $teams !== $sent ) {
			return new WP_Error( 'cgc_team_mismatch', __( 'The teams in the payload are not the teams of that match.', 'cgc' ), array( 'status' => 422 ) );
		}
		// A card of this very event that was saved before an interruption: nothing more to do.
		$recorded = self::recorded( $fixture, $payload, $tenant_id );
		if ( null !== $recorded ) {
			return $recorded;
		}
		$closed = self::not_open( $fixture, $payload, $tenant_id );
		if ( null !== $closed ) {
			return $closed;
		}
		// A quick check before the lock: a card that does not score is refused without waiting. Nothing is stored here.
		$preview = self::card( $fixture, $payload, $tenant_id );
		if ( is_wp_error( $preview ) ) {
			return $preview;
		}
		$sent_at = self::sent_at( (string) ( $payload['sent_at'] ?? '' ) );

		return MatchTransaction::run(
			$tenant_id,
			static function () use ( $fixture, $payload, $sent_at, $tenant_id ): array|WP_Error {
				$match_id = (int) $fixture['id'];
				$current  = MatchRepository::get( $match_id, $tenant_id );
				if ( null === $current && Db::last_query_failed() ) {
					// A read that failed says nothing about the card: it is tried again.
					return MatchTransaction::db_error();
				}
				if ( null === $current ) {
					return new WP_Error( 'cgc_match_not_open', __( 'That match already has a result or is not ready for one.', 'cgc' ), array( 'status' => 409 ) );
				}
				// Another attempt at this very event may have saved it while this one waited for the lock.
				$recorded = self::recorded( $current, $payload, $tenant_id );
				if ( null !== $recorded ) {
					return $recorded;
				}
				// Checked again under the lock: the status, the replay and its tee time cannot change from here to the save.
				$closed = self::not_open( $current, $payload, $tenant_id );
				if ( null !== $closed ) {
					return $closed;
				}
				// The strokes and tee are read once, under the lock, and the card is scored with exactly those. When the match has
				// no snapshot yet they are stored with the result; a card refused below rolls them back with everything else.
				$card = self::card( $current, $payload, $tenant_id );
				if ( is_wp_error( $card ) ) {
					return $card;
				}
				$sides    = $card['sides'];
				$computed = $card['computed'];
				$kept     = MatchHandicaps::keep( $current, $sides, $tenant_id );
				if ( is_wp_error( $kept ) ) {
					return $kept;
				}
				$mismatches = self::mismatches( $payload, $computed, $sides );
				if ( ScorecardEngine::TIED === $computed['state'] ) {
					array_unshift( $mismatches, sprintf( 'The scores leave the match level after %d holes, so no winner can be worked out.', (int) $computed['holes_played'] ) );
				}
				$signed = array();
				foreach ( $payload['signed_off'] as $player_id ) {
					foreach ( array( 'a', 'b' ) as $key ) {
						foreach ( $sides[ $key ] as $player ) {
							if ( $player['player_id'] === $player_id && in_array( $player['role'], array( 'captain', 'player2' ), true ) ) {
								$signed[ $key ] = true;
							}
						}
					}
				}
				$both_signed = isset( $signed['a'], $signed['b'] );
				$claim       = array(
					'event_id'     => $payload['event_id'],
					'winner_team'  => $payload['result']['winner_team_id'],
					'margin'       => $payload['result']['margin'],
					'holes_played' => $payload['result']['holes_played'],
					'signed_off'   => $payload['signed_off'],
					'mismatches'   => $mismatches,
				);
				$played      = $sent_at ?? ResultService::played_at( $current );
				$more        = array(
					'played_at'    => $played,
					'holes_played' => $computed['holes_played'],
					'source'       => 'wedge',
				);
				$status      = array() !== $mismatches ? ResultService::DISPUTED : ResultService::SUBMITTED;
				$gross       = $payload['gross'];
				$result      = ResultService::insert(
					$current,
					0,
					0,
					$gross,
					$computed,
					$sides,
					$status,
					'wedge',
					Clock::mysql(),
					$tenant_id,
					array(
						'wedge'     => $claim,
						'played_at' => $played,
					)
				);
				if ( is_wp_error( $result ) ) {
					return $result;
				}
				$row = ResultService::get( $result, $tenant_id );
				if ( null === $row ) {
					return MatchTransaction::db_error();
				}
				if ( false === MatchRepository::add_event(
					$match_id,
					'result_submitted',
					0,
					0,
					array(
						'result_id' => $result,
						'source'    => 'wedge',
						'event_id'  => $payload['event_id'],
					),
					$tenant_id
				) ) {
					return MatchTransaction::db_error();
				}

				if ( array() !== $mismatches ) {
					$dispute = DisputeService::open( $current, $row, 0, 0, 'Wedge result does not match the scores: ' . implode( ' ', $mismatches ), $tenant_id );
					if ( is_wp_error( $dispute ) ) {
						return $dispute;
					}
					$moved = ResultService::set_match_status( $match_id, MatchRepository::DISPUTED, $more, $tenant_id );
					return is_wp_error( $moved ) ? $moved : array(
						'status'     => 'disputed',
						'result_id'  => $result,
						'dispute_id' => $dispute,
					);
				}
				if ( $both_signed ) {
					$done = ResultService::finalize( $current, $row, ResultService::AUTO_CONFIRMED, 0, 'Wedge result matched the scores and both captains signed off in Wedge.', 'wedge', $tenant_id );
					if ( is_wp_error( $done ) ) {
						return $done;
					}
					$moved = ResultService::set_match_status( $match_id, MatchRepository::COMPLETED, $more, $tenant_id );
					return is_wp_error( $moved ) ? $moved : array(
						'status'    => 'confirmed',
						'result_id' => $result,
					);
				}
				$moved = ResultService::set_match_status( $match_id, MatchRepository::SUBMITTED, $more, $tenant_id );
				if ( is_wp_error( $moved ) ) {
					return $moved;
				}
				foreach ( array( (int) $current['team_a_id'], (int) $current['team_b_id'] ) as $team ) {
					NotificationService::team(
						$team,
						'result.submitted',
						sprintf(
							/* translators: %s: match code. */
							__( 'Confirm the result of match %s', 'cgc' ),
							(string) $current['code']
						),
						sprintf(
							/* translators: 1: winner, 2: margin, 3: hours. */
							__( 'Wedge sent the result: %1$s won (%2$s). Confirm it or dispute it within %3$d hours. If nobody answers, it is confirmed.', 'cgc' ),
							MatchRepository::team_name( (int) $computed['winner_team_id'] ),
							(string) $computed['margin_text'],
							ResultService::confirm_hours()
						),
						$match_id,
						array(),
						$tenant_id
					);
				}
				do_action( 'cgc_result_submitted', $result, $match_id, $tenant_id );
				return array(
					'status'    => 'pending_confirmation',
					'result_id' => $result,
				);
			}
		);
	}

	/**
	 * Whether a saved Wedge card for this match code is still waiting to be processed (no outcome and no permanent error).
	 * A deadline waits for it, so a card that has arrived is never overtaken by a forfeit. Each waiting card is read the
	 * way the webhook reads it (so a code sent with spaces around it still matches), and when the waiting cards cannot be
	 * read the answer is yes: the deadline waits rather than risk a forfeit.
	 *
	 * @param string $code      Match code.
	 * @param int    $tenant_id Tenant.
	 */
	public static function has_pending( string $code, int $tenant_id = 1 ): bool {
		global $wpdb;

		$table = Schema::table( 'webhook_events' );
		$rows  = $wpdb->get_col( $wpdb->prepare( "SELECT payload_json FROM {$table} WHERE tenant_id = %d AND processed_at IS NULL AND ( error IS NULL OR error = '' ) ORDER BY id ASC LIMIT 500", $tenant_id ) );
		if ( ! is_array( $rows ) || Db::last_query_failed() || count( $rows ) >= 500 ) {
			return true;
		}
		$code = trim( $code );
		foreach ( $rows as $json ) {
			try {
				$payload = WedgePayload::parse( json_decode( (string) $json, true ) );
			} catch ( InvalidArgumentException $e ) {
				unset( $e );
				continue;
			}
			if ( WedgePayload::COMPLETED === $payload['event'] && $payload['match_code'] === $code ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Why a card cannot be this match's result right now (the match is closed, or is to be replayed and the card is not
	 * from the replay), or null. A replay card must be sent, and signed off by its players, after the replay's tee time:
	 * the sign-off times show when the round was played, so a late card from the original round cannot count.
	 *
	 * @param array<string, mixed> $fixture   Match row.
	 * @param array<string, mixed> $payload   Parsed payload.
	 * @param int                  $tenant_id Tenant.
	 */
	private static function not_open( array $fixture, array $payload, int $tenant_id ): ?WP_Error {
		if ( ! in_array( (string) $fixture['status'], MatchRepository::ARRANGING, true ) ) {
			return new WP_Error( 'cgc_match_not_open', __( 'That match already has a result or is not ready for one.', 'cgc' ), array( 'status' => 409 ) );
		}
		if ( ResultService::awaiting_replay( $fixture, $tenant_id ) ) {
			return new WP_Error( 'cgc_replay_not_arranged', __( 'That match is to be replayed and has no new date yet, so this card cannot be its result.', 'cgc' ), array( 'status' => 409 ) );
		}
		if ( array() === MatchRepository::events( (int) $fixture['id'], 'replay', $tenant_id ) ) {
			return null;
		}
		$start = MatchRepository::time( (string) ( $fixture['scheduled_at'] ?? '' ) );
		$times = array( self::sent_at( (string) ( $payload['sent_at'] ?? '' ) ) );
		foreach ( (array) ( $payload['signed_off_at'] ?? array() ) as $at ) {
			$times[] = self::sent_at( (string) $at );
		}
		$after = null !== $start && count( $times ) > 1;
		foreach ( $times as $time ) {
			$after = $after && null !== $time && null !== $start && $time >= $start->format( 'Y-m-d H:i:s' );
		}
		return $after ? null : new WP_Error( 'cgc_replay_not_started', __( 'That match is to be replayed, and this card does not show it was played after the replay started: it must be sent, and signed off by its players, after the new tee time.', 'cgc' ), array( 'status' => 409 ) );
	}

	/**
	 * Reads the strokes of a match and scores the card with them. Nothing is stored. A level card is returned (when Wedge
	 * still names a winner, the card and the claim go to an organiser); a card that does not finish the match is refused.
	 *
	 * @param array<string, mixed> $fixture   Match row.
	 * @param array<string, mixed> $payload   Parsed payload.
	 * @param int                  $tenant_id Tenant.
	 * @return array{sides: array<string, mixed>, computed: array<string, mixed>}|WP_Error
	 */
	private static function card( array $fixture, array $payload, int $tenant_id ): array|WP_Error {
		$sides = MatchHandicaps::for_match( $fixture, false, $tenant_id );
		if ( is_wp_error( $sides ) ) {
			// A read that failed is not a verdict on the card: it is tried again.
			return Db::last_query_failed()
				? new WP_Error( 'cgc_db_error', __( 'The database did not answer, so the card will be tried again.', 'cgc' ), array( 'status' => 503 ) )
				: new WP_Error( $sides->get_error_code(), $sides->get_error_message(), array( 'status' => 422 ) );
		}
		$side_of = array();
		foreach ( array( 'a', 'b' ) as $key ) {
			foreach ( $sides[ $key ] as $player ) {
				$side_of[ $player['player_id'] ] = $key;
			}
		}
		foreach ( array_keys( $payload['gross'] ) as $player_id ) {
			if ( ! isset( $side_of[ $player_id ] ) ) {
				return new WP_Error( 'cgc_unknown_player', __( 'A player in the payload is not in either lineup of that match.', 'cgc' ), array( 'status' => 422 ) );
			}
		}
		$computed = self::score_card( $fixture, $sides, $payload );
		if ( is_wp_error( $computed ) ) {
			return $computed;
		}
		$problem = ScorecardEngine::TIED === $computed['state'] ? null : ResultService::unfinished( $computed );
		if ( null !== $problem ) {
			return new WP_Error( $problem->get_error_code(), $problem->get_error_message(), array( 'status' => 422 ) );
		}
		return array(
			'sides'    => $sides,
			'computed' => $computed,
		);
	}

	/**
	 * The outcome of a card of this event that was already saved as a result of the match, or null.
	 *
	 * @param array<string, mixed> $fixture   Match row.
	 * @param array<string, mixed> $payload   Parsed payload.
	 * @param int                  $tenant_id Tenant.
	 * @return array<string, mixed>|null
	 */
	private static function recorded( array $fixture, array $payload, int $tenant_id ): ?array {
		foreach ( ResultService::for_match( (int) $fixture['id'], array(), $tenant_id ) as $existing ) {
			if ( (string) ( $existing['computed']['wedge']['event_id'] ?? '' ) === (string) $payload['event_id'] ) {
				return array(
					'status'    => 'already_recorded',
					'result_id' => (int) $existing['id'],
				);
			}
		}
		return null;
	}

	/**
	 * Scores a Wedge card with the given strokes. A level card with a declared tiebreak is scored as a putt-off.
	 *
	 * @param array<string, mixed> $fixture Match row.
	 * @param array<string, mixed> $sides   From MatchHandicaps::for_match().
	 * @param array<string, mixed> $payload Parsed payload.
	 * @return array<string, mixed>|WP_Error The result of ResultService::compute(), or an error with an HTTP status.
	 */
	private static function score_card( array $fixture, array $sides, array $payload ): array|WP_Error {
		$computed = ResultService::compute( $fixture, $sides, $payload['gross'], null );
		if ( ! is_wp_error( $computed ) && ScorecardEngine::TIED === $computed['state'] && null !== $payload['result']['tiebreak'] ) {
			$winner_side = null;
			foreach ( array(
				'a' => (int) $fixture['team_a_id'],
				'b' => (int) $fixture['team_b_id'],
			) as $key => $team ) {
				$winner_side = $team === $payload['result']['winner_team_id'] ? $key : $winner_side;
			}
			if ( null !== $winner_side ) {
				$computed = ResultService::compute(
					$fixture,
					$sides,
					$payload['gross'],
					array(
						'winner' => $winner_side,
						'detail' => (string) $payload['result']['tiebreak'],
					)
				);
			}
		}
		if ( is_wp_error( $computed ) ) {
			return new WP_Error( $computed->get_error_code(), $computed->get_error_message(), array( 'status' => 422 ) );
		}
		return $computed;
	}

	/**
	 * What differs between Wedge's result and the one worked out here.
	 *
	 * @param array<string, mixed> $payload  Parsed payload.
	 * @param array<string, mixed> $computed From ResultService::compute().
	 * @param array<string, mixed> $sides    From MatchHandicaps::for_match().
	 * @return list<string>
	 */
	private static function mismatches( array $payload, array $computed, array $sides ): array {
		$out = array();
		if ( (int) ( $payload['result']['winner_team_id'] ?? 0 ) !== (int) $computed['winner_team_id'] ) {
			$out[] = sprintf( 'Wedge says team %s won; the scores say team %d won.', null === $payload['result']['winner_team_id'] ? 'none' : (string) $payload['result']['winner_team_id'], (int) $computed['winner_team_id'] );
		}
		if ( ScorecardEngine::PUTT_OFF !== $computed['method'] && WedgePayload::normal_margin( (string) $payload['result']['margin'] ) !== WedgePayload::normal_margin( (string) $computed['margin_text'] ) ) {
			$out[] = sprintf( 'Wedge says the margin was %s; the scores say %s.', (string) $payload['result']['margin'], (string) $computed['margin_text'] );
		}
		$ours = array();
		foreach ( array( 'a', 'b' ) as $key ) {
			foreach ( $sides[ $key ] as $player ) {
				$ours[ $player['player_id'] ] = $player['strokes'];
			}
		}
		foreach ( $payload['teams'] as $team ) {
			foreach ( $team['players'] as $player ) {
				if ( null !== $player['strokes'] && isset( $ours[ $player['player_id'] ] ) && $ours[ $player['player_id'] ] !== $player['strokes'] ) {
					$out[] = sprintf( 'Wedge gave player %d %d strokes; CGC has %d.', $player['player_id'], $player['strokes'], $ours[ $player['player_id'] ] );
				}
			}
		}
		return $out;
	}

	/**
	 * Wedge's sent_at as a UTC database time, or null when it is missing, unreadable or in the future.
	 *
	 * @param string $text ISO 8601 time.
	 */
	private static function sent_at( string $text ): ?string {
		if ( '' === $text ) {
			return null;
		}
		try {
			$time = new \DateTimeImmutable( $text, new \DateTimeZone( 'UTC' ) );
		} catch ( \Exception $e ) {
			unset( $e );
			return null;
		}
		$time = $time->setTimezone( new \DateTimeZone( 'UTC' ) );
		return $time > Clock::now() ? null : $time->format( 'Y-m-d H:i:s' );
	}

	/**
	 * A reply.
	 *
	 * @param int    $status  HTTP status.
	 * @param string $code    Error code.
	 * @param string $message Message.
	 * @return array{status: int, body: array<string, mixed>}
	 */
	private static function reply( int $status, string $code, string $message ): array {
		return array(
			'status' => $status,
			'body'   => array(
				'code'    => $code,
				'message' => $message,
			),
		);
	}
}
