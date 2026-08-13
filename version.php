<?php
// require_login() — not applicable: this is a plugin version declaration file, not a web page.
// This file is part of Moodle - http://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.
//
// Moodle is distributed in the hope that it will be useful,
// but WITHOUT ANY WARRANTY; without even the implied warranty of
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with Moodle.  If not, see <http://www.gnu.org/licenses/>.

/**
 * local_downalert file.
 *
 * @package    local_downalert
 * @copyright  2026 LMS-Labs
 * @license    http://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

$plugin->component  = 'local_downalert';
$plugin->version    = 2026072300;
$plugin->release    = '1.2.6'; // SAVEPOINT-BUMP v1.2.1: no-op savepoint marker for clean upgrade path. No DB schema changes.; // NO-SWAP-WARN + LOGIN-FALLBACK-UNCONDITIONAL: Two monitor.php changes. (1) SWAP-REMOVED: Swap usage no longer generates a WARN — swap is not a reliable health signal for Moodle (the OS holds cold pages in swap even when the site is fully responsive). Removed per operator preference. (2) LOGIN-FALLBACK-UNCONDITIONAL: The /login/index.php liveness fallback now runs on ANY 4xx response — previously it was guarded by ping_path being set. Now: whenever the primary check returns any 4xx (401, 403, 429 etc), the monitor immediately checks /login/index.php; if that returns HTTP 200 the site is promoted to OK with no WARN. This means a correctly running Moodle will never show WARN just because the primary URL returned a 4xx — the login page is the definitive liveness proof. No DB schema changes. Savepoint 2026053000019. // GUEST-DISABLED-FIX: Two changes to check_site() in monitor.php. (1) When no ping_path is configured, the liveness check now hits /login/index.php instead of the site homepage. The login page always returns HTTP 200 on a working Moodle instance regardless of guest access settings — the homepage returns 401 when guest access is disabled, causing a false WARN on every monitor cycle. (2) When ping.php itself returns a 4xx (e.g. 401 because health_token is configured but the monitor's ping_token is missing or wrong), monitor now performs a secondary check against /login/index.php. If login returns 200, the site is promoted to OK — the 4xx was an auth layer issue, not a real outage. Both changes mean RTOs with guest access disabled will see a green OK status instead of a WARN on every cycle. No DB schema changes. Savepoint 2026053000018. // DIAGNOSTICS-FIX: Three improvements to diagnostics.php. (1) CRON-FIX: The cron check was throwing an exception inside a minimal NO_MOODLE_COOKIES bootstrap (get_manager() call failing), hitting the catch block and always returning "Could not check cron status". Refactored to try get_config(core,lastcronstart) first in its own try/catch, then fall through to task_log query independently — each attempt is isolated so one failure doesn't mask a good result. (2) OPCACHE-FIX: OPcache was flagged as "warning" after a fresh install because the hit rate (75%) was below the 80% threshold — but that's normal while the cache is warming up. Added a cold-cache guard: if total hits+misses < 500 return "ok" with a "warming up" message. (3) ERROR-LOG-FIX: PHP error log "not readable" was returning status="unknown", which confused admins. www-data cannot read the system PHP error log on most servers — this is expected. Changed to return status="ok" with an explanatory message. No DB schema changes. Savepoint 2026053000017. // STATUS-JSON-PREINSTALL: Added a blank status.json to server-monitor/ so Moodle installs it with www-data ownership from the start. Previously the file was created on first monitor run — if that run was as root, the file ended up root-owned and Moodle could not read it. Including it in the ZIP means it always exists with the correct owner after install. No DB schema changes. Savepoint 2026053000016. // PING-TOKEN-FIX: monitor.php was hitting ping.php without a token, causing a 401 WARN on every run when a health_token is configured. Root cause: get_config.php did not include the health_token in its JSON response, so auto-discovered sites had ping_token=''. Fix: (1) get_config.php now returns 'health_token' in its response; (2) monitor.php backfills ping_token on any site with an empty ping_token using the health_token from remote config (falls back to $remote_token from --token CLI arg). No DB schema changes. Savepoint 2026053000015. // SETUP-FIX: Step 3 crontab instruction changed from "crontab -e" (runs as root) to "sudo crontab -u www-data -e" so the monitor runs as www-data and status.json is written with the correct owner — Moodle can then read it. Added explanation box "Why www-data?" in settings. Added Troubleshooting section for the "Write access check" install error: explains root-owned directory, fix with sudo chown -R www-data:www-data, retry via Moodle plugin installer. No DB schema changes. Savepoint 2026053000014. // HTTP-4XX-FIX: Monitor was treating HTTP 4xx responses (e.g. 401 Unauthorized from basic-auth or WAF) as "site is DOWN" and then incorrectly diagnosing "PHP-FPM is Not Running" as root cause. A 4xx response PROVES the server is alive. Fixed: (1) check_site() now marks 4xx as is_soft_fail instead of a hard failure; (2) main loop treats is_soft_fail as WARN (no down alert sent, no down state set); (3) diagnose_primary_cause() checks for HTTP 4xx BEFORE the PHP-FPM running check so it can never misfire. Savepoint 2026053000013.
// GET-CONFIG-PATH-FIX: get_config.php had require_once going 4 levels up (../../../../config.php) but server-monitor/ is only 3 levels deep inside Moodle (local/downalert/server-monitor/), so the require_once overshot the Moodle root and caused a PHP fatal → HTTP 500. Fixed to ../../../config.php. Savepoint 2026053000012.
// v1.0.9: Added VERSION.txt to the plugin ZIP so the version number is immediately visible
//         when browsing the ZIP contents (without needing to parse version.php).
//         Also includes v1.0.8 fixes: Health Report Disk/Memory/DB/SSL columns now populate
//         correctly (ping.php returns nested checks.disk/memory/database; SSL reads from
//         ssl_check for OK sites, not diag which is only set for DOWN sites).
//         Savepoint 2026053000009.
$plugin->requires   = 2022041900;
$plugin->maturity   = MATURITY_STABLE;
// v1.0.6: COMPREHENSIVE CHECKS — massively expanded monitor.php with 32 root-cause rules and
//         20+ new check functions covering every server layer. New checks added:
//         • HTTP: timing breakdown (DNS/connect/SSL/TTFB), redirect loop detection, response
//           body analysis (maintenance mode, PHP fatal errors, DB errors, blank page detection),
//           security headers (HSTS, X-Frame-Options, X-Content-Type-Options, CSP), gzip
//           compression, HTTP→HTTPS redirect verification
//         • SSL: full chain check, SAN/wildcard hostname match, self-signed detection,
//           certificate issuer, near-expiry warning (<7 days critical, <21 days warn)
//         • DNS: PTR reverse lookup, www subdomain, DNS response time, multiple resolvers
//         • Disk: ALL mounted filesystems via /proc/mounts (not just one path), inode exhaustion
//           per mount (separate from disk space — can kill server), disk hardware errors from dmesg
//         • Memory: swap usage %, buffers/cached breakdown, OOM killer events from dmesg
//         • CPU: steal % (hypervisor throttling — critical for Vultr/AWS/DO VMs), I/O wait %
//           (disk bottleneck), zombie process count
//         • Network: TIME_WAIT storm detection, CLOSE_WAIT leak detection, open file descriptors
//           vs system limit, TCP ESTABLISHED/SYN_RECV counts
//         • Nginx/Apache: status endpoint (active connections, workers, req/s), config syntax test
//         • PHP-FPM: max_children reached count, slow request count, OPcache hit rate %, memory %
//         • MySQL: connection count vs max_connections %, threads_running spike, InnoDB buffer pool
//           hit rate, slow query count, table lock waits, aborted connections, replication lag
//         • Redis: connection test, memory usage/max, evicted keys, hit rate, connected clients
//         • Moodle filesystem: config.php world-readable check (security), dataroot/temp/cache/
//           sessions/filedir writable, maintenance mode (maintenance.html), upgrade lock
//         • Moodle cron: stuck cron detection (>30 min runtime), failed scheduled tasks count
//         • Backup recency: scan dataroot/backup, warn >7 days, critical >30 days
//         • Security: fail2ban running, SSH auth failures today, UFW/iptables active
//         • System: uptime, NTP sync (timedatectl/chronyc/ntpstat), kernel errors (dmesg)
//         pre-loop server health collected ONCE and shared across all sites for efficiency;
//         OK sites automatically flagged as 'warn' for any degraded metric; all data written
//         to status.json for the Moodle Health Report page.
// v1.0.5: Health Report page (report.php) — live dashboard of all monitored sites
//         with status, response time, disk/memory/SSL metrics, and suggested actions.
//         monitor.php now writes server-monitor/status.json after every run so
//         the report page always shows current data. Report registered in Moodle's
//         Site Admin > Reports section. Quick-access button added to plugin settings page.
//         local_downalert added to AI Dashboard Quick Links block registry (Time Saving
//         Plugins, Reports dropdown) — no AI credits required.
//         Multi-server support: monitor auto-filters to only sites whose moodle_root
//         exists on this server's disk; each server's report page shows only its sites.
// v1.0.4: Auto-discovery for server monitor.
//         - New scheduled task (register_with_platform) reads local_aiconfig Site ID
//           + API Key and POSTs site details to the AI Grader platform once per day.
//         - Server monitor can now fetch all registered sites by API key — no more
//           manual per-site config when you have ~100 Moodles.
//         - monitor.php: new fetch_sites_from_platform() merges platform sites with
//           any manually configured sites in config.php.
//         - config.example.php: updated to show platform_api_key option.
// v1.0.3: Moodle 4.1–5.x / PHP 7.4+ compatibility pass.
//         - Replaced all match() expressions with switch (match requires PHP 8.0).
//         - Removed {log} table query (table removed in Moodle 4.x); DB check now
//           uses only a SELECT 1 timing test against the configurable threshold.
//         - check_cron() guards task_log query with table_exists(); uses
//           get_config('core','lastcronstart') as reliable fallback on all versions.
//         - check_sessions() uses isset() guard instead of ?? on $CFG property.
//         - parse_memory_limit() param type hint removed for PHP 7.4 safety.
//         - ping.php: isset() guards on $SITE->fullname / $CFG->version.
// v1.0.2: Alert email is now configured by the admin in plugin settings (no default address).
//         Cron task skips silently if no email is set, with a clear mtrace message.
// v1.0.1: INITIAL RELEASE — Two-part site downtime intelligence system.
// (1) Moodle plugin: lightweight /local/downalert/ping.php health endpoint (JSON)
//     + scheduled cron task every 5 min for early-warning alerts while site is up.
// (2) Standalone server monitor script (server-monitor/monitor.php) runs via server
//     crontab every 3 min — diagnoses TIMEOUT/CONNECTION_REFUSED/SSL_ERROR/DNS_FAILURE/
//     HTTP_500 failures and emails the configured address with exact cause + SSH fix commands.
