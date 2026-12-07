<?php
/**
 * Email: a played match is confirmed.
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
	__( 'A match result is final.', 'cgc' ),
	__( 'Open your match', 'cgc' ),
	__( 'Your match result', 'cgc' )
);
