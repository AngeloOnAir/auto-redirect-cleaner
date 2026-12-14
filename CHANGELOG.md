# Changelog

All notable changes to this project are documented here.
Format based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/).

## [1.0.0] - 2026-12-14

### Added
- GPL-2.0 license file and complete plugin header (License, License URI, Text Domain, Domain Path, Plugin URI).
- Composer tooling with WordPress Coding Standards, PHPCompatibilityWP and PHPUnit.
- Coding standards configuration, with temporary per-file suppressions for the legacy classes, to be removed as each class is refactored.
- `ARC_PLUGIN_FILE` constant and `ARC_DB_VERSION`, independent from the plugin version.
- Normalized `path` column with an index, for reliable grouping and matching of logged redirects.
- Index on `access_time` and migration runner based on `ARC_DB_VERSION` with a resumable, time-boxed path backfill.
- Table creation for every site on network activation and for newly initialized multisite sites.
- Database helpers: `get_last_access_map()`, `get_path_stats()`, `get_logs_batch()`, `delete_many()` and `purge_older_than()`.
- Self-healing table check on admin requests.
- Redirect logging now relies only on the documented `rank_math/redirection/add_query_string` filter plus `wp_redirect`, removing false positives from the undocumented `redirection_match` filter.
- `arc_after_log_redirect`, `arc_should_log_bots` and `arc_is_bot` extension hooks.
- Optional bot filtering (`arc_log_bots` option, enabled by default to match Rank Math hit counting).
- Analysis now considers every source of a redirection, not just the first one.
- `ARC_Analyzer::utc_to_local()` converts plugin dates (stored in UTC) to the site timezone.
- `arc_rank_math_redirects_limit` filter to raise the number of redirections loaded for analysis.
- Settings API options for the log retention window (`arc_retention_days`, 90 days by default, `0` keeps logs forever) and bot logging (`arc_log_bots`).
- Daily scheduled maintenance (`arc_daily_maintenance`) that purges expired log entries, also triggered when the retention setting changes.
- Network-wide activation, deactivation and new-site handling for the scheduled job.
- Settings screen with the retention window and bot logging options.
- Dedicated `assets/admin.css` and `assets/admin.js`, enqueued only on the plugin screens.
- Translation template (`languages/auto-redirect-cleaner.pot`) with the GitHub issue tracker as the bug-report address.
- GitHub Actions CI: PHP lint matrix (7.4—8.3), PHPCS and a check that the POT file is up to date.
- Integration test suite on the WordPress test suite (database schema, migrations, logger, analyzer, settings, activation and uninstall), run through `wp-env` with PHPUnit.
- `tests` CI job that starts the `wp-env` test environment and runs the PHPUnit suite.
- npm tooling (`@wordpress/env`, `.wp-env.json`, `phpunit.xml.dist`) for the local test environment.

### Changed
- Plugin version is now read from the plugin header (single source of truth).
- The plugin header description is now in English, matching the interface.
- Minimum requirements raised to WordPress 6.5 and PHP 7.4.
- Activation now stores the database schema version and handles network activation.
- Uninstall removes the `arc_db_version` option, the backfill options and the settings.
- Source files reformatted according to the WordPress Coding Standards (tabs, spacing, array syntax).
- The admin screens are fully translatable, escape every output, verify nonces and capabilities, and redirect with `wp_safe_redirect()`.
- CSV export streams the log in batches, adds a UTF-8 BOM and neutralizes spreadsheet formula injection.
- Admin notices replace the previous inline status messages, and the log page size is now 25 rows.
- Dashboard and log dates are converted from UTC to the site timezone before display.
- Log timestamps are now stored in UTC and compared against `UTC_TIMESTAMP()`.
- Log inserts truncate URLs and user agents to the column length and always populate the normalized path.
- Query ordering uses an explicit allow-list instead of `sanitize_sql_orderby()`.
- `ARC_Analyzer::normalize_path()` now delegates to the database layer, so there is a single normalization implementation.
- Existing rows keep their original timestamps; the path backfill runs in small batches and continues via a scheduled event.
- The logger only records 3xx responses, resets its state on every request and sanitizes host, request URI, user agent and referrer before storing them.
- 410/451 responses are not recorded as redirect hits, because Rank Math returns them before the redirect filter runs.
- Bot filtering now reads its preference from the settings layer instead of a hard-coded option lookup.
- Unused redirects are now detected against the whole log (grouped by normalized path) instead of the 1,000 oldest entries.
- Wildcard-style sources are matched with Rank Math's own comparison rules, falling back to a local implementation when the plugin is not loaded.
- "Most/least accessed" statistics group by normalized path instead of the full logged URL.

### Fixed
- Schema no longer relies on `datetime DEFAULT CURRENT_TIMESTAMP` (unsupported before MySQL 5.6.5).
- The `old_url` index prefix no longer risks exceeding the 767-byte limit on older MySQL/InnoDB versions.
- Homepage redirect detection now handles relative targets, query strings and trailing slashes.
- Plugin last-access dates are converted from UTC before display, instead of being shown as raw UTC.
- Saving the retention setting for the first time now purges expired logs immediately (`update_option()` delegates to `add_option()` when the option is missing).
- Checkbox settings are stored as `1`/`0`, so disabling bot logging works even when the option has never been saved.
- The request host is sanitized with an allowlist regex, avoiding HTML entities leaking into logged URLs.

### Removed
- Dead code: `ARC_DB::get_last_access_time_for_url()`, `ARC_Analyzer::get_logged_redirects()`, the unused `ARC_Analyzer` constructor and the unused `$unused_urls` variable.
- The `rank_math/redirection/redirection_match` hook, which also fires for redirects that do not match.

## [0.5.0] - 2026-11-29

### Added
- Upgrade routine for the plugin database table (dbDelta on version change).
- URL normalization helper for consistent matching between Rank Math redirects and plugin logs.
- Support for the current Rank Math redirections schema (`sources`, `header_code`).

### Changed
- Rank Math integration reworked: reads redirects from `rank_math_redirections` with serialized `sources`.
- Logger now hooks `rank_math/redirection/redirection_match` and `wp_redirect` to record only Rank Math redirects.
- Redirect deactivation uses `\RankMath\Redirections\DB::change_status()`.
- `ARC_PLUGIN_VERSION` aligned with the plugin header (`0.5.0`).

### Fixed
- Invalid SQL `PRIMARY_KEY  (id)` → `PRIMARY KEY (id)` (table was not being created).
- `wpdb::prepare()` called with empty argument list in `count_redirect_logs()`.
- Unsafe `sanitize_sql_orderby()` result handling (fallback to `access_time`).
- Unused-redirect detection no longer reports false positives due to URL slash mismatches.
- Version mismatch between plugin header (`0.5`) and `ARC_PLUGIN_VERSION` (`0.1`).

### Tested
- Logging of real Rank Math redirect hits (status code, referrer, user agent).
- Detection and one-click deactivation of unused redirects.
- Dashboard statistics, pagination and CSV export on WordPress 7.1.5 + Rank Math.
