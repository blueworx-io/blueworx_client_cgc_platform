<?php
/**
 * Late cancellation and suspended matches.
 *
 * @package CGC\Championship
 */

declare(strict_types=1);

namespace CGC\Championship\Domain\Scheduling;

use DateInterval;
use DateTimeImmutable;

/**
 * Rule 5.5: cancelling a confirmed match with under 24 hours' notice, without a valid emergency, may forfeit it
 * (the organiser decides). Rule 5.15: a suspended match resumes from the same hole and score; if it cannot resume
 * within 7 days or before the round ends, the teams may agree to replay, otherwise it is a coin flip.
 */
final class CancellationRules {

	public const NOTICE_HOURS = 24;
	public const RESUME_DAYS  = 7;

	/**
	 * Whether a cancellation at this time is late.
	 *
	 * @param DateTimeImmutable $scheduled Agreed tee time.
	 * @param DateTimeImmutable $now       Clock::now().
	 */
	public static function is_late( DateTimeImmutable $scheduled, DateTimeImmutable $now ): bool {
		return $now > $scheduled->sub( new DateInterval( 'PT' . self::NOTICE_HOURS . 'H' ) );
	}

	/**
	 * Last moment a suspended match may resume: 7 days after it stopped, or the end of the round if that is sooner.
	 *
	 * @param DateTimeImmutable      $suspended_at When play stopped.
	 * @param DateTimeImmutable|null $round_end    Match deadline.
	 */
	public static function resume_by( DateTimeImmutable $suspended_at, ?DateTimeImmutable $round_end ): DateTimeImmutable {
		$limit = $suspended_at->add( new DateInterval( 'P' . self::RESUME_DAYS . 'D' ) );
		return null !== $round_end && $round_end < $limit ? $round_end : $limit;
	}
}
