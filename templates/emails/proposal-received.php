<?php
/**
 * Email: the other team proposed dates.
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
	__( 'Your opponent has proposed dates for your match.', 'cgc' ),
	__( 'Reply to the dates', 'cgc' ),
	__( 'Dates proposed for your match', 'cgc' )
);
