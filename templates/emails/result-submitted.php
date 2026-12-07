<?php
/**
 * Email: the other team submitted a result and yours must confirm it (it is confirmed automatically after 48 hours).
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
	__( 'A result is waiting for your confirmation.', 'cgc' ),
	__( 'Confirm or dispute the result', 'cgc' ),
	__( 'Confirm the result of your match', 'cgc' )
);
