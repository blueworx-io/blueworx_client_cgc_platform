<?php
/**
 * Plugin Name: CGC Championship
 * Description: Creator Golf Club championship platform: entry, groups, brackets, scoring and finals (demo build).
 * Version: 0.11.4
 * Requires at least: 6.5
 * Requires PHP: 8.1
 * Author: BlueWorx
 * Text Domain: cgc
 *
 * @package CGC\Championship
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// Mirrors the Version header above. Used for asset cache-busting.
const CGC_VERSION = '0.11.4';

// Changes only when the database schema changes. Triggers dbDelta and data migrations.
const CGC_DB_VERSION = '14';

const CGC_PLUGIN_FILE = __FILE__;

// Demo-only code (time travel, simulators, seed data) is switched on from CGC > Settings on an allowed site.
// wp-config.php can override it: define( 'CGC_DEMO_MODE', true or false ) locks the switch. Not defined here on purpose.

// The site updates itself from this repo's GitHub Releases. This runs before the Composer
// check below on purpose: a copy that is missing its dependencies can still receive a fixed update.
require_once __DIR__ . '/plugin-update-checker/plugin-update-checker.php';

use YahnisElsts\PluginUpdateChecker\v5\PucFactory;

$cgc_update_checker = PucFactory::buildUpdateChecker(
	'https://github.com/blueworx-io/blueworx_client_cgc_platform/',
	__FILE__,
	// Must equal the folder the plugin is installed in on the CGC site and the release workflow's
	// plugin_slug (.github/workflows/release.yml), or WordPress installs the update as a second copy.
	'cgc-championship'
);

/*
 * If the repo is private, the site needs a token to see releases. It lives in
 * wp-config.php, never in the plugin or the repo:
 *
 *     define( 'BLUEWORX_PLUGIN_UPDATE_TOKEN', 'github_pat_...' );
 */
if ( defined( 'BLUEWORX_PLUGIN_UPDATE_TOKEN' ) && BLUEWORX_PLUGIN_UPDATE_TOKEN ) {
	$cgc_update_checker->setAuthentication( BLUEWORX_PLUGIN_UPDATE_TOKEN );
}

// Install the zip attached to the Release, not GitHub's source tarball (wrong folder name).
$cgc_update_checker->getVcsApi()->enableReleaseAssets();

$cgc_autoload = __DIR__ . '/vendor/autoload.php';
if ( ! is_readable( $cgc_autoload ) ) {
	// The notice uses the shared design system, loaded here because nothing else of the plugin is.
	require_once __DIR__ . '/assets/blueworx-admin-design.php';
	add_action( 'admin_enqueue_scripts', 'blueworx_admin_design_enqueue' );
	add_action(
		'admin_notices',
		static function (): void {
			echo '<div class="bw-admin"><div class="bw-notice bw-notice--danger" role="alert"><div class="bw-notice__body"><p class="bw-notice__text">'
				. esc_html__( 'CGC Championship: run "composer install" in the plugin folder.', 'cgc' )
				. '</p></div></div></div>';
		}
	);
	return;
}
require_once $cgc_autoload;

// The shared admin design system registers itself here, at plugin load time, so the newest copy on the site wins.
require_once __DIR__ . '/assets/blueworx-admin-design.php';

// The shared page editor builds the CGC > Settings screen. The newest copy on the site serves every plugin.
require_once __DIR__ . '/blueworx-page-editor/blueworx-page-editor.php';

// Action Scheduler is loaded from the Composer copy unless another plugin already loaded it.
$cgc_action_scheduler = __DIR__ . '/vendor/woocommerce/action-scheduler/action-scheduler.php';
if ( is_readable( $cgc_action_scheduler ) ) {
	require_once $cgc_action_scheduler;
}

register_activation_hook( __FILE__, array( \CGC\Championship\Infrastructure\Installer::class, 'activate' ) );

add_action( 'plugins_loaded', array( \CGC\Championship\Plugin::class, 'boot' ) );
