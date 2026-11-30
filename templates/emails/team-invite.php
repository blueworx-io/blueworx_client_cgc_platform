<?php
/**
 * Email: team invite.
 *
 * @package CGC\Championship
 * @var array<string, mixed> $data Values from Notifier::send(): team, captain, role, link.
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

return array(
	'subject' => sprintf(
		/* translators: %s: team name. */
		__( 'You are invited to join %s', 'cgc' ),
		(string) ( $data['team'] ?? '' )
	),
	'body'    => sprintf(
		/* translators: 1: captain name, 2: team name, 3: role, 4: invite link. */
		__( "%1\$s has invited you to join the team %2\$s as %3\$s in the Creator Golf Club championship.\n\nAccept or decline here:\n%4\$s", 'cgc' ),
		(string) ( $data['captain'] ?? '' ),
		(string) ( $data['team'] ?? '' ),
		(string) ( $data['role'] ?? '' ),
		(string) ( $data['link'] ?? '' )
	),
);
