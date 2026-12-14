<?php
/**
 * Tests for the database layer.
 *
 * @package AutoRedirectCleaner
 */

/**
 * Covers the log table schema and the database helpers.
 */
class ARC_DB_Test extends WP_UnitTestCase {

	/**
	 * Table name used by the plugin in the test database.
	 *
	 * @return string
	 */
	private function table() {
		global $wpdb;

		return $wpdb->prefix . ARC_REDIRECT_LOG_TABLE;
	}

	/**
	 * Creates a clean table before each test.
	 */
	public function setUp(): void {
		parent::setUp();

		ARC_DB::init();
		ARC_DB::drop_log_table();

		delete_option( 'arc_db_version' );
		delete_option( 'arc_db_needs_path_backfill' );
		delete_option( 'arc_db_backfill_cursor' );
		delete_transient( 'arc_db_backfill_lock' );

		ARC_DB::create_log_table();
	}

	/**
	 * Removes the custom table after each test.
	 */
	public function tearDown(): void {
		ARC_DB::drop_log_table();

		delete_option( 'arc_db_version' );
		delete_option( 'arc_db_needs_path_backfill' );
		delete_option( 'arc_db_backfill_cursor' );
		delete_transient( 'arc_db_backfill_lock' );

		parent::tearDown();
	}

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
	 * Inserts a log row with an explicit access time.
	 *
	 * @param string $old_url     Requested URL.
	 * @param string $access_time UTC date in MySQL format.
	 * @param string $user_agent  User agent.
	 * @return int Inserted row ID.
	 */
	private function insert_raw_log( $old_url, $access_time, $user_agent = '' ) {
		global $wpdb;

		$wpdb->insert(
			$this->table(),
			array(
				'path'        => ARC_DB::normalize_path( $old_url ),
				'old_url'     => $old_url,
				'new_url'     => 'https://example.com/new/',
				'status_code' => 301,
				'access_time' => $access_time,
				'user_agent'  => $user_agent,
				'referrer'    => '',
			),
			array( '%s', '%s', '%s', '%d', '%s', '%s', '%s' )
		);

		return (int) $wpdb->insert_id;
	}

	/**
	 * Normalizes URLs and paths to a leading and trailing slash.
	 */
	public function test_normalize_path() {
		$cases = array(
			'https://example.com/foo/bar?x=1' => '/foo/bar/',
			'https://example.com/'            => '/',
			'https://example.com'             => '/',
			'https://example.com?x=1'         => '/',
			'/foo'                            => '/foo/',
			'foo'                             => '/foo/',
			'a/b/'                            => '/a/b/',
			''                                => '/',
			'?x=1'                            => '/',
			'#fragment'                       => '/',
			'//example.com/scheme-relative'   => '/scheme-relative/',
		);

		foreach ( $cases as $input => $expected ) {
			$this->assertSame( $expected, ARC_DB::normalize_path( $input ), 'Input: ' . $input );
		}
	}

	/**
	 * The table is created with the expected columns and indexes.
	 */
	public function test_create_log_table_has_path_and_access_time_indexes() {
		global $wpdb;

		$indexes = $wpdb->get_results( 'SHOW INDEX FROM ' . $this->table() ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		$names   = array();

		foreach ( $indexes as $index ) {
			$names[] = (string) $index->Key_name; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- MySQL column name.
		}

		$this->assertContains( 'path', $names );
		$this->assertContains( 'access_time', $names );
	}

	/**
	 * Inserting a log entry fills the normalized path and truncates long values.
	 */
	public function test_insert_log_entry_normalizes_and_truncates() {
		$long_url    = 'https://example.com/' . str_repeat( 'a', 3000 ) . '?query=1';
		$long_target = 'https://example.com/' . str_repeat( 'b', 3000 );
		$long_agent  = str_repeat( 'c', 300 );

		$log_id = ARC_DB::insert_log_entry( $long_url, $long_target, 301, $long_agent, 'https://referrer.example/' );

		$this->assertIsInt( $log_id );
		$this->assertGreaterThan( 0, $log_id );

		$row = ARC_DB::get_redirect_logs( array( 'limit' => 1 ) );
		$row = $row[0];

		$this->assertLessThanOrEqual( 255, strlen( $row->path ) );
		$this->assertLessThanOrEqual( 2048, strlen( $row->old_url ) );
		$this->assertLessThanOrEqual( 2048, strlen( $row->new_url ) );
		$this->assertLessThanOrEqual( 255, strlen( $row->user_agent ) );
		$this->assertSame( 301, (int) $row->status_code );
		$this->assertStringStartsWith( '/aaa', $row->path );
	}

	/**
	 * The stored timestamps are in UTC, not in the site timezone.
	 */
	public function test_insert_log_entry_uses_utc() {
		update_option( 'timezone_string', 'Europe/Rome' );

		ARC_DB::insert_log_entry( 'https://example.com/utc/', 'https://example.com/new/', 302 );

		$row = ARC_DB::get_redirect_logs( array( 'limit' => 1 ) );
		$row = $row[0];

		$stored = strtotime( $row->access_time . ' UTC' );
		$now    = time();

		$this->assertLessThanOrEqual( 5, abs( $now - $stored ) );

		update_option( 'timezone_string', '' );
	}

	/**
	 * Logs can be paginated and searched.
	 */
	public function test_get_redirect_logs_pagination_and_search() {
		$this->insert_raw_log( 'https://example.com/alpha/', '2026-01-01 10:00:00' );
		$this->insert_raw_log( 'https://example.com/beta/', '2026-01-02 10:00:00' );
		$this->insert_raw_log( 'https://example.com/gamma/', '2026-01-03 10:00:00' );

		$page = ARC_DB::get_redirect_logs(
			array(
				'limit'  => 2,
				'offset' => 0,
			)
		);

		$this->assertCount( 2, $page );
		$this->assertSame( 'https://example.com/gamma/', $page[0]->old_url );

		$search = ARC_DB::get_redirect_logs(
			array(
				'search' => 'beta',
			)
		);

		$this->assertCount( 1, $search );
		$this->assertSame( 'https://example.com/beta/', $search[0]->old_url );
		$this->assertSame( 1, ARC_DB::count_redirect_logs( array( 'search' => 'beta' ) ) );
	}

	/**
	 * Batches are returned by ascending ID and support search.
	 */
	public function test_get_logs_batch() {
		$first  = $this->insert_raw_log( 'https://example.com/one/', '2026-01-01 10:00:00' );
		$second = $this->insert_raw_log( 'https://example.com/two/', '2026-01-02 10:00:00' );

		$batch = ARC_DB::get_logs_batch( 0, 1 );
		$this->assertCount( 1, $batch );
		$this->assertSame( $first, (int) $batch[0]->id );

		$batch = ARC_DB::get_logs_batch( $first, 10 );
		$this->assertCount( 1, $batch );
		$this->assertSame( $second, (int) $batch[0]->id );

		$batch = ARC_DB::get_logs_batch( 0, 10, 'two' );
		$this->assertCount( 1, $batch );
		$this->assertSame( 'https://example.com/two/', $batch[0]->old_url );
	}

	/**
	 * The last access map is grouped by normalized path.
	 */
	public function test_get_last_access_map() {
		$this->insert_raw_log( 'https://example.com/repeated/', '2026-01-01 10:00:00' );
		$this->insert_raw_log( 'https://example.com/repeated/?page=2', '2026-01-03 10:00:00' );
		$this->insert_raw_log( 'https://example.com/other/', '2026-01-02 10:00:00' );

		$map = ARC_DB::get_last_access_map();

		$this->assertSame( '2026-01-03 10:00:00', $map['/repeated/'] );
		$this->assertSame( '2026-01-02 10:00:00', $map['/other/'] );
		$this->assertArrayNotHasKey( 'https://example.com/repeated/', $map );
	}

	/**
	 * Path statistics are grouped and ordered by access count.
	 */
	public function test_get_path_stats() {
		foreach ( array( 1, 2, 3 ) as $index ) {
			$this->insert_raw_log( 'https://example.com/popular/', gmdate( 'Y-m-d H:i:s', time() - $index ) );
		}

		$this->insert_raw_log( 'https://example.com/rare/', gmdate( 'Y-m-d H:i:s', time() - 10 ) );

		$stats = ARC_DB::get_path_stats( 5, 30, 'DESC' );

		$this->assertSame( '/popular/', $stats[0]->path );
		$this->assertSame( 3, (int) $stats[0]->access_count );
		$this->assertSame( '/rare/', $stats[1]->path );
	}

	/**
	 * Retention purges only the rows older than the window.
	 */
	public function test_purge_older_than() {
		$old_id    = $this->insert_raw_log( 'https://example.com/old/', gmdate( 'Y-m-d H:i:s', time() - ( 40 * DAY_IN_SECONDS ) ) );
		$recent_id = $this->insert_raw_log( 'https://example.com/recent/', gmdate( 'Y-m-d H:i:s', time() - ( 10 * DAY_IN_SECONDS ) ) );

		$deleted = ARC_DB::purge_older_than( 30 );

		$this->assertSame( 1, $deleted );
		$this->assertSame( 0, (int) ARC_DB::delete_log_entry( $old_id ) );
		$this->assertSame( 1, (int) ARC_DB::delete_log_entry( $recent_id ) );
	}

	/**
	 * A retention of zero keeps every row.
	 */
	public function test_purge_older_than_zero_keeps_everything() {
		$this->insert_raw_log( 'https://example.com/ancient/', '2000-01-01 00:00:00' );

		$this->assertSame( 0, ARC_DB::purge_older_than( 0 ) );
		$this->assertSame( 1, ARC_DB::count_redirect_logs() );
	}

	/**
	 * Entries can be deleted by ID, individually or in bulk.
	 */
	public function test_delete_log_entry_and_delete_many() {
		$first  = $this->insert_raw_log( 'https://example.com/one/', '2026-01-01 10:00:00' );
		$second = $this->insert_raw_log( 'https://example.com/two/', '2026-01-02 10:00:00' );
		$third  = $this->insert_raw_log( 'https://example.com/three/', '2026-01-03 10:00:00' );

		$this->assertSame( 1, (int) ARC_DB::delete_log_entry( $first ) );
		$this->assertSame( 2, ARC_DB::delete_many( array( $second, $third, 0, 'invalid' ) ) );
		$this->assertSame( 0, ARC_DB::delete_many( array() ) );
		$this->assertSame( 0, ARC_DB::count_redirect_logs() );
	}

	/**
	 * The backfill fills the path column of legacy rows and clears its options.
	 */
	public function test_backfill_paths_completes_and_clears_options() {
		global $wpdb;

		$wpdb->insert(
			$this->table(),
			array(
				'path'        => '',
				'old_url'     => 'https://example.com/legacy/path/?x=1',
				'new_url'     => 'https://example.com/new/',
				'status_code' => 301,
				'access_time' => '2026-01-01 10:00:00',
				'user_agent'  => '',
				'referrer'    => '',
			),
			array( '%s', '%s', '%s', '%d', '%s', '%s', '%s' )
		);

		update_option( 'arc_db_needs_path_backfill', 1 );
		update_option( 'arc_db_backfill_cursor', 0 );

		$this->assertTrue( ARC_DB::needs_backfill() );
		$this->assertTrue( ARC_DB::backfill_paths() );
		$this->assertFalse( ARC_DB::needs_backfill() );

		$paths = $wpdb->get_col( 'SELECT path FROM ' . $this->table() ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		$this->assertSame( array( '/legacy/path/' ), $paths );
	}

	/**
	 * The backfill does not run while another request holds the lock.
	 */
	public function test_backfill_paths_respects_lock() {
		update_option( 'arc_db_needs_path_backfill', 1 );
		set_transient( 'arc_db_backfill_lock', 1, MINUTE_IN_SECONDS );

		$this->assertFalse( ARC_DB::backfill_paths() );
		$this->assertTrue( ARC_DB::needs_backfill() );

		delete_transient( 'arc_db_backfill_lock' );

		$this->assertTrue( ARC_DB::backfill_paths() );
	}

	/**
	 * Upgrading from version 1 creates the table, backfills and stores version 2.
	 */
	public function test_maybe_upgrade_from_version_one() {
		global $wpdb;

		update_option( 'arc_db_version', '1' );

		$wpdb->insert(
			$this->table(),
			array(
				'path'        => '',
				'old_url'     => 'https://example.com/upgrade/',
				'new_url'     => 'https://example.com/new/',
				'status_code' => 301,
				'access_time' => '2026-01-01 10:00:00',
				'user_agent'  => '',
				'referrer'    => '',
			),
			array( '%s', '%s', '%s', '%d', '%s', '%s', '%s' )
		);

		ARC_DB::maybe_upgrade();

		$this->assertSame( ARC_DB_VERSION, (string) get_option( 'arc_db_version' ) );
		$this->assertFalse( ARC_DB::needs_backfill() );
		$this->assertSame( '/upgrade/', (string) $wpdb->get_var( 'SELECT path FROM ' . $this->table() . ' LIMIT 1' ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
	}

	/**
	 * The self-heal routine recreates a missing table.
	 */
	public function test_maybe_create_table_recreates_missing_table() {
		global $wpdb;

		$this->drop_real_log_table();
		delete_option( 'arc_db_version' );

		ARC_DB::maybe_create_table();

		$found = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $this->table() ) ) );

		$this->assertSame( $this->table(), $found );
		$this->assertSame( ARC_DB_VERSION, (string) get_option( 'arc_db_version' ) );
	}
}
