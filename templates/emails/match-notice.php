<?php
/**
 * Email: a match notice (proposal, reminder, escalation, forfeit and so on).
 *
 * @package CGC\Championship
 * @var array<string, mixed> $data Values from Notifier::send(): subject, message, link.
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

return array(
	'subject' => (string) ( $data['subject'] ?? __( 'Your CGC match', 'cgc' ) ),
	'body'    => sprintf(
		/* translators: 1: message, 2: link to the match in the player portal. */
		__( "%1\$s\n\nOpen your match: %2\$s", 'cgc' ),
		(string) ( $data['message'] ?? '' ),
		(string) ( $data['link'] ?? '' )
	),
);
