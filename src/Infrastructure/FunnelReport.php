<?php
/**
 * Registration funnel.
 *
 * @package CGC\Championship
 */

declare(strict_types=1);

namespace CGC\Championship\Infrastructure;

// Table names come from Schema::table(), never from input.
// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared

/**
 * Counts teams at each step of entry: started, paid, partner invited, partner accepted,
 * handicap verified, approved, grouped (BUILD_BRIEF section 4, Tournament Admin).
 *
 * Each step counts only the teams that also passed every step before it, so the numbers never go up
 * from one step to the next. A refunded team is not paid, so it drops out after "started".
 */
final class FunnelReport {

	/**
	 * Step keys in order.
	 *
	 * @return list<string>
	 */
	public static function steps(): array {
		return array( 'started', 'paid', 'partner_invited', 'partner_accepted', 'handicap_verified', 'approved', 'grouped' );
	}

	/**
	 * Step labels in the same order.
	 *
	 * @return array<string, string>
	 */
	public static function labels(): array {
		return array(
			'started'           => __( 'Started', 'cgc' ),
			'paid'              => __( 'Paid', 'cgc' ),
			'partner_invited'   => __( 'Partner invited', 'cgc' ),
			'partner_accepted'  => __( 'Partner accepted', 'cgc' ),
			'handicap_verified' => __( 'Handicap verified', 'cgc' ),
			'approved'          => __( 'Approved', 'cgc' ),
			'grouped'           => __( 'Grouped', 'cgc' ),
		);
	}

	/**
	 * Team counts per step for a tournament.
	 *
	 * @param int $tournament_id Tournament.
	 * @param int $tenant_id     Tenant.
	 * @return array<string, int> Step key => teams.
	 */
	public static function counts( int $tournament_id, int $tenant_id = 1 ): array {
		global $wpdb;

		$teams    = Schema::table( 'teams' );
		$payments = Schema::table( 'payments' );
		$members  = Schema::table( 'team_members' );
		$players  = Schema::table( 'players' );
		$holds    = PaymentService::holds_money_sql( 'p' );

		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT t.id, t.status, t.group_id,
					( SELECT COUNT(*) FROM {$payments} p WHERE p.team_id = t.id AND p.tenant_id = t.tenant_id AND {$holds} ) AS paid,
					( SELECT COUNT(*) FROM {$members} m WHERE m.team_id = t.id AND m.tenant_id = t.tenant_id AND m.role = 'player2' AND m.left_at IS NULL AND m.invite_status IN ( 'invited', 'accepted' ) ) AS invited,
					( SELECT COUNT(*) FROM {$members} m WHERE m.team_id = t.id AND m.tenant_id = t.tenant_id AND m.role = 'player2' AND m.left_at IS NULL AND m.invite_status = 'accepted' ) AS accepted,
					( SELECT COUNT(*) FROM {$members} m INNER JOIN {$players} pl ON pl.id = m.player_id
						WHERE m.team_id = t.id AND m.tenant_id = t.tenant_id AND m.role IN ( 'captain', 'player2' ) AND m.left_at IS NULL AND m.invite_status = 'accepted'
						AND pl.verification_status = 'verified' ) AS verified_core
				FROM {$teams} t WHERE t.tournament_id = %d AND t.tenant_id = %d",
				$tournament_id,
				$tenant_id
			),
			ARRAY_A
		);

		$counts = array_fill_keys( self::steps(), 0 );
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			++$counts['started'];
			if ( (int) $row['paid'] < 1 ) {
				continue;
			}
			++$counts['paid'];
			if ( (int) $row['invited'] < 1 ) {
				continue;
			}
			++$counts['partner_invited'];
			if ( (int) $row['accepted'] < 1 ) {
				continue;
			}
			++$counts['partner_accepted'];
			if ( (int) $row['verified_core'] < 2 ) {
				continue;
			}
			++$counts['handicap_verified'];
			if ( ! in_array( $row['status'], array( 'approved', 'active', 'eliminated', 'qualified' ), true ) ) {
				continue;
			}
			++$counts['approved'];
			if ( (int) $row['group_id'] > 0 ) {
				++$counts['grouped'];
			}
		}
		return $counts;
	}
}
