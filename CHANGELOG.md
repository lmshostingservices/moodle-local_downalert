# Changelog

## 1.3.0 - 2026-12-12

### Fixed
- The server monitor now sends alerts when the site is down. Before, with the `--moodle-url` and `--token` setup it fetched its settings from Moodle on every run and stopped when Moodle did not answer, so it never alerted during an outage. It now keeps a copy of the settings on the server and uses it when the site is down.
- The `--moodle-url` setup now checks the site you give it. Before, it only checked sites returned by an lms-labs.com auto-discovery service that no longer exists, so it reported "No sites to monitor".
- The cron check reads the right setting (`tool_task/lastcronstart`) and the right `task_log` column.
- The failed-tasks check in the monitor never ran (it tested whether a PHP file was executable).

### Changed
- The monitor sends its results to the site (`monitor_api.php`), which keeps them in moodledata. Nothing is written into the plugin folder any more, so the code folder can stay read-only.
- Each site only receives its own results, so admins of one site never see other sites on the same server.
- The health endpoint (`ping.php`) and the monitor endpoint always need the health token. Upgrading creates a token if a site had none.
- The health endpoint no longer returns lines from the PHP error log.
- Early-warning emails go through Moodle's own mail settings instead of PHP `mail()`.
- The health report is a Mustache template with language strings and scoped CSS; all page text is translatable.
- Moodle 4.5 to 5.3 supported. Moodle Plugin CI runs on GitHub; the code checker and PHPDoc checker pass with no errors or warnings. PHPUnit tests added.
- README rewritten: requirements, setup, what the monitor runs on the server, privacy.

### Removed
- The lms-labs.com auto-discovery (daily "Register site" task and the API key setting). It sent the site URL, folders and token to a service that no longer exists. The plugin now sends nothing to LMS Labs or any other outside service.
- Build files that should not ship: BUILD_INFO.json, VERSION.txt, an empty thirdpartylibs.xml and a placeholder status.json.

## 1.2.6 - 2026-07-23
- Upgrade savepoint only. No other change.

## 1.2.0 to 1.2.5 - 2026-05-30
- Swap use is no longer a warning (the system keeps cold pages in swap on healthy servers).
- Any 4xx answer triggers a check of /login/index.php; when the login page answers, the site counts as up.
- With no health endpoint configured, the monitor checks /login/index.php instead of the front page, so sites with guest access off no longer show a warning.

## 1.1.0 to 1.1.8 - 2026-05
- Diagnostics: cron check isolated from other failures, OPcache "warming up" state, unreadable PHP error log no longer reported as a problem.
- The monitor runs from the web server user's crontab, so its files have the right owner.
- HTTP 4xx answers count as a warning, not as "down", and never as "PHP-FPM not running".
- The monitor can read its settings from the plugin settings page (`--moodle-url`, `--token`).

## 1.0.1 to 1.0.9 - 2026-05
- First releases: health endpoint, early-warning task, standalone server monitor with 32 root-cause rules, health report page.
