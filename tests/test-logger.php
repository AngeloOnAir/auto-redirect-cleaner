<?php
/**
 * Tests for the redirect logger.
 *
 * @package AutoRedirectCleaner
 */

/**
 * Covers the Rank Math hooks, the request URL and the bot filter.
 */
class ARC_Logger_Test extends WP_UnitTestCase {

	/**
	 * Logger under test.
	 *
	 * @var ARC_Logger
	 */
	private $logger;

	/**
	 * Arguments received by the arc_after_log_redirect action.
	 *
	 * @var array
	 */
	private $action_args = array();

	/**
	 * Creates a clean table and a logger for each test.
	 */
	public function setUp(): void {
		parent::setUp();

		ARC_DB::init();
		ARC_DB::drop_log_table();
		ARC_DB::create_log_table();

		delete_option( ARC_Settings::OPTION_LOG_BOTS );

		unset( $_SERVER['HTTPS'], $_SERVER['SERVER_PORT'] );

		$this->logger      = new ARC_Logger();
		$this->action_args = array();
	}

	/**
	 * Removes the logger hooks and the custom table.
	 */
	public function tearDown(): void {
		remove_action( 'wp', array( $this->logger, 'capture_request' ), 0 );
		remove_filter( 'rank_math/redirection/add_query_string', array( $this->logger, 'capture_rank_math_match' ), 10 );
		remove_filter( 'wp_redirect', array( $this->logger, 'maybe_log_redirect' ), 10 );
		remove_action( 'arc_after_log_redirect', array( $this, 'collect_action_args' ), 10 );

		ARC_DB::drop_log_table();
		delete_option( ARC_Settings::OPTION_LOG_BOTS );

		unset( $_SERVER['HTTPS'], $_SERVER['SERVER_PORT'] );

		parent::tearDown();
	}

	/**
	 * Stores the arguments of the arc_after_log_redirect action.
	 *
	 * @param string $old_url    Requested URL.
	 * @param string $new_url    Redirect target.
	 * @param int    $status     HTTP status code.
	 * @param string $user_agent Client user agent.
	 * @param string $referrer   Referrer URL.
	 */
	public function collect_action_args( $old_url, $new_url, $status, $user_agent, $referrer ) {
		$this->action_args = array( $old_url, $new_url, $status, $user_agent, $referrer );
	}

	/**
	 * Configures the current request.
	 *
	 * @param string $uri        Request URI.
	 * @param string $user_agent User agent.
	 */
	private function set_request( $uri = '/old-path?x=1', $user_agent = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64)' ) {
		$_SERVER['HTTP_HOST']       = 'example.com';
		$_SERVER['REQUEST_URI']     = $uri;
		$_SERVER['HTTP_USER_AGENT'] = $user_agent;
	}

	/**
	 * Calls a private method on the logger.
	 *
	 * @param string $method Method name.
	 * @param array  $args   Arguments.
	 * @return mixed
	 */
	private function invoke_private( $method, $args = array() ) {
		$reflection = new ReflectionMethod( 'ARC_Logger', $method );
		$reflection->setAccessible( true );

		return $reflection->invokeArgs( $this->logger, $args );
	}

	/**
	 * A Rank Math redirect is stored with the request URL and the user agent.
	 */
	public function test_logs_a_rank_math_redirect() {
		$this->set_request();
		$this->logger->capture_request();
		$this->logger->capture_rank_math_match( true, array( 'id' => 1 ) );

		$location = $this->logger->maybe_log_redirect( 'https://example.com/new-path', 301 );

		$this->assertSame( 'https://example.com/new-path', $location );

		$rows = ARC_DB::get_redirect_logs();

		$this->assertCount( 1, $rows );
		$this->assertSame( 'http://example.com/old-path?x=1', $rows[0]->old_url );
		$this->assertSame( '/old-path/', $rows[0]->path );
		$this->assertSame( 'https://example.com/new-path', $rows[0]->new_url );
		$this->assertSame( 301, (int) $rows[0]->status_code );
		$this->assertStringContainsString( 'Mozilla', $rows[0]->user_agent );
	}

	/**
	 * Nothing is logged when Rank Math did not report a match.
	 */
	public function test_does_not_log_without_a_rank_math_match() {
		$this->set_request();
		$this->logger->capture_request();

		$this->logger->maybe_log_redirect( 'https://example.com/new-path', 301 );

		$this->assertSame( 0, ARC_DB::count_redirect_logs() );
	}

	/**
	 * The same request is logged only once.
	 */
	public function test_logs_only_once_per_request() {
		$this->set_request();
		$this->logger->capture_request();
		$this->logger->capture_rank_math_match( true, array( 'id' => 1 ) );

		$this->logger->maybe_log_redirect( 'https://example.com/first', 301 );
		$this->logger->maybe_log_redirect( 'https://example.com/second', 301 );

		$this->assertSame( 1, ARC_DB::count_redirect_logs() );
	}

	/**
	 * Capturing a new request resets the per-request state.
	 */
	public function test_capture_request_resets_state() {
		$this->set_request();
		$this->logger->capture_request();
		$this->logger->capture_rank_math_match( true, array( 'id' => 1 ) );
		$this->logger->maybe_log_redirect( 'https://example.com/first', 301 );

		$this->logger->capture_request();
		$this->logger->maybe_log_redirect( 'https://example.com/second', 301 );

		$this->assertSame( 1, ARC_DB::count_redirect_logs() );
	}

	/**
	 * Only 3xx responses are logged.
	 */
	public function test_ignores_non_redirect_status_codes() {
		$this->set_request();
		$this->logger->capture_request();
		$this->logger->capture_rank_math_match( true, array( 'id' => 1 ) );

		$this->logger->maybe_log_redirect( 'https://example.com/new', 200 );
		$this->logger->maybe_log_redirect( 'https://example.com/new', 404 );
		$this->logger->maybe_log_redirect( 'https://example.com/new', 410 );

		$this->assertSame( 0, ARC_DB::count_redirect_logs() );
	}

	/**
	 * Redirects that do not change the URL are ignored.
	 */
	public function test_ignores_redirects_to_the_same_url() {
		$this->set_request( '/same/' );
		$this->logger->capture_request();
		$this->logger->capture_rank_math_match( true, array( 'id' => 1 ) );

		$this->logger->maybe_log_redirect( 'http://example.com/same/', 301 );

		$this->assertSame( 0, ARC_DB::count_redirect_logs() );
	}

	/**
	 * Bots are logged by default.
	 */
	public function test_logs_bots_by_default() {
		$this->set_request( '/bot/', 'Googlebot/2.1 (+http://www.google.com/bot.html)' );
		$this->logger->capture_request();
		$this->logger->capture_rank_math_match( true, array( 'id' => 1 ) );

		$this->logger->maybe_log_redirect( 'https://example.com/human/', 301 );

		$this->assertSame( 1, ARC_DB::count_redirect_logs() );
	}

	/**
	 * Bots can be excluded from the log through the setting.
	 */
	public function test_bots_can_be_excluded() {
		update_option( ARC_Settings::OPTION_LOG_BOTS, 0 );

		$this->set_request( '/bot/', 'Googlebot/2.1' );
		$this->logger->capture_request();
		$this->logger->capture_rank_math_match( true, array( 'id' => 1 ) );
		$this->logger->maybe_log_redirect( 'https://example.com/human/', 301 );

		$this->assertSame( 0, ARC_DB::count_redirect_logs() );

		$this->set_request( '/human/', 'Mozilla/5.0' );
		$this->logger->capture_request();
		$this->logger->capture_rank_math_match( true, array( 'id' => 1 ) );
		$this->logger->maybe_log_redirect( 'https://example.com/human/', 301 );

		$this->assertSame( 1, ARC_DB::count_redirect_logs() );
	}

	/**
	 * The arc_should_log_bots filter can override the setting.
	 */
	public function test_should_log_bots_filter_overrides_the_setting() {
		update_option( ARC_Settings::OPTION_LOG_BOTS, 0 );
		add_filter( 'arc_should_log_bots', '__return_true' );

		$this->set_request( '/bot/', 'Googlebot/2.1' );
		$this->logger->capture_request();
		$this->logger->capture_rank_math_match( true, array( 'id' => 1 ) );
		$this->logger->maybe_log_redirect( 'https://example.com/human/', 301 );

		remove_filter( 'arc_should_log_bots', '__return_true' );

		$this->assertSame( 1, ARC_DB::count_redirect_logs() );
	}

	/**
	 * The bot detection covers common crawlers and empty user agents.
	 */
	public function test_is_bot_detection() {
		$this->assertTrue( $this->invoke_private( 'is_bot', array( '' ) ) );
		$this->assertTrue( $this->invoke_private( 'is_bot', array( 'Googlebot/2.1' ) ) );
		$this->assertTrue( $this->invoke_private( 'is_bot', array( 'python-requests/2.31' ) ) );
		$this->assertTrue( $this->invoke_private( 'is_bot', array( 'curl/8.0' ) ) );
		$this->assertFalse( $this->invoke_private( 'is_bot', array( 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7)' ) ) );
	}

	/**
	 * The arc_is_bot filter can override the detection.
	 */
	public function test_is_bot_filter_overrides_detection() {
		add_filter( 'arc_is_bot', '__return_true' );

		$this->assertTrue( $this->invoke_private( 'is_bot', array( 'Mozilla/5.0' ) ) );

		remove_filter( 'arc_is_bot', '__return_true' );
	}

	/**
	 * The request URL uses the sanitized host and the request URI.
	 */
	public function test_build_request_url() {
		$_SERVER['HTTPS']       = 'on';
		$_SERVER['HTTP_HOST']   = 'example.com';
		$_SERVER['REQUEST_URI'] = '/path/?x=1';

		$this->assertSame( 'https://example.com/path/?x=1', $this->invoke_private( 'build_request_url' ) );
	}

	/**
	 * The request host is sanitized before being stored.
	 */
	public function test_get_request_host_sanitizes_the_host() {
		$_SERVER['HTTP_HOST'] = 'exa<mple.com';

		$this->assertSame( 'example.com', $this->invoke_private( 'get_request_host' ) );
	}

	/**
	 * The arc_after_log_redirect action receives the logged data.
	 */
	public function test_fires_action_after_logging() {
		add_action( 'arc_after_log_redirect', array( $this, 'collect_action_args' ), 10, 5 );

		$this->set_request();
		$this->logger->capture_request();
		$this->logger->capture_rank_math_match( true, array( 'id' => 1 ) );
		$this->logger->maybe_log_redirect( 'https://example.com/new', 302 );

		$this->assertSame( 'http://example.com/old-path?x=1', $this->action_args[0] );
		$this->assertSame( 'https://example.com/new', $this->action_args[1] );
		$this->assertSame( 302, $this->action_args[2] );
	}
}
