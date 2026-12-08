<?php
/**
 * Email: an announcement from the organisers.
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
	__( 'A message from the organisers.', 'cgc' ),
	__( 'Open the portal', 'cgc' ),
	__( 'A message from the organisers', 'cgc' )
);
