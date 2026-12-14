<?php
/**
 * Tests for the redirect analyzer.
 *
 * @package AutoRedirectCleaner
 */

/**
 * Covers the Rank Math table fallback, source matching and the analysis output.
 */
class ARC_Analyzer_Test extends WP_UnitTestCase {

	/**
	 * Analyzer under test.
	 *
	 * @var ARC_Analyzer
	 */
	private $analyzer;

	/**
	 * Rank Math redirections table name in the test database.
	 *
	 * @var string
	 */
	private $rank_math_table;

	/**
	 * Creates clean tables and an analyzer for each test.
	 */
	public function setUp(): void {
		parent::setUp();

		global $wpdb;

		ARC_DB::init();
		ARC_DB::drop_log_table();
		ARC_DB::create_log_table();

		$this->rank_math_table = $wpdb->prefix . 'rank_math_redirections';

		$this->drop_rank_math_table();
		$this->create_rank_math_table();

		update_option( 'timezone_string', '' );

		$this->analyzer = new ARC_Analyzer();
	}

	/**
	 * Removes the custom tables and the timezone override.
	 */
	public function tearDown(): void {
		ARC_DB::drop_log_table();
		$this->drop_rank_math_table();

		update_option( 'timezone_string', '' );

		parent::tearDown();
	}

	/**
	 * Creates a Rank Math redirections table with the columns the plugin reads.
	 */
	private function create_rank_math_table() {
		global $wpdb;

		$charset_collate = $wpdb->get_charset_collate();
		$table           = $this->rank_math_table;

		$wpdb->query(
			"CREATE TABLE {$table} (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				sources text NOT NULL,
				url_to text NOT NULL,
				header_code smallint(4) unsigned NOT NULL DEFAULT 301,
				hits bigint(20) unsigned NOT NULL DEFAULT 0,
				status varchar(10) NOT NULL DEFAULT 'active',
				created datetime NOT NULL,
				updated datetime NOT NULL,
				last_accessed datetime NOT NULL,
				PRIMARY KEY  (id)
			) {$charset_collate};"
		); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	/**
	 * Drops the fake Rank Math table.
	 */
	private function drop_rank_math_table() {
		global $wpdb;

		$wpdb->query( 'DROP TABLE IF EXISTS ' . $this->rank_math_table ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
	}

	/**
	 * Inserts a redirect in the fake Rank Math table.
	 *
	 * @param array  $sources     Sources list.
	 * @param string $url_to      Redirect target.
	 * @param int    $hits        Rank Math hit counter.
	 * @param string $status      Redirect status.
	 * @param int    $header_code HTTP status code.
	 * @return int Inserted row ID.
	 */
	private function insert_redirect( $sources, $url_to = 'https://example.com/target/', $hits = 0, $status = 'active', $header_code = 301 ) {
		global $wpdb;

		$wpdb->insert(
			$this->rank_math_table,
			array(
				'sources'       => maybe_serialize( $sources ),
				'url_to'        => $url_to,
				'header_code'   => $header_code,
				'hits'          => $hits,
				'status'        => $status,
				'created'       => '2026-01-01 00:00:00',
				'updated'       => '2026-01-01 00:00:00',
				'last_accessed' => '2026-01-01 00:00:00',
			),
			array( '%s', '%s', '%d', '%d', '%s', '%s', '%s', '%s' )
		);

		return (int) $wpdb->insert_id;
	}

	/**
	 * Inserts a log row with a controlled access time.
	 *
	 * @param string $old_url     Requested URL.
	 * @param string $access_time UTC date in MySQL format.
	 * @return int Inserted row ID.
	 */
	private function insert_log( $old_url, $access_time = '' ) {
		global $wpdb;

		if ( '' === $access_time ) {
			$access_time = current_time( 'mysql', true );
		}

		$wpdb->insert(
			$wpdb->prefix . ARC_REDIRECT_LOG_TABLE,
			array(
				'path'        => ARC_DB::normalize_path( $old_url ),
				'old_url'     => $old_url,
				'new_url'     => 'https://example.com/new/',
				'status_code' => 301,
				'access_time' => $access_time,
				'user_agent'  => '',
				'referrer'    => '',
			),
			array( '%s', '%s', '%s', '%d', '%s', '%s', '%s' )
		);

		return (int) $wpdb->insert_id;
	}

	/**
	 * Finds a normalized redirect by ID.
	 *
	 * @param array $redirects Redirect list.
	 * @param int   $id        Redirect ID.
	 * @return object|null
	 */
	private function find_by_id( $redirects, $id ) {
		foreach ( $redirects as $redirect ) {
			if ( (int) $redirect->id === (int) $id ) {
				return $redirect;
			}
		}

		return null;
	}

	/**
	 * Rank Math is not loaded in the test environment, so the fallback runs.
	 */
	public function test_rank_math_class_is_not_available() {
		$this->assertFalse( class_exists( '\RankMath\Redirections\DB' ) );
	}

	/**
	 * Sources are normalized and only exact sources produce paths.
	 */
	public function test_get_rank_math_redirects_normalizes_sources() {
		$id = $this->insert_redirect(
			array(
				array(
					'pattern'    => '/first/',
					'comparison' => 'exact',
					'ignore'     => '',
				),
				array(
					'pattern'    => '/second/',
					'comparison' => 'exact',
					'ignore'     => '',
				),
				array(
					'pattern'    => 'promo',
					'comparison' => 'contains',
					'ignore'     => '',
				),
				array(
					'pattern'    => '^legacy-',
					'comparison' => 'regex',
					'ignore'     => '',
				),
			),
			'https://example.com/target/',
			4,
			'active',
			302
		);

		$redirects = $this->analyzer->get_rank_math_redirects();

		$this->assertCount( 1, $redirects );

		$redirect = $redirects[0];

		$this->assertSame( $id, $redirect->id );
		$this->assertSame( 4, $redirect->hits );
		$this->assertSame( 302, $redirect->type );
		$this->assertSame( 'active', $redirect->status );
		$this->assertSame( home_url( '/first/' ), $redirect->url_from );
		$this->assertCount( 3, $redirect->urls_from );
		$this->assertSame( array( '/first/', '/second/' ), $redirect->paths_from );
	}

	/**
	 * Redirects in the trash are not returned.
	 */
	public function test_get_rank_math_redirects_excludes_trashed_rows() {
		$this->insert_redirect(
			array(
				array(
					'pattern'    => '/trashed/',
					'comparison' => 'exact',
					'ignore'     => '',
				),
			),
			'https://example.com/target/',
			0,
			'trashed'
		);

		$this->assertSame( array(), $this->analyzer->get_rank_math_redirects() );
	}

	/**
	 * The search is case-insensitive and checks sources and targets.
	 */
	public function test_get_rank_math_redirects_search() {
		$this->insert_redirect(
			array(
				array(
					'pattern'    => '/alpha/',
					'comparison' => 'exact',
					'ignore'     => '',
				),
			),
			'https://example.com/target-alpha/'
		);

		$this->insert_redirect(
			array(
				array(
					'pattern'    => 'promo-code',
					'comparison' => 'contains',
					'ignore'     => '',
				),
			),
			'https://example.com/target-beta/'
		);

		$by_source = $this->analyzer->get_rank_math_redirects( 'PROMO' );

		$this->assertCount( 1, $by_source );
		$this->assertSame( 'https://example.com/target-beta/', $by_source[0]->url_to );

		$by_target = $this->analyzer->get_rank_math_redirects( 'target-alpha' );

		$this->assertCount( 1, $by_target );
		$this->assertSame( home_url( '/alpha/' ), $by_target[0]->url_from );
	}

	/**
	 * Without the Rank Math table the analyzer returns no redirects.
	 */
	public function test_get_rank_math_redirects_without_table() {
		$this->drop_rank_math_table();

		$this->assertSame( array(), $this->analyzer->get_rank_math_redirects() );
	}

	/**
	 * The analysis combines hits, exact paths, wildcards and the homepage check.
	 */
	public function test_analyze_redirects() {
		$this->insert_log( 'https://example.com/used/' );
		$this->insert_log( 'https://example.com/summer-promo/' );
		$this->insert_log( 'https://example.com/legacy-page/' );

		foreach ( array( 1, 2, 3 ) as $index ) {
			$this->insert_log( 'https://example.com/popular/', gmdate( 'Y-m-d H:i:s', time() - $index ) );
		}

		$unused_id = $this->insert_redirect(
			array(
				array(
					'pattern'    => '/unused/',
					'comparison' => 'exact',
					'ignore'     => '',
				),
			)
		);

		$used_id = $this->insert_redirect(
			array(
				array(
					'pattern'    => '/used/',
					'comparison' => 'exact',
					'ignore'     => '',
				),
			)
		);

		$rank_math_hit_id = $this->insert_redirect(
			array(
				array(
					'pattern'    => '/rankmath-used/',
					'comparison' => 'exact',
					'ignore'     => '',
				),
			),
			'https://example.com/target/',
			3
		);

		$contains_id = $this->insert_redirect(
			array(
				array(
					'pattern'    => 'promo',
					'comparison' => 'contains',
					'ignore'     => '',
				),
			)
		);

		$regex_id = $this->insert_redirect(
			array(
				array(
					'pattern'    => '^legacy-',
					'comparison' => 'regex',
					'ignore'     => '',
				),
			)
		);

		$homepage_id = $this->insert_redirect(
			array(
				array(
					'pattern'    => '/home-redirect/',
					'comparison' => 'exact',
					'ignore'     => '',
				),
			),
			home_url( '/' ),
			1
		);

		$popular_id = $this->insert_redirect(
			array(
				array(
					'pattern'    => '/popular/',
					'comparison' => 'exact',
					'ignore'     => '',
				),
			)
		);

		$result = $this->analyzer->analyze_redirects();

		$unused_ids = wp_list_pluck( $result['unused_redirects'], 'id' );
		$home_ids   = wp_list_pluck( $result['homepage_redirects'], 'id' );
		$ranked     = $this->find_by_id( $result['rank_math_redirects'], $used_id );
		$rank_hit   = $this->find_by_id( $result['rank_math_redirects'], $rank_math_hit_id );
		$contains   = $this->find_by_id( $result['rank_math_redirects'], $contains_id );
		$regex      = $this->find_by_id( $result['rank_math_redirects'], $regex_id );
		$popular    = $this->find_by_id( $result['rank_math_redirects'], $popular_id );

		$this->assertSame( array( $unused_id ), array_map( 'intval', $unused_ids ) );
		$this->assertContains( $homepage_id, array_map( 'intval', $home_ids ) );
		$this->assertContains( '/used/', $ranked->matched_paths );
		$this->assertNotSame( '', $ranked->last_access_plugin );
		$this->assertNotContains( $rank_math_hit_id, array_map( 'intval', $unused_ids ) );
		$this->assertContains( '/summer-promo/', $contains->matched_paths );
		$this->assertContains( '/legacy-page/', $regex->matched_paths );
		$this->assertContains( '/popular/', $popular->matched_paths );
		$this->assertNotSame( '', $result['last_access_times']['/used/'] );
		$this->assertSame( '/popular/', $result['most_accessed_redirects'][0]->old_url );
		$this->assertSame( 3, $result['most_accessed_redirects'][0]->access_count );
	}

	/**
	 * The analysis uses the whole log, not only recent entries.
	 */
	public function test_analyze_redirects_uses_the_whole_log() {
		$this->insert_log( 'https://example.com/very-old/', gmdate( 'Y-m-d H:i:s', time() - ( 3 * YEAR_IN_SECONDS ) ) );

		$id = $this->insert_redirect(
			array(
				array(
					'pattern'    => '/very-old/',
					'comparison' => 'exact',
					'ignore'     => '',
				),
			)
		);

		$result   = $this->analyzer->analyze_redirects();
		$redirect = $this->find_by_id( $result['rank_math_redirects'], $id );

		$this->assertContains( '/very-old/', $redirect->matched_paths );
		$this->assertNotContains( $id, wp_list_pluck( $result['unused_redirects'], 'id' ) );
	}

	/**
	 * UTC dates are converted to the site timezone.
	 */
	public function test_utc_to_local() {
		update_option( 'timezone_string', 'Europe/Rome' );

		$this->assertSame( '2026-01-15 13:00:00', ARC_Analyzer::utc_to_local( '2026-01-15 12:00:00', 'Y-m-d H:i:s' ) );
		$this->assertSame( '2026-07-15 14:00:00', ARC_Analyzer::utc_to_local( '2026-07-15 12:00:00', 'Y-m-d H:i:s' ) );
		$this->assertSame( '', ARC_Analyzer::utc_to_local( '' ) );
	}

	/**
	 * The analyzer delegates path normalization to the database layer.
	 */
	public function test_normalize_path_delegates_to_the_database_layer() {
		$this->assertSame( ARC_DB::normalize_path( 'https://example.com/path/?x=1' ), ARC_Analyzer::normalize_path( 'https://example.com/path/?x=1' ) );
	}
}
