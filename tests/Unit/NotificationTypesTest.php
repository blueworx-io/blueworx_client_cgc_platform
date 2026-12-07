<?php
/**
 * Notification types and their email templates.
 *
 * @package CGC\Championship
 */

declare(strict_types=1);

namespace CGC\Championship\Tests\Unit;

use CGC\Championship\Domain\Notification\NotificationTypes;
use PHPUnit\Framework\TestCase;

/**
 * "Every notification type has a template" (M8 acceptance): each type in the registry names a template file that
 * exists and renders a subject and a body, and every type the code sends is in the registry.
 */
final class NotificationTypesTest extends TestCase {

	private const EVENTS = array(
		'match.opened',
		'match.proposal',
		'match.escalation_1',
		'match.escalation_2',
		'match.escalation_3',
		'match.reminder',
		'result.submitted',
		'result.disputed',
		'match.forfeit',
		'match.advanced',
		'match.dropped_second_chance',
		'team.qualified',
		'golden_ticket.won',
		'reserve.requested',
		'reserve.decided',
		'announcement',
	);

	/**
	 * Renders a template file the way Notifier does.
	 *
	 * @param string $template Template name.
	 * @return mixed
	 */
	private function render( string $template ): mixed {
		$data = array(
			'subject' => 'Subject line',
			'message' => 'The message.',
			'link'    => 'https://example.com/portal/',
		);
		return ( static function ( string $path, array $data ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter -- The template reads $data.
			return include $path;
		} )( dirname( __DIR__, 2 ) . '/templates/emails/' . $template . '.php', $data );
	}

	public function test_each_event_the_brief_names_is_a_type(): void {
		foreach ( self::EVENTS as $type ) {
			$this->assertNotNull( NotificationTypes::get( $type ), $type . ' has no entry.' );
		}
	}

	public function test_every_type_has_a_template_file_that_renders(): void {
		foreach ( NotificationTypes::all() as $type => $entry ) {
			$file = dirname( __DIR__, 2 ) . '/templates/emails/' . $entry['template'] . '.php';
			$this->assertFileExists( $file, $type . ' uses a template that does not exist.' );
			$result = $this->render( $entry['template'] );
			$this->assertIsArray( $result, $entry['template'] );
			$this->assertSame( 'Subject line', $result['subject'], $entry['template'] );
			$this->assertStringContainsString( 'The message.', $result['body'], $entry['template'] );
			$this->assertStringContainsString( 'https://example.com/portal/', $result['body'], $entry['template'] );
		}
	}

	public function test_a_template_says_what_it_is_for_when_the_subject_is_missing(): void {
		foreach ( NotificationTypes::templates() as $template ) {
			if ( 'match-notice' === $template ) {
				continue;
			}
			$file   = dirname( __DIR__, 2 ) . '/templates/emails/' . $template . '.php';
			$data   = array( 'message' => 'Hello' );
			$result = ( static function ( string $path, array $data ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter -- The template reads $data.
				return include $path;
			} )( $file, $data );
			$this->assertNotSame( '', $result['subject'], $template );
		}
	}

	public function test_every_type_written_in_the_code_is_in_the_registry(): void {
		$found = array();
		$files = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( dirname( __DIR__, 2 ) . '/src', \FilesystemIterator::SKIP_DOTS ) );
		foreach ( $files as $file ) {
			if ( 'php' !== $file->getExtension() ) {
				continue;
			}
			$code = (string) file_get_contents( $file->getPathname() );
			if ( preg_match_all( '/NotificationService::team\(\s*\$[a-z_]+,\s*\'([a-z_.]+)\'/', $code, $matches ) ) {
				$found = array_merge( $found, $matches[1] );
			}
			if ( preg_match_all( '/NotificationService::(?:team|to_people)\([^;]*?\'(match|result|dispute|team|golden_ticket|reserve)\.([a-z_0-9]+)\'/s', $code, $matches, PREG_SET_ORDER ) ) {
				foreach ( $matches as $match ) {
					$found[] = $match[1] . '.' . $match[2];
				}
			}
		}
		// A type that ends in an underscore is a prefix: the step number is added in code, and the steps are listed above.
		$found = array_unique( array_filter( $found, static fn( string $type ): bool => ! in_array( substr( $type, -1 ), array( '_', '.' ), true ) ) );
		$this->assertNotEmpty( $found );
		foreach ( $found as $type ) {
			$this->assertNotNull( NotificationTypes::get( $type ), $type . ' is sent but is not in NotificationTypes.' );
		}
	}

	public function test_every_way_a_match_can_end_has_a_type(): void {
		foreach ( array( 'regulation', 'sudden_death', 'putt_off', 'admin_override', 'walkover', 'forfeit', 'double_forfeit', 'coin_toss' ) as $method ) {
			$this->assertNotNull( NotificationTypes::get( 'match.' . $method ), $method );
		}
	}

	public function test_a_type_nobody_listed_falls_back_to_the_generic_notice(): void {
		$this->assertSame( 'match-notice', NotificationTypes::template( 'something.new' ) );
	}

	public function test_no_template_in_the_folder_is_left_out_of_the_registry(): void {
		$used = NotificationTypes::templates();
		foreach ( (array) glob( dirname( __DIR__, 2 ) . '/templates/emails/*.php' ) as $file ) {
			$name = basename( $file, '.php' );
			if ( in_array( $name, array( 'magic-link', 'team-invite' ), true ) ) {
				continue; // Account emails, sent by Notifier directly.
			}
			$this->assertContains( $name, $used, $name . ' is not used by any notification type.' );
		}
	}
}
