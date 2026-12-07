<?php
/**
 * Email: a result or dispute message.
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
	__( 'A result is in dispute.', 'cgc' ),
	__( 'Open the match', 'cgc' ),
	__( 'A result is disputed', 'cgc' )
);
