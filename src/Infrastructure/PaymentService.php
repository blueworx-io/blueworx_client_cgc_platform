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
	 * Start of the claim value while the provider is being asked, followed by a colon and the Unix time.
	 */
	private const PENDING = 'pending';

	/**
	 * How long a claim still counts as a refund in progress. Older than this, nobody knows what happened.
	 */
	private const IN_PROGRESS_SECONDS = 300;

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
		if ( self::has_stuck_charge( $team_id, $tenant_id ) ) {
			return new WP_Error( 'cgc_paid_not_saved', __( 'A payment for this team was taken but could not be saved or given back. An organiser needs to check it. Do not pay again.', 'cgc' ) );
		}
		// A draft team must not be charged again while a payment of it is marked paid: another payment may still be
		// finishing, or its team update may have failed. Do not claim the save failed; ask the captain to look again.
		if ( self::team_holds_money( $team_id, $tenant_id ) ) {
			return new WP_Error( 'cgc_payment_in_progress', __( 'A payment for this team has already been taken. Do not pay again. Refresh this page in a moment and check the payment status; if the team still does not show as paid, an organiser needs to check it.', 'cgc' ) );
		}
		$issues = TeamRepository::roster_issues( $team_id, $tenant_id );
		if ( array() !== $issues ) {
			return new WP_Error( 'cgc_team_not_eligible', $issues[0]['message'] );
		}
		$tournament = TournamentRepository::get( (int) $team['tournament_id'], $tenant_id );
		if ( null === $tournament ) {
			return new WP_Error( 'cgc_no_tournament', __( 'This tournament could not be found.', 'cgc' ) );
		}
		$closed = TournamentRepository::refuse_if_suspended( (int) $team['tournament_id'], $tenant_id );
		if ( null !== $closed ) {
			return $closed;
		}
		$amount   = TournamentRepository::entry_fee_pence();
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

		$gateway      = $gateway ?? self::gateway();
		$result       = $gateway->createCheckout( $team_id, $amount, $currency );
		$status_saved = self::save_status( $payment_id, $result->status, $result->provider_ref, $tenant_id );
		if ( GatewayResult::PAID === $result->status && ! $status_saved ) {
			return self::charge_not_saved( $gateway, $payment_id, $result->provider_ref, $amount, $tenant_id );
		}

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
			// 0 rows: another request already paid the team. false: the database failed and the team is still a draft.
			$db_failed = false === $moved;
			$give_back = $gateway->refund( $result->provider_ref, $amount, 'Duplicate payment' );
			if ( GatewayResult::REFUNDED !== $give_back->status ) {
				// The money was taken twice and the provider did not give it back. The payment stays paid, so
				// it still shows in the Payments list, and an audit row tells an organiser to refund it by hand.
				AuditLogger::log(
					'payment.duplicate_not_refunded',
					'payment',
					$payment_id,
					'Duplicate payment, automatic refund failed',
					array( 'payment' => array( 'status' => GatewayResult::PAID ) ),
					array(
						'payment' => array(
							'status'       => GatewayResult::PAID,
							'provider_ref' => $result->provider_ref,
						),
					),
					$tenant_id
				);
				if ( $db_failed ) {
					return new WP_Error( 'cgc_paid_not_saved', __( 'The payment was taken but the site could not save it on the team, and it could not be given back automatically. An organiser needs to check it. Do not pay again.', 'cgc' ) );
				}
				return new WP_Error( 'cgc_duplicate_not_refunded', __( 'This team has already paid, and this second payment could not be given back automatically. An organiser needs to refund it. Do not pay again.', 'cgc' ) );
			}
			$marked = $wpdb->update(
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
			if ( 1 !== $marked ) {
				// The provider gave the money back but the site could not say so. Keep the provider's reference
				// in the audit log, where Refund looks for it, so refunding this payment later saves the refund
				// without asking the provider a second time.
				$kept = AuditLogger::log(
					'payment.refund_unsaved',
					'payment',
					$payment_id,
					'Duplicate payment',
					array( 'payment' => array( 'status' => GatewayResult::PAID ) ),
					array(
						'payment' => array(
							'status'     => GatewayResult::REFUNDED,
							'refund_ref' => $give_back->provider_ref,
						),
					),
					$tenant_id
				);
				if ( false === $kept ) {
					return new WP_Error(
						'cgc_refund_not_saved_manual',
						sprintf(
							/* translators: %s: the provider's refund reference. */
							__( 'The second payment was refunded by the provider (reference %s) but the site could not save or note it. Do NOT use Refund on it. Write the reference down and ask the developer to record it.', 'cgc' ),
							$give_back->provider_ref
						)
					);
				}
				if ( $db_failed ) {
					// The team is still a draft and the charge was given back: the captain can simply pay again.
					return new WP_Error( 'cgc_db_error', __( 'The database could not save that. The payment was given back, so nothing was charged. Try again.', 'cgc' ) );
				}
				return new WP_Error( 'cgc_refund_not_saved', __( 'The second payment was given back but the site could not save that, so the Payments screen shows it as "Refunded, not saved yet". An organiser can use Refund on it to finish saving; the money will not be refunded twice.', 'cgc' ) );
			}
			if ( $db_failed ) {
				return new WP_Error( 'cgc_db_error', __( 'The database could not save that. The payment was given back and nothing was charged. Try again.', 'cgc' ) );
			}
			return new WP_Error( 'cgc_already_paid', __( 'This team has already paid.', 'cgc' ) );
		}

		$payment = self::get( $payment_id, $tenant_id );
		return $payment ?? array( 'id' => $payment_id );
	}

	/**
	 * Refunds a paid payment in full and writes an audit row. The team is withdrawn when this was its last
	 * paid payment and it is entered (see save_refund()); refunding a leftover duplicate leaves it in place.
	 *
	 * Before the provider is asked, the refund is claimed in the options table with a plain INSERT on the
	 * unique option name, so only one request can claim a payment, with or without database locks. The
	 * claim holds "pending" until the provider answers, then the provider's reference. It is removed once
	 * the refund is saved. A claim left behind means money may have moved without being saved, so another
	 * refund is refused until a person has looked (pending), or saves the same reference without asking
	 * the provider again (a reference).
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
		$payment = self::get( $payment_id, $tenant_id );
		if ( null !== $payment && GatewayResult::PENDING === $payment['status'] ) {
			// A charge the provider took that the site could not save as paid: save it now so it can be refunded.
			$stuck_ref = self::stuck_ref( $payment_id, $tenant_id );
			if ( null !== $stuck_ref ) {
				if ( ! self::save_status( $payment_id, GatewayResult::PAID, $stuck_ref, $tenant_id ) ) {
					return new WP_Error( 'cgc_refund_cannot_save', __( 'The payment was taken but the site cannot save it yet. Nothing was refunded. Try again in a moment.', 'cgc' ) );
				}
				$payment = self::get( $payment_id, $tenant_id );
			}
		}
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
		$amount  = (int) $payment['amount_pence'];

		// A refund the provider made but the site could not save is remembered, so trying again saves it
		// without asking the provider to refund a second time.
		$ref = self::claimed_ref( $payment_id, $tenant_id );
		if ( is_wp_error( $ref ) ) {
			return $ref;
		}
		$asked = '' === $ref;
		if ( $asked ) {
			// Check the save can work before any money moves: a site that cannot start a transaction would
			// otherwise refund and then fail every retry.
			if ( ! Db::begin( array( 'payments', 'teams', 'team_members', 'audit_log' ) ) ) {
				return new WP_Error( 'cgc_refund_cannot_save', __( 'The database cannot save a refund safely right now (its tables cannot roll back). Nothing was refunded or changed.', 'cgc' ) );
			}
			Db::rollback();
			if ( ! self::claim( $payment_id ) ) {
				return new WP_Error( 'cgc_refund_busy', __( 'Another refund of this payment is in progress, or the site could not note this one. Nothing was refunded. Try again in a moment.', 'cgc' ) );
			}
			// The payment was read before the claim. Another refund may have finished and let go of its claim
			// in between, so read it again now that this request holds the claim, before any money moves.
			$current = self::get( $payment_id, $tenant_id );
			if ( null === $current || GatewayResult::PAID !== $current['status'] ) {
				self::release( $payment_id );
				return new WP_Error( 'cgc_not_refundable', __( 'Only a paid payment can be refunded.', 'cgc' ) );
			}
			$gateway = $gateway ?? self::gateway();
			$result  = $gateway->refund( (string) $payment['provider_ref'], $amount, $reason );
			if ( GatewayResult::REFUNDED !== $result->status ) {
				self::release( $payment_id );
				return new WP_Error( 'cgc_refund_failed', __( 'The refund did not go through. Nothing was changed.', 'cgc' ) );
			}
			$ref = $result->provider_ref;
			// The claim now holds the reference. If this write fails the claim stays "pending", which still
			// stops a second provider refund.
			self::note_ref( $payment_id, $ref );
		}

		$after = array(
			'payment' => array(
				'status'         => GatewayResult::REFUNDED,
				'amount_pence'   => $amount,
				'refunded_pence' => $amount,
				'refund_ref'     => $ref,
			),
			'team'    => array( 'status' => (string) ( $team['status'] ?? '' ) ), // Set by save_refund() when it withdraws the team.
		);

		// The payment, the team and the audit row are saved together or not at all.
		$withdrew = false;
		$saved    = self::save_refund( $payment_id, $team_id, $amount, $reason, $before, $after, $tenant_id, $withdrew );
		if ( true !== $saved ) {
			if ( 'cgc_not_refundable' === $saved->get_error_code() ) {
				// The payment stopped being paid while the provider was asked. Keep the reference so the
				// second provider refund can be found, and let go of the claim.
				if ( $asked ) {
					AuditLogger::log( 'payment.refund_duplicate', 'payment', $payment_id, $reason, $before, $after, $tenant_id );
				}
				self::release( $payment_id );
				return $saved;
			}
			// The reference is kept in the claim and in an audit row. Say so only if one of them holds it:
			// otherwise a retry could refund a second time.
			$remembered = false !== AuditLogger::log( 'payment.refund_unsaved', 'payment', $payment_id, $reason, $before, $after, $tenant_id );
			$remembered = $remembered || self::claim_value( $payment_id ) === $ref;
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
					__( 'The provider refunded the money (reference %s) but the site could not save it, so the Payments screen shows it as "Refunded, not saved yet". Use Refund again to save it. The money will not be refunded twice.', 'cgc' ),
					$ref
				)
			);
		}
		self::release( $payment_id );

		// A team that left is taken out of its draw: a draft draw is cleared, and in a published draw its opponents win by walkover.
		$resolved = $withdrew ? DrawService::resolve_withdrawal( $team_id, $tenant_id ) : array();
		if ( $withdrew && is_wp_error( $resolved ) ) {
			AuditLogger::log( 'draw.withdrawal_unresolved', 'team', $team_id, $resolved->get_error_message(), array(), array( 'payment_id' => $payment_id ), $tenant_id );
		}

		$row                      = self::get( $payment_id, $tenant_id ) ?? $payment;
		$row['team_withdrawn']    = $withdrew;
		$row['fixtures_resolved'] = ! is_wp_error( $resolved );
		return $row;
	}

	/**
	 * Saves a refund in one transaction: marks the payment refunded, withdraws the team when this refund took away
	 * its last paid fee, and writes the audit row.
	 *
	 * The team row is locked first, so refunds of two payments of the same team save one after the other and
	 * the second sees the first. A team that is entered is withdrawn when no other payment of it is still paid.
	 * A draft team (a payment left behind by a failure), a withdrawn team and a disqualified one are left alone.
	 *
	 * @param int                  $payment_id Payment.
	 * @param int                  $team_id    Team.
	 * @param int                  $amount     Amount refunded, in pence.
	 * @param string               $reason     Reason.
	 * @param array<string, mixed> $before     Audit snapshot before.
	 * @param array<string, mixed> $after      Audit snapshot after.
	 * @param int                  $tenant_id  Tenant.
	 * @param bool                 $withdrew   Set to true when this refund withdrew the team.
	 * @return true|WP_Error cgc_not_refundable when the payment was no longer paid, cgc_refund_not_saved on any other failure.
	 */
	private static function save_refund( int $payment_id, int $team_id, int $amount, string $reason, array $before, array $after, int $tenant_id, bool &$withdrew = false ): bool|WP_Error {
		global $wpdb;

		$failed = new WP_Error( 'cgc_refund_not_saved', '' );
		if ( ! Db::begin( array( 'payments', 'teams', 'team_members', 'audit_log' ) ) ) {
			return $failed;
		}
		$teams_table = Schema::table( 'teams' );
		$team_status = $wpdb->get_var( $wpdb->prepare( "SELECT status FROM {$teams_table} WHERE id = %d AND tenant_id = %d FOR UPDATE", $team_id, $tenant_id ) );
		if ( Db::last_query_failed() ) {
			Db::rollback();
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
		if ( 1 !== $changed ) {
			Db::rollback();
			return $failed;
		}
		// Any team that is entered (paid, approved and the later states) loses its place. A draft team, a team
		// already withdrawn and a disqualified one are left as they are.
		$withdraw = false;
		if ( is_string( $team_status ) && ! in_array( $team_status, array( TeamRepository::DRAFT, TeamRepository::WITHDRAWN, 'dq' ), true ) ) {
			$other = self::other_paid_exists( $payment_id, $team_id, $tenant_id );
			if ( null === $other ) {
				Db::rollback();
				return $failed;
			}
			$withdraw = ! $other;
		}
		if ( $withdraw ) {
			$after['team'] = array( 'status' => TeamRepository::WITHDRAWN );
		}
		if ( ( $withdraw && ! TeamRepository::withdraw( $team_id, $tenant_id ) ) || false === AuditLogger::log( 'payment.refund', 'payment', $payment_id, $reason, $before, $after, $tenant_id ) ) {
			Db::rollback();
			return $failed;
		}
		if ( ! Db::commit() ) {
			return $failed;
		}
		$withdrew = $withdraw;
		return true;
	}

	/**
	 * Whether the team has another payment that is still paid and really holds money. A payment whose
	 * refund the provider made but the site could not save (an audit row `payment.refund_unsaved`) does not
	 * count. A locking read, so it sees refunds saved
	 * by other requests. Call it inside the refund transaction, after the team row is locked.
	 *
	 * @param int $payment_id Payment being refunded.
	 * @param int $team_id    Team.
	 * @param int $tenant_id  Tenant.
	 * @return bool|null Null when the query failed.
	 */
	private static function other_paid_exists( int $payment_id, int $team_id, int $tenant_id ): ?bool {
		global $wpdb;

		$table = Schema::table( 'payments' );
		$holds = self::holds_money_sql( 'p' );
		$found = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT p.id FROM {$table} p WHERE p.team_id = %d AND p.tenant_id = %d AND p.id <> %d AND {$holds} LIMIT 1 FOR UPDATE",
				$team_id,
				$tenant_id,
				$payment_id
			)
		);
		return Db::last_query_failed() ? null : null !== $found;
	}

	/**
	 * Name of the options row that claims the refund of a payment.
	 *
	 * @param int $payment_id Payment.
	 */
	private static function claim_name( int $payment_id ): string {
		return 'cgc_refund_claim_' . $payment_id;
	}

	/**
	 * Reads the claim straight from the options table (no cache), or null when there is none.
	 *
	 * @param int $payment_id Payment.
	 */
	private static function claim_value( int $payment_id ): ?string {
		global $wpdb;

		$value = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", self::claim_name( $payment_id ) ) );
		return is_string( $value ) ? $value : null;
	}

	/**
	 * Claims the refund of a payment. A plain INSERT on the unique option name fails for a second claimer.
	 *
	 * @param int $payment_id Payment.
	 * @return bool Whether this request now holds the claim.
	 */
	private static function claim( int $payment_id ): bool {
		global $wpdb;

		$suppress = $wpdb->suppress_errors( true );
		$inserted = $wpdb->insert(
			$wpdb->options,
			array(
				'option_name'  => self::claim_name( $payment_id ),
				'option_value' => self::PENDING . ':' . time(),
				'autoload'     => 'no',
			)
		);
		$wpdb->suppress_errors( $suppress );
		return 1 === $inserted;
	}

	/**
	 * Stores the provider's reference in the claim.
	 *
	 * @param int    $payment_id Payment.
	 * @param string $ref        The provider's refund reference.
	 */
	private static function note_ref( int $payment_id, string $ref ): void {
		global $wpdb;

		$suppress = $wpdb->suppress_errors( true );
		$wpdb->update( $wpdb->options, array( 'option_value' => $ref ), array( 'option_name' => self::claim_name( $payment_id ) ) );
		$wpdb->suppress_errors( $suppress );
	}

	/**
	 * Lets go of the claim.
	 *
	 * @param int $payment_id Payment.
	 */
	private static function release( int $payment_id ): void {
		global $wpdb;

		$suppress = $wpdb->suppress_errors( true );
		$wpdb->delete( $wpdb->options, array( 'option_name' => self::claim_name( $payment_id ) ) );
		$wpdb->suppress_errors( $suppress );
	}

	/**
	 * The provider's refund reference of a refund that was made but not saved, or an empty string when none
	 * was made. A claim still "pending" means the provider may have refunded and nobody knows: an error.
	 *
	 * @param int $payment_id Payment.
	 * @param int $tenant_id  Tenant.
	 * @return string|WP_Error
	 */
	private static function claimed_ref( int $payment_id, int $tenant_id ): string|WP_Error {
		global $wpdb;

		$claim = self::claim_value( $payment_id );
		if ( null !== $claim && ! str_starts_with( $claim, self::PENDING ) && '' !== $claim ) {
			return $claim;
		}

		// No claim reference, but an audit row from a refund that was made and could not be saved.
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
		$ref   = is_array( $data ) && is_string( $data['payment']['refund_ref'] ?? null ) ? (string) $data['payment']['refund_ref'] : '';
		if ( '' === $ref && null !== $claim && str_starts_with( $claim, self::PENDING ) ) {
			$started = (int) substr( $claim, strlen( self::PENDING ) + 1 );
			if ( $started > 0 && time() - $started < self::IN_PROGRESS_SECONDS ) {
				return new WP_Error( 'cgc_refund_in_progress', __( 'This refund is still going through. Wait a few minutes, then look at the Payments screen. Do not refund again.', 'cgc' ) );
			}
			return new WP_Error( 'cgc_refund_pending', __( 'A refund of this payment was started and its result is not known. Nothing was changed. Check with the payment provider whether it refunded, and ask the developer to record it. Do not refund again until then.', 'cgc' ) );
		}
		return $ref;
	}

	/**
	 * SQL that is true for a payment whose refund the provider confirmed but the site could not mark: an audit row
	 * `payment.refund_unsaved`, or a refund claim option that already holds the provider's refund reference (not
	 * "pending"). The text has no placeholders and no input.
	 *
	 * @param string $alias Alias of the payments table in the query.
	 */
	public static function refund_confirmed_sql( string $alias ): string {
		global $wpdb;

		$audit = Schema::table( 'audit_log' );
		return "( EXISTS ( SELECT 1 FROM {$audit} ua WHERE ua.tenant_id = {$alias}.tenant_id AND ua.action = 'payment.refund_unsaved' AND ua.entity_type = 'payment' AND ua.entity_id = {$alias}.id )
				OR EXISTS ( SELECT 1 FROM {$wpdb->options} ur WHERE ur.option_name = CONCAT( 'cgc_refund_claim_', {$alias}.id ) AND ur.option_value <> '' AND LEFT( ur.option_value, 7 ) <> 'pending' ) )";
	}

	/**
	 * SQL that is true for a payment that really holds money: marked paid, and not one the provider refunded
	 * without the site being able to mark it (see refund_confirmed_sql()); or still pending but
	 * taken by the provider and never saved or given back (an audit row `payment.charge_stuck`, or, when that row could
	 * not be written, the option `cgc_stuck_charge_<payment id>`). Every screen and count
	 * that asks "has this team paid" uses it, so they agree. The text has no placeholders and no input.
	 *
	 * @param string $alias Alias of the payments table in the query.
	 */
	public static function holds_money_sql( string $alias ): string {
		global $wpdb;

		$audit = Schema::table( 'audit_log' );
		return "( ( {$alias}.status = 'paid' AND NOT " . self::refund_confirmed_sql( $alias ) . " )
			OR ( {$alias}.status = 'pending' AND ( EXISTS ( SELECT 1 FROM {$audit} us WHERE us.tenant_id = {$alias}.tenant_id AND us.action = 'payment.charge_stuck' AND us.entity_type = 'payment' AND us.entity_id = {$alias}.id )
				OR EXISTS ( SELECT 1 FROM {$wpdb->options} uo WHERE uo.option_name = CONCAT( 'cgc_stuck_charge_', {$alias}.id ) AND uo.option_value <> '' ) ) ) )";
	}

	/**
	 * Whether the team has a payment that really holds money (see holds_money_sql()).
	 *
	 * @param int $team_id   Team.
	 * @param int $tenant_id Tenant.
	 */
	public static function team_holds_money( int $team_id, int $tenant_id = 1 ): bool {
		global $wpdb;

		$table = Schema::table( 'payments' );
		$holds = self::holds_money_sql( 'p' );
		$found = $wpdb->get_var( $wpdb->prepare( "SELECT p.id FROM {$table} p WHERE p.team_id = %d AND p.tenant_id = %d AND {$holds} LIMIT 1", $team_id, $tenant_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table and SQL fragment come from the plugin, not input.
		return null !== $found && false !== $found;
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
	 * The payment that stands for a team's entry, or null: the first paid one, otherwise the newest.
	 * A refunded duplicate taken later never hides the payment that is still paid.
	 *
	 * @param int $team_id   Team.
	 * @param int $tenant_id Tenant.
	 * @return array<string, mixed>|null
	 */
	public static function latest_for_team( int $team_id, int $tenant_id = 1 ): ?array {
		global $wpdb;

		$table = Schema::table( 'payments' );
		$holds = self::holds_money_sql( 'p' );
		$row   = $wpdb->get_row( $wpdb->prepare( "SELECT p.*, {$holds} AS holds_money FROM {$table} p WHERE p.team_id = %d AND p.tenant_id = %d ORDER BY {$holds} DESC, CASE WHEN {$holds} THEN p.id END ASC, p.id DESC LIMIT 1", $team_id, $tenant_id ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table and SQL fragment come from the plugin, not input.
		if ( ! is_array( $row ) ) {
			return null;
		}
		if ( GatewayResult::PAID === $row['status'] && 1 !== (int) $row['holds_money'] ) {
			// The provider gave this payment back; the site only could not mark it.
			$row['status'] = GatewayResult::REFUNDED;
		} elseif ( GatewayResult::PENDING === $row['status'] && 1 === (int) $row['holds_money'] ) {
			// The provider took this payment; the site only could not mark it.
			$row['status'] = GatewayResult::PAID;
			$ref           = self::stuck_ref( (int) $row['id'], $tenant_id );
			if ( null !== $ref ) {
				$row['provider_ref'] = $ref;
			}
		}
		unset( $row['holds_money'] );
		return $row;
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

		$payments  = Schema::table( 'payments' );
		$teams     = Schema::table( 'teams' );
		$confirmed = self::refund_confirmed_sql( 'p' );
		$rows      = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT p.*, t.name AS team_name, {$confirmed} AS refund_confirmed FROM {$payments} p INNER JOIN {$teams} t ON t.id = p.team_id
				WHERE t.tournament_id = %d AND p.tenant_id = %d ORDER BY p.id DESC",
				$tournament_id,
				$tenant_id
			),
			ARRAY_A
		);
		$rows      = is_array( $rows ) ? array_values( $rows ) : array();
		foreach ( $rows as $i => $row ) {
			if ( GatewayResult::PENDING === $row['status'] ) {
				// A stuck charge (taken, but the site could not save it) is listed as paid with its reference, so Refund is offered.
				$ref = self::stuck_ref( (int) $row['id'], $tenant_id );
				if ( null !== $ref ) {
					$rows[ $i ]['status']       = GatewayResult::PAID;
					$rows[ $i ]['provider_ref'] = $ref;
				}
			}
		}
		return $rows;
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
	private static function save_status( int $payment_id, string $status, string $provider_ref, int $tenant_id ): bool {
		global $wpdb;

		$changed = $wpdb->update(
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
		return 1 === $changed;
	}

	/**
	 * The provider took the money but the site could not record that the payment is paid. The team is not
	 * moved. The charge is given back at once; if that fails too, an audit row keeps the provider's reference
	 * so an organiser can find and refund it.
	 *
	 * @param PaymentGateway $gateway      Gateway that took the payment.
	 * @param int            $payment_id   Payment row.
	 * @param string         $provider_ref Provider reference of the charge.
	 * @param int            $amount      Amount in pence.
	 * @param int            $tenant_id    Tenant.
	 */
	private static function charge_not_saved( PaymentGateway $gateway, int $payment_id, string $provider_ref, int $amount, int $tenant_id ): WP_Error {
		$give_back = $gateway->refund( $provider_ref, $amount, 'Payment could not be saved' );
		$gave_back = GatewayResult::REFUNDED === $give_back->status;
		$kept      = AuditLogger::log(
			$gave_back ? 'payment.charge_not_saved' : 'payment.charge_stuck',
			'payment',
			$payment_id,
			$gave_back ? 'Charge taken but not saved; given back at once' : 'Charge taken but not saved; automatic refund failed',
			array( 'payment' => array( 'status' => GatewayResult::PENDING ) ),
			array(
				'payment' => array(
					'status'       => $gave_back ? GatewayResult::REFUNDED : GatewayResult::PAID,
					'provider_ref' => $provider_ref,
					'refund_ref'   => $gave_back ? $give_back->provider_ref : null,
				),
			),
			$tenant_id
		);
		if ( $gave_back ) {
			self::save_status( $payment_id, GatewayResult::REFUNDED, $provider_ref, $tenant_id );
			return new WP_Error( 'cgc_db_error', __( 'The database could not save that. The payment was given back, so nothing was charged. Try again.', 'cgc' ) );
		}
		if ( false === $kept ) {
			// The audit row could not be written either: keep the reference in an option, so the team still cannot pay again.
			add_option( self::stuck_option( $payment_id ), $provider_ref, '', false );
		}
		// Try once more to mark it paid, so it shows in the Payments list with a Refund button.
		self::save_status( $payment_id, GatewayResult::PAID, $provider_ref, $tenant_id );
		return new WP_Error(
			'cgc_paid_not_saved',
			sprintf(
				/* translators: %s: the provider's payment reference. */
				__( 'The payment was taken (reference %s) but the site could not save it, and it could not be given back automatically. An organiser needs to check it. Do not pay again.', 'cgc' ),
				$provider_ref
			)
		);
	}

	/**
	 * The provider reference of a stuck charge (audit row `payment.charge_stuck`) whose payment row is still
	 * pending, or null.
	 *
	 * @param int $payment_id Payment.
	 * @param int $tenant_id  Tenant.
	 */
	private static function stuck_ref( int $payment_id, int $tenant_id ): ?string {
		global $wpdb;

		$audit = Schema::table( 'audit_log' );
		$json  = $wpdb->get_var( $wpdb->prepare( "SELECT after_json FROM {$audit} WHERE tenant_id = %d AND entity_type = 'payment' AND entity_id = %d AND action = 'payment.charge_stuck' ORDER BY id DESC LIMIT 1", $tenant_id, $payment_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table comes from the plugin.
		$data  = is_string( $json ) ? json_decode( $json, true ) : null;
		$ref   = is_array( $data ) && isset( $data['payment']['provider_ref'] ) ? (string) $data['payment']['provider_ref'] : '';
		if ( '' === $ref ) {
			$ref = (string) get_option( self::stuck_option( $payment_id ), '' );
		}
		return '' === $ref ? null : $ref;
	}

	/**
	 * Name of the options row that keeps the reference of a stuck charge when no audit row could be written.
	 *
	 * @param int $payment_id Payment.
	 */
	private static function stuck_option( int $payment_id ): string {
		return 'cgc_stuck_charge_' . $payment_id;
	}

	/**
	 * Whether a charge for the team was taken but could neither be saved nor given back (audit row
	 * `payment.charge_stuck`) and its payment is not refunded yet.
	 *
	 * @param int $team_id   Team.
	 * @param int $tenant_id Tenant.
	 */
	private static function has_stuck_charge( int $team_id, int $tenant_id ): bool {
		global $wpdb;

		$payments  = Schema::table( 'payments' );
		$audit     = Schema::table( 'audit_log' );
		$options   = $wpdb->options;
		$confirmed = self::refund_confirmed_sql( 'p' );
		$found     = $wpdb->get_var( $wpdb->prepare( "SELECT p.id FROM {$payments} p WHERE p.team_id = %d AND p.tenant_id = %d AND p.status IN ( 'pending', 'paid' ) AND NOT {$confirmed} AND ( EXISTS ( SELECT 1 FROM {$audit} a WHERE a.tenant_id = p.tenant_id AND a.entity_type = 'payment' AND a.entity_id = p.id AND a.action = 'payment.charge_stuck' ) OR EXISTS ( SELECT 1 FROM {$options} o WHERE o.option_name = CONCAT( 'cgc_stuck_charge_', p.id ) ) ) LIMIT 1", $team_id, $tenant_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Tables come from the plugin.
		return null !== $found && false !== $found;
	}
}
