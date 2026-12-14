<?php
/**
 * Tests for the plugin lifecycle.
 *
 * @package AutoRedirectCleaner
 */

/**
 * Covers activation, deactivation, uninstall and the version helper.
 */
class ARC_Plugin_Test extends WP_UnitTestCase {

	/**
	 * Drops both the temporary test table and the permanent one.
	 *
	 * The WordPress test suite rewrites CREATE/DROP TABLE to temporary tables,
	 * which leave a real table with the same name visible underneath.
	 */
	private function drop_real_log_table() {
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );

		ARC_DB::drop_log_table();
		ARC_DB::drop_log_table();

		add_filter( 'query', array( $this, '_drop_temporary_tables' ) );
	}

	/**
	 * Resets the plugin state before each test.
	 */
	public function setUp(): void {
		parent::setUp();

		ARC_DB::init();
		$this->drop_real_log_table();

		delete_option( 'arc_db_version' );
		delete_option( 'arc_db_needs_path_backfill' );
		delete_option( 'arc_db_backfill_cursor' );
		delete_transient( 'arc_db_backfill_lock' );
		delete_option( ARC_Settings::OPTION_RETENTION );
		delete_option( ARC_Settings::OPTION_LOG_BOTS );
		ARC_Settings::clear_maintenance();
	}

	/**
	 * Restores a clean state after each test.
	 */
	public function tearDown(): void {
		ARC_DB::drop_log_table();

		delete_option( 'arc_db_version' );
		delete_option( 'arc_db_needs_path_backfill' );
		delete_option( 'arc_db_backfill_cursor' );
		delete_transient( 'arc_db_backfill_lock' );
		delete_option( ARC_Settings::OPTION_RETENTION );
		delete_option( ARC_Settings::OPTION_LOG_BOTS );
		ARC_Settings::clear_maintenance();

		parent::tearDown();
	}

	/**
	 * The version is read from the plugin header.
	 */
	public function test_plugin_version_comes_from_the_header() {
		$version = arc_get_plugin_version();

		$this->assertNotSame( '0.0.0', $version );
		$this->assertMatchesRegularExpression( '/^\d+\.\d+(\.\d+)?/', $version );
	}

	/**
	 * Activating the plugin creates the table, stores the schema version and schedules the job.
	 */
	public function test_activation_sets_up_the_site() {
		global $wpdb;

		arc_activate( false );

		$found = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $wpdb->prefix . ARC_REDIRECT_LOG_TABLE ) ) );

		$this->assertSame( $wpdb->prefix . ARC_REDIRECT_LOG_TABLE, $found );
		$this->assertSame( ARC_DB_VERSION, (string) get_option( 'arc_db_version' ) );
		$this->assertNotFalse( wp_next_scheduled( ARC_Settings::CRON_HOOK ) );
	}

	/**
	 * Deactivation removes the scheduled maintenance job.
	 */
	public function test_deactivation_clears_the_scheduled_job() {
		ARC_Settings::schedule_maintenance();

		arc_deactivate( false );

		$this->assertFalse( wp_next_scheduled( ARC_Settings::CRON_HOOK ) );
	}

	/**
	 * Uninstall drops the table and removes every plugin option.
	 */
	public function test_uninstall_removes_data_and_options() {
		global $wpdb;

		arc_setup_current_site();
		update_option( ARC_Settings::OPTION_RETENTION, 30 );
		update_option( ARC_Settings::OPTION_LOG_BOTS, 0 );

		arc_uninstall();

		$found = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $wpdb->prefix . ARC_REDIRECT_LOG_TABLE ) ) );

		$this->assertNull( $found );
		$this->assertFalse( get_option( 'arc_db_version' ) );
		$this->assertFalse( get_option( ARC_Settings::OPTION_RETENTION ) );
		$this->assertFalse( get_option( ARC_Settings::OPTION_LOG_BOTS ) );
		$this->assertFalse( wp_next_scheduled( ARC_Settings::CRON_HOOK ) );
	}

	/**
	 * The setup helper is idempotent.
	 */
	public function test_setup_current_site_is_idempotent() {
		global $wpdb;

		arc_setup_current_site();
		arc_setup_current_site();

		$found = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $wpdb->prefix . ARC_REDIRECT_LOG_TABLE ) ) );

		$this->assertSame( $wpdb->prefix . ARC_REDIRECT_LOG_TABLE, $found );
		$this->assertSame( ARC_DB_VERSION, (string) get_option( 'arc_db_version' ) );
	}
}
