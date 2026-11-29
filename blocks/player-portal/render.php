<?php
/**
 * Player portal block, drawn on the server.
 *
 * @package CGC\Championship
 * @var array<string, mixed> $attributes Block attributes.
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// PortalView escapes every value it prints.
echo \CGC\Championship\Http\PortalView::render( $attributes ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
