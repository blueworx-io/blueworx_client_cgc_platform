<?php
/**
 * Email: a match date is agreed.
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
	__( 'Your match now has a date.', 'cgc' ),
	__( 'Open your match', 'cgc' ),
	__( 'Your match is arranged', 'cgc' )
);
