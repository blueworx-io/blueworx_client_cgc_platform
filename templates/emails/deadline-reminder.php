<?php
/**
 * Email: a deadline reminder (14 days, 72 hours, 24 hours).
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
	__( 'A match deadline is coming up.', 'cgc' ),
	__( 'Open your match', 'cgc' ),
	__( 'Match deadline reminder', 'cgc' )
);
