<?php
/**
 * Tests for the settings and the retention job.
 *
 * @package AutoRedirectCleaner
 */

/**
 * Covers option sanitization and the scheduled cleanup.
 */
class ARC_Settings_Test extends WP_UnitTestCase {

	/**
	 * Resets options, cron events and the log table before each test.
	 */
	public function setUp(): void {
		parent::setUp();

		ARC_DB::init();
		ARC_DB::drop_log_table();
		ARC_DB::create_log_table();

		delete_option( ARC_Settings::OPTION_RETENTION );
		delete_option( ARC_Settings::OPTION_LOG_BOTS );
		ARC_Settings::clear_maintenance();
	}

	/**
	 * Removes the custom table and the scheduled job after each test.
	 */
	public function tearDown(): void {
		ARC_DB::drop_log_table();

		delete_option( ARC_Settings::OPTION_RETENTION );
		delete_option( ARC_Settings::OPTION_LOG_BOTS );
		ARC_Settings::clear_maintenance();

		parent::tearDown();
	}

	/**
	 * Inserts a log row older than the retention window.
	 *
	 * @param int $days_ago Age in days.
	 * @return int Inserted row ID.
	 */
	private function insert_old_log( $days_ago ) {
		global $wpdb;

		$wpdb->insert(
			$wpdb->prefix . ARC_REDIRECT_LOG_TABLE,
			array(
				'path'        => '/old/',
				'old_url'     => 'https://example.com/old/',
				'new_url'     => 'https://example.com/new/',
				'status_code' => 301,
				'access_time' => gmdate( 'Y-m-d H:i:s', time() - ( $days_ago * DAY_IN_SECONDS ) ),
				'user_agent'  => '',
				'referrer'    => '',
			),
			array( '%s', '%s', '%s', '%d', '%s', '%s', '%s' )
		);

		return (int) $wpdb->insert_id;
	}

	/**
	 * Retention values are clamped between zero and the maximum.
	 */
	public function test_sanitize_retention_days() {
		$cases = array(
			-10   => 0,
			0     => 0,
			'90'  => 90,
			3650  => 3650,
			4000  => ARC_Settings::MAX_RETENTION_DAYS,
			'abc' => 0,
		);

		foreach ( $cases as $input => $expected ) {
			$this->assertSame( $expected, ARC_Settings::sanitize_retention_days( $input ), 'Input: ' . $input );
		}
	}

	/**
	 * Boolean settings accept the usual WordPress checkbox values.
	 */
	public function test_sanitize_boolean() {
		$this->assertSame( 1, ARC_Settings::sanitize_boolean( '1' ) );
		$this->assertSame( 1, ARC_Settings::sanitize_boolean( 'true' ) );
		$this->assertSame( 1, ARC_Settings::sanitize_boolean( true ) );
		$this->assertSame( 0, ARC_Settings::sanitize_boolean( '0' ) );
		$this->assertSame( 0, ARC_Settings::sanitize_boolean( 'false' ) );
		$this->assertSame( 0, ARC_Settings::sanitize_boolean( '' ) );
	}

	/**
	 * The sanitized checkbox value is stored even when the option is missing.
	 */
	public function test_sanitize_boolean_can_persist_false() {
		delete_option( ARC_Settings::OPTION_LOG_BOTS );

		update_option( ARC_Settings::OPTION_LOG_BOTS, ARC_Settings::sanitize_boolean( '0' ) );

		$this->assertFalse( ARC_Settings::should_log_bots() );
	}

	/**
	 * The getters return the defaults until an option is stored.
	 */
	public function test_defaults() {
		$this->assertSame( ARC_Settings::DEFAULT_RETENTION_DAYS, ARC_Settings::get_retention_days() );
		$this->assertTrue( ARC_Settings::should_log_bots() );
	}

	/**
	 * Stored values are returned, and out-of-range retention falls back to the default.
	 */
	public function test_getters() {
		update_option( ARC_Settings::OPTION_RETENTION, 0 );
		update_option( ARC_Settings::OPTION_LOG_BOTS, 0 );

		$this->assertSame( 0, ARC_Settings::get_retention_days() );
		$this->assertFalse( ARC_Settings::should_log_bots() );

		update_option( ARC_Settings::OPTION_RETENTION, ARC_Settings::MAX_RETENTION_DAYS + 1 );

		$this->assertSame( ARC_Settings::DEFAULT_RETENTION_DAYS, ARC_Settings::get_retention_days() );
	}

	/**
	 * The daily job is scheduled once and can be removed.
	 */
	public function test_schedule_and_clear_maintenance() {
		$this->assertFalse( wp_next_scheduled( ARC_Settings::CRON_HOOK ) );

		ARC_Settings::schedule_maintenance();

		$first = wp_next_scheduled( ARC_Settings::CRON_HOOK );
		$this->assertNotFalse( $first );

		ARC_Settings::schedule_maintenance();

		$this->assertSame( $first, wp_next_scheduled( ARC_Settings::CRON_HOOK ) );

		ARC_Settings::clear_maintenance();

		$this->assertFalse( wp_next_scheduled( ARC_Settings::CRON_HOOK ) );
	}

	/**
	 * Changing the retention setting immediately purges expired rows.
	 */
	public function test_updating_retention_purges_expired_logs() {
		$this->insert_old_log( 40 );

		update_option( ARC_Settings::OPTION_RETENTION, 30 );

		$this->assertSame( 0, ARC_DB::count_redirect_logs() );
	}

	/**
	 * A later change of an existing retention setting also purges immediately.
	 */
	public function test_changing_an_existing_retention_purges_expired_logs() {
		update_option( ARC_Settings::OPTION_RETENTION, 90 );

		$this->insert_old_log( 40 );

		update_option( ARC_Settings::OPTION_RETENTION, 30 );

		$this->assertSame( 0, ARC_DB::count_redirect_logs() );
	}

	/**
	 * A retention of zero keeps the logs and skips the purge.
	 */
	public function test_zero_retention_keeps_logs() {
		$this->insert_old_log( 400 );

		update_option( ARC_Settings::OPTION_RETENTION, 0 );

		$this->assertSame( 1, ARC_DB::count_redirect_logs() );
	}

	/**
	 * The cron callback runs the same purge as the settings change.
	 */
	public function test_run_maintenance_purges_expired_logs() {
		$this->insert_old_log( 100 );
		update_option( ARC_Settings::OPTION_RETENTION, 90 );

		ARC_Settings::run_maintenance();

		$this->assertSame( 0, ARC_DB::count_redirect_logs() );
	}
}
