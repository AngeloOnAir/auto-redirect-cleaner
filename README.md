# Auto Redirect Cleaner

[![CI](https://github.com/AngeloOnAir/auto-redirect-cleaner/actions/workflows/ci.yml/badge.svg)](https://github.com/AngeloOnAir/auto-redirect-cleaner/actions/workflows/ci.yml)

WordPress plugin that analyzes and optimizes the redirects managed by [Rank Math](https://rankmath.com/).

It integrates natively with Rank Math through internal hooks to record every redirect "hit" in real time, then provides a dashboard to identify unused redirects, highlight redirects to the homepage, show statistics, Top 5 most used redirects, and a log with URL, HTTP code, referrer and user agent, with CSV export.

## Requirements

- WordPress 6.5+
- PHP 7.4+
- Rank Math SEO (required plugin)

## Installation

1. Download the latest release from the [Releases](../../releases) page, or clone this repository.
2. Upload the plugin folder to `/wp-content/plugins/`.
3. Activate the plugin through the WordPress "Plugins" screen.
4. Configure from the "Redirect Cleaner" menu in the WordPress admin.

## Data and privacy

Redirect hits are stored in a dedicated database table (`{prefix}arc_redirect_logs`).
Each record contains the requested URL, the destination URL, the HTTP status code, the
timestamp, the user agent and the referrer. No IP addresses are stored.

Logged data is kept according to the retention setting (90 days by default; `0` keeps it
forever), enforced by a daily scheduled cleanup that also runs when the setting changes.
Bot and monitoring requests are logged by default and can be excluded from the settings.
The table, the options and the scheduled job are removed on uninstall.

## Development

The plugin has no runtime dependencies. Development tooling is installed with Composer, while the WordPress test environment is managed by `@wordpress/env` (Docker required):

```bash
composer install
npm install
npx wp-env start
```

Available scripts:

| Command | Description |
| --- | --- |
| `composer phpcs` | Coding standards check. |
| `composer phpcs:debt` | Shows every violation, including the temporary suppressions. |
| `composer phpcbf` | Auto-fixes coding standards violations. |
| `npm test` | Runs the PHPUnit suite inside the wp-env test environment. |
| `composer test` | Runs PHPUnit directly, when `WP_TESTS_DIR` points to the WordPress test suite. |

The legacy classes still carry file-level `phpcs:disable` annotations for the
sniffs that will be addressed by the 1.0 refactor. `composer phpcs:debt` ignores
those annotations and reports the full, unfiltered list.

The plugin targets WordPress 6.5+ and PHP 7.4+. The coding standards are checked
against the `WordPress` ruleset plus `PHPCompatibilityWP` for PHP 7.4.

### Automated tests

`tests/` contains integration tests that run on the real WordPress test suite,
so the database schema, the migrations, the logger hooks, the analyzer and the
settings are exercised against WordPress and MySQL instead of stubs.

```bash
npx wp-env start
npm test
```

`.wp-env.json` maps the plugin into a WordPress environment running PHP 7.4;
`npm test` runs PHPUnit in the `tests-cli` container. Use `npx wp-env stop` to
shut the containers down and `npm run env:clean` to reset them.

### Translations

The `.pot` template lives in `languages/` and is verified in CI. Regenerate it
after adding or changing strings (WP-CLI 2.11+):

```bash
wp i18n make-pot . languages/auto-redirect-cleaner.pot \
  --domain=auto-redirect-cleaner \
  --exclude=vendor,node_modules,.git,.github \
  --skip-js \
  --headers='{"Report-Msgid-Bugs-To":"https://github.com/AngeloOnAir/auto-redirect-cleaner/issues"}'
```

### Continuous integration

`.github/workflows/ci.yml` runs on every push to `main` and on every pull
request:

- `php -l` on PHP 7.4, 8.0, 8.1, 8.2 and 8.3;
- `composer phpcs`;
- a check that `languages/auto-redirect-cleaner.pot` is up to date;
- the PHPUnit suite inside `wp-env`.

## Status

1.0 in development (current release: 0.5.0). Feedback and issues are welcome.

## License

GPL-2.0-or-later. See [LICENSE](LICENSE).

## Author

Angelo Cicchiello — [angelocicchiello.dev](https://angelocicchiello.dev) · [GitHub](https://github.com/AngeloOnAir)
