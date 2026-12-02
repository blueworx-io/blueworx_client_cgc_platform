<?php
/**
 * Escalation of a silent opponent, and the deadline reminders.
 *
 * @package CGC\Championship
 */

declare(strict_types=1);

namespace CGC\Championship\Domain\Scheduling;

use DateInterval;
use DateTimeImmutable;

/**
 * Non-response: wait 48 hours, then message (step 1), then call or text (step 2), then contact support (step 3,
 * the admin queue). Each step is due one more escalation period after the last proposal or activation.
 */
final class Escalation {

	public const STEP_REMINDER = 1;
	public const STEP_CALL     = 2;
	public const STEP_ADMIN    = 3;
	public const LAST_STEP     = 3;

	/**
	 * When a step is due.
	 *
	 * @param DateTimeImmutable $base  Last proposal, or when the match was activated.
	 * @param int               $step  1 to 3.
	 * @param int               $hours Hours between steps (setting escalation_hours).
	 */
	public static function due_at( DateTimeImmutable $base, int $step, int $hours ): DateTimeImmutable {
		return $base->add( new DateInterval( 'PT' . ( max( 1, $hours ) * $step ) . 'H' ) );
	}

	/**
	 * Steps that are due now and not yet done, in order.
	 *
	 * @param DateTimeImmutable $base  Last proposal, or when the match was activated.
	 * @param DateTimeImmutable $now   Clock::now().
	 * @param int               $hours Hours between steps.
	 * @param int               $done  Highest step already done for this base.
	 * @return list<int>
	 */
	public static function steps_due( DateTimeImmutable $base, DateTimeImmutable $now, int $hours, int $done ): array {
		$due = array();
		for ( $step = $done + 1; $step <= self::LAST_STEP; $step++ ) {
			if ( self::due_at( $base, $step, $hours ) <= $now ) {
				$due[] = $step;
			}
		}
		return $due;
	}

	/**
	 * Reminder offsets (before the deadline) that are due now and not yet sent: 14 days, 72 hours and 24 hours.
	 *
	 * @param DateTimeImmutable  $deadline Match deadline.
	 * @param DateTimeImmutable  $now      Clock::now().
	 * @param array<int, string> $sent     Offsets already sent.
	 * @return list<string> Offset names: 14d, 72h or 24h.
	 */
	public static function reminders_due( DateTimeImmutable $deadline, DateTimeImmutable $now, array $sent ): array {
		$due = array();
		foreach ( self::reminder_offsets() as $name => $interval ) {
			if ( ! in_array( $name, $sent, true ) && $deadline->sub( new DateInterval( $interval ) ) <= $now && $now < $deadline ) {
				$due[] = $name;
			}
		}
		return $due;
	}

	/**
	 * Offset name => ISO interval.
	 *
	 * @return array<string, string>
	 */
	public static function reminder_offsets(): array {
		return array(
			'14d' => 'P14D',
			'72h' => 'PT72H',
			'24h' => 'PT24H',
		);
	}
}
