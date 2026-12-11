<?php
/**
 * Plugin bootstrap.
 *
 * @package CGC\Championship
 */

declare(strict_types=1);

namespace CGC\Championship;

use CGC\Championship\Cli\DemoCommand;
use CGC\Championship\Demo\Console;
use CGC\Championship\Http\Admin;
use CGC\Championship\Http\AnnouncementsAdmin;
use CGC\Championship\Http\AppShell;
use CGC\Championship\Http\DrawAdmin;
use CGC\Championship\Http\FinalsAdmin;
use CGC\Championship\Http\MatchAdmin;
use CGC\Championship\Http\Portal;
use CGC\Championship\Http\PortalMatches;
use CGC\Championship\Http\PortalNotifications;
use CGC\Championship\Http\ProgressionAdmin;
use CGC\Championship\Http\PublicSite;
use CGC\Championship\Http\ResultsAdmin;
use CGC\Championship\Http\RoleSwitcher;
use CGC\Championship\Http\SettingsAdmin;
use CGC\Championship\Http\WedgeController;
use CGC\Championship\Infrastructure\AdminScope;
use CGC\Championship\Infrastructure\GoldenTicketService;
use CGC\Championship\Infrastructure\Installer;
use CGC\Championship\Infrastructure\Notifier;
use CGC\Championship\Infrastructure\Privacy;
use CGC\Championship\Infrastructure\QualificationService;
use CGC\Championship\Jobs\MatchJobs;

/**
 * Wires the plugin into WordPress. Keep this class thin.
 */
final class Plugin {

	/**
	 * Runs on plugins_loaded. Upgrades the database when the schema version changed.
	 */
	public static function boot(): void {
		Installer::maybe_upgrade();
		add_action( 'admin_notices', array( Installer::class, 'failure_notice' ) );
		AdminScope::register();
		Portal::register();
		PublicSite::register();
		AppShell::register();
		RoleSwitcher::register();
		Admin::register();
		DrawAdmin::register();
		MatchAdmin::register();
		PortalMatches::register();
		ResultsAdmin::register();
		ProgressionAdmin::register();
		FinalsAdmin::register();
		QualificationService::register();
		GoldenTicketService::register();
		AnnouncementsAdmin::register();
		PortalNotifications::register();
		SettingsAdmin::register();
		WedgeController::register();
		MatchJobs::register();
		Notifier::register();
		Privacy::register();
		if ( DemoMode::enabled() ) {
			Console::register();
		}
		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			DemoCommand::register();
		}
	}
}
