<?php
/**
 * Email: a captain asks for a reserve player (sent to organisers).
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
	__( 'A reserve player needs your approval.', 'cgc' ),
	__( 'Open the registrations', 'cgc' ),
	__( 'A reserve player needs approval', 'cgc' )
);
