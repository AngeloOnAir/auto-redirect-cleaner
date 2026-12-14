<?php
/**
 * Database access layer for the redirect log.
 *
 * @package AutoRedirectCleaner
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly.
}

// This class is the plugin's database layer: every query targets the custom
// log table and must always return fresh data, so object caching does not apply.
// phpcs:disable WordPress.DB.DirectDatabaseQuery

/**
 * Handles the redirect log table schema and data access.
 */
class ARC_DB {

	/**
	 * Fully qualified table name for the current site.
	 *
	 * @var string
	 */
	private static $table_name = '';

	/**
	 * Initializes the table name for the current site.
	 */
	public static function init() {
		global $wpdb;
		self::$table_name = $wpdb->prefix . ARC_REDIRECT_LOG_TABLE;
	}

	/**
	 * Returns the table name, initializing it on demand.
	 *
	 * @return string
	 */
	private static function table() {
		if ( '' === self::$table_name ) {
			self::init();
		}

		return self::$table_name;
	}

	/**
	 * Creates or updates the database table for redirect logs.
	 */
	public static function create_log_table() {
		global $wpdb;

		$table           = self::table();
		$charset_collate = $wpdb->get_charset_collate();

		$sql = "CREATE TABLE {$table} (
			id bigint(20) NOT NULL AUTO_INCREMENT,
			path varchar(255) NOT NULL DEFAULT '',
			old_url varchar(2048) NOT NULL,
			new_url varchar(2048) NOT NULL,
			status_code int(11) NOT NULL,
			access_time datetime NOT NULL,
			user_agent varchar(255) NOT NULL DEFAULT '',
			referrer varchar(2048) NOT NULL DEFAULT '',
			PRIMARY KEY  (id),
			KEY path (path(191)),
			KEY access_time (access_time)
		) {$charset_collate};";

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		dbDelta( $sql );
	}

	/**
	 * Drops the database table for redirect logs.
	 */
	public static function drop_log_table() {
		global $wpdb;

		$table = self::table();
		$wpdb->query( "DROP TABLE IF EXISTS {$table}" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	/**
	 * Recreates the log table when it is missing (for example after a manual drop).
	 *
	 * Runs on admin requests only, to keep front-end requests free of schema checks.
	 */
	public static function maybe_create_table() {
		global $wpdb;

		$table = self::table();
		$found = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery

		if ( null === $found ) {
			self::create_log_table();
			update_option( 'arc_db_version', ARC_DB_VERSION );
		}

		if ( self::needs_backfill() ) {
			self::schedule_backfill();
		}
	}

	/**
	 * Runs the schema upgrade routine when the stored version is outdated.
	 */
	public static function maybe_upgrade() {
		$stored = (string) get_option( 'arc_db_version', '0' );

		if ( version_compare( $stored, ARC_DB_VERSION, '>=' ) ) {
			if ( self::needs_backfill() ) {
				self::schedule_backfill();
			}

			return;
		}

		self::create_log_table();

		if ( version_compare( $stored, '2', '<' ) ) {
			self::start_path_backfill();
		}

		update_option( 'arc_db_version', ARC_DB_VERSION );
	}

	/**
	 * Inserts a new redirect log entry.
	 *
	 * @param string $old_url     The URL that was requested.
	 * @param string $new_url     The URL the request was redirected to.
	 * @param int    $status_code The HTTP status code of the redirect.
	 * @param string $user_agent  The user agent of the client.
	 * @param string $referrer    The referrer URL.
	 * @return int|false The inserted row ID on success, false on failure.
	 */
	public static function insert_log_entry( $old_url, $new_url, $status_code, $user_agent = '', $referrer = '' ) {
		global $wpdb;

		$old_url = self::truncate( (string) $old_url, 2048 );
		$path    = self::truncate( self::normalize_path( $old_url ), 255 );

		$result = $wpdb->insert(
			self::table(),
			array(
				'path'        => $path,
				'old_url'     => $old_url,
				'new_url'     => self::truncate( (string) $new_url, 2048 ),
				'status_code' => (int) $status_code,
				'access_time' => current_time( 'mysql', true ),
				'user_agent'  => self::truncate( (string) $user_agent, 255 ),
				'referrer'    => self::truncate( (string) $referrer, 2048 ),
			),
			array(
				'%s', // path.
				'%s', // old_url.
				'%s', // new_url.
				'%d', // status_code.
				'%s', // access_time.
				'%s', // user_agent.
				'%s', // referrer.
			)
		);

		if ( false === $result && defined( 'WP_DEBUG' ) && WP_DEBUG ) {
			error_log( 'ARC_DB Error: failed to insert redirect log entry. WPDB error: ' . $wpdb->last_error ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
			error_log( 'ARC_DB Data: old_url=' . $old_url . ', new_url=' . $new_url . ', status_code=' . $status_code ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
		}

		return $result;
	}

	/**
	 * Retrieves redirect logs from the database with pagination and optional search.
	 *
	 * @param array $args Query arguments.
	 * @return array List of redirect log objects.
	 */
	public static function get_redirect_logs( $args = array() ) {
		global $wpdb;

		$defaults = array(
			'limit'    => 10,
			'offset'   => 0,
			'order_by' => 'access_time',
			'order'    => 'DESC',
			'search'   => '',
		);
		$args     = wp_parse_args( $args, $defaults );

		$order_by = self::sanitize_order_by( $args['order_by'] );
		$order    = ( 'ASC' === strtoupper( (string) $args['order'] ) ) ? 'ASC' : 'DESC';
		$table    = self::table();
		$limit    = absint( $args['limit'] );
		$offset   = absint( $args['offset'] );

		if ( ! empty( $args['search'] ) ) {
			$like = '%' . $wpdb->esc_like( (string) $args['search'] ) . '%';
			$sql  = $wpdb->prepare(
				"SELECT * FROM {$table} WHERE (old_url LIKE %s OR new_url LIKE %s) ORDER BY {$order_by} {$order} LIMIT %d OFFSET %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$like,
				$like,
				$limit,
				$offset
			);
		} else {
			$sql = $wpdb->prepare(
				"SELECT * FROM {$table} ORDER BY {$order_by} {$order} LIMIT %d OFFSET %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$limit,
				$offset
			);
		}

		return $wpdb->get_results( $sql ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
	}

	/**
	 * Retrieves a batch of logs by ascending ID, for streaming exports.
	 *
	 * @param int    $after_id Last processed log ID.
	 * @param int    $limit    Maximum number of rows to return.
	 * @param string $search   Optional search term.
	 * @return array List of redirect log objects.
	 */
	public static function get_logs_batch( $after_id = 0, $limit = 500, $search = '' ) {
		global $wpdb;

		$table     = self::table();
		$after_id  = absint( $after_id );
		$limit     = max( 1, absint( $limit ) );
		$sql       = "SELECT * FROM {$table} WHERE id > %d"; // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$arguments = array( $after_id );

		if ( '' !== (string) $search ) {
			$like        = '%' . $wpdb->esc_like( (string) $search ) . '%';
			$sql        .= ' AND (old_url LIKE %s OR new_url LIKE %s)';
			$arguments[] = $like;
			$arguments[] = $like;
		}

		$sql        .= ' ORDER BY id ASC LIMIT %d';
		$arguments[] = $limit;

		return $wpdb->get_results( $wpdb->prepare( $sql, $arguments ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
	}

	/**
	 * Counts total redirect logs with optional search.
	 *
	 * @param array $args Query arguments.
	 * @return int Total number of logs.
	 */
	public static function count_redirect_logs( $args = array() ) {
		global $wpdb;

		$args  = wp_parse_args( $args, array( 'search' => '' ) );
		$table = self::table();

		if ( ! empty( $args['search'] ) ) {
			$like = '%' . $wpdb->esc_like( (string) $args['search'] ) . '%';
			return (int) $wpdb->get_var(
				$wpdb->prepare(
					"SELECT COUNT(id) FROM {$table} WHERE (old_url LIKE %s OR new_url LIKE %s)", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
					$like,
					$like
				)
			);
		}

		return (int) $wpdb->get_var( "SELECT COUNT(id) FROM {$table}" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	/**
	 * Deletes a specific redirect log entry by ID.
	 *
	 * @param int $log_id The ID of the log entry to delete.
	 * @return int|false Number of rows deleted, or false on failure.
	 */
	public static function delete_log_entry( $log_id ) {
		global $wpdb;

		return $wpdb->delete(
			self::table(),
			array( 'id' => absint( $log_id ) ),
			array( '%d' )
		);
	}

	/**
	 * Deletes multiple log entries by ID.
	 *
	 * @param array $log_ids Log entry IDs.
	 * @return int Number of deleted rows.
	 */
	public static function delete_many( $log_ids ) {
		global $wpdb;

		$log_ids = array_values( array_filter( array_map( 'absint', (array) $log_ids ) ) );

		if ( empty( $log_ids ) ) {
			return 0;
		}

		$table        = self::table();
		$placeholders = implode( ',', array_fill( 0, count( $log_ids ), '%d' ) );

		$result = $wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE id IN ({$placeholders})", $log_ids ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare

		return false === $result ? 0 : (int) $result;
	}

	/**
	 * Retrieves the most accessed redirects within a given timeframe.
	 *
	 * @param int $limit The number of redirects to retrieve.
	 * @param int $days  The number of days to look back.
	 * @return array List of objects with old_url and access_count.
	 */
	public static function get_most_accessed_redirects( $limit = 5, $days = 30 ) {
		global $wpdb;

		$table = self::table();

		return $wpdb->get_results(
			$wpdb->prepare(
				"SELECT old_url, COUNT(id) as access_count FROM {$table} WHERE access_time >= DATE_SUB( UTC_TIMESTAMP(), INTERVAL %d DAY ) GROUP BY old_url ORDER BY access_count DESC LIMIT %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				absint( $days ),
				absint( $limit )
			)
		);
	}

	/**
	 * Retrieves the least accessed redirects within a given timeframe.
	 *
	 * @param int $limit The number of redirects to retrieve.
	 * @param int $days  The number of days to look back.
	 * @return array List of objects with old_url and access_count.
	 */
	public static function get_least_accessed_redirects( $limit = 5, $days = 30 ) {
		global $wpdb;

		$table = self::table();

		return $wpdb->get_results(
			$wpdb->prepare(
				"SELECT old_url, COUNT(id) as access_count FROM {$table} WHERE access_time >= DATE_SUB( UTC_TIMESTAMP(), INTERVAL %d DAY ) GROUP BY old_url HAVING access_count > 0 ORDER BY access_count ASC LIMIT %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				absint( $days ),
				absint( $limit )
			)
		);
	}

	/**
	 * Returns the last access time for every logged path.
	 *
	 * @param int $days Optional look-back window in days. 0 means no limit.
	 * @return array Map of path => last access time (UTC, MySQL format).
	 */
	public static function get_last_access_map( $days = 0 ) {
		global $wpdb;

		$table = self::table();
		$days  = absint( $days );

		if ( $days > 0 ) {
			$sql = $wpdb->prepare(
				"SELECT path, MAX(access_time) AS last_access FROM {$table} WHERE access_time >= DATE_SUB( UTC_TIMESTAMP(), INTERVAL %d DAY ) GROUP BY path", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$days
			);
		} else {
			$sql = "SELECT path, MAX(access_time) AS last_access FROM {$table} GROUP BY path"; // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		}

		$rows = $wpdb->get_results( $sql ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		$map  = array();

		foreach ( $rows as $row ) {
			$map[ (string) $row->path ] = (string) $row->last_access;
		}

		return $map;
	}

	/**
	 * Returns access counts grouped by normalized path.
	 *
	 * @param int    $limit The number of paths to retrieve.
	 * @param int    $days  The number of days to look back.
	 * @param string $order Sort direction: ASC or DESC.
	 * @return array List of objects with path and access_count.
	 */
	public static function get_path_stats( $limit = 5, $days = 30, $order = 'DESC' ) {
		global $wpdb;

		$table = self::table();
		$order = ( 'ASC' === strtoupper( (string) $order ) ) ? 'ASC' : 'DESC';

		return $wpdb->get_results(
			$wpdb->prepare(
				"SELECT path, COUNT(id) AS access_count FROM {$table} WHERE access_time >= DATE_SUB( UTC_TIMESTAMP(), INTERVAL %d DAY ) GROUP BY path ORDER BY access_count {$order} LIMIT %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				absint( $days ),
				absint( $limit )
			)
		);
	}

	/**
	 * Deletes log entries older than the given number of days.
	 *
	 * @param int $days Retention window in days. 0 disables the purge.
	 * @return int Number of deleted rows.
	 */
	public static function purge_older_than( $days ) {
		global $wpdb;

		$days = absint( $days );

		if ( 0 === $days ) {
			return 0;
		}

		$table  = self::table();
		$result = $wpdb->query(
			$wpdb->prepare(
				"DELETE FROM {$table} WHERE access_time < DATE_SUB( UTC_TIMESTAMP(), INTERVAL %d DAY )", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$days
			)
		);

		return false === $result ? 0 : (int) $result;
	}

	/**
	 * Normalizes a URL to its path, keeping a leading and trailing slash.
	 *
	 * @param string $url URL or path to normalize.
	 * @return string
	 */
	public static function normalize_path( $url ) {
		$url  = (string) $url;
		$path = wp_parse_url( $url, PHP_URL_PATH );

		if ( ! is_string( $path ) || '' === $path ) {
			// URLs without a path (for example "https://example.com?x=1")
			// point to the site root, not to the raw input string.
			$is_absolute = false !== strpos( $url, '://' );
			$is_query    = 0 === strpos( $url, '?' );
			$is_fragment = 0 === strpos( $url, '#' );

			$path = ( $is_absolute || $is_query || $is_fragment ) ? '/' : $url;
		}

		return trailingslashit( '/' . ltrim( $path, '/' ) );
	}

	/**
	 * Checks whether the path backfill is still pending.
	 *
	 * @return bool
	 */
	public static function needs_backfill() {
		return (bool) get_option( 'arc_db_needs_path_backfill', false );
	}

	/**
	 * Starts the path backfill when legacy rows need it.
	 */
	private static function start_path_backfill() {
		global $wpdb;

		$table = self::table();
		$found = $wpdb->get_var( "SELECT id FROM {$table} WHERE path = '' LIMIT 1" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		if ( null === $found ) {
			return;
		}

		update_option( 'arc_db_needs_path_backfill', 1 );
		update_option( 'arc_db_backfill_cursor', 0 );

		self::backfill_paths();
	}

	/**
	 * Backfills the normalized path for legacy rows, in small time-boxed batches.
	 *
	 * @return bool True when the backfill is complete.
	 */
	public static function backfill_paths() {
		global $wpdb;

		if ( ! self::needs_backfill() ) {
			return true;
		}

		if ( get_transient( 'arc_db_backfill_lock' ) ) {
			return false;
		}

		set_transient( 'arc_db_backfill_lock', 1, 5 * MINUTE_IN_SECONDS );

		$table      = self::table();
		$cursor     = (int) get_option( 'arc_db_backfill_cursor', 0 );
		$batch_size = 250;
		$started    = microtime( true );

		while ( ( microtime( true ) - $started ) < 3 ) {
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT id, old_url FROM {$table} WHERE id > %d AND path = '' ORDER BY id ASC LIMIT %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
					$cursor,
					$batch_size
				)
			);

			if ( empty( $rows ) ) {
				self::finish_backfill();
				return true;
			}

			foreach ( $rows as $row ) {
				$wpdb->update(
					$table,
					array( 'path' => self::truncate( self::normalize_path( $row->old_url ), 255 ) ),
					array( 'id' => (int) $row->id ),
					array( '%s' ),
					array( '%d' )
				);
				$cursor = (int) $row->id;
			}

			update_option( 'arc_db_backfill_cursor', $cursor );

			if ( count( $rows ) < $batch_size ) {
				self::finish_backfill();
				return true;
			}
		}

		delete_transient( 'arc_db_backfill_lock' );
		self::schedule_backfill();

		return false;
	}

	/**
	 * Cron callback for continuing the path backfill.
	 */
	public static function run_backfill() {
		self::backfill_paths();
	}

	/**
	 * Marks the path backfill as complete.
	 */
	private static function finish_backfill() {
		delete_option( 'arc_db_needs_path_backfill' );
		delete_option( 'arc_db_backfill_cursor' );
		delete_transient( 'arc_db_backfill_lock' );
	}

	/**
	 * Schedules a single event to continue the path backfill.
	 */
	private static function schedule_backfill() {
		if ( ! wp_next_scheduled( 'arc_backfill_redirect_paths' ) ) {
			wp_schedule_single_event( time() + MINUTE_IN_SECONDS, 'arc_backfill_redirect_paths' );
		}
	}

	/**
	 * Returns the allow-listed column used for ordering.
	 *
	 * @param string $order_by Requested column.
	 * @return string
	 */
	private static function sanitize_order_by( $order_by ) {
		$allowed = array( 'id', 'path', 'old_url', 'new_url', 'status_code', 'access_time' );

		return in_array( (string) $order_by, $allowed, true ) ? (string) $order_by : 'access_time';
	}

	/**
	 * Truncates a string to the given number of characters.
	 *
	 * @param string $value  Value to truncate.
	 * @param int    $length Maximum length.
	 * @return string
	 */
	private static function truncate( $value, $length ) {
		if ( mb_strlen( $value ) <= $length ) {
			return $value;
		}

		return mb_substr( $value, 0, $length );
	}
}
