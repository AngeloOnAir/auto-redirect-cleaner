<?php
/**
 * Plugin Name: Auto Redirect Cleaner
 * Plugin URI: https://github.com/AngeloOnAir/auto-redirect-cleaner
 * Description: Analyze and optimize the redirects managed by Rank Math.
 * Version: 0.5.0
 * Requires at least: 6.5
 * Requires PHP: 7.4
 * Requires Plugins: seo-by-rank-math
 * Author: Angelo Cicchiello
 * Author URI: https://angelocicchiello.dev
 * License: GPL-2.0-or-later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: auto-redirect-cleaner
 * Domain Path: /languages
 *
 * @package AutoRedirectCleaner
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly.
}

/**
 * Returns the plugin version from the plugin header.
 *
 * The header is the single source of truth, so the version does not need to be
 * kept in sync in multiple places.
 *
 * @return string
 */
function arc_get_plugin_version() {
	static $version = null;

	if ( null === $version ) {
		$version = '0.0.0';

		if ( function_exists( 'get_file_data' ) ) {
			$data = get_file_data(
				ARC_PLUGIN_FILE,
				array(
					'Version' => 'Version',
				)
			);

			if ( ! empty( $data['Version'] ) ) {
				$version = $data['Version'];
			}
		}
	}

	return $version;
}

if ( ! defined( 'ARC_PLUGIN_FILE' ) ) {
	define( 'ARC_PLUGIN_FILE', __FILE__ );
}

if ( ! defined( 'ARC_PLUGIN_VERSION' ) ) {
	define( 'ARC_PLUGIN_VERSION', arc_get_plugin_version() );
}

/**
 * Database schema version.
 *
 * Bump this only when the database schema changes. It is intentionally
 * independent from the plugin version so that dbDelta does not run on every
 * plugin release.
 */
if ( ! defined( 'ARC_DB_VERSION' ) ) {
	define( 'ARC_DB_VERSION', '2' );
}

if ( ! defined( 'ARC_REDIRECT_LOG_TABLE' ) ) {
	define( 'ARC_REDIRECT_LOG_TABLE', 'arc_redirect_logs' );
}

// Load the plugin classes.
require_once plugin_dir_path( ARC_PLUGIN_FILE ) . 'includes/class-arc-db.php';
require_once plugin_dir_path( ARC_PLUGIN_FILE ) . 'includes/class-arc-settings.php';
require_once plugin_dir_path( ARC_PLUGIN_FILE ) . 'includes/class-arc-admin.php';
require_once plugin_dir_path( ARC_PLUGIN_FILE ) . 'includes/class-arc-logger.php';
require_once plugin_dir_path( ARC_PLUGIN_FILE ) . 'includes/class-arc-analyzer.php';

/**
 * Creates the redirect log table and schedules maintenance for the current site.
 */
function arc_setup_current_site() {
	ARC_DB::init();
	ARC_DB::create_log_table();
	ARC_Settings::schedule_maintenance();

	update_option( 'arc_db_version', ARC_DB_VERSION );
}

/**
 * Runs on plugin activation.
 *
 * Creates the redirect log table and stores the schema version. On a network
 * activation the setup runs for every existing site.
 *
 * @param bool $network_wide Whether the plugin is being activated network-wide.
 */
function arc_activate( $network_wide = false ) {
	if ( is_multisite() && $network_wide ) {
		$site_ids = get_sites(
			array(
				'fields' => 'ids',
				'number' => 0,
			)
		);

		foreach ( $site_ids as $site_id ) {
			switch_to_blog( (int) $site_id );
			arc_setup_current_site();
			restore_current_blog();
		}

		return;
	}

	arc_setup_current_site();
}
register_activation_hook( ARC_PLUGIN_FILE, 'arc_activate' );

/**
 * Runs on plugin deactivation.
 *
 * Removes the scheduled maintenance job for every affected site.
 *
 * @param bool $network_wide Whether the plugin is being deactivated network-wide.
 */
function arc_deactivate( $network_wide = false ) {
	if ( is_multisite() && $network_wide ) {
		$site_ids = get_sites(
			array(
				'fields' => 'ids',
				'number' => 0,
			)
		);

		foreach ( $site_ids as $site_id ) {
			switch_to_blog( (int) $site_id );
			ARC_Settings::clear_maintenance();
			restore_current_blog();
		}

		return;
	}

	ARC_Settings::clear_maintenance();
}
register_deactivation_hook( ARC_PLUGIN_FILE, 'arc_deactivate' );

/**
 * Creates the redirect log table for a newly initialized multisite site.
 *
 * @param WP_Site $site The new site object.
 */
function arc_initialize_site( $site ) {
	switch_to_blog( (int) $site->blog_id );
	arc_setup_current_site();
	restore_current_blog();
}
add_action( 'wp_initialize_site', 'arc_initialize_site', 20 );

/**
 * Runs on plugin uninstall.
 *
 * Drops the redirect log table and removes every plugin option.
 */
function arc_uninstall() {
	ARC_DB::init();
	ARC_DB::drop_log_table();

	ARC_Settings::clear_maintenance();

	delete_option( 'arc_db_version' );
	delete_option( 'arc_db_needs_path_backfill' );
	delete_option( 'arc_db_backfill_cursor' );
	delete_option( ARC_Settings::OPTION_RETENTION );
	delete_option( ARC_Settings::OPTION_LOG_BOTS );
	delete_transient( 'arc_db_backfill_lock' );
}
register_uninstall_hook( ARC_PLUGIN_FILE, 'arc_uninstall' );

/**
 * Initializes the plugin.
 */
function arc_init() {
	ARC_DB::init();
	ARC_DB::maybe_upgrade();
	ARC_Settings::init();

	load_plugin_textdomain( 'auto-redirect-cleaner', false, dirname( plugin_basename( ARC_PLUGIN_FILE ) ) . '/languages' );

	new ARC_Admin();
	new ARC_Logger();
}
add_action( 'plugins_loaded', 'arc_init' );

// Recreate the log table if it goes missing, and keep the path backfill moving.
add_action( 'admin_init', array( 'ARC_DB', 'maybe_create_table' ) );
add_action( 'arc_backfill_redirect_paths', array( 'ARC_DB', 'run_backfill' ) );
