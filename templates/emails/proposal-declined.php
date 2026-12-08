<?php
/**
 * Email: the other team declined the dates.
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
	__( 'Your opponent declined the dates.', 'cgc' ),
	__( 'Propose new dates', 'cgc' ),
	__( 'Your dates were declined', 'cgc' )
);
