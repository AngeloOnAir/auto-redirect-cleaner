<?php
/**
 * Redirect analysis logic.
 *
 * @package AutoRedirectCleaner
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly.
}

/**
 * Analyses the redirects configured in Rank Math against the plugin log.
 */
class ARC_Analyzer {

	/**
	 * Time window (in days) used by the "most/least accessed" statistics.
	 *
	 * @var int
	 */
	const STATS_WINDOW_DAYS = 30;

	/**
	 * Normalizes a URL to its path, with a leading and trailing slash.
	 *
	 * Kept for backward compatibility; the database layer owns the logic.
	 *
	 * @param string $url URL or path to normalize.
	 * @return string
	 */
	public static function normalize_path( $url ) {
		return ARC_DB::normalize_path( $url );
	}

	/**
	 * Converts a UTC MySQL date to the site timezone.
	 *
	 * Plugin logs are stored in UTC, while Rank Math stores its own dates in
	 * local time. This helper makes the plugin dates displayable next to them.
	 *
	 * @param string $datetime UTC date in MySQL format.
	 * @param string $format   Optional date format. Defaults to the site format.
	 * @return string Empty string when no date is given.
	 */
	public static function utc_to_local( $datetime, $format = '' ) {
		$datetime = (string) $datetime;

		if ( '' === $datetime ) {
			return '';
		}

		if ( '' === $format ) {
			$format = (string) get_option( 'date_format', 'Y-m-d' ) . ' ' . (string) get_option( 'time_format', 'H:i' );
		}

		return (string) get_date_from_gmt( $datetime, $format );
	}

	/**
	 * Retrieves the redirects configured in Rank Math, normalized for analysis.
	 *
	 * @param string $search Optional search term.
	 * @return array List of normalized redirect objects.
	 */
	public function get_rank_math_redirects( $search = '' ) {
		$search  = sanitize_text_field( (string) $search );
		$rows    = $this->query_rank_math_redirects( $search );
		$results = array();

		foreach ( $rows as $row ) {
			$redirect = $this->normalize_redirect( $row );

			if ( null === $redirect ) {
				continue;
			}

			if ( '' !== $search && $this->uses_fallback_query() && ! $this->redirect_matches_search( $redirect, $search ) ) {
				continue;
			}

			$results[] = $redirect;
		}

		return $results;
	}

	/**
	 * Runs the analysis.
	 *
	 * A redirect is reported as unused when Rank Math never counted a hit for
	 * it and the plugin log has no matching request, so the whole log is used
	 * instead of an arbitrary slice of older entries.
	 *
	 * @param string $search Optional search term.
	 * @return array Analysis results.
	 */
	public function analyze_redirects( $search = '' ) {
		$redirects          = $this->get_rank_math_redirects( $search );
		$last_access_map    = ARC_DB::get_last_access_map();
		$unused_redirects   = array();
		$homepage_redirects = array();
		$last_access_times  = array();

		foreach ( $redirects as $redirect ) {
			$matches = $this->find_matches( $redirect, $last_access_map );

			$redirect->matched_paths = array_keys( $matches );

			if ( ! empty( $matches ) ) {
				$redirect->last_access_plugin = (string) max( $matches );
			}

			foreach ( $matches as $path => $accessed_at ) {
				$last_access_times[ $path ] = $accessed_at;
			}

			foreach ( $redirect->paths_from as $path ) {
				if ( ! isset( $last_access_times[ $path ] ) ) {
					$last_access_times[ $path ] = '';
				}
			}

			if ( 0 === (int) $redirect->hits && empty( $matches ) ) {
				$unused_redirects[] = $redirect;
			}

			if ( $this->is_homepage_redirect( $redirect->url_to ) ) {
				$homepage_redirects[] = $redirect;
			}
		}

		return array(
			'rank_math_redirects'      => $redirects,
			'logged_paths'             => array_keys( $last_access_map ),
			'unused_redirects'         => $unused_redirects,
			'homepage_redirects'       => $homepage_redirects,
			'most_accessed_redirects'  => $this->get_access_stats( 5, 'DESC' ),
			'least_accessed_redirects' => $this->get_access_stats( 5, 'ASC' ),
			'last_access_times'        => $last_access_times,
		);
	}

	/**
	 * Fetches the redirect rows from Rank Math, with a database fallback.
	 *
	 * @param string $search Optional search term.
	 * @return array Raw redirect rows as arrays.
	 */
	private function query_rank_math_redirects( $search = '' ) {
		if ( class_exists( '\RankMath\Redirections\DB' ) ) {
			$result = \RankMath\Redirections\DB::get_redirections(
				array(
					'search'  => $search,
					'status'  => 'any',
					'limit'   => (int) apply_filters( 'arc_rank_math_redirects_limit', 10000 ),
					'paged'   => 1,
					'orderby' => 'id',
					'order'   => 'DESC',
				)
			);

			if ( is_array( $result ) && isset( $result['redirections'] ) && is_array( $result['redirections'] ) ) {
				return $result['redirections'];
			}

			return array();
		}

		return $this->query_rank_math_table();
	}

	/**
	 * Whether the Rank Math API is unavailable and the table is queried directly.
	 *
	 * @return bool
	 */
	private function uses_fallback_query() {
		return ! class_exists( '\RankMath\Redirections\DB' );
	}

	/**
	 * Reads every redirect row directly from the Rank Math table.
	 *
	 * Only used when the Rank Math class is missing but its table exists, so the
	 * search is applied in PHP on the normalized data instead of on the
	 * serialized "sources" column.
	 *
	 * @return array Raw redirect rows as arrays.
	 */
	private function query_rank_math_table() {
		global $wpdb;

		$table = $wpdb->prefix . 'rank_math_redirections';
		$found = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery

		if ( $found !== $table ) {
			return array();
		}

		$rows = $wpdb->get_results( "SELECT * FROM {$table} WHERE status != 'trashed' ORDER BY id DESC", ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Normalizes a raw redirect row.
	 *
	 * @param mixed $row Raw row from Rank Math.
	 * @return object|null Null when the row is not usable.
	 */
	private function normalize_redirect( $row ) {
		if ( is_object( $row ) ) {
			$row = (array) $row;
		}

		if ( ! is_array( $row ) ) {
			return null;
		}

		$sources    = $this->normalize_sources( isset( $row['sources'] ) ? $row['sources'] : array() );
		$urls_from  = array();
		$paths_from = array();

		foreach ( $sources as $source ) {
			$url_from = $this->build_source_url( $source['pattern'], $source['comparison'] );

			if ( '' === $url_from ) {
				continue;
			}

			$urls_from[] = $url_from;

			if ( 'exact' === $source['comparison'] ) {
				$paths_from[] = self::normalize_path( $url_from );
			}
		}

		$paths_from = array_values( array_unique( $paths_from ) );

		return (object) array(
			'id'                 => isset( $row['id'] ) ? (int) $row['id'] : 0,
			'sources'            => $sources,
			'url_from'           => empty( $urls_from ) ? '' : $urls_from[0],
			'urls_from'          => $urls_from,
			'paths_from'         => $paths_from,
			'url_to'             => isset( $row['url_to'] ) ? (string) $row['url_to'] : '',
			'type'               => isset( $row['header_code'] ) ? (int) $row['header_code'] : 0,
			'status'             => isset( $row['status'] ) ? (string) $row['status'] : '',
			'hits'               => isset( $row['hits'] ) ? (int) $row['hits'] : 0,
			'last_accessed'      => isset( $row['last_accessed'] ) ? (string) $row['last_accessed'] : '',
			'created'            => isset( $row['created'] ) ? (string) $row['created'] : '',
			'matched_paths'      => array(),
			'last_access_plugin' => '',
		);
	}

	/**
	 * Normalizes the serialized "sources" column into a list of source arrays.
	 *
	 * @param mixed $raw_sources Serialized sources, or an already unserialized array.
	 * @return array List of arrays with pattern, comparison and ignore keys.
	 */
	private function normalize_sources( $raw_sources ) {
		$sources = maybe_unserialize( $raw_sources );

		if ( ! is_array( $sources ) ) {
			return array();
		}

		$normalized = array();

		foreach ( $sources as $source ) {
			if ( is_object( $source ) ) {
				$source = (array) $source;
			}

			if ( ! is_array( $source ) || ! isset( $source['pattern'] ) ) {
				continue;
			}

			$pattern = trim( (string) $source['pattern'] );

			if ( '' === $pattern ) {
				continue;
			}

			$normalized[] = array(
				'pattern'    => wp_specialchars_decode( $pattern, ENT_QUOTES ),
				'comparison' => isset( $source['comparison'] ) && '' !== (string) $source['comparison'] ? (string) $source['comparison'] : 'exact',
				'ignore'     => isset( $source['ignore'] ) ? (string) $source['ignore'] : '',
			);
		}

		return $normalized;
	}

	/**
	 * Builds a full URL from a source pattern.
	 *
	 * @param string $pattern    Source pattern.
	 * @param string $comparison Comparison type.
	 * @return string Empty string when the pattern cannot be represented as a URL.
	 */
	private function build_source_url( $pattern, $comparison ) {
		$pattern = (string) $pattern;

		if ( '' === $pattern || 'regex' === $comparison ) {
			return '';
		}

		if ( false !== strpos( $pattern, '://' ) ) {
			return $pattern;
		}

		return home_url( '/' . ltrim( $pattern, '/' ) );
	}

	/**
	 * Finds the logged requests that match a redirect.
	 *
	 * Exact sources are resolved through a direct lookup. Wildcard-style sources
	 * are only scanned when Rank Math reports no hits, which is the only case
	 * where the answer changes the analysis result.
	 *
	 * @param object $redirect        Normalized redirect.
	 * @param array  $last_access_map Path => last access time (UTC).
	 * @return array Map of matching path => last access time.
	 */
	private function find_matches( $redirect, $last_access_map ) {
		$matches = array();

		foreach ( $redirect->paths_from as $path ) {
			if ( isset( $last_access_map[ $path ] ) ) {
				$matches[ $path ] = $last_access_map[ $path ];
			}
		}

		if ( ! empty( $matches ) || 0 !== (int) $redirect->hits ) {
			return $matches;
		}

		foreach ( $redirect->sources as $source ) {
			if ( 'exact' === $source['comparison'] ) {
				continue;
			}

			foreach ( $last_access_map as $path => $accessed_at ) {
				if ( $this->source_matches_path( $source, $path ) ) {
					$matches[ $path ] = $accessed_at;
				}
			}
		}

		return $matches;
	}

	/**
	 * Checks whether a source matches a logged path.
	 *
	 * Delegates to Rank Math when available, so the comparison rules are exactly
	 * the ones used to serve the redirect.
	 *
	 * @param array  $source Normalized source.
	 * @param string $path   Normalized logged path.
	 * @return bool
	 */
	private function source_matches_path( $source, $path ) {
		$uri = ltrim( (string) $path, '/' );

		if ( class_exists( '\RankMath\Redirections\DB' ) && method_exists( '\RankMath\Redirections\DB', 'compare_sources' ) ) {
			return (bool) \RankMath\Redirections\DB::compare_sources( array( $source ), $uri );
		}

		return $this->compare_source_fallback( $source, $uri );
	}

	/**
	 * Minimal comparison used only when Rank Math is not loaded.
	 *
	 * @param array  $source Normalized source.
	 * @param string $uri    Request URI without leading slash.
	 * @return bool
	 */
	private function compare_source_fallback( $source, $uri ) {
		$pattern    = untrailingslashit( (string) $source['pattern'] );
		$compare    = untrailingslashit( (string) $uri );
		$comparison = (string) $source['comparison'];

		if ( 'contains' === $comparison ) {
			return false !== strpos( $compare, $pattern );
		}

		if ( 'start' === $comparison ) {
			return 0 === strpos( $compare, $pattern );
		}

		if ( 'end' === $comparison ) {
			$length = strlen( $pattern );

			return 0 === $length || substr( $compare, -$length ) === $pattern;
		}

		if ( 'regex' === $comparison ) {
			return (bool) preg_match( '@' . stripslashes( (string) $source['pattern'] ) . '@', $uri ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		}

		$is_case_insensitive = isset( $source['ignore'] ) && 'case' === $source['ignore'];

		if ( $is_case_insensitive ) {
			return strtolower( trim( $pattern, '/' ) ) === strtolower( $compare );
		}

		return trim( $pattern, '/' ) === $compare;
	}

	/**
	 * Whether a redirect target points to the site homepage.
	 *
	 * @param string $url_to Redirect target.
	 * @return bool
	 */
	private function is_homepage_redirect( $url_to ) {
		$url_to = trim( (string) $url_to );

		if ( '' === $url_to ) {
			return false;
		}

		$target_host = wp_parse_url( $url_to, PHP_URL_HOST );
		$target_path = wp_parse_url( $url_to, PHP_URL_PATH );
		$target_path = is_string( $target_path ) ? $target_path : '/';

		if ( ! is_string( $target_host ) || '' === $target_host ) {
			return '' === trim( $target_path, '/' );
		}

		$home_host = wp_parse_url( home_url(), PHP_URL_HOST );

		return strtolower( $target_host ) === strtolower( (string) $home_host ) && '' === trim( $target_path, '/' );
	}

	/**
	 * Whether a normalized redirect matches a search term.
	 *
	 * @param object $redirect Normalized redirect.
	 * @param string $search   Search term.
	 * @return bool
	 */
	private function redirect_matches_search( $redirect, $search ) {
		$needle = $this->lower( $search );

		$candidates   = $redirect->urls_from;
		$candidates[] = $redirect->url_to;

		foreach ( $redirect->sources as $source ) {
			$candidates[] = $source['pattern'];
		}

		foreach ( array_filter( $candidates ) as $candidate ) {
			if ( false !== strpos( $this->lower( $candidate ), $needle ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Lowercases a string for case-insensitive comparisons.
	 *
	 * @param string $value Value to lowercase.
	 * @return string
	 */
	private function lower( $value ) {
		return function_exists( 'mb_strtolower' ) ? mb_strtolower( (string) $value ) : strtolower( (string) $value );
	}

	/**
	 * Returns the most or least accessed paths for the statistics panels.
	 *
	 * @param int    $limit Number of paths to return.
	 * @param string $order Sort direction, ASC or DESC.
	 * @return array List of objects with old_url and access_count properties.
	 */
	private function get_access_stats( $limit, $order ) {
		$rows   = ARC_DB::get_path_stats( $limit, self::STATS_WINDOW_DAYS, $order );
		$result = array();

		foreach ( $rows as $row ) {
			$path = isset( $row->path ) ? (string) $row->path : '';

			if ( '' === $path ) {
				continue;
			}

			$result[] = (object) array(
				'old_url'      => $path,
				'access_count' => isset( $row->access_count ) ? (int) $row->access_count : 0,
			);
		}

		return $result;
	}
}
