<?php
/**
 * Email: a team qualifies for the next stage.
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
	__( 'Your team has qualified.', 'cgc' ),
	__( 'Open your portal', 'cgc' ),
	__( 'Your team has qualified', 'cgc' )
);
