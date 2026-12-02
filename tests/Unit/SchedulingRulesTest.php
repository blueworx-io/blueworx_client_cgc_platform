<?php
/**
 * Scheduling rule tests: proposals, escalation by the Clock, the deadline forfeit policy, lineups, cancellations.
 *
 * @package CGC\Championship
 */

declare(strict_types=1);

namespace CGC\Championship\Tests\Unit;

use CGC\Championship\Clock;
use CGC\Championship\Domain\Scheduling\CancellationRules;
use CGC\Championship\Domain\Scheduling\Escalation;
use CGC\Championship\Domain\Scheduling\ForfeitPolicy;
use CGC\Championship\Domain\Scheduling\LineupRules;
use CGC\Championship\Domain\Scheduling\ProposalRules;
use DateTimeImmutable;
use DateTimeZone;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;

/**
 * The rules from BUILD_BRIEF sections 2 and 6 that need no database.
 */
final class SchedulingRulesTest extends TestCase {

	/**
	 * Parses "Y-m-d H:i" texts in London time.
	 *
	 * @param array<int, string> $texts Times.
	 * @return list<DateTimeImmutable>
	 */
	private function times( array $texts ): array {
		$zone = new DateTimeZone( 'Europe/London' );
		$out  = array();
		foreach ( $texts as $text ) {
			$parsed = ProposalRules::parse( $text, $zone );
			$this->assertNotNull( $parsed, $text );
			$out[] = $parsed;
		}
		return $out;
	}

	private function utc( string $text ): DateTimeImmutable {
		return new DateTimeImmutable( $text, new DateTimeZone( 'UTC' ) );
	}

	public function test_three_dates_on_one_weekend_are_rejected(): void {
		// Saturday 5 June and Sunday 6 June 2027, and the Saturday again later in the day.
		$times    = $this->times( array( '2027-06-05 09:00', '2027-06-05 14:00', '2027-06-06 09:00' ) );
		$problems = ProposalRules::problems( $times, $this->utc( '2027-05-25 00:00' ), $this->utc( '2027-06-20 23:59' ) );
		$this->assertContains( 'At least 2 of the dates must be on separate weekends (a Saturday or Sunday).', $problems );
	}

	public function test_three_dates_with_two_separate_weekends_pass(): void {
		$times = $this->times( array( '2027-06-05 09:00', '2027-06-12 09:00', '2027-06-09 17:30' ) );
		$this->assertSame( array(), ProposalRules::problems( $times, $this->utc( '2027-05-25 00:00' ), $this->utc( '2027-06-20 23:59' ) ) );
	}

	public function test_a_sunday_and_the_saturday_before_are_one_weekend(): void {
		$times = $this->times( array( '2027-06-05 09:00', '2027-06-06 09:00', '2027-06-09 17:30' ) );
		$this->assertNotSame( array(), ProposalRules::problems( $times, $this->utc( '2027-05-25 00:00' ), null ) );
	}

	public function test_two_dates_are_too_few_and_duplicates_do_not_count(): void {
		$times    = $this->times( array( '2027-06-05 09:00', '2027-06-12 09:00', '2027-06-12 09:00' ) );
		$problems = ProposalRules::problems( $times, $this->utc( '2027-05-25 00:00' ), null );
		$this->assertContains( 'Propose at least 3 different dates (two times on one day count as one date).', $problems );
	}

	public function test_dates_outside_the_round_are_rejected(): void {
		$times    = $this->times( array( '2027-06-05 09:00', '2027-06-12 09:00', '2027-07-03 09:00' ) );
		$problems = ProposalRules::problems( $times, $this->utc( '2027-06-06 00:00' ), $this->utc( '2027-06-20 23:59' ) );
		$this->assertContains( 'Every date must be in the future and inside the round.', $problems );
		$this->assertContains( 'Every date must be on or before the match deadline.', $problems );
	}

	public function test_two_times_on_one_day_are_one_date(): void {
		$times    = $this->times( array( '2027-06-05 09:00', '2027-06-05 14:00', '2027-06-12 09:00' ) );
		$problems = ProposalRules::problems( $times, $this->utc( '2027-05-25 00:00' ), null );
		$this->assertContains( 'Propose at least 3 different dates (two times on one day count as one date).', $problems );
	}

	public function test_bad_text_is_not_a_date(): void {
		$zone = new DateTimeZone( 'UTC' );
		$this->assertNull( ProposalRules::parse( '2027-02-31 09:00', $zone ) );
		$this->assertNull( ProposalRules::parse( 'soon', $zone ) );
		$this->assertNotNull( ProposalRules::parse( '2027-06-05T09:00', $zone ) );
	}

	public function test_escalation_steps_are_due_48_hours_apart(): void {
		$base = $this->utc( '2027-06-01 10:00:00' );
		$this->assertSame( array(), Escalation::steps_due( $base, $this->utc( '2027-06-03 09:59:59' ), 48, 0 ) );
		$this->assertSame( array( 1 ), Escalation::steps_due( $base, $this->utc( '2027-06-03 10:00:00' ), 48, 0 ) );
		$this->assertSame( array( 2, 3 ), Escalation::steps_due( $base, $this->utc( '2027-06-08 00:00:00' ), 48, 1 ) );
		$this->assertSame( array(), Escalation::steps_due( $base, $this->utc( '2027-06-08 00:00:00' ), 48, 3 ) );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_silence_escalates_at_48_hours_by_the_clock(): void {
		define( 'CGC_DEMO_MODE', true );
		$base = $this->utc( '2027-06-01 10:00:00' );

		update_option( Clock::DEMO_NOW_OPTION, '2027-06-03 09:59:00' );
		$this->assertSame( array(), Escalation::steps_due( $base, Clock::now(), 48, 0 ) );

		// Time travel to one minute later: step 1 is due, and only step 1.
		update_option( Clock::DEMO_NOW_OPTION, '2027-06-03 10:00:00' );
		$this->assertSame( array( 1 ), Escalation::steps_due( $base, Clock::now(), 48, 0 ) );
		$this->assertSame( array( Escalation::STEP_REMINDER ), Escalation::steps_due( $base, Clock::now(), 48, 0 ) );
	}

	public function test_reminders_are_due_at_14_days_72_hours_and_24_hours(): void {
		$deadline = $this->utc( '2027-06-20 23:59:00' );
		$this->assertSame( array(), Escalation::reminders_due( $deadline, $this->utc( '2027-06-06 00:00:00' ), array() ) );
		$this->assertSame( array( '14d' ), Escalation::reminders_due( $deadline, $this->utc( '2027-06-07 00:00:00' ), array() ) );
		$this->assertSame( array( '72h' ), Escalation::reminders_due( $deadline, $this->utc( '2027-06-17 23:59:00' ), array( '14d' ) ) );
		$this->assertSame( array( '24h' ), Escalation::reminders_due( $deadline, $this->utc( '2027-06-19 23:59:00' ), array( '14d', '72h' ) ) );
		$this->assertSame( array(), Escalation::reminders_due( $deadline, $this->utc( '2027-06-21 00:00:00' ), array() ) );
	}

	public function test_the_deadline_applies_the_forfeit_policy_in_all_three_cases(): void {
		$this->assertSame( ForfeitPolicy::WALKOVER_A, ForfeitPolicy::decide( true, false ) );
		$this->assertSame( ForfeitPolicy::WALKOVER_B, ForfeitPolicy::decide( false, true ) );
		$this->assertSame( ForfeitPolicy::DOUBLE_FORFEIT, ForfeitPolicy::decide( false, false ) );
		$this->assertSame( ForfeitPolicy::COIN_TOSS, ForfeitPolicy::decide( true, true ) );
		$this->assertSame( ForfeitPolicy::AUTO_CONFIRM, ForfeitPolicy::decide( false, false, true ) );
	}

	public function test_a_lineup_without_the_captain_or_player_two_is_rejected(): void {
		$roles = array(
			1 => 'captain',
			2 => 'player2',
			3 => 'reserve',
			4 => 'reserve',
		);
		$this->assertSame( array(), LineupRules::problems( $roles, array( 1, 3 ), 2 ) );
		$this->assertSame( array(), LineupRules::problems( $roles, array( 4, 2 ), 2 ) );
		$this->assertContains( 'The captain or the second player must play every match.', LineupRules::problems( $roles, array( 3, 4 ), 2 ) );
		$this->assertNotSame( array(), LineupRules::problems( $roles, array( 1 ), 2 ) );
		$this->assertNotSame( array(), LineupRules::problems( $roles, array( 1, 99 ), 2 ) );
		$this->assertNotSame( array(), LineupRules::problems( $roles, array( 1, 1 ), 2 ) );
	}

	public function test_a_cancellation_under_24_hours_before_the_tee_time_is_late(): void {
		$tee = $this->utc( '2027-06-05 09:00:00' );
		$this->assertFalse( CancellationRules::is_late( $tee, $this->utc( '2027-06-04 08:59:00' ) ) );
		$this->assertTrue( CancellationRules::is_late( $tee, $this->utc( '2027-06-04 09:01:00' ) ) );
	}

	public function test_a_suspended_match_resumes_within_7_days_or_before_the_round_ends(): void {
		$stopped = $this->utc( '2027-06-05 15:00:00' );
		$this->assertSame( '2027-06-12 15:00:00', CancellationRules::resume_by( $stopped, $this->utc( '2027-06-30 23:59:00' ) )->format( 'Y-m-d H:i:s' ) );
		$this->assertSame( '2027-06-07 23:59:00', CancellationRules::resume_by( $stopped, $this->utc( '2027-06-07 23:59:00' ) )->format( 'Y-m-d H:i:s' ) );
	}
}
