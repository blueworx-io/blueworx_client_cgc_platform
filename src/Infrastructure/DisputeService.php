<?php
/**
 * Result disputes: the queue, the 24 hour SLA, messages to both teams and the ruling.
 *
 * @package CGC\Championship
 */

declare(strict_types=1);

namespace CGC\Championship\Infrastructure;

use CGC\Championship\Clock;
use WP_Error;

// Table names come from Schema::table(), never from input.
// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared

/**
 * A dispute is raised when the other team says a result is wrong, or when Wedge's result does not match the one
 * worked out from the gross scores. The organisers have 24 hours to rule (the SLA). They see every scorecard, can
 * message both teams, and "Rule & resolve" ends the match with a reason that is audited.
 */
final class DisputeService {

	public const OPEN     = 'open';
	public const RESOLVED = 'resolved';

	public const SLA_HOURS = 24;

	/**
	 * Opens a dispute on a result that is waiting. Must run inside a MatchTransaction.
	 *
	 * @param array<string, mixed> $fixture   Match row.
	 * @param array<string, mixed> $result    The result being disputed (decoded).
	 * @param int                  $user_id   Who raised it (0 for the system, after a Wedge mismatch).
	 * @param int                  $team      Team that raised it (0 for the system).
	 * @param string               $reason    Why.
	 * @param int                  $tenant_id Tenant.
	 * @return int|WP_Error Dispute id.
	 */
	public static function open( array $fixture, array $result, int $user_id, int $team, string $reason, int $tenant_id = 1 ): int|WP_Error {
		global $wpdb;

		$match_id = (int) $fixture['id'];
		$now      = Clock::mysql();
		$due      = Clock::now()->modify( '+' . self::SLA_HOURS . ' hours' )->format( 'Y-m-d H:i:s' );
		$results  = Schema::table( 'match_results' );
		$ok       = $wpdb->insert(
			Schema::table( 'disputes' ),
			MatchRepository::base_row( $tenant_id ) + array(
				'match_id'   => $match_id,
				'raised_by'  => $user_id,
				'reason'     => mb_substr( $reason, 0, 2000 ),
				'status'     => self::OPEN,
				'sla_due_at' => $due,
			)
		);
		if ( false === $ok ) {
			return MatchTransaction::db_error();
		}
		$dispute_id = (int) $wpdb->insert_id;
		if ( false === $wpdb->query( $wpdb->prepare( "UPDATE {$results} SET status = %s, updated_at = %s WHERE id = %d AND tenant_id = %d", ResultService::DISPUTED, $now, (int) $result['id'], $tenant_id ) ) ) {
			return MatchTransaction::db_error();
		}
		$moved = ResultService::set_match_status( $match_id, MatchRepository::DISPUTED, array(), $tenant_id );
		if ( is_wp_error( $moved ) ) {
			return $moved;
		}
		if ( false === MatchRepository::add_event(
			$match_id,
			'dispute_opened',
			$team,
			$user_id,
			array(
				'dispute_id' => $dispute_id,
				'sla_due_at' => $due,
			),
			$tenant_id
		)
			|| false === AuditLogger::log(
				'result.dispute',
				'match',
				$match_id,
				$reason,
				array( 'status' => (string) $fixture['status'] ),
				array(
					'status'     => MatchRepository::DISPUTED,
					'dispute_id' => $dispute_id,
					'sla_due_at' => $due,
				),
				$tenant_id
			) ) {
			return MatchTransaction::db_error();
		}
		foreach ( array( (int) $fixture['team_a_id'], (int) $fixture['team_b_id'] ) as $notify ) {
			NotificationService::team(
				$notify,
				'result.disputed',
				sprintf(
					/* translators: %s: match code. */
					__( 'The result of match %s is disputed', 'cgc' ),
					(string) $fixture['code']
				),
				__( 'An organiser will look at both scorecards and rule within 24 hours. You may get a message from them here.', 'cgc' ),
				$match_id,
				array(),
				$tenant_id
			);
		}
		return $dispute_id;
	}

	/**
	 * One dispute.
	 *
	 * @param int $id        Dispute id.
	 * @param int $tenant_id Tenant.
	 * @return array<string, mixed>|null
	 */
	public static function get( int $id, int $tenant_id = 1 ): ?array {
		global $wpdb;

		$table = Schema::table( 'disputes' );
		$row   = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d AND tenant_id = %d", $id, $tenant_id ), ARRAY_A );
		return is_array( $row ) ? $row : null;
	}

	/**
	 * Open disputes, the one due first on top, each with the match and every scorecard.
	 *
	 * @param int $tenant_id Tenant.
	 * @return list<array<string, mixed>> Dispute rows plus "match", "results", "left_seconds" (negative when overdue) and "messages".
	 */
	public static function queue( int $tenant_id = 1 ): array {
		global $wpdb;

		$table = Schema::table( 'disputes' );
		$rows  = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} WHERE tenant_id = %d AND status = %s ORDER BY sla_due_at ASC, id ASC LIMIT 200", $tenant_id, self::OPEN ), ARRAY_A );
		$out   = array();
		$now   = Clock::now()->getTimestamp();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$fixture = MatchRepository::get( (int) $row['match_id'], $tenant_id );
			if ( null === $fixture ) {
				continue;
			}
			$due                 = MatchRepository::time( (string) $row['sla_due_at'] );
			$row['match']        = MatchRepository::with_names( $fixture );
			$row['results']      = ResultService::for_match( (int) $row['match_id'], array( ResultService::DISPUTED ), $tenant_id );
			$row['left_seconds'] = null === $due ? 0 : $due->getTimestamp() - $now;
			$row['messages']     = array_values(
				array_filter(
					MatchRepository::events( (int) $row['match_id'], 'dispute_message', $tenant_id ),
					static fn( array $event ): bool => (int) ( $event['payload']['dispute_id'] ?? 0 ) === (int) $row['id']
				)
			);
			$out[]               = $row;
		}
		return $out;
	}

	/**
	 * A plain description of the time left on the SLA.
	 *
	 * @param int $seconds Seconds left, negative when overdue.
	 */
	public static function sla_text( int $seconds ): string {
		$abs   = abs( $seconds );
		$hours = intdiv( $abs, 3600 );
		$mins  = intdiv( $abs % 3600, 60 );
		$span  = sprintf(
			/* translators: 1: hours, 2: minutes. */
			__( '%1$dh %2$02dm', 'cgc' ),
			$hours,
			$mins
		);
		return $seconds < 0
			? sprintf(
				/* translators: %s: time such as 2h 05m. */
				__( 'Overdue by %s', 'cgc' ),
				$span
			)
			: sprintf(
				/* translators: %s: time such as 23h 10m. */
				__( '%s left', 'cgc' ),
				$span
			);
	}

	/**
	 * An organiser messages both teams about a dispute.
	 *
	 * @param int    $dispute_id Dispute.
	 * @param string $text       The message.
	 * @param int    $tenant_id  Tenant.
	 * @return bool|WP_Error
	 */
	public static function message( int $dispute_id, string $text, int $tenant_id = 1 ): bool|WP_Error {
		if ( ! current_user_can( 'cgc_resolve_disputes' ) ) {
			return new WP_Error( 'cgc_forbidden', __( 'You do not have permission to do that.', 'cgc' ) );
		}
		$text = trim( $text );
		if ( '' === $text ) {
			return new WP_Error( 'cgc_message_needed', __( 'Write the message first.', 'cgc' ) );
		}
		return MatchTransaction::run(
			$tenant_id,
			static function () use ( $dispute_id, $text, $tenant_id ): bool|WP_Error {
				$dispute = self::get( $dispute_id, $tenant_id );
				$fixture = null === $dispute ? null : MatchRepository::get( (int) $dispute['match_id'], $tenant_id );
				if ( null === $dispute || null === $fixture || self::OPEN !== (string) $dispute['status'] ) {
					return new WP_Error( 'cgc_no_dispute', __( 'That dispute is not open.', 'cgc' ) );
				}
				if ( false === MatchRepository::add_event(
					(int) $fixture['id'],
					'dispute_message',
					0,
					get_current_user_id(),
					array(
						'dispute_id' => $dispute_id,
						'message'    => mb_substr( $text, 0, 1000 ),
					),
					$tenant_id
				)
					|| false === AuditLogger::log( 'dispute.message', 'match', (int) $fixture['id'], $text, null, array( 'dispute_id' => $dispute_id ), $tenant_id ) ) {
					return MatchTransaction::db_error();
				}
				foreach ( array( (int) $fixture['team_a_id'], (int) $fixture['team_b_id'] ) as $team ) {
					NotificationService::team(
						$team,
						'dispute.message',
						sprintf(
							/* translators: %s: match code. */
							__( 'Message about the disputed result of match %s', 'cgc' ),
							(string) $fixture['code']
						),
						mb_substr( $text, 0, 1000 ),
						(int) $fixture['id'],
						array(),
						$tenant_id
					);
				}
				return true;
			}
		);
	}

	/**
	 * "Rule & resolve": the organiser ends the match by accepting one of the scorecards, or by ruling a winner.
	 *
	 * @param int    $dispute_id Dispute.
	 * @param string $choice     "result:<id>" to accept a scorecard, or "rule" to name the winner.
	 * @param int    $winner     Winning team when the choice is "rule".
	 * @param string $ruling     The ruling and why. Required.
	 * @param int    $tenant_id  Tenant.
	 * @return bool|WP_Error
	 */
	public static function resolve( int $dispute_id, string $choice, int $winner, string $ruling, int $tenant_id = 1 ): bool|WP_Error {
		if ( ! current_user_can( 'cgc_resolve_disputes' ) ) {
			return new WP_Error( 'cgc_forbidden', __( 'You do not have permission to do that.', 'cgc' ) );
		}
		$ruling = trim( $ruling );
		if ( '' === $ruling ) {
			return new WP_Error( 'cgc_reason_needed', __( 'Write the ruling and why you made it.', 'cgc' ) );
		}
		return MatchTransaction::run(
			$tenant_id,
			static function () use ( $dispute_id, $choice, $winner, $ruling, $tenant_id ): bool|WP_Error {
				global $wpdb;

				$dispute = self::get( $dispute_id, $tenant_id );
				$fixture = null === $dispute ? null : MatchRepository::get( (int) $dispute['match_id'], $tenant_id );
				if ( null === $dispute || null === $fixture || self::OPEN !== (string) $dispute['status'] || MatchRepository::DISPUTED !== (string) $fixture['status'] ) {
					return new WP_Error( 'cgc_no_dispute', __( 'That dispute is not open.', 'cgc' ) );
				}
				$by     = get_current_user_id();
				$result = null;
				if ( 'rule' === $choice ) {
					if ( (int) $fixture['team_a_id'] !== $winner && (int) $fixture['team_b_id'] !== $winner ) {
						return new WP_Error( 'cgc_bad_winner', __( 'Choose one of the two teams as the winner.', 'cgc' ) );
					}
					// The ruling is stored as its own result, so the match still has a result row that says who won and why.
					// It keeps the play time of the card that was disputed (the time Wedge sent, for a Wedge card).
					$played = Clock::mysql();
					foreach ( ResultService::for_match( (int) $fixture['id'], array( ResultService::DISPUTED ), $tenant_id ) as $disputed ) {
						if ( ! empty( $disputed['computed']['played_at'] ) ) {
							$played = (string) $disputed['computed']['played_at'];
							break;
						}
					}
					$result_id = ResultService::insert(
						$fixture,
						$by,
						0,
						array(),
						array(
							'winner'         => (int) $fixture['team_a_id'] === $winner ? 'a' : 'b',
							'winner_team_id' => $winner,
							'margin_text'    => __( 'Organiser ruling', 'cgc' ),
							'method'         => 'admin_override',
							'holes_played'   => 0,
							'state_text'     => '',
							'tiebreak'       => null,
							'holes'          => array(),
						),
						array(
							'a' => array(),
							'b' => array(),
						),
						ResultService::DISPUTED,
						'admin',
						Clock::mysql(),
						$tenant_id,
						array(
							'ruling'    => $ruling,
							'played_at' => $played,
						)
					);
					if ( is_wp_error( $result_id ) ) {
						return $result_id;
					}
					$result = ResultService::get( $result_id, $tenant_id );
				} elseif ( 1 === preg_match( '/^result:([0-9]+)$/', $choice, $found ) ) {
					$result = ResultService::get( (int) $found[1], $tenant_id );
					if ( null !== $result && ( (int) $result['match_id'] !== (int) $fixture['id'] || ResultService::DISPUTED !== (string) $result['status'] ) ) {
						$result = null;
					}
				}
				if ( null !== $result && 'rule' !== $choice && (int) ( $result['winner_team_id'] ?? 0 ) <= 0 ) {
					return new WP_Error( 'cgc_no_winner', __( 'That scorecard leaves the match level, so it does not decide it. Rule a winner instead.', 'cgc' ) );
				}
				if ( null === $result ) {
					return new WP_Error( 'cgc_bad_choice', __( 'Choose a scorecard to accept, or rule a winner.', 'cgc' ) );
				}
				$source = 'admin';
				$done   = ResultService::finalize( $fixture, $result, ResultService::CONFIRMED, $by, 'Dispute ruled: ' . $ruling, $source, $tenant_id );
				if ( is_wp_error( $done ) ) {
					return $done;
				}
				$now = Clock::mysql();
				if ( false === $wpdb->update(
					Schema::table( 'disputes' ),
					array(
						'status'      => self::RESOLVED,
						'resolution'  => mb_substr( $ruling, 0, 2000 ),
						'resolved_by' => $by,
						'updated_at'  => $now,
					),
					array(
						'id'        => $dispute_id,
						'tenant_id' => $tenant_id,
					)
				) || false === AuditLogger::log(
					'dispute.resolve',
					'match',
					(int) $fixture['id'],
					$ruling,
					array(
						'status'     => MatchRepository::DISPUTED,
						'dispute_id' => $dispute_id,
					),
					array(
						'status'         => MatchRepository::COMPLETED,
						'result_id'      => (int) $result['id'],
						'winner_team_id' => (int) $result['winner_team_id'],
					),
					$tenant_id
				) ) {
					return MatchTransaction::db_error();
				}
				return true;
			}
		);
	}
}
