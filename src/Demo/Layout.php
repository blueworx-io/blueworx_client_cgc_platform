<?php
/**
 * Group layout of the demo season.
 *
 * @package CGC\Championship
 */

declare(strict_types=1);

namespace CGC\Championship\Demo;

/**
 * Which groups the seed makes, how many teams each holds and where they play. BUILD_BRIEF section 7. Demo only.
 */
final class Layout {

	public const SCALE_DEMO = 'demo';
	public const SCALE_FULL = 'full';

	/**
	 * The groups of a scale.
	 *
	 * Each group: name, region (the region name of the championship template), country and city of its teams'
	 * location, size and bye policy.
	 *
	 * @param string $scale demo or full.
	 * @return list<array{name: string, region: string, country: string, city: string, size: int, policy: string}>
	 */
	public static function groups( string $scale ): array {
		$groups = array();
		if ( self::SCALE_FULL === $scale ) {
			$uk = array(
				'SW'  => array( 'South West', 8 ),
				'NW'  => array( 'North West', 8 ),
				'MID' => array( 'Midlands', 7 ),
				'SE'  => array( 'South East', 8 ),
			);
			foreach ( $uk as $code => $info ) {
				for ( $n = 1; $n <= $info[1]; $n++ ) {
					$groups[] = self::group( $code . '-' . $n, $info[0], 'United Kingdom', '', 64 );
				}
			}
			for ( $n = 1; $n <= 7; $n++ ) {
				$groups[] = self::group( 'EUR-' . $n, 'Europe', 'Ireland', '', 64 );
			}
		} else {
			// One group of the demo (SW-2) has 60 teams, so four seeds get an opening-round bye: the hero team needs one. It uses the
			// late-entry policy, under which a team with a bye that loses its first played match (round 2) takes a reserved 2nd Chance place.
			foreach ( array(
				array( 'SW-1', 'South West', 64 ),
				array( 'SW-2', 'South West', 60, 'late_entry' ),
				array( 'NW-1', 'North West', 64 ),
				array( 'NW-2', 'North West', 64 ),
				array( 'MID-1', 'Midlands', 64 ),
				array( 'SE-1', 'South East', 64 ),
				array( 'SE-2', 'South East', 64 ),
			) as $row ) {
				$groups[] = self::group( $row[0], $row[1], 'United Kingdom', '', $row[2], $row[3] ?? 'exact_size' );
			}
			$groups[] = self::group( 'EUR-1', 'Europe', 'Ireland', '', 64 );
		}
		$groups[] = self::group( 'AUS-1', 'Rest of World', 'Australia', 'Sydney', 32 );
		$groups[] = self::group( 'USA-NYC', 'Rest of World', 'USA', 'New York City', 32 );
		// 24 teams in a bracket of 32: eight byes, and the late-entry policy shows the overflow banner.
		$groups[] = self::group( 'UAE', 'Rest of World', 'UAE', 'Dubai', 24, 'late_entry' );
		$groups[] = self::group( 'CAN-TOR', 'Rest of World', 'Canada', 'Toronto', 16 );
		return $groups;
	}

	/**
	 * Builds one group row.
	 *
	 * @param string $name    Group name.
	 * @param string $region  Region name.
	 * @param string $country Country of the teams.
	 * @param string $city    City of the teams ('' for the whole country).
	 * @param int    $size    Teams.
	 * @param string $policy  Bye policy.
	 * @return array{name: string, region: string, country: string, city: string, size: int, policy: string}
	 */
	private static function group( string $name, string $region, string $country, string $city, int $size, string $policy = 'exact_size' ): array {
		return array(
			'name'    => $name,
			'region'  => $region,
			'country' => $country,
			'city'    => $city,
			'size'    => $size,
			'policy'  => $policy,
		);
	}

	/**
	 * Name of the group that holds the hero team.
	 */
	public static function hero_group(): string {
		return 'SW-2';
	}

	/**
	 * The Europe group draws its teams from three countries.
	 *
	 * @return non-empty-list<string>
	 */
	public static function europe_countries(): array {
		return array( 'Ireland', 'Belgium', 'Netherlands' );
	}
}
