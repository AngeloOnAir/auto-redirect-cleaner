<?php
/**
 * Captures Rank Math redirect hits and stores them in the log.
 *
 * @package AutoRedirectCleaner
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly.
}

/**
 * Logs redirects performed by Rank Math.
 */
class ARC_Logger {

	/**
	 * Redirect matched by Rank Math for the current request.
	 *
	 * @var array|null
	 */
	private $matched_redirect = null;

	/**
	 * Full URL of the current request.
	 *
	 * @var string
	 */
	private $request_url = '';

	/**
	 * Whether the current request has already been logged.
	 *
	 * @var bool
	 */
	private $logged = false;

	/**
	 * Hooks the logger into Rank Math.
	 */
	public function __construct() {
		add_action( 'wp', array( $this, 'capture_request' ), 0 );
		// Rank Math applies this filter immediately before wp_redirect(), and only
		// when a redirection actually matched. The "redirection_match" filter is
		// intentionally not used: it also fires for redirects that do not match.
		add_filter( 'rank_math/redirection/add_query_string', array( $this, 'capture_rank_math_match' ), 10, 2 );
		add_filter( 'wp_redirect', array( $this, 'maybe_log_redirect' ), 10, 2 );
	}

	/**
	 * Resets per-request state and captures the request URL.
	 */
	public function capture_request() {
		$this->matched_redirect = null;
		$this->logged           = false;
		$this->request_url      = $this->build_request_url();
	}

	/**
	 * Stores the redirect matched by Rank Math.
	 *
	 * @param mixed $value   Value of the add_query_string filter.
	 * @param array $matched Matched redirection, or an empty array.
	 * @return mixed
	 */
	public function capture_rank_math_match( $value, $matched ) {
		if ( is_array( $matched ) && ! empty( $matched ) ) {
			$this->matched_redirect = $matched;
		}

		return $value;
	}

	/**
	 * Logs the redirect when it was produced by Rank Math.
	 *
	 * @param string $location Redirect target.
	 * @param int    $status   HTTP status code.
	 * @return string
	 */
	public function maybe_log_redirect( $location, $status ) {
		if ( $this->logged || null === $this->matched_redirect ) {
			return $location;
		}

		if ( is_admin() ) {
			return $location;
		}

		$status = (int) $status;

		// Only real redirects are logged. Rank Math returns 410/451 before this
		// point, so those error responses are not recorded as redirect hits.
		if ( $status < 300 || $status > 399 ) {
			return $location;
		}

		$old_url = '' !== $this->request_url ? $this->request_url : $this->build_request_url();
		$new_url = (string) $location;

		// Avoid logging redirects that do not change the URL.
		if ( trailingslashit( $old_url ) === trailingslashit( $new_url ) ) {
			return $location;
		}

		$user_agent = isset( $_SERVER['HTTP_USER_AGENT'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_USER_AGENT'] ) ) : '';
		$referrer   = isset( $_SERVER['HTTP_REFERER'] ) ? esc_url_raw( wp_unslash( $_SERVER['HTTP_REFERER'] ) ) : '';

		if ( ! $this->should_log_bots() && $this->is_bot( $user_agent ) ) {
			return $location;
		}

		$this->logged = true;

		ARC_DB::insert_log_entry( $old_url, $new_url, $status, $user_agent, $referrer );

		/**
		 * Fires after a Rank Math redirect hit has been logged.
		 *
		 * @param string $old_url    Requested URL.
		 * @param string $new_url    Redirect target.
		 * @param int    $status     HTTP status code.
		 * @param string $user_agent Client user agent.
		 * @param string $referrer   Referrer URL.
		 */
		do_action( 'arc_after_log_redirect', $old_url, $new_url, $status, $user_agent, $referrer );

		$this->matched_redirect = null;

		return $location;
	}

	/**
	 * Whether hits from bots should be logged.
	 *
	 * @return bool
	 */
	private function should_log_bots() {
		return (bool) apply_filters( 'arc_should_log_bots', ARC_Settings::should_log_bots() );
	}

	/**
	 * Detects common bots and monitoring user agents.
	 *
	 * @param string $user_agent Client user agent.
	 * @return bool
	 */
	private function is_bot( $user_agent ) {
		$user_agent = strtolower( (string) $user_agent );

		if ( '' === $user_agent ) {
			$is_bot = true;
		} else {
			$is_bot = (bool) preg_match(
				'/bot|crawl|spider|slurp|archiver|scraper|preview|monitor|uptime|pingdom|lighthouse|headless|phantomjs|python-requests|curl\/|wget\/|go-http-client|httpclient|facebookexternalhit|whatsapp|telegrambot|gptbot|chatgpt-user|claudebot|ccbot|bytespider|amazonbot|applebot|petalbot|semrush|ahrefs|mj12|dotbot|yandex|baidu|duckduckbot|bingpreview|google-inspectiontool|googleother|mediapartners-google|adsbot-google|feedfetcher|ia_archiver/i',
				$user_agent
			);
		}

		return (bool) apply_filters( 'arc_is_bot', $is_bot, $user_agent );
	}

	/**
	 * Rebuilds the full URL of the current request.
	 *
	 * @return string
	 */
	private function build_request_url() {
		$scheme = is_ssl() ? 'https' : 'http';
		$host   = $this->get_request_host();
		$uri    = isset( $_SERVER['REQUEST_URI'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REQUEST_URI'] ) ) : '/';

		if ( '' === $uri || '/' !== $uri[0] ) {
			$uri = '/' . ltrim( $uri, '/' );
		}

		return $scheme . '://' . $host . $uri;
	}

	/**
	 * Returns a sanitized request host.
	 *
	 * @return string
	 */
	private function get_request_host() {
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Sanitized by the allowlist regex below.
		$host = isset( $_SERVER['HTTP_HOST'] ) ? wp_unslash( $_SERVER['HTTP_HOST'] ) : '';
		$host = (string) preg_replace( '/[^a-zA-Z0-9.\-:\[\]]/', '', (string) $host );

		if ( '' === $host ) {
			$host = (string) wp_parse_url( home_url(), PHP_URL_HOST );
		}

		return $host;
	}
}
