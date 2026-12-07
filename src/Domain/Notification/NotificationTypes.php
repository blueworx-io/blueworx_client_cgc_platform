<?php
/**
 * Every notification type and the email template it uses.
 *
 * @package CGC\Championship
 */

declare(strict_types=1);

namespace CGC\Championship\Domain\Notification;

/**
 * One list of what the plugin tells people (BUILD_BRIEF section 5, Notifications). Each type writes one
 * notifications row per person and, unless the type says otherwise, an email built from templates/emails/<template>.php.
 * A theme can replace a template with cgc/emails/<template>.php.
 *
 * Match end types follow the stored result method ("match.regulation", "match.walkover" and so on), and an
 * escalation step adds its number ("match.escalation_2"), so those are matched by prefix.
 */
final class NotificationTypes {

	public const ANNOUNCEMENT = 'announcement';

	/**
	 * Type => template, label and whether an email is sent with it.
	 *
	 * @return array<string, array{template: string, label: string, email: bool}>
	 */
	public static function all(): array {
		return array(
			'match.opened'                => self::entry( 'opponent-drawn', __( 'Opponent drawn', 'cgc' ) ),
			'match.round_open'            => self::entry( 'opponent-drawn', __( 'Round opened', 'cgc' ) ),
			'match.proposal'              => self::entry( 'proposal-received', __( 'Dates proposed', 'cgc' ) ),
			'match.agreed'                => self::entry( 'match-agreed', __( 'Date agreed', 'cgc' ) ),
			'match.declined'              => self::entry( 'proposal-declined', __( 'Dates declined', 'cgc' ) ),
			'match.escalation_1'          => self::entry( 'escalation', __( 'Escalation: reminder', 'cgc' ) ),
			'match.escalation_2'          => self::entry( 'escalation', __( 'Escalation: call your opponent', 'cgc' ) ),
			'match.escalation_3'          => self::entry( 'escalation', __( 'Escalation: support told', 'cgc' ) ),
			'match.reminder'              => self::entry( 'deadline-reminder', __( 'Deadline reminder', 'cgc' ) ),
			'result.submitted'            => self::entry( 'result-submitted', __( 'Result needs confirming', 'cgc' ) ),
			'result.overdue'              => self::entry( 'result-overdue', __( 'Result overdue', 'cgc' ) ),
			'result.disputed'             => self::entry( 'dispute', __( 'Result disputed', 'cgc' ) ),
			'dispute.message'             => self::entry( 'dispute', __( 'Dispute message', 'cgc' ) ),
			'match.forfeit'               => self::entry( 'forfeit', __( 'Forfeit', 'cgc' ) ),
			'match.walkover'              => self::entry( 'forfeit', __( 'Walkover', 'cgc' ) ),
			'match.double_forfeit'        => self::entry( 'forfeit', __( 'Double forfeit', 'cgc' ) ),
			'match.coin_toss'             => self::entry( 'forfeit', __( 'Coin toss', 'cgc' ) ),
			'match.regulation'            => self::entry( 'match-result', __( 'Match result', 'cgc' ) ),
			'match.sudden_death'          => self::entry( 'match-result', __( 'Match result', 'cgc' ) ),
			'match.putt_off'              => self::entry( 'match-result', __( 'Match result', 'cgc' ) ),
			'match.admin_override'        => self::entry( 'match-result', __( 'Match result', 'cgc' ) ),
			'match.advanced'              => self::entry( 'advanced', __( 'Advanced to the next round', 'cgc' ) ),
			'match.dropped_second_chance' => self::entry( 'dropped-second-chance', __( 'Dropped to the 2nd Chance Bracket', 'cgc' ) ),
			'team.qualified'              => self::entry( 'qualified', __( 'Qualified', 'cgc' ) ),
			'golden_ticket.won'           => self::entry( 'golden-ticket', __( 'Golden Ticket', 'cgc' ) ),
			'golden_ticket.reassigned'    => self::entry( 'golden-ticket', __( 'Golden Ticket reassigned', 'cgc' ) ),
			'team.disqualified'           => self::entry( 'match-notice', __( 'Disqualified', 'cgc' ) ),
			'match.cancelled'             => self::entry( 'match-notice', __( 'Match cancelled', 'cgc' ) ),
			'match.suspended'             => self::entry( 'match-notice', __( 'Match suspended', 'cgc' ) ),
			'match.replay'                => self::entry( 'match-notice', __( 'Match replay', 'cgc' ) ),
			'reserve.requested'           => self::entry( 'reserve-requested', __( 'Reserve player requested', 'cgc' ) ),
			'reserve.decided'             => self::entry( 'reserve-decided', __( 'Reserve player decision', 'cgc' ) ),
			self::ANNOUNCEMENT            => self::entry( 'announcement', __( 'Announcement', 'cgc' ) ),
		);
	}

	/**
	 * What a type uses, or null for a type nobody registered.
	 *
	 * @param string $type Notification type.
	 * @return array{template: string, label: string, email: bool}|null
	 */
	public static function get( string $type ): ?array {
		return self::all()[ $type ] ?? null;
	}

	/**
	 * The email template of a type. A type that is not in the list uses the generic match notice, so a new event
	 * still reaches people; the tests fail until it is added here.
	 *
	 * @param string $type Notification type.
	 */
	public static function template( string $type ): string {
		$found = self::get( $type );
		return null === $found ? 'match-notice' : $found['template'];
	}

	/**
	 * Whether an email goes with the notification.
	 *
	 * @param string $type Notification type.
	 */
	public static function sends_email( string $type ): bool {
		$found = self::get( $type );
		return null === $found || $found['email'];
	}

	/**
	 * The label of a type, for lists.
	 *
	 * @param string $type Notification type.
	 */
	public static function label( string $type ): string {
		$found = self::get( $type );
		return null === $found ? $type : $found['label'];
	}

	/**
	 * Every template name in use, without repeats.
	 *
	 * @return list<string>
	 */
	public static function templates(): array {
		$names = array();
		foreach ( self::all() as $entry ) {
			$names[ $entry['template'] ] = true;
		}
		return array_keys( $names );
	}

	/**
	 * Builds a registry entry.
	 *
	 * @param string $template Template name.
	 * @param string $label    Label.
	 * @param bool   $email    Whether an email is sent.
	 * @return array{template: string, label: string, email: bool}
	 */
	private static function entry( string $template, string $label, bool $email = true ): array {
		return array(
			'template' => $template,
			'label'    => $label,
			'email'    => $email,
		);
	}
}
