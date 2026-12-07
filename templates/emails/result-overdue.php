<?php
/**
 * Email: a result has not been submitted in time.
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
	__( 'A match result is overdue.', 'cgc' ),
	__( 'Submit the result', 'cgc' ),
	__( 'Your match result is overdue', 'cgc' )
);
