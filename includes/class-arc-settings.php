<?php
/**
 * Plugin settings and scheduled maintenance.
 *
 * @package AutoRedirectCleaner
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly.
}

/**
 * Registers the plugin options and the daily log maintenance job.
 */
class ARC_Settings {

	/**
	 * Settings group used by the settings page.
	 *
	 * @var string
	 */
	const OPTION_GROUP = 'arc_settings';

	/**
	 * Option holding the log retention window, in days.
	 *
	 * @var string
	 */
	const OPTION_RETENTION = 'arc_retention_days';

	/**
	 * Option holding whether bot hits are logged.
	 *
	 * @var string
	 */
	const OPTION_LOG_BOTS = 'arc_log_bots';

	/**
	 * Default retention window, in days.
	 *
	 * @var int
	 */
	const DEFAULT_RETENTION_DAYS = 90;

	/**
	 * Maximum accepted retention window, in days.
	 *
	 * @var int
	 */
	const MAX_RETENTION_DAYS = 3650;

	/**
	 * Cron hook used for the daily maintenance job.
	 *
	 * @var string
	 */
	const CRON_HOOK = 'arc_daily_maintenance';

	/**
	 * Registers hooks and makes sure the maintenance job is scheduled.
	 */
	public static function init() {
		add_action( 'admin_init', array( __CLASS__, 'register_settings' ) );
		add_action( self::CRON_HOOK, array( __CLASS__, 'run_maintenance' ) );
		// update_option() delegates to add_option() when the option is missing,
		// so the first save needs the dynamic "add_option_" hook as well.
		add_action( 'update_option_' . self::OPTION_RETENTION, array( __CLASS__, 'purge_logs' ), 10, 0 );
		add_action( 'add_option_' . self::OPTION_RETENTION, array( __CLASS__, 'purge_logs' ), 10, 0 );

		self::schedule_maintenance();
	}

	/**
	 * Registers the plugin options with the Settings API.
	 */
	public static function register_settings() {
		register_setting(
			self::OPTION_GROUP,
			self::OPTION_RETENTION,
			array(
				'type'              => 'integer',
				'default'           => self::DEFAULT_RETENTION_DAYS,
				'description'       => __( 'Number of days to keep redirect logs. Use 0 to keep them forever.', 'auto-redirect-cleaner' ),
				'sanitize_callback' => array( __CLASS__, 'sanitize_retention_days' ),
				'show_in_rest'      => false,
			)
		);

		register_setting(
			self::OPTION_GROUP,
			self::OPTION_LOG_BOTS,
			array(
				'type'              => 'boolean',
				'default'           => true,
				'description'       => __( 'Whether requests from bots and monitoring services are logged.', 'auto-redirect-cleaner' ),
				'sanitize_callback' => array( __CLASS__, 'sanitize_boolean' ),
				'show_in_rest'      => false,
			)
		);
	}

	/**
	 * Returns the retention window, in days.
	 *
	 * @return int Zero means logs are kept forever.
	 */
	public static function get_retention_days() {
		$days = (int) get_option( self::OPTION_RETENTION, self::DEFAULT_RETENTION_DAYS );

		if ( $days < 0 || $days > self::MAX_RETENTION_DAYS ) {
			return self::DEFAULT_RETENTION_DAYS;
		}

		return $days;
	}

	/**
	 * Whether requests from bots should be logged.
	 *
	 * @return bool
	 */
	public static function should_log_bots() {
		return (bool) get_option( self::OPTION_LOG_BOTS, true );
	}

	/**
	 * Sanitizes the retention setting.
	 *
	 * @param mixed $value Raw value.
	 * @return int
	 */
	public static function sanitize_retention_days( $value ) {
		$days = (int) $value;

		return max( 0, min( $days, self::MAX_RETENTION_DAYS ) );
	}

	/**
	 * Sanitizes a checkbox-like setting.
	 *
	 * Stored as 1/0 instead of true/false: update_option() treats a missing
	 * option as false, so storing false would be a no-op for the first save
	 * and the option default would win.
	 *
	 * @param mixed $value Raw value.
	 * @return int
	 */
	public static function sanitize_boolean( $value ) {
		return filter_var( $value, FILTER_VALIDATE_BOOLEAN ) ? 1 : 0;
	}

	/**
	 * Schedules the daily maintenance job when it is missing.
	 */
	public static function schedule_maintenance() {
		if ( ! wp_next_scheduled( self::CRON_HOOK ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', self::CRON_HOOK );
		}
	}

	/**
	 * Removes the scheduled maintenance job.
	 */
	public static function clear_maintenance() {
		wp_clear_scheduled_hook( self::CRON_HOOK );
	}

	/**
	 * Daily job: purges expired logs.
	 */
	public static function run_maintenance() {
		self::purge_logs();
	}

	/**
	 * Deletes logs older than the retention window.
	 *
	 * Runs on the daily cron job and whenever the retention setting changes.
	 */
	public static function purge_logs() {
		$days = self::get_retention_days();

		if ( 0 === $days ) {
			return;
		}

		ARC_DB::purge_older_than( $days );
	}
}
