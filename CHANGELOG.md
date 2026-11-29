# Changelog

All notable changes to this project are documented here.
Format based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/).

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