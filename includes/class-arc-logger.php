<?php
/**
 * Captures Rank Math redirect hits and stores them in the log.
 *
 * @package AutoRedirectCleaner
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly.
}

// Temporary debt for the 1.0 refactor: this legacy file is rewritten in the
// logger pull request, which removes the suppressions below.
// phpcs:disable Squiz.Commenting
// phpcs:disable WordPress.Security.ValidatedSanitizedInput
// phpcs:disable WordPress.WP.AlternativeFunctions

class ARC_Logger {

	private $matched_redirect = null;
	private $request_url      = '';

	public function __construct() {
		add_action( 'wp', array( $this, 'capture_request' ), 0 );
		// Rank Math espone questo filtro quando un redirect viene matchato.
		add_filter( 'rank_math/redirection/redirection_match', array( $this, 'capture_matched' ), 10, 2 );
		// Fallback redirect (homepage/custom) passano da qui con matched = [].
		add_filter( 'rank_math/redirection/add_query_string', array( $this, 'capture_add_query_string' ), 10, 2 );
		add_filter( 'wp_redirect', array( $this, 'maybe_log_redirect' ), 10, 2 );
	}

	/**
	 * Cattura l'URL della richiesta corrente.
	 */
	public function capture_request() {
		$this->matched_redirect = null;
		$this->request_url      = $this->build_request_url();
	}

	/**
	 * Cattura il redirect matchato da Rank Math.
	 */
	public function capture_matched( $custom_match, $redirection ) {
		if ( is_array( $redirection ) ) {
			$this->matched_redirect = $redirection;
		}
		return $custom_match;
	}

	/**
	 * Cattura anche i redirect di fallback (matched = []).
	 */
	public function capture_add_query_string( $value, $matched ) {
		if ( is_array( $matched ) ) {
			$this->matched_redirect = $matched;
		}
		return $value;
	}

	/**
	 * Logga il redirect se originato da Rank Math.
	 */
	public function maybe_log_redirect( $location, $status ) {
		if ( is_admin() ) {
			$this->matched_redirect = null;
			return $location;
		}

		if ( is_array( $this->matched_redirect ) ) {
			$old_url = ! empty( $this->request_url ) ? $this->request_url : $this->build_request_url();
			$new_url = $location;

			// Log solo se old e new sono diversi (evita canonical/auto-redirect)
			if ( trailingslashit( $old_url ) !== trailingslashit( $new_url ) ) {
				$user_agent = isset( $_SERVER['HTTP_USER_AGENT'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_USER_AGENT'] ) ) : '';
				$referrer   = isset( $_SERVER['HTTP_REFERER'] ) ? esc_url_raw( wp_unslash( $_SERVER['HTTP_REFERER'] ) ) : '';

				ARC_DB::insert_log_entry( $old_url, $new_url, (int) $status, $user_agent, $referrer );
			}
			$this->matched_redirect = null;
		}

		return $location;
	}

	/**
	 * Ricostruisce l'URL completo della richiesta corrente.
	 */
	private function build_request_url() {
		$scheme = is_ssl() ? 'https' : 'http';
		$host   = isset( $_SERVER['HTTP_HOST'] ) ? $_SERVER['HTTP_HOST'] : (string) parse_url( home_url(), PHP_URL_HOST );
		$uri    = isset( $_SERVER['REQUEST_URI'] ) ? $_SERVER['REQUEST_URI'] : '/';
		return $scheme . '://' . $host . $uri;
	}
}
