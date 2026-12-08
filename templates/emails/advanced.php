<?php
/**
 * Email: a team advances to the next round.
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
	__( 'Your team has moved on.', 'cgc' ),
	__( 'Open your next match', 'cgc' ),
	__( 'Your team has advanced', 'cgc' )
);
