<?php
/**
 * Season simulator.
 *
 * @package CGC\Championship
 */

declare(strict_types=1);

namespace CGC\Championship\Demo;

// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery -- Table names come from Schema::table(); every value goes through prepare().

use CGC\Championship\Clock;
use CGC\Championship\DemoMode;
use CGC\Championship\Domain\Finals\GrandFinalStandings;
use CGC\Championship\Domain\Scoring\ScorecardEngine;
use CGC\Championship\Http\RoleSwitcher;
use CGC\Championship\Infrastructure\DeadlineService;
use CGC\Championship\Infrastructure\DisputeService;
use CGC\Championship\Infrastructure\DrawService;
use CGC\Championship\Infrastructure\FinalsService;
use CGC\Championship\Infrastructure\GoldenTicketService;
use CGC\Championship\Infrastructure\GroupService;
use CGC\Championship\Infrastructure\MatchHandicaps;
use CGC\Championship\Infrastructure\MatchRepository;
use CGC\Championship\Infrastructure\MatchTransaction;
use CGC\Championship\Infrastructure\ProgressionService;
use CGC\Championship\Infrastructure\ProposalService;
use CGC\Championship\Infrastructure\ResultService;
use CGC\Championship\Infrastructure\Schema;
use CGC\Championship\Infrastructure\TournamentRepository;
use CGC\Championship\Infrastructure\WedgeService;
use CGC\Championship\Infrastructure\WedgeSimulator;
use CGC\Championship\Jobs\MatchJobs;
use DateTimeImmutable;
use DateTimeZone;
use WP_Error;

/**
 * `wp cgc simulate --to=<date>` (BUILD_BRIEF section 7). It moves the demo clock forward and, at every step, does
 * what people and the organiser would do: the organiser publishes the draws and runs the Golden Ticket draw, home
 * captains propose dates and the opponents accept, matches are played from each player's index (about 70% of the
 * results go through the signed Wedge webhook, the rest are typed in as scorecards), the opponent confirms,
 * disputes or says nothing, and the organiser rules on disputes and coin tosses. The clock stops at 08:00 and
 * 20:00 each day (and at the target), and the match sweeper runs at each stop, so deadlines, forfeits, escalations
 * and auto-advances all happen through the plugin's own code. Every choice comes from the seed (Rng), so the same
 * seed gives the same season. Demo only.
 *
 * The hero team (Jordan & Riley) follows a script: a round-one bye, a loss in round two, the 2nd Chance
 * bracket (won), the Regional Final (qualifies) and the Grand Final.
 */
final class Simulator {

	/**
	 * Default behaviour rates.
	 *
	 * @var array<string, float>
	 */
	public const RATES = array(
		'dispute'     => 0.04,
		'forfeit'     => 0.03,
		'late_submit' => 0.05,
		'wedge'       => 0.7,
	);

	/**
	 * Random numbers.
	 *
	 * @var Rng
	 */
	private Rng $rng;

	/**
	 * Rates in use.
	 *
	 * @var array<string, float>
	 */
	private array $rates;

	/**
	 * Tournament.
	 *
	 * @var int
	 */
	private int $tid;

	/**
	 * Season year.
	 *
	 * @var int
	 */
	private int $season;

	/**
	 * The hero team's details from the seed.
	 *
	 * @var array<string, int>
	 */
	private array $hero;

	/**
	 * Captain user ids by team.
	 *
	 * @var array<int, int>
	 */
	private array $captains = array();

	/**
	 * Course ids the bots choose from.
	 *
	 * @var list<int>
	 */
	private array $courses = array();

	/**
	 * Counters of what the bots did, and errors met.
	 *
	 * @var array<string, mixed>
	 */
	private array $stats = array(
		'steps'     => 0,
		'proposals' => 0,
		'accepts'   => 0,
		'wedge'     => 0,
		'manual'    => 0,
		'confirms'  => 0,
		'disputes'  => 0,
		'rulings'   => 0,
		'tosses'    => 0,
		'errors'    => array(),
	);

	/**
	 * Constructor.
	 *
	 * @param Rng                  $rng   Random numbers.
	 * @param array<string, float> $rates Behaviour rates (dispute, forfeit, late_submit, wedge).
	 */
	private function __construct( Rng $rng, array $rates ) {
		$this->rng    = $rng;
		$this->rates  = $rates + self::RATES;
		$this->tid    = TournamentRepository::default_id();
		$row          = TournamentRepository::get( $this->tid );
		$this->season = null === $row ? 2027 : (int) $row['season_year'];
		$seeded       = get_option( Seeder::OPTION, array() );
		$this->hero   = is_array( $seeded ) && is_array( $seeded['hero'] ?? null ) ? array_map( 'intval', $seeded['hero'] ) : array();
	}

	/**
	 * Moves the clock to the target and plays the season up to it.
	 *
	 * @param string               $target Date (Y-m-d, noon that day) or date and time (Y-m-d H:i, UTC).
	 * @param array<string, float> $rates  Rates (dispute, forfeit, late_submit, wedge).
	 * @return array<string, mixed>|WP_Error What happened.
	 */
	public static function to( string $target, array $rates = array() ): array|WP_Error {
		if ( ! DemoMode::enabled() ) {
			return new WP_Error( 'cgc_not_demo', __( 'Time travel only works in demo mode.', 'cgc' ) );
		}
		$seeded = get_option( Seeder::OPTION, array() );
		if ( ! is_array( $seeded ) || ! isset( $seeded['seed'] ) ) {
			return new WP_Error( 'cgc_not_seeded', __( 'There is no demo season yet. Run wp cgc seed first.', 'cgc' ) );
		}
		$utc  = new DateTimeZone( 'UTC' );
		$text = trim( $target );
		$end  = 1 === preg_match( '/^\d{4}-\d{2}-\d{2}$/', $text )
			? DateTimeImmutable::createFromFormat( '!Y-m-d H:i', $text . ' 12:00', $utc )
			: DateTimeImmutable::createFromFormat( '!Y-m-d H:i', str_replace( 'T', ' ', substr( $text, 0, 16 ) ), $utc );
		if ( false === $end ) {
			return new WP_Error( 'cgc_bad_date', __( 'Use a date such as 2027-07-01 or 2027-07-01 12:00.', 'cgc' ) );
		}
		if ( $end < Clock::now() ) {
			return new WP_Error( 'cgc_backwards', __( 'The clock cannot run backwards. Restore a snapshot from before that date, then simulate forward.', 'cgc' ) );
		}
		$sim      = new self( new Rng( (int) $seeded['seed'] ), $rates );
		$previous = get_current_user_id();
		try {
			return $sim->run( $end );
		} finally {
			// The run acts as the demo super admin: put the person who started it back, so their one-time message is theirs.
			wp_set_current_user( $previous );
		}
	}

	/**
	 * Runs the clock to the end time.
	 *
	 * @param DateTimeImmutable $end When to stop.
	 * @return array<string, mixed>
	 */
	private function run( DateTimeImmutable $end ): array {
		global $wpdb;

		$this->act_as_admin();
		$this->courses = array_map( 'intval', (array) $wpdb->get_col( 'SELECT DISTINCT c.id FROM ' . Schema::table( 'courses' ) . ' c JOIN ' . Schema::table( 'tees' ) . " t ON t.course_id = c.id WHERE c.name NOT LIKE 'Vilamoura%' ORDER BY c.id ASC" ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		$started       = Clock::now();
		// The sweeper below does what the scheduled jobs would, so thousands of single actions are not queued.
		add_filter( 'cgc_schedule_jobs', '__return_false' );

		$guard = 0;
		while ( $guard++ < 2000 ) {
			$now  = Clock::now();
			$next = $now->setTime( 8, 0 );
			if ( $next <= $now ) {
				$next = $now->setTime( 20, 0 );
			}
			if ( $next <= $now ) {
				$next = $now->modify( 'tomorrow 08:00' );
			}
			if ( $next > $end ) {
				$this->set_clock( $end );
				$this->sweep();
				break;
			}
			$this->set_clock( $next );
			++$this->stats['steps'];
			if ( 8 === (int) $next->format( 'G' ) ) {
				$this->morning( $next );
			} else {
				$this->evening();
			}
		}
		remove_filter( 'cgc_schedule_jobs', '__return_false' );
		return array(
			'from'  => $started->format( 'Y-m-d H:i' ),
			'to'    => Clock::now()->format( 'Y-m-d H:i' ),
			'stats' => $this->stats,
		);
	}

	/**
	 * Sets the demo clock.
	 *
	 * @param DateTimeImmutable $when New time (UTC).
	 */
	private function set_clock( DateTimeImmutable $when ): void {
		update_option( Clock::DEMO_NOW_OPTION, $when->format( 'Y-m-d\TH:i:s' ), false );
	}

	/**
	 * Runs the match sweeper, as the Action Scheduler would every few minutes.
	 */
	private function sweep(): void {
		MatchJobs::sweep();
		GoldenTicketService::expire_due();
	}

	/**
	 * Records a problem the bots met, without stopping the season.
	 *
	 * @param string $where What was being done.
	 * @param mixed  $error A WP_Error or text.
	 */
	private function note( string $where, mixed $error ): void {
		$text = $error instanceof WP_Error ? $error->get_error_code() . ': ' . $error->get_error_message() : (string) $error;
		if ( count( $this->stats['errors'] ) < 50 ) {
			$this->stats['errors'][] = $where . ' / ' . $text;
		}
	}

	/**
	 * 08:00: organiser steps, then the teams arrange their matches.
	 *
	 * @param DateTimeImmutable $now Now.
	 */
	private function morning( DateTimeImmutable $now ): void {
		$this->golden_ticket_draw( $now );
		$this->publish_draws( $now );
		$this->sweep();
		$this->golden_ticket_answers( $now );
		$this->arrange( $now );
		$this->organiser_queue();
		$this->confirmations( $now );
		$this->finals( $now );
	}

	/**
	 * 20:00: matches whose tee time has passed are played.
	 */
	private function evening(): void {
		$this->play();
		WedgeService::recover_stuck();
	}

	/**
	 * The organiser runs the Golden Ticket draw once the cut-off has passed.
	 *
	 * @param DateTimeImmutable $now Now.
	 */
	private function golden_ticket_draw( DateTimeImmutable $now ): void {
		if ( null !== GoldenTicketService::draw_for( $this->tid ) || $now->format( 'Y-m-d H:i:s' ) <= GoldenTicketService::cutoff( $this->tid ) ) {
			return;
		}
		$done = self::draw_golden_tickets();
		if ( is_wp_error( $done ) ) {
			$this->note( 'golden ticket draw', $done );
		}
	}

	/**
	 * `wp cgc golden-tickets draw`: the organiser runs the Golden Ticket draw (it needs the clock to be past the
	 * cut-off) and each offered ticket is assigned to its team's Regional Final.
	 *
	 * @param string $seed Seed of the draw (empty: one made from the season seed).
	 * @return array<string, mixed>|WP_Error
	 */
	public static function draw_golden_tickets( string $seed = '' ): array|WP_Error {
		if ( ! DemoMode::enabled() ) {
			return new WP_Error( 'cgc_not_demo', __( 'The demo commands only work in demo mode.', 'cgc' ) );
		}
		$seeded   = get_option( Seeder::OPTION, array() );
		$sim      = new self( new Rng( is_array( $seeded ) ? (int) ( $seeded['seed'] ?? 0 ) : 0 ), array() );
		$previous = get_current_user_id();
		$sim->act_as_admin();
		try {
			$done = GoldenTicketService::draw( $sim->tid, '' === $seed ? 'cgc-golden-' . $sim->rng->seed() : $seed, get_current_user_id() );
			if ( ! is_wp_error( $done ) ) {
				FinalsService::ensure_regional_events( $sim->tid );
				$sim->assign_tickets();
			}
			return $done;
		} finally {
			wp_set_current_user( $previous );
		}
	}

	/**
	 * Acts as the demo super admin, so rulings and draws are written by someone with the capabilities.
	 */
	private function act_as_admin(): void {
		$admin = RoleSwitcher::seeded_user( 'super' );
		if ( null !== $admin ) {
			wp_set_current_user( $admin->ID );
		}
	}

	/**
	 * Gives every offered ticket that has no venue yet the Regional Final of its team's region.
	 */
	private function assign_tickets(): void {
		foreach ( GoldenTicketService::tickets( $this->tid ) as $ticket ) {
			if ( 'offered' !== (string) $ticket['status'] || ! empty( $ticket['event_id'] ) ) {
				continue;
			}
			$event = $this->regional_event_of_team( (int) $ticket['team_id'] );
			if ( null === $event ) {
				continue;
			}
			$assigned = GoldenTicketService::assign( (int) $ticket['id'], $event );
			if ( is_wp_error( $assigned ) ) {
				$this->note( 'golden ticket assign', $assigned );
			}
		}
	}

	/**
	 * The regional final of the region a team plays in.
	 *
	 * @param int $team_id Team.
	 */
	private function regional_event_of_team( int $team_id ): ?int {
		global $wpdb;

		$region = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT region_id FROM ' . Schema::table( 'teams' ) . ' WHERE id = %d', $team_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		$event  = $region > 0 ? FinalsService::ensure_event( $this->tid, FinalsService::REGIONAL, $region ) : null;
		return is_array( $event ) ? (int) $event['id'] : null;
	}

	/**
	 * Teams answer their Golden Tickets (most say yes within three days, a few say no or stay silent).
	 *
	 * @param DateTimeImmutable $now Now.
	 */
	private function golden_ticket_answers( DateTimeImmutable $now ): void {
		foreach ( GoldenTicketService::tickets( $this->tid ) as $ticket ) {
			if ( 'offered' !== (string) $ticket['status'] ) {
				continue;
			}
			$id    = (int) $ticket['id'];
			$sent  = new DateTimeImmutable( (string) ( $ticket['offered_at'] ?? $ticket['created_at'] ), new DateTimeZone( 'UTC' ) );
			$delay = $this->rng->int( 'ticket:' . $ticket['team_name'] . ':delay', 0, 3 );
			if ( $this->rng->chance( 'ticket:' . $ticket['team_name'] . ':silent', 0.1 ) || $now < $sent->modify( '+' . $delay . ' days' ) ) {
				continue;
			}
			$answered = GoldenTicketService::respond( $id, ! $this->rng->chance( 'ticket:' . $ticket['team_name'] . ':no', 0.1 ) );
			if ( is_wp_error( $answered ) ) {
				$this->note( 'golden ticket answer', $answered );
			}
		}
		// A ticket passed on to another team goes to that team's regional final.
		$this->assign_tickets();
	}

	/**
	 * The organiser publishes every draw once the first round is due to open.
	 *
	 * @param DateTimeImmutable $now Now.
	 */
	private function publish_draws( DateTimeImmutable $now ): void {
		global $wpdb;

		$stage = GroupService::stage_id( $this->tid );
		$start = (string) $wpdb->get_var( $wpdb->prepare( 'SELECT starts_at FROM ' . Schema::table( 'stages' ) . ' WHERE id = %d', $stage ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		if ( '' === $start || $now->format( 'Y-m-d H:i:s' ) < $start ) {
			return;
		}
		foreach ( GroupService::all( $this->tid ) as $group ) {
			if ( ! empty( $group['draw_published_at'] ) || 0 === (int) $group['team_count'] ) {
				continue;
			}
			$this->publish_group( (int) $group['id'], (string) $group['name'], (string) $group['bye_policy'] );
		}
	}

	/**
	 * Draws and publishes one group. The hero group's draw is swapped so the hero team has the bye.
	 *
	 * @param int    $group_id Group.
	 * @param string $name     Group name.
	 * @param string $policy   Bye policy.
	 */
	private function publish_group( int $group_id, string $name, string $policy ): void {
		$seed    = 'cgc-draw-' . $this->rng->seed() . '-' . $name;
		$preview = DrawService::preview( $group_id, 'random', $policy, array(), $seed );
		if ( is_wp_error( $preview ) ) {
			$this->note( 'draw ' . $name, $preview );
			return;
		}
		if ( Layout::hero_group() === $name && isset( $this->hero['team'] ) ) {
			$this->give_hero_a_bye( $group_id );
		}
		$group    = GroupService::get( $group_id );
		$fixtures = DrawService::fixtures( $group_id );
		$revision = DrawService::fixtures_revision( $fixtures, (string) ( $group['draw_seed'] ?? $seed ), (string) ( $group['bye_policy'] ?? $policy ) );
		$done     = DrawService::publish( $group_id, $revision );
		if ( is_wp_error( $done ) ) {
			$this->note( 'publish ' . $name, $done );
		}
	}

	/**
	 * Swaps the hero team with a team that has a first-round bye (the organiser's swap, which is audited).
	 *
	 * @param int $group_id Group.
	 */
	private function give_hero_a_bye( int $group_id ): void {
		$hero     = (int) $this->hero['team'];
		$fixtures = DrawService::fixtures( $group_id );
		foreach ( $fixtures as $fixture ) {
			if ( 'bye' === (string) $fixture['status'] && (int) $fixture['team_a_id'] === $hero ) {
				return;
			}
		}
		foreach ( $fixtures as $fixture ) {
			if ( 'bye' === (string) $fixture['status'] && ! empty( $fixture['team_a_id'] ) ) {
				$swapped = DrawService::swap( $group_id, $hero, (int) $fixture['team_a_id'], 'Demo script: the hero team Jordan & Riley gets a first-round bye.' );
				if ( is_wp_error( $swapped ) ) {
					$this->note( 'hero swap', $swapped );
				}
				return;
			}
		}
	}

	/**
	 * What a match's two teams do about it: normal, forfeit (only the home team proposes) or deadlock (both engage, no
	 * agreement, so the organiser tosses a coin). A match with the hero team is always normal.
	 *
	 * @param array<string, mixed> $fixture Match row.
	 */
	private function behaviour( array $fixture ): string {
		if ( $this->has_hero( $fixture ) ) {
			return 'normal';
		}
		$roll = $this->rng->unit( 'match:' . $fixture['code'] . ':class' );
		if ( $roll < $this->rates['forfeit'] ) {
			return 'forfeit';
		}
		if ( $roll < $this->rates['forfeit'] + 0.01 ) {
			return 'deadlock';
		}
		return 'normal';
	}

	/**
	 * Whether the hero team is in a match.
	 *
	 * @param array<string, mixed> $fixture Match row.
	 */
	private function has_hero( array $fixture ): bool {
		$hero = (int) ( $this->hero['team'] ?? 0 );
		return $hero > 0 && ( (int) $fixture['team_a_id'] === $hero || (int) $fixture['team_b_id'] === $hero );
	}

	/**
	 * The team the script wants to win a match, or 0.
	 *
	 * @param array<string, mixed> $fixture Match row.
	 */
	private function favourite( array $fixture ): int {
		if ( ! $this->has_hero( $fixture ) ) {
			return 0;
		}
		$hero  = (int) $this->hero['team'];
		$other = (int) $fixture['team_a_id'] === $hero ? (int) $fixture['team_b_id'] : (int) $fixture['team_a_id'];
		// The hero loses the second round of the Main bracket, and wins everything else.
		return 'main' === (string) $fixture['bracket'] && 2 === (int) $fixture['round_no'] ? $other : $hero;
	}

	/**
	 * The user id of a team's captain.
	 *
	 * @param int $team_id Team.
	 */
	private function captain( int $team_id ): int {
		global $wpdb;

		if ( ! isset( $this->captains[ $team_id ] ) ) {
			$this->captains[ $team_id ] = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT p.user_id FROM ' . Schema::table( 'teams' ) . ' t JOIN ' . Schema::table( 'players' ) . ' p ON p.id = t.captain_player_id WHERE t.id = %d', $team_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		}
		return $this->captains[ $team_id ];
	}

	/**
	 * Teams propose dates and accept them.
	 *
	 * @param DateTimeImmutable $now Now.
	 */
	private function arrange( DateTimeImmutable $now ): void {
		global $wpdb;

		$matches = Schema::table( 'matches' );
		$rows    = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$matches} WHERE status IN ( 'open', 'proposing' ) AND team_a_id IS NOT NULL AND team_b_id IS NOT NULL AND deadline_at > %s ORDER BY id ASC", $now->format( 'Y-m-d H:i:s' ) ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		foreach ( is_array( $rows ) ? $rows : array() as $match ) {
			$id    = (int) $match['id'];
			$class = $this->behaviour( $match );
			$home  = MatchRepository::home_team( $match );
			$away  = MatchRepository::opponent( $match, $home );
			if ( 'open' === (string) $match['status'] ) {
				$opened = $this->round_open( $match );
				if ( null !== $opened && $now >= $opened->modify( '+' . $this->rng->int( 'match:' . $match['code'] . ':start', 0, 3 ) . ' days' ) ) {
					$this->propose( $match, $home, $now, true );
				}
				continue;
			}
			$open = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . Schema::table( 'match_proposals' ) . " WHERE match_id = %d AND status = 'open' ORDER BY id DESC LIMIT 1", $id ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
			if ( ! is_array( $open ) ) {
				continue;
			}
			$sent    = new DateTimeImmutable( (string) $open['created_at'], new DateTimeZone( 'UTC' ) );
			$replies = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . Schema::table( 'match_proposals' ) . ' WHERE match_id = %d', $id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
			$wait    = $this->rng->int( 'match:' . $match['code'] . ':reply:' . $replies, 0, 3 );
			if ( $now < $sent->modify( '+' . $wait . ' days' ) || (int) $open['team_id'] === $away || 'forfeit' === $class ) {
				continue;
			}
			if ( 'deadlock' === $class ) {
				// The away team counters with its own dates (once), and the home team never answers.
				if ( 1 === $replies ) {
					$this->propose( $match, $away, $now, false );
				}
				continue;
			}
			$slots = array_values( array_filter( (array) json_decode( (string) $open['slots_json'], true ), static fn( $slot ): bool => (string) $slot > $now->modify( '+1 hour' )->format( 'Y-m-d H:i:s' ) ) );
			if ( array() === $slots ) {
				// Every date has gone: the team that was asked counters with new ones.
				$this->propose( $match, $away, $now, false );
				continue;
			}
			$index  = $this->rng->int( 'match:' . $match['code'] . ':slot', 0, count( $slots ) - 1 );
			$index  = array_search( $slots[ $index ], array_values( (array) json_decode( (string) $open['slots_json'], true ) ), true );
			$course = empty( $open['course_id'] ) ? $this->pick_course( (string) $match['code'] ) : (int) $open['course_id'];
			$agreed = ProposalService::accept( $id, $this->captain( $away ), (int) $open['id'], $index, $course );
			if ( is_wp_error( $agreed ) ) {
				$this->note( 'accept ' . $match['code'], $agreed );
			} else {
				++$this->stats['accepts'];
			}
		}
	}

	/**
	 * When the round of a match opened.
	 *
	 * @param array<string, mixed> $fixture Match row.
	 */
	private function round_open( array $fixture ): ?DateTimeImmutable {
		$window = MatchRepository::window( $fixture );
		return MatchRepository::time( (string) ( $window['opens_at'] ?? '' ) );
	}

	/**
	 * A course for a match.
	 *
	 * @param string $key What the course is for (a match code), so the same match always gets the same course.
	 */
	private function pick_course( string $key ): int {
		return array() === $this->courses ? 0 : $this->rng->pick( 'course:' . $key, $this->courses );
	}

	/**
	 * A team proposes three dates on two weekends.
	 *
	 * @param array<string, mixed> $fixture Match row.
	 * @param int                  $team  Team proposing.
	 * @param DateTimeImmutable    $now   Now.
	 * @param bool                 $home  Whether this is the home team's first proposal.
	 */
	private function propose( array $fixture, int $team, DateTimeImmutable $now, bool $home ): void {
		$zone     = new DateTimeZone( 'Europe/London' );
		$earliest = $now->setTimezone( $zone )->modify( '+2 days' )->setTime( 0, 0 );
		$saturday = $earliest->modify( 'saturday this week' );
		if ( $saturday < $earliest ) {
			$saturday = $saturday->modify( '+7 days' );
		}
		$slots = array(
			$saturday->setTime( 10, 0 )->format( 'Y-m-d H:i' ),
			$saturday->modify( '+1 day' )->setTime( 10, 0 )->format( 'Y-m-d H:i' ),
			$saturday->modify( '+7 days' )->setTime( 9, 30 )->format( 'Y-m-d H:i' ),
		);
		$made  = ProposalService::propose( (int) $fixture['id'], $this->captain( $team ), $slots, $home ? $this->pick_course( (string) $fixture['code'] ) : 0 );
		if ( is_wp_error( $made ) ) {
			$this->note( 'propose ' . $fixture['code'], $made );
			return;
		}
		++$this->stats['proposals'];
	}

	/**
	 * Organiser: coin tosses for deadlocked matches and rulings on disputes.
	 */
	private function organiser_queue(): void {
		global $wpdb;

		$matches = Schema::table( 'matches' );
		$queued  = $wpdb->get_results( "SELECT id, code FROM {$matches} WHERE status = 'awaiting_admin' ORDER BY id ASC", ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		foreach ( is_array( $queued ) ? $queued : array() as $waiting ) {
			$toss = DeadlineService::coin_toss( (int) $waiting['id'], 'winner', $this->rng->int( 'match:' . $waiting['code'] . ':toss', 0, 1 ) );
			if ( is_wp_error( $toss ) ) {
				$this->note( 'coin toss ' . $waiting['code'], $toss );
			} else {
				++$this->stats['tosses'];
			}
		}
		// A bye team lost round 2 and no reserved 2nd Chance place is free: the organiser takes the team out.
		foreach ( ProgressionService::overflows() as $overflow ) {
			$settled = ProgressionService::decide_overflow( (int) $overflow['id'], 'eliminate', 0, 'Demo: every reserved 2nd Chance place is taken, so the organiser takes this team out.', get_current_user_id() );
			if ( is_wp_error( $settled ) ) {
				$this->note( 'overflow ' . $overflow['code'], $settled );
			}
		}
		$disputes = Schema::table( 'disputes' );
		$open     = $wpdb->get_results( "SELECT d.id, d.match_id, m.code, m.team_a_id, m.team_b_id FROM {$disputes} d JOIN {$matches} m ON m.id = d.match_id WHERE d.status = 'open' AND m.status = 'disputed' ORDER BY d.id ASC", ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		foreach ( is_array( $open ) ? $open : array() as $row ) {
			$winner = 0 === $this->rng->int( 'dispute:' . $row['code'] . ':winner', 0, 1 ) ? (int) $row['team_a_id'] : (int) $row['team_b_id'];
			$done   = DisputeService::resolve( (int) $row['id'], 'rule', $winner, 'Demo ruling after checking both scorecards.' );
			if ( is_wp_error( $done ) ) {
				$this->note( 'ruling ' . $row['id'], $done );
			} else {
				++$this->stats['rulings'];
			}
		}
	}

	/**
	 * The opponent confirms, disputes, or says nothing (and the result confirms itself after 48 hours).
	 *
	 * @param DateTimeImmutable $now Now.
	 */
	private function confirmations( DateTimeImmutable $now ): void {
		global $wpdb;

		$matches = Schema::table( 'matches' );
		$rows    = $wpdb->get_results( "SELECT * FROM {$matches} WHERE status = 'result_submitted' ORDER BY id ASC", ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		foreach ( is_array( $rows ) ? $rows : array() as $match ) {
			$id     = (int) $match['id'];
			$result = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . Schema::table( 'match_results' ) . " WHERE match_id = %d AND status = 'submitted' ORDER BY id DESC LIMIT 1", $id ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
			if ( ! is_array( $result ) ) {
				continue;
			}
			$sent = new DateTimeImmutable( (string) $result['submitted_at'], new DateTimeZone( 'UTC' ) );
			if ( $now < $sent->modify( '+' . $this->rng->int( 'match:' . $match['code'] . ':confirm', 0, 1 ) . ' days' ) ) {
				continue;
			}
			$by       = MatchRepository::team_of_user( $match, (int) $result['submitted_by'], true );
			$opponent = $by > 0 ? MatchRepository::opponent( $match, $by ) : 0;
			if ( $opponent <= 0 ) {
				continue;
			}
			$hero = $this->has_hero( $match );
			if ( ! $hero && $this->rng->chance( 'match:' . $match['code'] . ':silent', $this->rates['late_submit'] ) ) {
				continue; // The opponent says nothing: the 48 hour auto-confirm does it.
			}
			if ( ! $hero && $this->rng->chance( 'match:' . $match['code'] . ':dispute', $this->rates['dispute'] ) ) {
				$raised = ResultService::dispute( $id, $this->captain( $opponent ), 'We scored that hole differently.' );
				if ( is_wp_error( $raised ) ) {
					$this->note( 'dispute ' . $match['code'], $raised );
				} else {
					++$this->stats['disputes'];
				}
				continue;
			}
			$confirmed = ResultService::confirm( $id, $this->captain( $opponent ) );
			if ( is_wp_error( $confirmed ) ) {
				$this->note( 'confirm ' . $match['code'], $confirmed );
			} else {
				++$this->stats['confirms'];
			}
		}
	}

	/**
	 * Matches whose tee time has passed are played: through the signed Wedge webhook, or as a typed scorecard.
	 */
	private function play(): void {
		global $wpdb;

		$matches = Schema::table( 'matches' );
		$limit   = Clock::now()->modify( '-4 hours' )->format( 'Y-m-d H:i:s' );
		$rows    = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$matches} WHERE status = 'agreed' AND scheduled_at IS NOT NULL AND scheduled_at <= %s ORDER BY id ASC", $limit ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		foreach ( is_array( $rows ) ? $rows : array() as $match ) {
			$id        = (int) $match['id'];
			$favourite = $this->favourite( $match );
			$disputed  = ! $this->has_hero( $match ) && $this->rng->chance( 'match:' . $match['code'] . ':dispute', $this->rates['dispute'] );
			if ( $this->rng->chance( 'match:' . $match['code'] . ':wedge', $this->rates['wedge'] ) ) {
				$sent = WedgeSimulator::simulate( $id, $disputed, 'evt_sim_' . $match['code'], 1, $favourite, (string) $match['code'] );
				if ( is_wp_error( $sent ) ) {
					$this->note( 'wedge ' . $match['code'], $sent );
				} elseif ( 200 !== $sent['status'] ) {
					$this->note( 'wedge ' . $match['code'], 'status ' . $sent['status'] );
				} else {
					++$this->stats['wedge'];
				}
				continue;
			}
			$sides = MatchHandicaps::for_match( $match, true );
			if ( is_wp_error( $sides ) ) {
				$this->note( 'handicaps ' . $match['code'], $sides );
				continue;
			}
			$card = WedgeSimulator::card( $match, $sides, $favourite, (string) $match['code'] );
			if ( is_wp_error( $card ) ) {
				$this->note( 'card ' . $match['code'], $card );
				continue;
			}
			$submitted = ResultService::submit( $id, $this->captain( (int) $match['team_a_id'] ), $card['gross'] );
			if ( is_wp_error( $submitted ) ) {
				$this->note( 'submit ' . $match['code'], $submitted );
			} else {
				++$this->stats['manual'];
			}
		}
	}

	/**
	 * Regional Finals and the Grand Final: set up, score and close each event once its day has come.
	 *
	 * @param DateTimeImmutable $now Now.
	 */
	private function finals( DateTimeImmutable $now ): void {
		$today = $now->format( 'Y-m-d' );
		foreach ( FinalsService::events( $this->tid ) as $event ) {
			if ( FinalsService::OPEN !== (string) $event['status'] || array() === FinalsService::entries( (int) $event['id'] ) ) {
				continue;
			}
			$regional = FinalsService::REGIONAL === (string) $event['kind'];
			$this->fix_tie_seed( $event );
			foreach ( FinalsService::rounds( (int) $event['id'] ) as $i => $round ) {
				if ( $today < $this->round_date( $round, $i, $regional, (string) $event['name'] ) || ! $this->score_round( $event, $round ) ) {
					break;
				}
			}
			$closed = FinalsService::close_event( (int) $event['id'], get_current_user_id() );
			if ( is_wp_error( $closed ) && ! in_array( $closed->get_error_code(), array( 'cgc_qualification_pending', 'cgc_scores_missing' ), true ) ) {
				$this->note( 'close event ' . $event['name'], $closed );
			}
		}
	}

	/**
	 * The recorded random draw for ties is made from the season seed, so a season can be played again identically.
	 *
	 * @param array<string, mixed> $event Event.
	 */
	private function fix_tie_seed( array $event ): void {
		global $wpdb;

		$seed = substr( md5( $this->rng->seed() . ':' . $event['name'] ), 0, 16 );
		if ( (string) $event['tie_seed'] !== $seed ) {
			$wpdb->update( Schema::table( 'final_events' ), array( 'tie_seed' => $seed ), array( 'id' => (int) $event['id'] ) );
		}
	}

	/**
	 * Fixes the course and day of a final's round (Europe has no venue, the Grand Final is at Vilamoura) and returns the day.
	 *
	 * @param array<string, mixed> $round    Round.
	 * @param int                  $index    Position of the round in the event.
	 * @param bool                 $regional Whether it is a Regional Final.
	 * @param string               $event_name Name of the event.
	 */
	private function round_date( array $round, int $index, bool $regional, string $event_name ): string {
		global $wpdb;

		if ( ! empty( $round['play_date'] ) && ! empty( $round['course_id'] ) ) {
			return (string) $round['play_date'];
		}
		if ( $regional ) {
			$date   = ! empty( $round['play_date'] ) ? (string) $round['play_date'] : $this->season . '-10-12';
			$course = ! empty( $round['course_id'] ) ? (int) $round['course_id'] : $this->pick_course( $event_name . ':' . (int) $round['round_no'] );
		} else {
			$names  = array( 'Vilamoura Victoria', 'Vilamoura Pinhal', 'Vilamoura Laguna' );
			$stage  = FinalsService::stage( $this->tid, FinalsService::GRAND );
			$first  = null === $stage ? $this->season . '-11-22' : substr( (string) $stage['starts_at'], 0, 10 );
			$date   = ( new DateTimeImmutable( $first, new DateTimeZone( 'UTC' ) ) )->modify( '+' . ( $index + 1 ) . ' days' )->format( 'Y-m-d' );
			$course = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM ' . Schema::table( 'courses' ) . ' WHERE name = %s LIMIT 1', $names[ $index % 3 ] ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		}
		$done = MatchTransaction::run( 1, static fn() => FinalsService::configure_round( (int) $round['id'], (string) $round['format'], $course, $date ) );
		if ( is_wp_error( $done ) ) {
			$this->note( 'configure round', $done );
		}
		return $date;
	}

	/**
	 * Scores every entry of a round that has no score yet.
	 *
	 * @param array<string, mixed> $event Event.
	 * @param array<string, mixed> $round Round.
	 * @return bool Whether every entry now has a score (or the round is a matchplay round that is decided).
	 */
	private function score_round( array $event, array $round ): bool {
		$round = FinalsService::round( (int) $round['id'] ) ?? $round;
		if ( GrandFinalStandings::MATCHPLAY === (string) $round['format'] ) {
			if ( empty( $round['winner_team_id'] ) ) {
				$finalists = FinalsService::finalists( $event, $round );
				if ( array() === $finalists ) {
					return false;
				}
				$done = MatchTransaction::run( 1, static fn() => FinalsService::record_matchplay( (int) $round['id'], (int) $finalists[0], '2&1' ) );
				if ( is_wp_error( $done ) ) {
					$this->note( 'matchplay final', $done );
					return false;
				}
			}
			return true;
		}
		$complete = true;
		$hero     = (int) ( $this->hero['team'] ?? 0 );
		foreach ( FinalsService::entries( (int) $event['id'] ) as $entry ) {
			$team = (int) $entry['team_id'];
			if ( array() !== FinalsService::saved_gross( (int) $round['id'], $team ) ) {
				continue;
			}
			$players = FinalsService::playing_handicaps( $round, $entry );
			if ( is_wp_error( $players ) ) {
				$this->note( 'final handicaps', $players );
				$complete = false;
				continue;
			}
			$gross = array();
			foreach ( array_values( $players ) as $p_index => $player ) {
				$strokes = ScorecardEngine::strokes_by_hole( $player['tee'], (int) $player['strokes'] );
				foreach ( $player['tee']->holes as $hole ) {
					$roll = $this->rng->int( 'final:' . $event['name'] . ':' . $round['round_no'] . ':' . MatchRepository::team_name( $team ) . ':' . $p_index . ':' . $hole->hole, 0, 5 );

					$gross[ $player['player_id'] ][ $hole->hole ] = max( 1, $hole->par + ( $strokes[ $hole->hole ] ?? 0 ) + array( -1, 0, 0, 1, 1, 2 )[ $roll ] - ( $team === $hero ? 1 : 0 ) );
				}
			}
			$saved = MatchTransaction::run( 1, static fn() => FinalsService::record_scores( (int) $round['id'], $team, $gross, get_current_user_id() ) );
			if ( is_wp_error( $saved ) ) {
				$this->note( 'final scores', $saved );
				$complete = false;
			}
		}
		return $complete;
	}
}
