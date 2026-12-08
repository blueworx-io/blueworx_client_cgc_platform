<?php
/**
 * Builds the subject and body shared by the notification email templates.
 *
 * @package CGC\Championship
 */

declare(strict_types=1);

namespace CGC\Championship\Domain\Notification;

/**
 * Each file in templates/emails/ says what is specific to its event (the opening line and the link label) and
 * calls this for the layout, so every email reads the same and a theme override stays short.
 */
final class NoticeEmail {

	/**
	 * Builds one message.
	 *
	 * @param array<string, mixed> $data   Values from Notifier::send(): subject, message, link.
	 * @param string               $intro  Opening line that says what kind of message this is.
	 * @param string               $action Label for the link, such as "Open your match".
	 * @param string               $fallback Subject when the data has none.
	 * @return array{subject: string, body: string}
	 */
	public static function build( array $data, string $intro, string $action, string $fallback ): array {
		$subject = trim( (string) ( $data['subject'] ?? '' ) );
		$message = trim( (string) ( $data['message'] ?? '' ) );
		$link    = trim( (string) ( $data['link'] ?? '' ) );
		$body    = $intro . "\n\n" . $message;
		if ( '' !== $link ) {
			$body .= "\n\n" . $action . ': ' . $link;
		}
		return array(
			'subject' => '' === $subject ? $fallback : $subject,
			'body'    => $body,
		);
	}
}
