<?php
/**
 * Plugin uninstall handler.
 *
 * @package TotalMailQueue
 */

declare(strict_types=1);

namespace TotalMailQueue\Lifecycle;

use TotalMailQueue\Admin\Access;
use TotalMailQueue\Cron\AutoBlock;
use TotalMailQueue\Cron\CronLock;
use TotalMailQueue\Database\Migrator;
use TotalMailQueue\Database\Schema;
use TotalMailQueue\Smtp\M365Token;
use TotalMailQueue\Sources\WpVersionNotice;
use TotalMailQueue\Support\Paths;
use TotalMailQueue\Templates\Options as TemplateOptions;

/**
 * Callback invoked by WordPress when the plugin is deleted via the admin UI.
 *
 * Called from `uninstall.php`, which WordPress runs without loading the
 * plugin's main file, so none of the plugin's normal init has happened.
 * `uninstall.php` registers the same inline autoloader the main file does
 * (the release zip ships no Composer autoloader), and this handler relies on
 * nothing else.
 */
final class Uninstaller {

	/**
	 * Tear down everything the plugin persisted.
	 *
	 * @param string $main_file Absolute path to the plugin's main entry file
	 *                          (used to locate the legacy attachments folder).
	 */
	public static function uninstall( string $main_file ): void {
		// Options.
		delete_option( 'wp_tmq_settings' );
		delete_option( AutoBlock::OPTION );
		// The capabilities live on the roles, not in an option.
		Access::revokeAll();
		delete_option( Migrator::VERSION_OPTION );
		delete_option( Migrator::SCHEMA_REVISION_OPTION );
		delete_option( 'wp_tmq_last_cron' );
		delete_option( 'wp_tmq_last_send' );
		delete_option( CronLock::OPTION );
		delete_option( TemplateOptions::OPTION_NAME );
		delete_option( WpVersionNotice::OPTION_NAME );
		delete_site_transient( \TotalMailQueue\Update\GithubUpdater::CACHE_KEY );
		// Cached Microsoft 365 access tokens: credentials, so none outlives the plugin.
		M365Token::forgetAll();

		// Tables.
		Schema::drop();

		// Attachments directories — current location in uploads + legacy in plugin dir.
		global $wp_filesystem;
		if ( ! is_a( $wp_filesystem, 'WP_Filesystem_Base' ) ) {
			include_once ABSPATH . 'wp-admin/includes/file.php';
			WP_Filesystem();
		}
		$new_path = Paths::attachmentsDir();
		if ( is_dir( $new_path ) ) {
			$wp_filesystem->delete( $new_path, true, 'd' );
		}
		$legacy_path = Paths::legacyAttachmentsDir( $main_file );
		if ( is_dir( $legacy_path ) ) {
			$wp_filesystem->delete( $legacy_path, true, 'd' );
		}
	}
}
