<?php
/**
 * Email: an organiser decides on a reserve player (sent to the captain).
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
	__( 'A decision on your reserve player.', 'cgc' ),
	__( 'Open your team', 'cgc' ),
	__( 'Your reserve player request', 'cgc' )
);
