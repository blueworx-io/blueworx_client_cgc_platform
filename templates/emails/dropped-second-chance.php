<?php
/**
 * Email: a team drops to the 2nd Chance Bracket.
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
	__( 'Your team has dropped to the 2nd Chance Bracket.', 'cgc' ),
	__( 'Open your next match', 'cgc' ),
	__( 'You are in the 2nd Chance Bracket', 'cgc' )
);
