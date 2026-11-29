<?php
/**
 * Email: sign-in link.
 *
 * @package CGC\Championship
 * @var array<string, mixed> $data Values from Notifier::send(): link, minutes.
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

return array(
	'subject' => __( 'Your CGC sign-in link', 'cgc' ),
	'body'    => sprintf(
		/* translators: 1: sign-in link, 2: minutes the link works for. */
		__( "Use this link to sign in to Creator Golf Club:\n\n%1\$s\n\nIt works once and expires in %2\$d minutes. If you did not ask for it, ignore this email.", 'cgc' ),
		(string) ( $data['link'] ?? '' ),
		(int) ( $data['minutes'] ?? 10 )
	),
);
