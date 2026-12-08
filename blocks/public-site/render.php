<?php
/**
 * Public site block, drawn on the server.
 *
 * @package CGC\Championship
 * @var array<string, mixed> $attributes Block attributes.
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// PublicSite escapes every value it prints.
echo \CGC\Championship\Http\PublicSite::render( $attributes ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
