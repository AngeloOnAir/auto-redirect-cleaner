<?php
/**
 * Admin dashboard, screens, and request handlers.
 *
 * @package AutoRedirectCleaner
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly.
}

/**
 * Registers the plugin admin screens and handles their actions.
 */
class ARC_Admin {

	/**
	 * Dashboard menu slug.
	 *
	 * @var string
	 */
	const MENU_SLUG = 'arc-dashboard';

	/**
	 * Settings menu slug.
	 *
	 * @var string
	 */
	const SETTINGS_SLUG = 'arc-settings';

	/**
	 * Analyzer instance.
	 *
	 * @var ARC_Analyzer
	 */
	private $analyzer;

	/**
	 * Number of log rows per page.
	 *
	 * @var int
	 */
	private $logs_per_page = 25;

	/**
	 * Hook suffix of the dashboard screen.
	 *
	 * @var string
	 */
	private $dashboard_hook = '';

	/**
	 * Hook suffix of the settings screen.
	 *
	 * @var string
	 */
	private $settings_hook = '';

	/**
	 * Registers hooks.
	 */
	public function __construct() {
		$this->analyzer = new ARC_Analyzer();

		add_action( 'admin_menu', array( $this, 'register_pages' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_assets' ) );
		add_action( 'admin_post_arc_delete_log', array( $this, 'handle_delete_log' ) );
		add_action( 'admin_post_arc_export_logs', array( $this, 'handle_export_logs' ) );
		add_action( 'admin_post_arc_deactivate_redirect', array( $this, 'handle_deactivate_redirect' ) );
	}

	/**
	 * Registers the dashboard and settings screens.
	 */
	public function register_pages() {
		$this->dashboard_hook = add_menu_page(
			__( 'Auto Redirect Cleaner', 'auto-redirect-cleaner' ),
			__( 'Redirect Cleaner', 'auto-redirect-cleaner' ),
			'manage_options',
			self::MENU_SLUG,
			array( $this, 'render_dashboard' ),
			'dashicons-randomize',
			60
		);

		$this->settings_hook = add_submenu_page(
			self::MENU_SLUG,
			__( 'Auto Redirect Cleaner Settings', 'auto-redirect-cleaner' ),
			__( 'Settings', 'auto-redirect-cleaner' ),
			'manage_options',
			self::SETTINGS_SLUG,
			array( $this, 'render_settings' )
		);
	}

	/**
	 * Enqueues the admin assets on the plugin screens only.
	 *
	 * @param string $hook_suffix Current admin screen.
	 */
	public function enqueue_assets( $hook_suffix ) {
		if ( ! in_array( $hook_suffix, array( $this->dashboard_hook, $this->settings_hook ), true ) ) {
			return;
		}

		wp_enqueue_style(
			'arc-admin',
			plugins_url( 'assets/admin.css', ARC_PLUGIN_FILE ),
			array(),
			ARC_PLUGIN_VERSION
		);

		wp_enqueue_script(
			'arc-admin',
			plugins_url( 'assets/admin.js', ARC_PLUGIN_FILE ),
			array(),
			ARC_PLUGIN_VERSION,
			true
		);
	}

	/**
	 * Handles the deletion of a log entry.
	 */
	public function handle_delete_log() {
		$this->assert_capability();
		check_admin_referer( 'arc_delete_log_nonce' );

		$log_id = isset( $_POST['log_id'] ) ? absint( wp_unslash( $_POST['log_id'] ) ) : 0;

		if ( 0 === $log_id ) {
			$this->redirect_with_message( 'log_delete_failed' );
		}

		$deleted = ARC_DB::delete_log_entry( $log_id );

		$this->redirect_with_message( false !== $deleted && 0 < (int) $deleted ? 'log_deleted' : 'log_delete_failed' );
	}

	/**
	 * Streams the redirect log as a CSV file.
	 */
	public function handle_export_logs() {
		$this->assert_capability();
		check_admin_referer( 'arc_export_logs_nonce' );

		$filename = 'redirect-logs-' . wp_date( 'Y-m-d' ) . '.csv';

		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename=' . $filename );

		$output = fopen( 'php://output', 'w' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen

		if ( false === $output ) {
			exit;
		}

		// Byte order mark, so spreadsheet applications detect UTF-8.
		fwrite( $output, "\xEF\xBB\xBF" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite

		fputcsv( $output, array( 'ID', 'Old URL', 'New URL', 'Status code', 'Access time (UTC)', 'User agent', 'Referrer' ) );

		$batch_size = 500;
		$after_id   = 0;

		do {
			$rows    = ARC_DB::get_logs_batch( $after_id, $batch_size );
			$fetched = count( $rows );

			foreach ( $rows as $row ) {
				$after_id = (int) $row->id;

				fputcsv(
					$output,
					array(
						$after_id,
						$this->sanitize_csv_cell( $row->old_url ),
						$this->sanitize_csv_cell( $row->new_url ),
						(int) $row->status_code,
						$this->sanitize_csv_cell( $row->access_time ),
						$this->sanitize_csv_cell( $row->user_agent ),
						$this->sanitize_csv_cell( $row->referrer ),
					)
				);
			}
		} while ( $fetched === $batch_size );

		fclose( $output ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		exit;
	}

	/**
	 * Deactivates a redirect through the Rank Math API.
	 */
	public function handle_deactivate_redirect() {
		$this->assert_capability();
		check_admin_referer( 'arc_deactivate_redirect_nonce' );

		$redirect_id = isset( $_POST['redirect_id'] ) ? absint( wp_unslash( $_POST['redirect_id'] ) ) : 0;

		if ( 0 === $redirect_id ) {
			$this->redirect_with_message( 'redirect_deactivate_failed' );
		}

		if ( ! class_exists( '\RankMath\Redirections\DB' ) ) {
			$this->redirect_with_message( 'rank_math_not_found' );
		}

		$updated = \RankMath\Redirections\DB::change_status( array( $redirect_id ), 'inactive' );

		$this->redirect_with_message( false !== $updated ? 'redirect_deactivated' : 'redirect_deactivate_failed' );
	}

	/**
	 * Renders the dashboard screen.
	 */
	public function render_dashboard() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$search = $this->get_query_string( 's' );
		$page   = max( 1, absint( $this->get_query_string( 'paged' ) ) );

		$analysis = $this->analyzer->analyze_redirects( $search );

		$redirects          = $analysis['rank_math_redirects'];
		$unused_redirects   = $analysis['unused_redirects'];
		$homepage_redirects = $analysis['homepage_redirects'];
		$last_access_times  = $analysis['last_access_times'];

		$total_redirects = count( $redirects );
		$total_logs      = ARC_DB::count_redirect_logs( array( 'search' => $search ) );
		$total_pages     = max( 1, (int) ceil( $total_logs / $this->logs_per_page ) );
		$page            = min( $page, $total_pages );

		$logs = ARC_DB::get_redirect_logs(
			array(
				'limit'    => $this->logs_per_page,
				'offset'   => ( $page - 1 ) * $this->logs_per_page,
				'order_by' => 'access_time',
				'order'    => 'DESC',
				'search'   => $search,
			)
		);

		$this->render_notices();

		?>
		<div class="wrap">
			<h1><?php echo esc_html( get_admin_page_title() ); ?></h1>

			<?php if ( 0 < count( $unused_redirects ) ) : ?>
				<div class="notice notice-warning inline">
					<p>
						<?php
						printf(
							/* translators: %s: number of unused redirects. */
							esc_html( _n( '%s redirect has never been used. Consider deactivating it.', '%s redirects have never been used. Consider deactivating them.', count( $unused_redirects ), 'auto-redirect-cleaner' ) ),
							esc_html( number_format_i18n( count( $unused_redirects ) ) )
						);
						?>
					</p>
				</div>
			<?php endif; ?>

			<?php $this->render_stats_cards( $total_redirects, $total_logs, count( $unused_redirects ), count( $homepage_redirects ) ); ?>

			<h2 class="title"><?php esc_html_e( 'Rank Math redirects', 'auto-redirect-cleaner' ); ?></h2>
			<div class="postbox">
				<div class="inside">
					<?php $this->render_search_form( $search ); ?>

					<?php if ( empty( $redirects ) ) : ?>
						<p><?php esc_html_e( 'No Rank Math redirects found.', 'auto-redirect-cleaner' ); ?></p>
					<?php else : ?>
						<table class="wp-list-table widefat fixed striped arc-sticky-header">
							<thead>
								<tr>
									<th scope="col"><?php esc_html_e( 'ID', 'auto-redirect-cleaner' ); ?></th>
									<th scope="col"><?php esc_html_e( 'From', 'auto-redirect-cleaner' ); ?></th>
									<th scope="col"><?php esc_html_e( 'To', 'auto-redirect-cleaner' ); ?></th>
									<th scope="col"><?php esc_html_e( 'Code', 'auto-redirect-cleaner' ); ?></th>
									<th scope="col"><?php esc_html_e( 'Status', 'auto-redirect-cleaner' ); ?></th>
									<th scope="col"><?php esc_html_e( 'Rank Math hits', 'auto-redirect-cleaner' ); ?></th>
									<th scope="col"><?php esc_html_e( 'Analysis', 'auto-redirect-cleaner' ); ?></th>
									<th scope="col"><?php esc_html_e( 'Last logged hit', 'auto-redirect-cleaner' ); ?></th>
									<th scope="col"><?php esc_html_e( 'Actions', 'auto-redirect-cleaner' ); ?></th>
								</tr>
							</thead>
							<tbody>
								<?php foreach ( $redirects as $redirect ) : ?>
									<?php $this->render_redirect_row( $redirect, $last_access_times ); ?>
								<?php endforeach; ?>
							</tbody>
						</table>
					<?php endif; ?>
				</div>
			</div>

			<?php if ( 0 < count( $homepage_redirects ) ) : ?>
				<h2 class="title"><?php esc_html_e( 'Redirects to the homepage', 'auto-redirect-cleaner' ); ?></h2>
				<div class="postbox">
					<div class="inside">
						<p>
							<?php esc_html_e( 'These redirects point directly to the homepage. A more specific destination is often better for users and search engines.', 'auto-redirect-cleaner' ); ?>
						</p>
						<table class="wp-list-table widefat fixed striped arc-sticky-header">
							<thead>
								<tr>
									<th scope="col"><?php esc_html_e( 'ID', 'auto-redirect-cleaner' ); ?></th>
									<th scope="col"><?php esc_html_e( 'From', 'auto-redirect-cleaner' ); ?></th>
									<th scope="col"><?php esc_html_e( 'To', 'auto-redirect-cleaner' ); ?></th>
									<th scope="col"><?php esc_html_e( 'Code', 'auto-redirect-cleaner' ); ?></th>
									<th scope="col"><?php esc_html_e( 'Status', 'auto-redirect-cleaner' ); ?></th>
									<th scope="col"><?php esc_html_e( 'Rank Math hits', 'auto-redirect-cleaner' ); ?></th>
								</tr>
							</thead>
							<tbody>
								<?php foreach ( $homepage_redirects as $redirect ) : ?>
									<?php $this->render_homepage_row( $redirect ); ?>
								<?php endforeach; ?>
							</tbody>
						</table>
					</div>
				</div>
			<?php endif; ?>

			<h2 class="title"><?php esc_html_e( 'Redirect log', 'auto-redirect-cleaner' ); ?></h2>
			<div class="postbox">
				<div class="inside">
					<div class="arc-actions">
						<a href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=arc_export_logs' ), 'arc_export_logs_nonce', '_wpnonce' ) ); ?>" class="button button-primary">
							<span class="dashicons dashicons-download"></span>
							<?php esc_html_e( 'Export CSV', 'auto-redirect-cleaner' ); ?>
						</a>
					</div>

					<?php if ( empty( $logs ) ) : ?>
						<p><?php esc_html_e( 'No redirect hits logged yet.', 'auto-redirect-cleaner' ); ?></p>
					<?php else : ?>
						<table class="wp-list-table widefat fixed striped arc-sticky-header">
							<thead>
								<tr>
									<th scope="col"><?php esc_html_e( 'ID', 'auto-redirect-cleaner' ); ?></th>
									<th scope="col"><?php esc_html_e( 'Requested URL', 'auto-redirect-cleaner' ); ?></th>
									<th scope="col"><?php esc_html_e( 'Destination', 'auto-redirect-cleaner' ); ?></th>
									<th scope="col"><?php esc_html_e( 'Code', 'auto-redirect-cleaner' ); ?></th>
									<th scope="col"><?php esc_html_e( 'Date and time (site timezone)', 'auto-redirect-cleaner' ); ?></th>
									<th scope="col"><?php esc_html_e( 'User agent', 'auto-redirect-cleaner' ); ?></th>
									<th scope="col"><?php esc_html_e( 'Referrer', 'auto-redirect-cleaner' ); ?></th>
									<th scope="col"><?php esc_html_e( 'Actions', 'auto-redirect-cleaner' ); ?></th>
								</tr>
							</thead>
							<tbody>
								<?php foreach ( $logs as $log ) : ?>
									<?php $this->render_log_row( $log ); ?>
								<?php endforeach; ?>
							</tbody>
						</table>

						<?php $this->render_pagination( $page, $total_pages, $total_logs, $search ); ?>
					<?php endif; ?>
				</div>
			</div>

			<div class="arc-two-columns">
				<div class="postbox">
					<h2 class="hndle"><span><?php esc_html_e( 'Top 5 most used redirects (last 30 days)', 'auto-redirect-cleaner' ); ?></span></h2>
					<div class="inside">
						<?php $this->render_access_list( $analysis['most_accessed_redirects'] ); ?>
					</div>
				</div>

				<div class="postbox">
					<h2 class="hndle"><span><?php esc_html_e( 'Top 5 least used redirects (last 30 days, at least one hit)', 'auto-redirect-cleaner' ); ?></span></h2>
					<div class="inside">
						<?php $this->render_access_list( $analysis['least_accessed_redirects'] ); ?>
					</div>
				</div>
			</div>
		</div>
		<?php
	}

	/**
	 * Renders the settings screen.
	 */
	public function render_settings() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		?>
		<div class="wrap">
			<h1><?php echo esc_html( get_admin_page_title() ); ?></h1>
			<form method="post" action="options.php">
				<?php settings_fields( ARC_Settings::OPTION_GROUP ); ?>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row">
							<label for="arc_retention_days"><?php esc_html_e( 'Log retention', 'auto-redirect-cleaner' ); ?></label>
						</th>
						<td>
							<input
								type="number"
								id="arc_retention_days"
								name="<?php echo esc_attr( ARC_Settings::OPTION_RETENTION ); ?>"
								value="<?php echo esc_attr( (string) ARC_Settings::get_retention_days() ); ?>"
								min="0"
								max="<?php echo esc_attr( (string) ARC_Settings::MAX_RETENTION_DAYS ); ?>"
								step="1"
								class="small-text"
							/>
							<p class="description">
								<?php esc_html_e( 'Number of days to keep redirect logs. Use 0 to keep them forever.', 'auto-redirect-cleaner' ); ?>
							</p>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Bot traffic', 'auto-redirect-cleaner' ); ?></th>
						<td>
							<input type="hidden" name="<?php echo esc_attr( ARC_Settings::OPTION_LOG_BOTS ); ?>" value="0" />
							<label for="arc_log_bots">
								<input
									type="checkbox"
									id="arc_log_bots"
									name="<?php echo esc_attr( ARC_Settings::OPTION_LOG_BOTS ); ?>"
									value="1"
									<?php checked( ARC_Settings::should_log_bots() ); ?>
								/>
								<?php esc_html_e( 'Log requests from bots and monitoring services', 'auto-redirect-cleaner' ); ?>
							</label>
							<p class="description">
								<?php esc_html_e( 'Rank Math counts these requests in its own hit counter, so they are logged by default.', 'auto-redirect-cleaner' ); ?>
							</p>
						</td>
					</tr>
				</table>
				<?php submit_button(); ?>
			</form>
		</div>
		<?php
	}

	/**
	 * Renders the admin notices for the dashboard actions.
	 */
	private function render_notices() {
		$notices = array(
			'log_deleted'                => array( 'success', __( 'Log entry deleted.', 'auto-redirect-cleaner' ) ),
			'log_delete_failed'          => array( 'error', __( 'The log entry could not be deleted.', 'auto-redirect-cleaner' ) ),
			'redirect_deactivated'       => array( 'success', __( 'The Rank Math redirect has been deactivated.', 'auto-redirect-cleaner' ) ),
			'redirect_deactivate_failed' => array( 'error', __( 'The Rank Math redirect could not be deactivated.', 'auto-redirect-cleaner' ) ),
			'rank_math_not_found'        => array( 'error', __( 'The Rank Math redirect API is not available. Make sure Rank Math is active.', 'auto-redirect-cleaner' ) ),
		);

		$key = $this->get_query_string( 'message' );

		if ( ! isset( $notices[ $key ] ) ) {
			return;
		}

		$notice = $notices[ $key ];

		printf(
			'<div class="notice notice-%1$s is-dismissible"><p>%2$s</p></div>',
			esc_attr( $notice[0] ),
			esc_html( $notice[1] )
		);
	}

	/**
	 * Renders the summary cards.
	 *
	 * @param int $total_redirects  Number of Rank Math redirects.
	 * @param int $total_logs       Number of logged hits.
	 * @param int $total_unused     Number of unused redirects.
	 * @param int $total_homepage   Number of redirects to the homepage.
	 */
	private function render_stats_cards( $total_redirects, $total_logs, $total_unused, $total_homepage ) {
		$cards = array(
			array(
				'icon'  => 'admin-links',
				'color' => '#e0f7fa',
				'tint'  => '#00bcd4',
				'title' => __( 'Rank Math redirects', 'auto-redirect-cleaner' ),
				'value' => $total_redirects,
			),
			array(
				'icon'  => 'chart-bar',
				'color' => '#e8f5e9',
				'tint'  => '#4caf50',
				'title' => __( 'Logged hits', 'auto-redirect-cleaner' ),
				'value' => $total_logs,
			),
			array(
				'icon'  => 'warning',
				'color' => '#fff3e0',
				'tint'  => '#ff9800',
				'title' => __( 'Unused redirects', 'auto-redirect-cleaner' ),
				'value' => $total_unused,
			),
			array(
				'icon'  => 'admin-home',
				'color' => '#ffebee',
				'tint'  => '#f44336',
				'title' => __( 'Redirects to the homepage', 'auto-redirect-cleaner' ),
				'value' => $total_homepage,
			),
		);

		echo '<div class="arc-stats-cards">';

		foreach ( $cards as $card ) {
			printf(
				'<div class="arc-card"><div class="arc-card-icon" style="background-color:%1$s"><span class="dashicons dashicons-%2$s" style="color:%3$s"></span></div><div class="arc-card-content"><p class="arc-card-title">%4$s</p><p class="arc-card-number">%5$s</p></div></div>',
				esc_attr( $card['color'] ),
				esc_attr( $card['icon'] ),
				esc_attr( $card['tint'] ),
				esc_html( $card['title'] ),
				esc_html( number_format_i18n( $card['value'] ) )
			);
		}

		echo '</div>';
	}

	/**
	 * Renders the search form shared by the redirect and log tables.
	 *
	 * @param string $search Current search term.
	 */
	private function render_search_form( $search ) {
		?>
		<div class="arc-search-bar">
			<form method="get" action="<?php echo esc_url( admin_url( 'admin.php' ) ); ?>">
				<input type="hidden" name="page" value="<?php echo esc_attr( self::MENU_SLUG ); ?>" />
				<input
					type="search"
					name="s"
					value="<?php echo esc_attr( $search ); ?>"
					placeholder="<?php esc_attr_e( 'Search URLs…', 'auto-redirect-cleaner' ); ?>"
					class="regular-text"
				/>
				<input type="submit" class="button" value="<?php esc_attr_e( 'Search', 'auto-redirect-cleaner' ); ?>" />
				<?php if ( '' !== $search ) : ?>
					<a href="<?php echo esc_url( add_query_arg( 'page', self::MENU_SLUG, admin_url( 'admin.php' ) ) ); ?>" class="button">
						<?php esc_html_e( 'Reset', 'auto-redirect-cleaner' ); ?>
					</a>
				<?php endif; ?>
			</form>
		</div>
		<?php
	}

	/**
	 * Renders a Rank Math redirect row.
	 *
	 * @param object $redirect         Normalized redirect.
	 * @param array  $last_access_times Path => UTC date map, used for the fallback lookup.
	 */
	private function render_redirect_row( $redirect, $last_access_times ) {
		$last_access = (string) $redirect->last_access_plugin;

		if ( '' === $last_access && '' !== $redirect->url_from ) {
			$path = ARC_Analyzer::normalize_path( $redirect->url_from );

			if ( ! empty( $last_access_times[ $path ] ) ) {
				$last_access = (string) $last_access_times[ $path ];
			}
		}

		$is_unused     = 0 === (int) $redirect->hits && empty( $redirect->matched_paths );
		$extra_sources = max( 0, count( $redirect->urls_from ) - 1 );

		?>
		<tr>
			<td><?php echo esc_html( (string) $redirect->id ); ?></td>
			<td>
				<?php $this->render_url_cell( $redirect->url_from ); ?>
				<?php if ( 0 < $extra_sources ) : ?>
					<span class="arc-muted">
						<?php
						printf(
							/* translators: %s: number of additional sources. */
							esc_html( _n( '+%s more source', '+%s more sources', $extra_sources, 'auto-redirect-cleaner' ) ),
							esc_html( number_format_i18n( $extra_sources ) )
						);
						?>
					</span>
				<?php endif; ?>
			</td>
			<td><?php $this->render_url_cell( $redirect->url_to ); ?></td>
			<td><span class="arc-badge arc-badge-info"><?php echo esc_html( (string) $redirect->type ); ?></span></td>
			<td><?php $this->render_status_badge( $redirect->status ); ?></td>
			<td><?php echo esc_html( number_format_i18n( (int) $redirect->hits ) ); ?></td>
			<td>
				<span class="arc-badge arc-badge-<?php echo esc_attr( $is_unused ? 'warning' : 'success' ); ?>">
					<?php echo esc_html( $is_unused ? __( 'Unused', 'auto-redirect-cleaner' ) : __( 'Used', 'auto-redirect-cleaner' ) ); ?>
				</span>
			</td>
			<td>
				<?php
				if ( '' !== $last_access ) {
					echo esc_html( ARC_Analyzer::utc_to_local( $last_access ) );
				} elseif ( 0 < (int) $redirect->hits ) {
					esc_html_e( 'Not logged yet', 'auto-redirect-cleaner' );
				} else {
					echo '&mdash;';
				}
				?>
			</td>
			<td>
				<?php
				if ( $is_unused && 'active' === $redirect->status ) {
					$this->render_deactivate_form( (int) $redirect->id );
				}
				?>
			</td>
		</tr>
		<?php
	}

	/**
	 * Renders a homepage redirect row.
	 *
	 * @param object $redirect Normalized redirect.
	 */
	private function render_homepage_row( $redirect ) {
		?>
		<tr>
			<td><?php echo esc_html( (string) $redirect->id ); ?></td>
			<td><?php $this->render_url_cell( $redirect->url_from ); ?></td>
			<td><?php $this->render_url_cell( $redirect->url_to ); ?></td>
			<td><span class="arc-badge arc-badge-info"><?php echo esc_html( (string) $redirect->type ); ?></span></td>
			<td><?php $this->render_status_badge( $redirect->status ); ?></td>
			<td><?php echo esc_html( number_format_i18n( (int) $redirect->hits ) ); ?></td>
		</tr>
		<?php
	}

	/**
	 * Renders a log row.
	 *
	 * @param object $log Log row.
	 */
	private function render_log_row( $log ) {
		$user_agent = (string) $log->user_agent;

		?>
		<tr>
			<td><?php echo esc_html( (string) $log->id ); ?></td>
			<td><?php $this->render_url_cell( $log->old_url ); ?></td>
			<td><?php $this->render_url_cell( $log->new_url ); ?></td>
			<td><span class="arc-badge arc-badge-info"><?php echo esc_html( (string) $log->status_code ); ?></span></td>
			<td><?php echo esc_html( ARC_Analyzer::utc_to_local( $log->access_time ) ); ?></td>
			<td>
				<span title="<?php echo esc_attr( $user_agent ); ?>">
					<?php echo esc_html( 100 < strlen( $user_agent ) ? substr( $user_agent, 0, 100 ) . '…' : $user_agent ); ?>
				</span>
			</td>
			<td>
				<?php if ( '' !== (string) $log->referrer ) : ?>
					<a href="<?php echo esc_url( $log->referrer ); ?>" target="_blank" rel="noopener noreferrer">
						<span class="dashicons dashicons-external"></span>
						<?php echo esc_html( wp_basename( $log->referrer ) ); ?>
					</a>
				<?php else : ?>
					<span class="arc-muted">&mdash;</span>
				<?php endif; ?>
			</td>
			<td>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="arc-inline-form">
					<input type="hidden" name="action" value="arc_delete_log" />
					<input type="hidden" name="log_id" value="<?php echo esc_attr( (string) $log->id ); ?>" />
					<?php wp_nonce_field( 'arc_delete_log_nonce', '_wpnonce' ); ?>
					<button
						type="submit"
						class="button button-small"
						title="<?php esc_attr_e( 'Delete this log entry', 'auto-redirect-cleaner' ); ?>"
						data-arc-confirm="<?php esc_attr_e( 'Delete this log entry?', 'auto-redirect-cleaner' ); ?>"
					>
						<span class="dashicons dashicons-trash"></span>
					</button>
				</form>
			</td>
		</tr>
		<?php
	}

	/**
	 * Renders a URL with a copy button.
	 *
	 * @param string $url URL to display.
	 */
	private function render_url_cell( $url ) {
		$url = (string) $url;

		if ( '' === $url ) {
			echo '<span class="arc-muted">&mdash;</span>';

			return;
		}

		printf(
			'<span title="%1$s">%2$s</span><button type="button" class="button-link arc-copy-url" data-url="%1$s" data-copied-label="%3$s" title="%4$s"><span class="dashicons dashicons-admin-page"></span><span class="screen-reader-text">%4$s</span></button>',
			esc_attr( $url ),
			esc_html( wp_basename( $url ) ),
			esc_attr__( 'Copied!', 'auto-redirect-cleaner' ),
			esc_attr__( 'Copy URL', 'auto-redirect-cleaner' )
		);
	}

	/**
	 * Renders the deactivate button for an unused redirect.
	 *
	 * @param int $redirect_id Rank Math redirect ID.
	 */
	private function render_deactivate_form( $redirect_id ) {
		?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="arc-inline-form">
			<input type="hidden" name="action" value="arc_deactivate_redirect" />
			<input type="hidden" name="redirect_id" value="<?php echo esc_attr( (string) $redirect_id ); ?>" />
			<?php wp_nonce_field( 'arc_deactivate_redirect_nonce', '_wpnonce' ); ?>
			<button
				type="submit"
				class="button button-small"
				title="<?php esc_attr_e( 'Deactivate this redirect in Rank Math', 'auto-redirect-cleaner' ); ?>"
				data-arc-confirm="<?php esc_attr_e( 'Deactivate this redirect in Rank Math?', 'auto-redirect-cleaner' ); ?>"
			>
				<span class="dashicons dashicons-no"></span>
				<span class="screen-reader-text"><?php esc_html_e( 'Deactivate', 'auto-redirect-cleaner' ); ?></span>
			</button>
		</form>
		<?php
	}

	/**
	 * Renders the Rank Math status badge.
	 *
	 * @param string $status Redirect status.
	 */
	private function render_status_badge( $status ) {
		$labels = array(
			'active'   => __( 'Active', 'auto-redirect-cleaner' ),
			'inactive' => __( 'Inactive', 'auto-redirect-cleaner' ),
			'trashed'  => __( 'Trashed', 'auto-redirect-cleaner' ),
		);
		$label  = isset( $labels[ $status ] ) ? $labels[ $status ] : $status;

		printf(
			'<span class="arc-badge arc-badge-%1$s">%2$s</span>',
			esc_attr( 'active' === $status ? 'success' : 'danger' ),
			esc_html( $label )
		);
	}

	/**
	 * Renders a list of path access counts.
	 *
	 * @param array $rows Objects with old_url and access_count properties.
	 */
	private function render_access_list( $rows ) {
		if ( empty( $rows ) ) {
			echo '<p>' . esc_html__( 'No data available.', 'auto-redirect-cleaner' ) . '</p>';

			return;
		}

		echo '<ol>';

		foreach ( $rows as $row ) {
			printf(
				'<li><code>%1$s</code> (%2$s)</li>',
				esc_html( (string) $row->old_url ),
				esc_html(
					sprintf(
						/* translators: %s: number of redirect hits. */
						_n( '%s hit', '%s hits', (int) $row->access_count, 'auto-redirect-cleaner' ),
						number_format_i18n( (int) $row->access_count )
					)
				)
			);
		}

		echo '</ol>';
	}

	/**
	 * Renders the log pagination.
	 *
	 * @param int    $page        Current page.
	 * @param int    $total_pages Total number of pages.
	 * @param int    $total       Total number of rows.
	 * @param string $search      Current search term.
	 */
	private function render_pagination( $page, $total_pages, $total, $search ) {
		$links = paginate_links(
			array(
				'base'      => add_query_arg(
					array(
						'page'  => self::MENU_SLUG,
						'paged' => '%#%',
						's'     => $search,
					),
					admin_url( 'admin.php' )
				),
				'format'    => '',
				'prev_text' => '&laquo;',
				'next_text' => '&raquo;',
				'total'     => $total_pages,
				'current'   => $page,
			)
		);

		if ( ! $links ) {
			return;
		}

		printf(
			'<div class="tablenav bottom"><div class="tablenav-pages"><span class="displaying-num">%1$s</span>%2$s</div></div>',
			esc_html(
				sprintf(
					/* translators: %s: number of redirect hits. */
					_n( '%s hit', '%s hits', $total, 'auto-redirect-cleaner' ),
					number_format_i18n( $total )
				)
			),
			wp_kses_post( $links )
		);
	}

	/**
	 * Returns a sanitized value from the query string.
	 *
	 * The dashboard reads display-only parameters, which do not change state.
	 *
	 * @param string $key Query parameter name.
	 * @return string
	 */
	private function get_query_string( $key ) {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended
		if ( ! isset( $_GET[ $key ] ) || is_array( $_GET[ $key ] ) ) {
			return '';
		}

		return sanitize_text_field( wp_unslash( $_GET[ $key ] ) );
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
	}

	/**
	 * Returns a value with the given suffix when it could be interpreted as a formula.
	 *
	 * @param mixed $value Raw CSV cell value.
	 * @return string
	 */
	private function sanitize_csv_cell( $value ) {
		$value = (string) $value;

		if ( '' !== $value && false !== strpos( "=+-@\t\r", $value[0] ) ) {
			return "'" . $value;
		}

		return $value;
	}

	/**
	 * Stops the request when the current user cannot manage the plugin.
	 */
	private function assert_capability() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to manage this plugin.', 'auto-redirect-cleaner' ) );
		}
	}

	/**
	 * Redirects back to the dashboard with a notice code.
	 *
	 * @param string $message Notice code.
	 */
	private function redirect_with_message( $message ) {
		wp_safe_redirect(
			add_query_arg(
				array(
					'page'    => self::MENU_SLUG,
					'message' => $message,
				),
				admin_url( 'admin.php' )
			)
		);
		exit;
	}
}
