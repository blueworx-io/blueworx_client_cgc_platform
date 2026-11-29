<?php
/**
 * Entry fee payments and refunds.
 *
 * @package CGC\Championship
 */

declare(strict_types=1);

namespace CGC\Championship\Infrastructure;

use CGC\Championship\Clock;
use CGC\Championship\DemoMode;
use CGC\Championship\Domain\Payment\GatewayResult;
use CGC\Championship\Domain\Payment\PaymentGateway;
use CGC\Championship\Settings;
use WP_Error;

// Table names come from Schema::table(), never from input.
// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared

/**
 * Saves payments and calls the PaymentGateway. Business code goes through here, never to a gateway.
 *
 * It does not check who is asking: the caller checks that the user is the captain (checkout) or has
 * the cgc_manage_payments capability (refund).
 */
final class PaymentService {

	/**
	 * The gateway in use. The demo has only the mock; a real provider would be chosen here.
	 */
	public static function gateway(): PaymentGateway {
		return new MockGateway( (bool) Settings::get( 'mock_payment_fail', false ) );
	}

	/**
	 * Pays the entry fee for a draft team. The team must follow the entry rules first.
	 *
	 * @param int                 $team_id   Team.
	 * @param int                 $player_id Captain's player id.
	 * @param PaymentGateway|null $gateway   Gateway to use. Defaults to gateway().
	 * @param int                 $tenant_id Tenant.
	 * @return array<string, mixed>|WP_Error The payment row.
	 */
	public static function checkout( int $team_id, int $player_id, ?PaymentGateway $gateway = null, int $tenant_id = 1 ): array|WP_Error {
		global $wpdb;

		$team = TeamRepository::get( $team_id, $tenant_id );
		if ( null === $team || (int) $team['captain_player_id'] !== $player_id ) {
			return new WP_Error( 'cgc_not_captain', __( 'Only the captain can pay for the team.', 'cgc' ) );
		}
		if ( TeamRepository::DRAFT !== $team['status'] ) {
			return new WP_Error( 'cgc_already_paid', __( 'This team has already paid.', 'cgc' ) );
		}
		$issues = TeamRepository::roster_issues( $team_id, $tenant_id );
		if ( array() !== $issues ) {
			return new WP_Error( 'cgc_team_not_eligible', $issues[0]['message'] );
		}
		$tournament = TournamentRepository::get( (int) $team['tournament_id'], $tenant_id );
		if ( null === $tournament ) {
			return new WP_Error( 'cgc_no_tournament', __( 'This tournament could not be found.', 'cgc' ) );
		}
		$amount   = (int) $tournament['fee_pence'];
		$currency = (string) $tournament['currency'];

		$now  = Clock::mysql();
		$done = $wpdb->insert(
			Schema::table( 'payments' ),
			array(
				'tenant_id'    => $tenant_id,
				'created_at'   => $now,
				'updated_at'   => $now,
				'is_demo'      => DemoMode::enabled() ? 1 : 0,
				'team_id'      => $team_id,
				'player_id'    => $player_id,
				'amount_pence' => $amount,
				'currency'     => $currency,
				'provider'     => 'mock',
				'status'       => GatewayResult::PENDING,
			)
		);
		if ( false === $done ) {
			return new WP_Error( 'cgc_db_error', __( 'The database could not save that.', 'cgc' ) );
		}
		$payment_id = (int) $wpdb->insert_id;

		$gateway = $gateway ?? self::gateway();
		$result  = $gateway->createCheckout( $team_id, $amount, $currency );
		self::save_status( $payment_id, $result->status, $result->provider_ref, $tenant_id );

		if ( GatewayResult::PAID !== $result->status ) {
			return new WP_Error( 'cgc_payment_failed', __( 'The payment did not go through. Nothing was charged. Try again.', 'cgc' ) );
		}

		// Move the team to paid only if it is still a draft, so two clicks cannot pay twice.
		$moved = $wpdb->update(
			Schema::table( 'teams' ),
			array(
				'status'     => TeamRepository::PAID,
				'paid_at'    => $now,
				'updated_at' => $now,
			),
			array(
				'id'        => $team_id,
				'tenant_id' => $tenant_id,
				'status'    => TeamRepository::DRAFT,
			)
		);
		if ( 1 !== $moved ) {
			$gateway->refund( $result->provider_ref, $amount, 'Duplicate payment' );
			$wpdb->update(
				Schema::table( 'payments' ),
				array(
					'status'         => GatewayResult::REFUNDED,
					'refunded_pence' => $amount,
					'refund_reason'  => 'Duplicate payment',
					'updated_at'     => $now,
				),
				array(
					'id'        => $payment_id,
					'tenant_id' => $tenant_id,
				)
			);
			return new WP_Error( 'cgc_already_paid', __( 'This team has already paid.', 'cgc' ) );
		}

		$payment = self::get( $payment_id, $tenant_id );
		return $payment ?? array( 'id' => $payment_id );
	}

	/**
	 * Refunds a paid entry fee in full, withdraws the team and writes an audit row.
	 *
	 * @param int                 $payment_id Payment.
	 * @param string              $reason     Why. Required.
	 * @param PaymentGateway|null $gateway    Gateway to use. Defaults to gateway().
	 * @param int                 $tenant_id  Tenant.
	 * @return array<string, mixed>|WP_Error The refunded payment row.
	 */
	public static function refund( int $payment_id, string $reason, ?PaymentGateway $gateway = null, int $tenant_id = 1 ): array|WP_Error {
		$reason = trim( $reason );
		if ( '' === $reason ) {
			return new WP_Error( 'cgc_reason_required', __( 'Give a reason for the refund.', 'cgc' ) );
		}
		// One refund of a payment at a time, from the check to the save, so the provider is never asked twice.
		$lock = 'refund_' . $payment_id;
		if ( ! Db::lock( $lock ) ) {
			return new WP_Error( 'cgc_refund_busy', __( 'Another refund of this payment is in progress, or the database would not give the lock. Nothing was changed. Try again in a moment.', 'cgc' ) );
		}
		try {
			return self::refund_locked( $payment_id, $reason, $gateway, $tenant_id );
		} finally {
			Db::unlock( $lock );
		}
	}

	/**
	 * The refund itself, run while the payment's lock is held.
	 *
	 * @param int                 $payment_id Payment.
	 * @param string              $reason     Why.
	 * @param PaymentGateway|null $gateway    Gateway to use.
	 * @param int                 $tenant_id  Tenant.
	 * @return array<string, mixed>|WP_Error
	 */
	private static function refund_locked( int $payment_id, string $reason, ?PaymentGateway $gateway, int $tenant_id ): array|WP_Error {
		$payment = self::get( $payment_id, $tenant_id );
		if ( null === $payment ) {
			return new WP_Error( 'cgc_payment_missing', __( 'That payment could not be found.', 'cgc' ) );
		}
		if ( GatewayResult::PAID !== $payment['status'] ) {
			return new WP_Error( 'cgc_not_refundable', __( 'Only a paid payment can be refunded.', 'cgc' ) );
		}

		$team_id = (int) $payment['team_id'];
		$team    = TeamRepository::get( $team_id, $tenant_id );
		$before  = array(
			'payment'    => array(
				'status'         => $payment['status'],
				'amount_pence'   => (int) $payment['amount_pence'],
				'refunded_pence' => (int) $payment['refunded_pence'],
			),
			'team'       => array( 'status' => $team['status'] ?? null ),
			'member_ids' => array_map( 'intval', array_column( TeamRepository::members( $team_id, false, $tenant_id ), 'player_id' ) ),
		);

		$amount = (int) $payment['amount_pence'];

		// A refund the provider made but the site could not save is remembered, so trying again saves it
		// without asking the provider to refund a second time.
		$ref   = self::unsaved_refund_ref( $payment_id, $tenant_id );
		$asked = '' === $ref;
		if ( $asked ) {
			// Check the save can work before any money moves: a site that cannot start a transaction would
			// otherwise refund and then fail every retry.
			if ( ! Db::begin( array( 'payments', 'teams', 'team_members', 'audit_log' ) ) ) {
				return new WP_Error( 'cgc_refund_cannot_save', __( 'The database cannot save a refund safely right now (its tables cannot roll back). Nothing was refunded or changed.', 'cgc' ) );
			}
			Db::rollback();
			$gateway = $gateway ?? self::gateway();
			$result  = $gateway->refund( (string) $payment['provider_ref'], $amount, $reason );
			if ( GatewayResult::REFUNDED !== $result->status ) {
				return new WP_Error( 'cgc_refund_failed', __( 'The refund did not go through. Nothing was changed.', 'cgc' ) );
			}
			$ref = $result->provider_ref;
		}

		$after = array(
			'payment' => array(
				'status'         => GatewayResult::REFUNDED,
				'amount_pence'   => $amount,
				'refunded_pence' => $amount,
				'refund_ref'     => $ref,
			),
			'team'    => array( 'status' => TeamRepository::WITHDRAWN ),
		);

		// The payment, the team and the audit row are saved together or not at all.
		$saved = self::save_refund( $payment_id, $team_id, $amount, $reason, $before, $after, $tenant_id );
		if ( true !== $saved ) {
			if ( 'cgc_not_refundable' === $saved->get_error_code() ) {
				if ( $asked ) {
					// The payment stopped being paid while the provider was asked (only possible without the lock).
					// Keep the reference so the second provider refund can be found.
					AuditLogger::log( 'payment.refund_duplicate', 'payment', $payment_id, $reason, $before, $after, $tenant_id );
				}
				return $saved;
			}
			// Remember the provider's reference in two places, the audit log and an option, so that Refund again
			// finds it. If neither could be written, say so, because a retry would refund a second time.
			$remembered = false !== AuditLogger::log( 'payment.refund_unsaved', 'payment', $payment_id, $reason, $before, $after, $tenant_id );
			$remembered = update_option( self::unsaved_option( $payment_id ), $ref, false ) || $remembered;
			if ( ! $remembered ) {
				return new WP_Error(
					'cgc_refund_not_saved_manual',
					sprintf(
						/* translators: %s: the provider's refund reference. */
						__( 'The provider refunded the money (reference %s) but the site could not save it or note it. Do NOT use Refund again, as that would refund a second time. Write the reference down and ask the developer to record it.', 'cgc' ),
						$ref
					)
				);
			}
			return new WP_Error(
				'cgc_refund_not_saved',
				sprintf(
					/* translators: %s: the provider's refund reference. */
					__( 'The provider refunded the money (reference %s) but the site could not save it, so the payment still shows as paid. Use Refund again to save it. The money will not be refunded twice.', 'cgc' ),
					$ref
				)
			);
		}
		delete_option( self::unsaved_option( $payment_id ) );

		return self::get( $payment_id, $tenant_id ) ?? $payment;
	}

	/**
	 * Saves a refund in one transaction: marks the payment refunded, withdraws the team and writes the audit row.
	 *
	 * @param int                  $payment_id Payment.
	 * @param int                  $team_id    Team.
	 * @param int                  $amount     Amount refunded, in pence.
	 * @param string               $reason     Reason.
	 * @param array<string, mixed> $before     Audit snapshot before.
	 * @param array<string, mixed> $after      Audit snapshot after.
	 * @param int                  $tenant_id  Tenant.
	 * @return true|WP_Error cgc_not_refundable when the payment was no longer paid, cgc_refund_not_saved on any other failure.
	 */
	private static function save_refund( int $payment_id, int $team_id, int $amount, string $reason, array $before, array $after, int $tenant_id ): bool|WP_Error {
		global $wpdb;

		$failed = new WP_Error( 'cgc_refund_not_saved', '' );
		if ( ! Db::begin( array( 'payments', 'teams', 'team_members', 'audit_log' ) ) ) {
			return $failed;
		}
		// Only a payment that is still paid can be refunded, so two admins cannot refund it twice.
		$changed = $wpdb->update(
			Schema::table( 'payments' ),
			array(
				'status'         => GatewayResult::REFUNDED,
				'refunded_pence' => $amount,
				'refund_reason'  => $reason,
				'updated_at'     => Clock::mysql(),
			),
			array(
				'id'        => $payment_id,
				'tenant_id' => $tenant_id,
				'status'    => GatewayResult::PAID,
			)
		);
		if ( 0 === $changed ) {
			Db::rollback();
			return new WP_Error( 'cgc_not_refundable', __( 'Only a paid payment can be refunded.', 'cgc' ) );
		}
		if ( 1 !== $changed || ! TeamRepository::withdraw( $team_id, $tenant_id ) || false === AuditLogger::log( 'payment.refund', 'payment', $payment_id, $reason, $before, $after, $tenant_id ) ) {
			Db::rollback();
			return $failed;
		}
		return Db::commit() ? true : $failed;
	}

	/**
	 * Name of the option that keeps the reference of a refund that was made but not saved.
	 *
	 * @param int $payment_id Payment.
	 */
	private static function unsaved_option( int $payment_id ): string {
		return 'cgc_unsaved_refund_' . $payment_id;
	}

	/**
	 * The provider's refund reference of a refund that was made but not saved, or an empty string.
	 *
	 * @param int $payment_id Payment.
	 * @param int $tenant_id  Tenant.
	 */
	private static function unsaved_refund_ref( int $payment_id, int $tenant_id ): string {
		global $wpdb;

		$noted = get_option( self::unsaved_option( $payment_id ), '' );
		if ( is_string( $noted ) && '' !== $noted ) {
			return $noted;
		}

		$table = Schema::table( 'audit_log' );
		$json  = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT after_json FROM {$table} WHERE tenant_id = %d AND action = %s AND entity_type = %s AND entity_id = %d ORDER BY id DESC LIMIT 1",
				$tenant_id,
				'payment.refund_unsaved',
				'payment',
				$payment_id
			)
		);
		$data  = is_string( $json ) ? json_decode( $json, true ) : null;
		return is_array( $data ) && is_string( $data['payment']['refund_ref'] ?? null ) ? (string) $data['payment']['refund_ref'] : '';
	}

	/**
	 * One payment, or null.
	 *
	 * @param int $id        Payment id.
	 * @param int $tenant_id Tenant.
	 * @return array<string, mixed>|null
	 */
	public static function get( int $id, int $tenant_id = 1 ): ?array {
		global $wpdb;

		$table = Schema::table( 'payments' );
		$row   = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d AND tenant_id = %d", $id, $tenant_id ), ARRAY_A );
		return is_array( $row ) ? $row : null;
	}

	/**
	 * The newest payment of a team, or null.
	 *
	 * @param int $team_id   Team.
	 * @param int $tenant_id Tenant.
	 * @return array<string, mixed>|null
	 */
	public static function latest_for_team( int $team_id, int $tenant_id = 1 ): ?array {
		global $wpdb;

		$table = Schema::table( 'payments' );
		$row   = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE team_id = %d AND tenant_id = %d ORDER BY id DESC LIMIT 1", $team_id, $tenant_id ), ARRAY_A );
		return is_array( $row ) ? $row : null;
	}

	/**
	 * Payments of a tournament with the team name, newest first.
	 *
	 * @param int $tournament_id Tournament.
	 * @param int $tenant_id     Tenant.
	 * @return list<array<string, mixed>>
	 */
	public static function list_for_tournament( int $tournament_id, int $tenant_id = 1 ): array {
		global $wpdb;

		$payments = Schema::table( 'payments' );
		$teams    = Schema::table( 'teams' );
		$rows     = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT p.*, t.name AS team_name FROM {$payments} p INNER JOIN {$teams} t ON t.id = p.team_id
				WHERE t.tournament_id = %d AND p.tenant_id = %d ORDER BY p.id DESC",
				$tournament_id,
				$tenant_id
			),
			ARRAY_A
		);
		return is_array( $rows ) ? array_values( $rows ) : array();
	}

	/**
	 * Human label for a payment: "Paid (demo)", "Pending", "Refunded (demo)" and so on.
	 *
	 * @param array<string, mixed> $payment Payment row.
	 */
	public static function status_label( array $payment ): string {
		$demo  = 'mock' === ( $payment['provider'] ?? '' );
		$names = array(
			GatewayResult::PAID     => __( 'Paid', 'cgc' ),
			GatewayResult::PENDING  => __( 'Pending', 'cgc' ),
			GatewayResult::REFUNDED => __( 'Refunded', 'cgc' ),
			GatewayResult::FAILED   => __( 'Failed', 'cgc' ),
		);
		$label = $names[ $payment['status'] ?? '' ] ?? (string) ( $payment['status'] ?? '' );
		return $demo ? $label . ' ' . __( '(demo)', 'cgc' ) : $label;
	}

	/**
	 * Saves the outcome of a gateway call on a payment.
	 *
	 * @param int    $payment_id   Payment.
	 * @param string $status       New status.
	 * @param string $provider_ref Provider reference.
	 * @param int    $tenant_id    Tenant.
	 */
	private static function save_status( int $payment_id, string $status, string $provider_ref, int $tenant_id ): void {
		global $wpdb;

		$wpdb->update(
			Schema::table( 'payments' ),
			array(
				'status'       => $status,
				'provider_ref' => '' === $provider_ref ? null : $provider_ref,
				'updated_at'   => Clock::mysql(),
			),
			array(
				'id'        => $payment_id,
				'tenant_id' => $tenant_id,
			)
		);
	}
}
