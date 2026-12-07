<?php
/**
 * Email: a match ends by forfeit, walkover, double forfeit or coin toss.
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
	__( 'A match has ended without being played in full.', 'cgc' ),
	__( 'Open your match', 'cgc' ),
	__( 'Your match has ended', 'cgc' )
);
