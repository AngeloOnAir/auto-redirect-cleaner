# Changelog

All notable changes to this project are documented here.
Format based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/).

## [Unreleased]

### Added
- GPL-2.0 license file and complete plugin header (License, License URI, Text Domain, Domain Path, Plugin URI).
- Composer tooling with WordPress Coding Standards, PHPCompatibilityWP and PHPUnit.
- Coding standards configuration, with temporary per-file suppressions for the legacy classes, to be removed as each class is refactored.
- `ARC_DB_VERSION` constant, independent from the plugin version.
- `ARC_PLUGIN_FILE` constant.

### Changed
- Plugin version is now read from the plugin header (single source of truth).
- Minimum requirements raised to WordPress 6.5 and PHP 7.4.
- Activation now stores the database schema version.
- Uninstall now removes the `arc_db_version` option.
- Source files reformatted according to the WordPress Coding Standards (tabs, spacing, array syntax).

### Removed
- Dead code: `ARC_DB::get_last_access_time_for_url()`, `ARC_Analyzer::get_logged_redirects()`, the unused `ARC_Analyzer` constructor and the unused `$unused_urls` variable.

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
