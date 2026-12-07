<?php
/**
 * Email: your opponent is drawn or your next match opens.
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
	__( 'You have a new opponent.', 'cgc' ),
	__( 'Open your match', 'cgc' ),
	__( 'Your next match is open', 'cgc' )
);
