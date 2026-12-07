<?php
/**
 * Email: a team wins or is reassigned a Golden Ticket (7 days to reply).
 *
 * @package CGC\Championship
 * @var array<string, mixed> $data Values from Notifier::send(): subject, message, link.
 */

declare(strict_types=1);

use CGC\Championship\Domain\Notification\NoticeEmail;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

return NoticeEmail::build(
	$data,
	__( 'Your team has a Golden Ticket.', 'cgc' ),
	__( 'Reply to the Golden Ticket', 'cgc' ),
	__( 'You have a Golden Ticket', 'cgc' )
);
