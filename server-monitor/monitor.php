#!/usr/bin/env php
<?php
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
 * Site Down Alert — Standalone Server Monitor v1.0.6
 * ====================================================
 * Comprehensive health monitor for Moodle server infrastructure.
 * Runs on any Linux server via crontab every 3 minutes.
 * Works on Vultr, AWS, DigitalOcean, Hetzner, OVH, Google Cloud, Azure, etc.
 * @package    local_downalert
 * @copyright  2026 LMS-Labs
 * @license    http://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 *
 * Requirements: PHP 7.4+ CLI with the curl extension.
 *
 * CHECKS PERFORMED
 * ─── HTTP/HTTPS ─────────────────────────────────────────────────────────────
 *   HTTP status code, DNS lookup time, TCP connect time, SSL handshake time,
 *   TTFB, total response time. HTTP→HTTPS redirect working. Response body:
 *   maintenance mode, PHP fatal errors, expected Moodle content ("logintoken").
 *   Security headers: HSTS, X-Frame-Options, X-Content-Type-Options, CSP,
 *   Referrer-Policy. Gzip compression. Redirect loop detection. Abnormally
 *   small response body (blank page / PHP crash). Slow TTFB warning.
 *
 * ─── SSL Certificate ────────────────────────────────────────────────────────
 *   Expiry days (warn <21, critical <7, fatal <0). Subject CN / SAN wildcard
 *   match against hostname. Self-signed detection. OCSP stapling. Certificate
 *   issuer. Chain length. HSTS enforcement check.
 *
 * ─── DNS ────────────────────────────────────────────────────────────────────
 *   A/AAAA record resolution. DNS response time. PTR reverse DNS. Both www
 *   and bare domain resolving. Consistency across multiple resolvers.
 *
 * ─── Disk ───────────────────────────────────────────────────────────────────
 *   ALL mounted filesystems checked (/, /var, /tmp, /home, /opt, moodle paths).
 *   Inode exhaustion per mount — can kill server even with disk space free.
 *   Disk read/write hardware errors from dmesg. Moodle dataroot mount check.
 *
 * ─── Memory ─────────────────────────────────────────────────────────────────
 *   RAM usage %, available MB. Swap usage %, GB free. OOM killer events from
 *   dmesg (last 24h — find what the kernel killed). Buffers/cached breakdown.
 *
 * ─── CPU / Load ─────────────────────────────────────────────────────────────
 *   Load average 1/5/15min. CPU I/O wait % (disk bottleneck). CPU steal %
 *   (hypervisor stealing CPU — major issue on over-provisioned Vultr/AWS/DO).
 *   Zombie process count. CPU core count for load normalisation.
 *
 * ─── Network / Sockets ──────────────────────────────────────────────────────
 *   TCP socket states: TIME_WAIT, CLOSE_WAIT, ESTABLISHED, SYN_RECV counts.
 *   TIME_WAIT storm >500 (conntrack table at risk). CLOSE_WAIT leak >100
 *   (PHP or nginx not closing connections — causes port exhaustion).
 *   Open file descriptors vs system hard limit.
 *
 * ─── Web Server (Nginx / Apache) ────────────────────────────────────────────
 *   Process running. Worker count. Active connections. Accepts/s, requests/s
 *   from nginx_status or Apache server-status. Recent error log entries (last
 *   5 min). Config syntax test result (nginx -t / apache2ctl configtest).
 *
 * ─── PHP-FPM ────────────────────────────────────────────────────────────────
 *   Process running. Worker pool: active/total/max_used, saturation %. Listen
 *   queue. max_children reached count (worker exhaustion indicator). Slow
 *   requests. OPcache hit rate %, memory usage %, jit status. PHP error log
 *   recent entries. PHP-FPM slow log entries.
 *
 * ─── Database (MySQL / MariaDB / PostgreSQL) ────────────────────────────────
 *   Process running. Connection count vs max_connections %. Threads running vs
 *   connected (spike = queries piling up). Slow query count. InnoDB buffer
 *   pool hit rate (<95% = buffer pool too small). Table lock waits. Aborted
 *   connections. Replication lag seconds (if replica). MySQL error log entries.
 *   Database data directory disk usage.
 *
 * ─── Redis ──────────────────────────────────────────────────────────────────
 *   Process running. Connection test. Memory usage MB + max. Connected clients.
 *   Evicted keys (memory pressure). Hit rate %. Keyspace size.
 *
 * ─── Moodle Filesystem ──────────────────────────────────────────────────────
 *   config.php readable and valid. config.php NOT world-readable (security).
 *   Dataroot directory writable. temp/ writable. cache/ writable.
 *   sessions/ writable. filedir/ accessible. Maintenance mode (maintenance.html
 *   present in dataroot). Upgrade pending flag. Version file readable.
 *
 * ─── Moodle Cron / Tasks ────────────────────────────────────────────────────
 *   Cron not stuck (cron.php running >30 min = likely hung). Cron overdue
 *   (last run time from dataroot). Failed scheduled tasks count.
 *   Ad-hoc task queue size.
 *
 * ─── Backup Recency ─────────────────────────────────────────────────────────
 *   Newest backup file in dataroot/backup. Warn if >7 days. Critical if >30.
 *
 * ─── Security ───────────────────────────────────────────────────────────────
 *   Fail2ban running and active (jail status). SSH auth failures last hour
 *   (from /var/log/auth.log / /var/log/secure). config.php world-readable.
 *   UFW/iptables active.
 *
 * ─── System ─────────────────────────────────────────────────────────────────
 *   System uptime. NTP time sync (clock drift causes cron/session issues).
 *   dmesg critical errors (hardware failures, disk errors, kernel panics).
 *
 * The MINIMUM config.php is just two lines:
 *   'alert_email'      => 'you@yourdomain.com',
 *   'platform_api_key' => 'ak_xxxxxx',
 */

if (php_sapi_name() !== 'cli') {
    http_response_code(403);
    exit('CLI only');
}

// ── Config loading: remote (Moodle settings) or local file ───────────────────
// Preferred (v1.1.0+): pass --moodle-url and --token as CLI arguments.
//   monitor.php fetches its config from the Moodle plugin settings page
//   (stored in the database) — survives plugin upgrades with no local file needed.
//
// Fallback: local config.php in the same directory (legacy / manual setup).
//
// CLI usage examples:
//   php monitor.php --moodle-url=https://moodle.example.com --token=YOUR_HEALTH_TOKEN
//   php monitor.php                                      # falls back to local config.php
//
$opts = getopt('', ['moodle-url:', 'token:']);
$moodle_url   = isset($opts['moodle-url']) ? rtrim($opts['moodle-url'], '/') : null;
$remote_token = $opts['token'] ?? null;

if ($moodle_url && $remote_token) {
    // ── Remote config: fetch from Moodle plugin settings via HTTP ────────────
    $config_url = $moodle_url . '/local/downalert/server-monitor/get_config.php?token=' . urlencode($remote_token);
    echo "[" . date('Y-m-d H:i:s') . "] Fetching config from Moodle: {$moodle_url}\n";

    $ch = curl_init($config_url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => 10,
        CURLOPT_FOLLOWLOCATION => true,
    ]);
    $raw  = curl_exec($ch);
    $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err  = curl_error($ch);
    curl_close($ch);

    if ($err || $code !== 200) {
        echo "[ERROR] Could not fetch remote config (HTTP {$code}): {$err}\n";
        echo "        URL: {$config_url}\n";
        echo "        Check that the Moodle URL and token are correct.\n";
        exit(1);
    }

    $CONFIG = json_decode($raw, true);
    if (!is_array($CONFIG)) {
        echo "[ERROR] Remote config returned invalid JSON. Response:\n{$raw}\n";
        exit(1);
    }

    echo "[" . date('Y-m-d H:i:s') . "] Remote config loaded (alert_email="
        . ($CONFIG['alert_email'] ?? '(none)') . ", api_key="
        . (!empty($CONFIG['platform_api_key']) ? '***set***' : '(none)') . ").\n";

} else {
    // ── Local config file fallback ────────────────────────────────────────────
    $configfile = __DIR__ . '/config.php';
    if (!file_exists($configfile)) {
        echo "[ERROR] config.php not found.\n";
        echo "  Option A (recommended — no file needed after upgrades):\n";
        echo "    php monitor.php --moodle-url=https://moodle.example.com --token=YOUR_HEALTH_TOKEN\n";
        echo "    (Get your token from: Moodle → Site Admin → Plugins → Site Down Alert → Settings)\n";
        echo "  Option B (legacy): copy config.example.php to config.php and edit it.\n";
        exit(1);
    }
    $CONFIG = require $configfile;
}

// ═══════════════════════════════════════════════════════════════════════════════
// AUTO-DETECT server stack — fills in anything not set in config.php
// ═══════════════════════════════════════════════════════════════════════════════

$CONFIG = auto_detect_and_merge($CONFIG);

echo "[" . date('Y-m-d H:i:s') . "] Server stack detected: "
    . $CONFIG['_detected_webserver'] . " | "
    . $CONFIG['_detected_php_fpm'] . " | "
    . $CONFIG['_detected_db']
    . (!empty($CONFIG['_detected_redis']) ? " | Redis" : "")
    . "\n";

// ═══════════════════════════════════════════════════════════════════════════════
// AUTO-DISCOVERY: fetch registered sites from AI Grader platform
// ═══════════════════════════════════════════════════════════════════════════════

$sites = $CONFIG['sites'] ?? [];

if (!empty($CONFIG['platform_api_key'])) {
    $platform_sites = fetch_sites_from_platform(
        $CONFIG['platform_api_key'],
        $CONFIG['platform_url'] ?? 'https://lms-labs.com'
    );
    if ($platform_sites !== null) {
        $manual_urls   = array_column($sites, 'url');
        $local_count   = 0;
        $skipped_count = 0;

        foreach ($platform_sites as $ps) {
            if (in_array($ps['url'], $manual_urls)) continue;

            // MULTI-SERVER SUPPORT: only monitor sites whose moodle_root
            // exists on THIS server's filesystem.
            if (!empty($ps['moodle_root']) && !is_dir($ps['moodle_root'])) {
                $skipped_count++;
                continue;
            }

            $sites[] = $ps;
            $local_count++;
        }

        $msg = "[" . date('Y-m-d H:i:s') . "] Auto-discovery: "
             . $local_count . " local site(s) added from platform";
        if ($skipped_count > 0) {
            $msg .= ", {$skipped_count} skipped (belong to other servers)";
        }
        echo $msg . ". Total to check: " . count($sites) . ".\n";
    }
}

if (empty($sites)) {
    echo "[" . date('Y-m-d H:i:s') . "] No sites to monitor. "
        . "Set platform_api_key in config.php or add entries to the sites array.\n";
    exit(0);
}

// ═══════════════════════════════════════════════════════════════════════════════
// PING TOKEN BACKFILL
// If get_config.php returned a health_token (v1.1.5+), apply it as the
// ping_token for any site that doesn't already have one.  This fixes the
// 401 WARN that occurred when the monitor hit ping.php without a token
// because the platform auto-discovery API never had access to the token.
// ═══════════════════════════════════════════════════════════════════════════════
$remote_health_token = $CONFIG['health_token'] ?? ($remote_token ?? '');
if (!empty($remote_health_token)) {
    foreach ($sites as &$site) {
        if (empty($site['ping_token'])) {
            $site['ping_token'] = $remote_health_token;
        }
    }
    unset($site);
}

// ═══════════════════════════════════════════════════════════════════════════════
// PRE-LOOP: comprehensive server-level health (collected once, shared by all sites)
// ═══════════════════════════════════════════════════════════════════════════════

$server_health = collect_server_health($CONFIG);
echo "[" . date('Y-m-d H:i:s') . "] Server health: "
    . "disk=" . $server_health['disk_summary']['worst_pct'] . "% "
    . "mem=" . $server_health['memory']['used_pct'] . "% "
    . "swap=" . $server_health['swap']['used_pct'] . "% "
    . "load=" . $server_health['load']['avg1'] . " "
    . "steal=" . $server_health['cpu']['steal_pct'] . "% "
    . "iowait=" . $server_health['cpu']['iowait_pct'] . "%\n";

// ═══════════════════════════════════════════════════════════════════════════════
// MAIN LOOP — check each site
// ═══════════════════════════════════════════════════════════════════════════════

$state       = load_state($CONFIG['state_file'] ?? '/tmp/sitedown_state.json');
$run_results = [];

foreach ($sites as $site) {
    echo "[" . date('Y-m-d H:i:s') . "] Checking: {$site['url']}\n";

    $result = check_site($site, $CONFIG['thresholds'] ?? []);

    // ── Build per-site result record for status.json ──────────────────────────
    $site_result = [
        'url'               => $site['url'],
        'name'              => $site['name'] ?? $site['url'],
        'status'            => 'ok',
        'http_code'         => $result['http_code'],
        'response_ms'       => $result['duration_ms'],
        'timing'            => $result['timing']      ?? [],
        'body_check'        => $result['body_check']  ?? [],
        'sec_headers'       => $result['sec_headers'] ?? [],
        'ssl_check'         => $result['ssl_check']   ?? [],
        'error_type'        => $result['error_type'],
        'error_detail'      => $result['error_detail'],
        'last_check'        => date('Y-m-d H:i:s'),
        'primary_cause'     => null,
        'diag'              => null,
        'ping_data'         => null,
        'warnings'          => [],
    ];

    if ($result['ok']) {
        echo "  OK ({$result['duration_ms']}ms, HTTP {$result['http_code']})\n";

        // Collect warnings from ping data
        if (!empty($result['ping_data'])) {
            $pd = $result['ping_data'];
            $site_result['ping_data'] = $pd;
        }

        // Collect warnings from body check
        $bc = $result['body_check'] ?? [];
        if (!empty($bc['in_maintenance'])) {
            $site_result['warnings'][] = 'Site is in Moodle maintenance mode';
            $site_result['status'] = 'warn';
        }
        if (!empty($bc['has_error'])) {
            $site_result['warnings'][] = 'PHP fatal error detected in response body';
            $site_result['status'] = 'warn';
        }
        if (!empty($bc['response_too_small'])) {
            $site_result['warnings'][] = 'Response body suspiciously small (possible blank page)';
            $site_result['status'] = 'warn';
        }
        if (!empty($bc['no_https_redirect'])) {
            $site_result['warnings'][] = 'HTTP does not redirect to HTTPS';
        }

        // SSL near-expiry warning
        $ssl = $result['ssl_check'] ?? [];
        if (!empty($ssl['expires_days']) && $ssl['expires_days'] < 21 && $ssl['expires_days'] >= 0) {
            $site_result['warnings'][] = "SSL expires in {$ssl['expires_days']} days";
            $site_result['status'] = 'warn';
        }

        // Slow TTFB warning
        $ttfb = $result['timing']['ttfb_ms'] ?? 0;
        if ($ttfb > 3000) {
            $site_result['warnings'][] = "Slow TTFB: {$ttfb}ms (Moodle may be struggling)";
            $site_result['status'] = 'warn';
        }

        // Server-level warnings (disk, memory, swap, CPU from pre-loop health)
        foreach (check_server_warnings($server_health, $CONFIG['thresholds'] ?? []) as $w) {
            $site_result['warnings'][] = $w;
            if ($site_result['status'] === 'ok') $site_result['status'] = 'warn';
        }

        // Ping endpoint health warnings
        if (!empty($result['ping_data'])) {
            $pd = $result['ping_data'];
            if (isset($pd['disk_used_pct']) && $pd['disk_used_pct'] >= 85) {
                $site_result['warnings'][] = "Moodle disk: {$pd['disk_used_pct']}% full";
                $site_result['status'] = 'warn';
            }
            if (isset($pd['mem_used_pct']) && $pd['mem_used_pct'] >= 85) {
                $site_result['warnings'][] = "Moodle server memory: {$pd['mem_used_pct']}% used";
                $site_result['status'] = 'warn';
            }
        }

        $run_results[] = $site_result;

        if (!empty($state[$site['url']]['down'])) {
            $downtime = time() - ($state[$site['url']]['down_since'] ?? time());
            send_recovery_email($site, $CONFIG, $result, $downtime);
            echo "  Recovery email sent\n";
        }

        if (!empty($site_result['warnings'])) {
            echo "  WARN: " . implode(', ', $site_result['warnings']) . "\n";
        }

        $state[$site['url']]['down'] = false;
        continue;
    }

    // ── Site returned 4xx (server IS alive — treat as WARN, not DOWN) ─────────
    // A 4xx response requires a running web server (and often PHP-FPM) to produce.
    // Common causes: basic auth, WAF, Moodle guest access disabled, rate-limiting.
    // Do NOT send a "site is down" alert for these — they are configuration
    // or access issues, not outages. Show a warning on the health report instead.
    if (!empty($result['is_soft_fail'])) {
        $http_code = $result['http_code'];
        $code_msgs = [
            401 => 'HTTP 401 — site requires authentication (basic auth, WAF, or Moodle guest access disabled). The server IS running.',
            403 => 'HTTP 403 — access denied by WAF, IP block, or Moodle permissions. The server IS running.',
            429 => 'HTTP 429 — rate-limiting active. The server IS running but throttling requests.',
        ];
        $warn_msg = $code_msgs[$http_code] ?? "HTTP {$http_code} — server responded with a client error. The server IS running.";
        $site_result['status']   = 'warn';
        $site_result['warnings'][] = $warn_msg;
        $run_results[] = $site_result;
        echo "  WARN (HTTP {$http_code} — server is alive): {$warn_msg}\n";
        // Clear any previous down state — site is responding
        $state[$site['url']]['down'] = false;
        continue;
    }

    // ── Site is DOWN ──────────────────────────────────────────────────────────
    echo "  FAIL {$result['error_type']}: {$result['error_detail']}\n";
    $site_result['status'] = 'down';

    $cooldown   = $CONFIG['alert_cooldown'] ?? 600;
    $last_alert = $state[$site['url']]['last_alert'] ?? 0;

    echo "  Running server diagnostics...\n";
    $diag = run_server_diagnostics($site, $CONFIG, $result, $server_health);
    $primary_cause = diagnose_primary_cause($result, $diag, $CONFIG);

    $state[$site['url']]['last_diag']          = $diag;
    $state[$site['url']]['last_primary_cause'] = $primary_cause;

    $site_result['diag']          = $diag;
    $site_result['primary_cause'] = $primary_cause;
    $run_results[] = $site_result;

    if ((time() - $last_alert) < $cooldown) {
        $remaining = $cooldown - (time() - $last_alert);
        echo "  Cooldown active ({$remaining}s remaining) — skipping email\n";

        if (empty($state[$site['url']]['down'])) {
            $state[$site['url']]['down_since'] = time();
        }
        $state[$site['url']]['down'] = true;
        continue;
    }

    if (empty($state[$site['url']]['down'])) {
        $state[$site['url']]['down_since'] = time();
    }
    $state[$site['url']]['down']       = true;
    $state[$site['url']]['last_alert'] = time();

    if (empty($CONFIG['alert_email'])) {
        echo "  [WARN] alert_email not set in config.php — skipping email.\n";
        continue;
    }

    send_down_alert($site, $CONFIG, $result, $diag);
    echo "  Alert email sent to {$CONFIG['alert_email']}\n";
}

save_state($CONFIG['state_file'] ?? '/tmp/sitedown_state.json', $state);

// ── Write status.json for the Moodle report page ──────────────────────────────
$ok_cnt   = count(array_filter($run_results, function ($r) { return $r['status'] === 'ok'; }));
$warn_cnt = count(array_filter($run_results, function ($r) { return $r['status'] === 'warn'; }));
$down_cnt = count(array_filter($run_results, function ($r) { return $r['status'] === 'down'; }));

$status_json = [
    'generated'     => date('Y-m-d H:i:s'),
    'generated_ts'  => time(),
    'server' => [
        'hostname'      => (string)(gethostname() ?: ''),
        'webserver'     => $CONFIG['_detected_webserver'] ?? '',
        'php_fpm'       => $CONFIG['_detected_php_fpm']   ?? '',
        'db'            => $CONFIG['_detected_db']         ?? '',
        'redis'         => $CONFIG['_detected_redis']      ?? '',
        'load_1'        => $server_health['load']['avg1']  ?? 0,
        'load_5'        => $server_health['load']['avg5']  ?? 0,
        'load_15'       => $server_health['load']['avg15'] ?? 0,
        'disk_used_pct' => $server_health['disk_summary']['worst_pct'] ?? 0,
        'mem_used_pct'  => $server_health['memory']['used_pct']        ?? 0,
        'swap_used_pct' => $server_health['swap']['used_pct']          ?? 0,
        'cpu_steal_pct' => $server_health['cpu']['steal_pct']          ?? 0,
        'cpu_iowait_pct'=> $server_health['cpu']['iowait_pct']         ?? 0,
        'uptime_days'   => $server_health['uptime']['days']            ?? null,
        'ntp_synced'    => $server_health['ntp']['synced']             ?? null,
        'health'        => $server_health,
    ],
    'summary' => [
        'total' => count($run_results),
        'ok'    => $ok_cnt,
        'warn'  => $warn_cnt,
        'down'  => $down_cnt,
    ],
    'sites' => $run_results,
];

$json_path = __DIR__ . '/status.json';
file_put_contents($json_path, json_encode($status_json, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
echo "[" . date('Y-m-d H:i:s') . "] Status saved to {$json_path}\n";
echo "[" . date('Y-m-d H:i:s') . "] Done. ({$ok_cnt} OK, {$warn_cnt} warn, {$down_cnt} down)\n";

// ═══════════════════════════════════════════════════════════════════════════════
// AUTO-DETECTION — detects server stack, fills gaps in user config
// ═══════════════════════════════════════════════════════════════════════════════

function auto_detect_and_merge(array $config): array {
    // ── PHP version & FPM ─────────────────────────────────────────────────────
    $php_fpm_service = 'php-fpm';
    $php_fpm_names   = [];
    $fpm_log         = '';

    $phpver = trim((string)shell_exec('php -r "echo PHP_MAJOR_VERSION.\'.\'.PHP_MINOR_VERSION;" 2>/dev/null'));
    if (preg_match('/^\d+\.\d+$/', $phpver)) {
        $versioned = "php{$phpver}-fpm";
        $php_fpm_service = $versioned;
        $php_fpm_names   = [$versioned, 'php-fpm'];
        if (is_readable("/var/log/php{$phpver}-fpm.log")) {
            $fpm_log = "/var/log/php{$phpver}-fpm.log";
        }
    } else {
        $php_fpm_names = ['php-fpm'];
    }

    if (empty($fpm_log) && is_readable('/var/log/php-fpm/error.log')) $fpm_log = '/var/log/php-fpm/error.log';
    if (empty($fpm_log) && is_readable('/var/log/php-fpm.log'))       $fpm_log = '/var/log/php-fpm.log';

    // ── PHP error log ─────────────────────────────────────────────────────────
    $php_error_log = '';
    $php_error_log_candidates = [
        '/var/log/php/error.log',
        '/var/log/php_errors.log',
        '/var/log/apache2/php_errors.log',
        '/tmp/php_errors.log',
    ];
    // Also try to get it from php.ini
    $ini_error_log = trim((string)shell_exec('php -r "echo ini_get(\'error_log\');" 2>/dev/null'));
    if (!empty($ini_error_log) && is_readable($ini_error_log)) {
        $php_error_log = $ini_error_log;
    } else {
        foreach ($php_error_log_candidates as $p) {
            if (is_readable($p)) { $php_error_log = $p; break; }
        }
    }

    // ── Web server ────────────────────────────────────────────────────────────
    $webserver_service = 'nginx';
    $webserver_names   = [];
    $webserver_log     = '';
    $webserver_access  = '';
    $webserver_status_url = '';

    foreach (['nginx' => 'nginx', 'apache2' => 'apache2', 'httpd' => 'httpd'] as $proc => $service) {
        $pid = trim((string)shell_exec("pgrep -x " . escapeshellarg($proc) . " 2>/dev/null"));
        if (!empty($pid)) {
            $webserver_service = $service;
            $webserver_names   = [$proc];
            break;
        }
    }
    foreach (['nginx', 'apache2', 'httpd'] as $ws) {
        if (!in_array($ws, $webserver_names)) $webserver_names[] = $ws;
    }

    $ws_error_candidates = [
        '/var/log/nginx/error.log',
        '/var/log/apache2/error.log',
        '/var/log/httpd/error_log',
    ];
    foreach ($ws_error_candidates as $p) {
        if (is_readable($p)) { $webserver_log = $p; break; }
    }

    $ws_access_candidates = [
        '/var/log/nginx/access.log',
        '/var/log/apache2/access.log',
        '/var/log/httpd/access_log',
    ];
    foreach ($ws_access_candidates as $p) {
        if (is_readable($p)) { $webserver_access = $p; break; }
    }

    // Web server status endpoint auto-detect
    if ($webserver_service === 'nginx') {
        foreach (['http://127.0.0.1/nginx_status', 'http://localhost/nginx_status'] as $try) {
            $ch = curl_init($try);
            curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 2]);
            $body = curl_exec($ch);
            curl_close($ch);
            if ($body && strpos($body, 'Active connections') !== false) {
                $webserver_status_url = $try;
                break;
            }
        }
    } elseif (in_array($webserver_service, ['apache2', 'httpd'])) {
        foreach (['http://127.0.0.1/server-status?auto', 'http://localhost/server-status?auto'] as $try) {
            $ch = curl_init($try);
            curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 2]);
            $body = curl_exec($ch);
            curl_close($ch);
            if ($body && strpos($body, 'Total Accesses') !== false) {
                $webserver_status_url = $try;
                break;
            }
        }
    }

    // ── Database ──────────────────────────────────────────────────────────────
    $db_service = 'mysql';
    $db_names   = [];
    $db_log     = '';

    foreach (['mysqld', 'mariadbd', 'mariadb', 'postgres'] as $proc) {
        $pid = trim((string)shell_exec("pgrep -x " . escapeshellarg($proc) . " 2>/dev/null"));
        if (!empty($pid)) {
            $db_service = $proc;
            $db_names   = [$proc];
            break;
        }
    }
    foreach (['mysqld', 'mariadbd', 'mariadb', 'postgres'] as $db) {
        if (!in_array($db, $db_names)) $db_names[] = $db;
    }

    $db_log_candidates = [
        '/var/log/mysql/error.log',
        '/var/log/mysqld.log',
        '/var/log/mariadb/mariadb.log',
        '/var/log/mysql.log',
    ];
    foreach ($db_log_candidates as $p) {
        if (is_readable($p)) { $db_log = $p; break; }
    }

    // ── Redis ─────────────────────────────────────────────────────────────────
    $redis_detected = '';
    $redis_pid = trim((string)shell_exec("pgrep -x redis-server 2>/dev/null"));
    if (!empty($redis_pid)) {
        $redis_detected = 'redis-server';
    }

    // ── PHP-FPM status URL ────────────────────────────────────────────────────
    $fpm_status_url = '';
    if (empty($config['fpm_status_url'])) {
        foreach (['http://127.0.0.1/fpm-status', 'http://localhost/fpm-status',
                  'http://127.0.0.1/php-fpm-status', 'http://localhost/php-fpm-status'] as $try_url) {
            $ch = curl_init($try_url);
            curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 2, CURLOPT_CONNECTTIMEOUT => 1]);
            $body = curl_exec($ch);
            $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
            curl_close($ch);
            if ($code === 200 && strpos((string)$body, 'active processes') !== false) {
                $fpm_status_url = $try_url;
                break;
            }
        }
    }

    // ── Merge: user config wins; auto-detect fills gaps ───────────────────────
    if (empty($config['processes'])) $config['processes'] = [];
    if (empty($config['processes']['webserver'])) $config['processes']['webserver'] = $webserver_names;
    if (empty($config['processes']['php_fpm']))   $config['processes']['php_fpm']   = $php_fpm_names;
    if (empty($config['processes']['database']))  $config['processes']['database']  = $db_names;

    // Redis process entry (optional — only if detected)
    if (!empty($redis_detected) && empty($config['processes']['redis'])) {
        $config['processes']['redis'] = ['redis-server'];
    }

    $auto_logs = [];
    if (!empty($webserver_log))  $auto_logs['nginx_error']  = $webserver_log;
    if (!empty($webserver_access)) $auto_logs['nginx_access'] = $webserver_access;
    if (!empty($fpm_log))        $auto_logs['php_fpm']      = $fpm_log;
    if (!empty($php_error_log))  $auto_logs['php_error']    = $php_error_log;
    if (!empty($db_log))         $auto_logs['mysql']        = $db_log;

    if (empty($config['logs'])) {
        $config['logs'] = $auto_logs;
    } else {
        foreach ($auto_logs as $key => $path) {
            if (empty($config['logs'][$key])) $config['logs'][$key] = $path;
        }
    }

    if (empty($config['fpm_status_url']) && !empty($fpm_status_url)) {
        $config['fpm_status_url'] = $fpm_status_url;
    }

    if (empty($config['webserver_status_url']) && !empty($webserver_status_url)) {
        $config['webserver_status_url'] = $webserver_status_url;
    }

    $default_thresholds = [
        'disk_warn_pct'     => 85,
        'disk_crit_pct'     => 95,
        'inode_warn_pct'    => 85,
        'inode_crit_pct'    => 95,
        'mem_warn_pct'      => 85,
        'mem_crit_pct'      => 95,
        'swap_warn_pct'     => 50,
        'swap_crit_pct'     => 80,
        'load_warn'         => 4.0,
        'load_crit'         => 10.0,
        'iowait_warn_pct'   => 20,
        'steal_warn_pct'    => 10,
        'ssl_warn_days'     => 21,
        'ssl_crit_days'     => 7,
        'ttfb_warn_ms'      => 3000,
        'fpm_pool_warn_pct' => 70,
        'fpm_pool_crit_pct' => 90,
        'time_wait_warn'    => 500,
        'close_wait_warn'   => 100,
        'check_timeout'     => 10,
        'mysql_conn_warn_pct' => 75,
        'mysql_conn_crit_pct' => 90,
        'redis_mem_warn_pct'  => 85,
        'backup_warn_days'    => 7,
        'backup_crit_days'    => 30,
    ];
    if (empty($config['thresholds'])) {
        $config['thresholds'] = $default_thresholds;
    } else {
        foreach ($default_thresholds as $k => $v) {
            if (!isset($config['thresholds'][$k])) $config['thresholds'][$k] = $v;
        }
    }

    $config['_detected_webserver'] = $webserver_service;
    $config['_detected_php_fpm']   = $php_fpm_service;
    $config['_detected_db']        = $db_service;
    $config['_detected_redis']     = $redis_detected;

    return $config;
}

// ═══════════════════════════════════════════════════════════════════════════════
// PLATFORM AUTO-DISCOVERY
// ═══════════════════════════════════════════════════════════════════════════════

function fetch_sites_from_platform(string $api_key, string $platform_url): ?array {
    $url = rtrim($platform_url, '/') . '/api/downalert/sites?api_key=' . urlencode($api_key);

    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => 10,
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
        CURLOPT_USERAGENT      => 'SiteDownAlert-Monitor/1.0.6',
        CURLOPT_HTTPHEADER     => ['Accept: application/json'],
    ]);

    $body   = curl_exec($ch);
    $code   = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $errno  = curl_errno($ch);
    $errmsg = curl_error($ch);
    curl_close($ch);

    if ($errno !== 0) {
        echo "[WARN] Platform auto-discovery failed (curl error {$errno}): {$errmsg}\n";
        return null;
    }
    if ($code !== 200) {
        echo "[WARN] Platform auto-discovery returned HTTP {$code}: {$body}\n";
        return null;
    }

    $data = json_decode($body, true);
    if (!is_array($data) || empty($data['ok']) || !isset($data['sites'])) {
        echo "[WARN] Platform auto-discovery: unexpected response format.\n";
        return null;
    }

    $result = [];
    foreach ($data['sites'] as $s) {
        $url = $s['url'] ?? '';
        if (empty($url)) continue;
        $result[] = [
            'name'        => parse_url($url, PHP_URL_HOST) ?: $url,
            'url'         => $url,
            'moodle_root' => $s['moodle_root'] ?? '',
            'dataroot'    => $s['dataroot']     ?? '',
            'ping_path'   => $s['ping_path']    ?? '/local/downalert/ping.php',
            'ping_token'  => $s['ping_token']   ?? '',
        ];
    }

    return $result;
}

// ═══════════════════════════════════════════════════════════════════════════════
// SITE CHECK — HTTP health check with comprehensive response analysis
// ═══════════════════════════════════════════════════════════════════════════════

function check_site(array $site, array $thresholds): array {
    $timeout = $thresholds['check_timeout'] ?? 10;

    $ping_url = '';
    if (!empty($site['ping_path'])) {
        $ping_url = rtrim($site['url'], '/') . $site['ping_path'];
        if (!empty($site['ping_token'])) {
            $ping_url .= '?token=' . urlencode($site['ping_token']);
        }
    }

    // GUEST-DISABLED-FIX (v1.1.8): When no ping_path is configured, use the Moodle
    // login page instead of the homepage as the liveness check. The login page always
    // returns HTTP 200 when Moodle is running, regardless of guest access settings.
    // The homepage returns 401 when guest access is disabled, causing a false WARN
    // on every monitor cycle — enabling guest mode just for monitoring is wrong.
    $login_url    = rtrim($site['url'], '/') . '/login/index.php';
    $url_to_check = !empty($ping_url) ? $ping_url : $login_url;

    $ch = curl_init($url_to_check);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => $timeout,
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_MAXREDIRS      => 5,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
        CURLOPT_USERAGENT      => 'SiteDownAlert-Monitor/1.0.6',
        CURLOPT_HTTPHEADER     => ['Accept: application/json, text/html', 'Accept-Encoding: gzip, deflate'],
        CURLOPT_ENCODING       => '',   // let curl decode gzip
        CURLOPT_HEADER         => true, // include response headers in output
    ]);

    $t0       = microtime(true);
    $response = curl_exec($ch);
    $duration = microtime(true) - $t0;
    $info     = curl_getinfo($ch);
    $errno    = curl_errno($ch);
    $errmsg   = curl_error($ch);
    curl_close($ch);

    // Separate headers from body
    $header_size = $info['header_size'] ?? 0;
    $headers_raw = substr((string)$response, 0, $header_size);
    $body        = substr((string)$response, $header_size);

    // Parse response headers into associative array
    $resp_headers = [];
    foreach (explode("\r\n", $headers_raw) as $line) {
        if (strpos($line, ':') !== false) {
            [$k, $v] = explode(':', $line, 2);
            $resp_headers[strtolower(trim($k))] = trim($v);
        }
    }

    // Timing breakdown in milliseconds
    $timing = [
        'dns_ms'         => (int)round(($info['namelookup_time']  ?? 0) * 1000),
        'connect_ms'     => (int)round(($info['connect_time']     ?? 0) * 1000),
        'ssl_ms'         => (int)round((($info['pretransfer_time']  ?? 0) - ($info['connect_time'] ?? 0)) * 1000),
        'ttfb_ms'        => (int)round(($info['starttransfer_time'] ?? 0) * 1000),
        'total_ms'       => (int)round($duration * 1000),
        'redirect_count' => (int)($info['redirect_count'] ?? 0),
        'download_bytes' => (int)strlen($body),
    ];

    // SSL details (captured from curl)
    $ssl_check = [];
    $host = parse_url($url_to_check, PHP_URL_HOST);
    if (!empty($host) && strpos($url_to_check, 'https://') === 0) {
        $ssl_check = check_ssl_detailed($host);
    }

    // Security headers analysis
    $sec_headers = [
        'hsts'             => !empty($resp_headers['strict-transport-security']),
        'x_frame_options'  => !empty($resp_headers['x-frame-options']),
        'x_content_type'   => !empty($resp_headers['x-content-type-options']),
        'referrer_policy'  => !empty($resp_headers['referrer-policy']),
        'csp'              => !empty($resp_headers['content-security-policy']),
        'compression'      => in_array($resp_headers['content-encoding'] ?? '', ['gzip', 'br', 'deflate']),
        'server_header'    => $resp_headers['server'] ?? '',
        'powered_by'       => $resp_headers['x-powered-by'] ?? '',
        'cache_control'    => $resp_headers['cache-control'] ?? '',
    ];

    // Body analysis (only for homepage, not ping endpoint)
    $body_check = [];
    if (!empty($body)) {
        $body_lower = strtolower(substr($body, 0, 8192)); // Only check first 8KB
        $body_len   = strlen($body);

        $body_check['response_size_bytes'] = $body_len;
        $body_check['response_too_small']  = ($body_len < 200 && ($info['http_code'] ?? 0) === 200);

        if (empty($site['ping_path'])) {
            // Homepage body checks
            $body_check['in_maintenance'] = (
                strpos($body_lower, 'in maintenance') !== false ||
                strpos($body_lower, 'under maintenance') !== false ||
                strpos($body_lower, 'site is currently undergoing') !== false ||
                strpos($body_lower, 'maintenance mode') !== false ||
                strpos($body_lower, 'back soon') !== false
            );
            $body_check['has_moodle_content'] = (
                strpos($body_lower, 'moodle') !== false ||
                strpos($body_lower, 'logintoken') !== false ||
                strpos($body_lower, 'username') !== false
            );
            $body_check['has_php_error'] = (
                strpos($body_lower, 'fatal error') !== false ||
                strpos($body_lower, 'parse error') !== false ||
                strpos($body_lower, 'call to undefined') !== false ||
                strpos($body_lower, 'uncaught exception') !== false ||
                strpos($body_lower, 'database error') !== false ||
                strpos($body_lower, 'connection refused') !== false
            );
            $body_check['has_db_error'] = (
                strpos($body_lower, 'mysql_connect') !== false ||
                strpos($body_lower, 'connection to server') !== false ||
                strpos($body_lower, 'moodle database') !== false ||
                strpos($body_lower, 'error in query') !== false
            );
            // Detect if it's a 200 but looks like an error page (Moodle error box)
            $body_check['moodle_error_page'] = (
                strpos($body_lower, 'error</h2>') !== false ||
                strpos($body_lower, 'class="errorbox"') !== false ||
                strpos($body_lower, 'class="alert-danger"') !== false
            );
        } else {
            // Ping endpoint checks
            $parsed = json_decode($body, true);
            if (is_array($parsed)) {
                $body_check['ping_valid_json']   = true;
                $body_check['ping_status']       = $parsed['status'] ?? 'unknown';
                $body_check['ping_moodle_ok']    = ($parsed['status'] ?? '') === 'ok';
            } else {
                $body_check['ping_valid_json']    = false;
            }
        }
    }

    // HTTP → HTTPS redirect check (if URL starts with http://)
    $body_check['no_https_redirect'] = false;
    if (strpos($site['url'], 'http://') === 0) {
        $https_url = 'https://' . substr($site['url'], 7);
        $ch2 = curl_init($site['url']);
        curl_setopt_array($ch2, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => 5,
            CURLOPT_NOBODY         => true,
            CURLOPT_FOLLOWLOCATION => false,
        ]);
        curl_exec($ch2);
        $redir_code = curl_getinfo($ch2, CURLINFO_HTTP_CODE);
        $redir_loc  = curl_getinfo($ch2, CURLINFO_REDIRECT_URL);
        curl_close($ch2);
        if (!in_array($redir_code, [301, 302, 307, 308]) ||
            strpos((string)$redir_loc, 'https://') !== 0) {
            $body_check['no_https_redirect'] = true;
        }
    }

    $result = [
        'ok'             => false,
        'http_code'      => $info['http_code'] ?? 0,
        'duration_ms'    => $timing['total_ms'],
        'timing'         => $timing,
        'error_type'     => null,
        'error_detail'   => null,
        'ping_data'      => null,
        'url_checked'    => $url_to_check,
        'timeout_secs'   => $timeout,
        'final_url'      => $info['url'] ?? $url_to_check,
        'body_check'     => $body_check,
        'sec_headers'    => $sec_headers,
        'ssl_check'      => $ssl_check,
        'redirect_count' => $timing['redirect_count'],
    ];

    // Parse ping endpoint JSON response
    if (!empty($body) && !empty($site['ping_path'])) {
        $parsed = @json_decode($body, true);
        if (is_array($parsed) && isset($parsed['status'])) {
            $result['ping_data'] = $parsed;
        }
    }

    // Error classification
    if ($errno === CURLE_OPERATION_TIMEOUTED) {
        $result['error_type']   = 'TIMEOUT';
        $result['error_detail'] = "No response after {$timeout} seconds";
    } elseif ($errno === CURLE_COULDNT_CONNECT) {
        $result['error_type']   = 'CONNECTION_REFUSED';
        $result['error_detail'] = 'Connection refused on port 80/443';
    } elseif (in_array($errno, [CURLE_SSL_CONNECT_ERROR, CURLE_SSL_CERTPROBLEM, CURLE_SSL_CIPHER, CURLE_SSL_CACERT])) {
        $result['error_type']   = 'SSL_ERROR';
        $result['error_detail'] = "SSL handshake failed: {$errmsg}";
    } elseif ($errno === CURLE_COULDNT_RESOLVE_HOST) {
        $result['error_type']   = 'DNS_FAILURE';
        $result['error_detail'] = 'DNS could not resolve hostname';
    } elseif ($errno === CURLE_TOO_MANY_REDIRECTS) {
        $result['error_type']   = 'REDIRECT_LOOP';
        $result['error_detail'] = 'Too many redirects — redirect loop detected';
    } elseif ($errno !== 0) {
        $result['error_type']   = 'CURL_ERROR_' . $errno;
        $result['error_detail'] = $errmsg;
    } elseif (($info['http_code'] ?? 0) >= 500) {
        $result['error_type']   = 'HTTP_' . $info['http_code'];
        $result['error_detail'] = "Server returned HTTP {$info['http_code']}";
        // Check body for specific Moodle error
        if (!empty($body_check['has_db_error'])) {
            $result['error_detail'] .= ' (database connection error detected in body)';
        }
    } elseif (($info['http_code'] ?? 0) === 0) {
        $result['error_type']   = 'NO_RESPONSE';
        $result['error_detail'] = 'No HTTP response received';
    } elseif (($info['http_code'] ?? 0) >= 400 && ($info['http_code'] ?? 0) < 500) {
        // 4xx — the server IS alive and responding. This is NOT a "site is down"
        // event; it is a soft/warn condition. Common legitimate cases:
        //   401 — basic auth, WAF auth, or Moodle guest access disabled
        //   403 — WAF rule, IP block, or Moodle locked-out
        //   429 — rate-limiting (server overloaded but running)
        // Mark is_soft_fail so the main loop treats this as WARN, not DOWN.
        $result['error_type']    = 'HTTP_' . ($info['http_code'] ?? 0);
        $result['error_detail']  = "Unexpected HTTP " . ($info['http_code'] ?? 0);
        $result['is_soft_fail']  = true;   // server is alive — do NOT send down alert
        // LOGIN-FALLBACK (v1.1.9): Any 4xx from the primary URL check triggers a
        // secondary liveness check against /login/index.php. The login page always
        // returns HTTP 200 on a working Moodle — regardless of guest-access settings,
        // WAF rules, or ping.php token configuration. If login returns 200 the site
        // is alive and the dashboard should show OK, not WARN.
        // This runs unconditionally (ping_path not required).
        $ch_lg = curl_init($login_url);
        curl_setopt_array($ch_lg, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => 5,
            CURLOPT_NOBODY         => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS      => 3,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
        ]);
        curl_exec($ch_lg);
        $login_code = (int)curl_getinfo($ch_lg, CURLINFO_HTTP_CODE);
        curl_close($ch_lg);
        if ($login_code === 200) {
            // Login page is accessible — site is alive. Promote to OK.
            $result['ok']                   = true;
            $result['is_soft_fail']         = false;
            $result['error_type']           = null;
            $result['error_detail']         = null;
            $result['site_alive_via_login'] = true;
        }
    } elseif (($info['http_code'] ?? 0) >= 200 && ($info['http_code'] ?? 0) < 400) {
        // Site responded — check if body indicates a problem
        if (!empty($body_check['has_php_error'])) {
            // PHP fatal error visible in page — still "down" from user perspective
            $result['error_type']   = 'PHP_FATAL_ERROR';
            $result['error_detail'] = 'PHP fatal error or database error in response body';
        } else {
            $result['ok'] = true;
        }
    } else {
        $result['error_type']   = 'HTTP_' . ($info['http_code'] ?? 0);
        $result['error_detail'] = "Unexpected HTTP " . ($info['http_code'] ?? 0);
    }

    return $result;
}

// ═══════════════════════════════════════════════════════════════════════════════
// PRE-LOOP SERVER HEALTH — comprehensive server-level checks (run once per cycle)
// ═══════════════════════════════════════════════════════════════════════════════

function collect_server_health(array $CONFIG): array {
    $thresholds = $CONFIG['thresholds'] ?? [];
    return [
        'disk_all'     => check_disk_all_mounts($thresholds),
        'disk_summary' => check_disk_summary($thresholds),
        'memory'       => check_memory(),
        'swap'         => check_swap(),
        'load'         => check_load($thresholds),
        'cpu'          => check_cpu_stats(),
        'inodes'       => check_inodes_all($thresholds),
        'sockets'      => check_socket_states($thresholds),
        'open_files'   => check_open_files($thresholds),
        'uptime'       => check_uptime(),
        'ntp'          => check_ntp_sync(),
        'zombies'      => check_zombie_processes(),
        'oom_events'   => check_oom_events(),
        'disk_errors'  => check_dmesg_disk_errors(),
        'processes'    => check_processes($CONFIG['processes'] ?? []),
        'fpm'          => check_fpm($CONFIG['fpm_status_url'] ?? '', $thresholds),
        'opcache'      => check_php_opcache($CONFIG['fpm_status_url'] ?? ''),
        'webserver'    => check_webserver_status($CONFIG['webserver_status_url'] ?? '', $CONFIG),
        'redis'        => !empty($CONFIG['_detected_redis']) ? check_redis($thresholds) : ['detected' => false],
        'security'     => check_security(),
    ];
}

/**
 * Returns an array of human-readable warning strings for things that are
 * degraded at the server level — used to flag OK sites as 'warn'.
 */
function check_server_warnings(array $health, array $thresholds): array {
    $warnings = [];
    $t = array_merge([
        'disk_warn_pct'   => 85, 'disk_crit_pct'   => 95,
        'inode_warn_pct'  => 85,
        'mem_warn_pct'    => 85, 'swap_warn_pct'   => 50,
        'load_warn'       => 4.0, 'steal_warn_pct'  => 10,
        'iowait_warn_pct' => 20, 'time_wait_warn'  => 500,
        'close_wait_warn' => 100,
    ], $thresholds);

    // Disk
    foreach ($health['disk_all'] ?? [] as $mount => $d) {
        if (($d['used_pct'] ?? 0) >= $t['disk_warn_pct']) {
            $warnings[] = "Disk {$mount}: {$d['used_pct']}% full ({$d['free_gb']}GB free)";
        }
    }
    // Inodes
    foreach ($health['inodes'] ?? [] as $mount => $in) {
        if (($in['used_pct'] ?? 0) >= $t['inode_warn_pct']) {
            $warnings[] = "Inodes {$mount}: {$in['used_pct']}% used";
        }
    }
    // Memory
    if (($health['memory']['used_pct'] ?? 0) >= $t['mem_warn_pct']) {
        $warnings[] = "Memory: {$health['memory']['used_pct']}% used ({$health['memory']['available_mb']}MB free)";
    }
    // Swap: deliberately not checked — swap usage is not a reliable signal
    // for Moodle site health (OS uses swap for cold pages; site can be fully
    // responsive even at 80%+ swap). Removed per operator preference.
    // Load
    if (($health['load']['avg1'] ?? 0) >= $t['load_warn']) {
        $warnings[] = "High load: {$health['load']['avg1']} (5min: {$health['load']['avg5']})";
    }
    // CPU steal
    if (($health['cpu']['steal_pct'] ?? 0) >= $t['steal_warn_pct']) {
        $warnings[] = "CPU steal: {$health['cpu']['steal_pct']}% — hypervisor is throttling this VM";
    }
    // I/O wait
    if (($health['cpu']['iowait_pct'] ?? 0) >= $t['iowait_warn_pct']) {
        $warnings[] = "I/O wait: {$health['cpu']['iowait_pct']}% — disk bottleneck";
    }
    // Socket states
    if (($health['sockets']['time_wait'] ?? 0) >= $t['time_wait_warn']) {
        $warnings[] = "TIME_WAIT sockets: {$health['sockets']['time_wait']} (possible conntrack exhaustion)";
    }
    if (($health['sockets']['close_wait'] ?? 0) >= $t['close_wait_warn']) {
        $warnings[] = "CLOSE_WAIT sockets: {$health['sockets']['close_wait']} (PHP/nginx connection leak)";
    }
    // OOM events
    if (($health['oom_events']['count'] ?? 0) > 0) {
        $warnings[] = "OOM killer fired {$health['oom_events']['count']} time(s) recently — processes were killed";
    }
    // Disk errors
    if (($health['disk_errors']['count'] ?? 0) > 0) {
        $warnings[] = "Disk hardware errors detected in kernel log — disk may be failing";
    }
    // NTP
    if (isset($health['ntp']['synced']) && !$health['ntp']['synced']) {
        $warnings[] = "NTP not synced — clock drift can cause Moodle cron and session issues";
    }
    // Zombies
    if (($health['zombies']['count'] ?? 0) >= 10) {
        $warnings[] = "Zombie processes: {$health['zombies']['count']} (parent process may be stuck)";
    }
    // FPM pool near-full
    if (($health['fpm']['pool_pct'] ?? 0) >= ($t['fpm_pool_warn_pct'] ?? 70)) {
        $warnings[] = "PHP-FPM pool: {$health['fpm']['pool_pct']}% workers busy";
    }
    // Redis
    if (!empty($health['redis']['detected']) && !empty($health['redis']['reachable'])) {
        if (($health['redis']['mem_pct'] ?? 0) >= ($t['redis_mem_warn_pct'] ?? 85)) {
            $warnings[] = "Redis memory: {$health['redis']['mem_pct']}% of max";
        }
        if (($health['redis']['evicted_keys'] ?? 0) > 0) {
            $warnings[] = "Redis evicted {$health['redis']['evicted_keys']} keys (out of memory)";
        }
    }

    return $warnings;
}

// ═══════════════════════════════════════════════════════════════════════════════
// SERVER DIAGNOSTICS — deep dive called when a site is DOWN
// ═══════════════════════════════════════════════════════════════════════════════

function run_server_diagnostics(array $site, array $CONFIG, array $check_result, array $server_health): array {
    $diag = [];

    // Reuse pre-collected server health
    $diag['processes']   = $server_health['processes'] ?? check_processes($CONFIG['processes'] ?? []);
    $diag['load']        = $server_health['load']      ?? check_load($CONFIG['thresholds'] ?? []);
    $diag['memory']      = $server_health['memory']    ?? check_memory();
    $diag['swap']        = $server_health['swap']      ?? check_swap();
    $diag['cpu']         = $server_health['cpu']       ?? check_cpu_stats();
    $diag['fpm']         = $server_health['fpm']       ?? check_fpm($CONFIG['fpm_status_url'] ?? '', $CONFIG['thresholds'] ?? []);
    $diag['opcache']     = $server_health['opcache']   ?? check_php_opcache($CONFIG['fpm_status_url'] ?? '');
    $diag['webserver']   = $server_health['webserver'] ?? check_webserver_status($CONFIG['webserver_status_url'] ?? '', $CONFIG);
    $diag['sockets']     = $server_health['sockets']   ?? check_socket_states($CONFIG['thresholds'] ?? []);
    $diag['open_files']  = $server_health['open_files']?? check_open_files($CONFIG['thresholds'] ?? []);
    $diag['oom_events']  = $server_health['oom_events']?? check_oom_events();
    $diag['disk_errors'] = $server_health['disk_errors']?? check_dmesg_disk_errors();
    $diag['zombies']     = $server_health['zombies']   ?? check_zombie_processes();
    $diag['uptime']      = $server_health['uptime']    ?? check_uptime();
    $diag['ntp']         = $server_health['ntp']       ?? check_ntp_sync();
    $diag['redis']       = $server_health['redis']     ?? (['detected' => false]);
    $diag['security']    = $server_health['security']  ?? check_security();

    // Per-site disk check (on moodle_root and dataroot mount)
    $disk_path = !empty($site['dataroot']) ? $site['dataroot']
               : (!empty($site['moodle_root']) ? $site['moodle_root'] : '/var');
    $diag['disk']      = check_disk($disk_path);
    $diag['disk_all']  = $server_health['disk_all'] ?? check_disk_all_mounts($CONFIG['thresholds'] ?? []);
    $diag['inodes']    = $server_health['inodes']   ?? check_inodes_all($CONFIG['thresholds'] ?? []);

    // SSL check
    $host = parse_url($site['url'], PHP_URL_HOST);
    $diag['ssl'] = !empty($host) ? check_ssl_detailed($host)
                 : ['checked' => false, 'status' => 'unknown'];

    // DNS deep check
    $diag['dns'] = !empty($host) ? check_dns_deep($host)
                 : ['resolves' => false, 'status' => 'unknown'];

    // Error logs (web server, PHP-FPM, PHP error log, MySQL)
    $diag['error_logs'] = read_recent_errors($CONFIG['logs'] ?? []);

    // Moodle-specific checks (only if we have a moodle_root)
    $diag['moodle_fs']      = check_moodle_filesystem($site);
    $diag['moodle_cron']    = check_moodle_cron($site);
    $diag['moodle_backup']  = check_moodle_backup($site, $CONFIG['thresholds'] ?? []);

    // MySQL deep check
    $diag['mysql'] = check_mysql_deep($CONFIG);

    // Webserver config test
    $diag['webserver_config'] = check_webserver_config($CONFIG);

    // Previous ping data if available
    if (!empty($check_result['ping_data'])) {
        $diag['ping_health'] = $check_result['ping_data'];
    }

    return $diag;
}

// ═══════════════════════════════════════════════════════════════════════════════
// CHECK FUNCTIONS — processes, disk, memory, load, SSL, DNS, FPM, logs, cron
// ═══════════════════════════════════════════════════════════════════════════════

function check_processes(array $process_groups): array {
    $results = [];
    foreach ($process_groups as $name => $pnames) {
        $running    = false;
        $pid        = null;
        $worker_cnt = 0;
        foreach ((array)$pnames as $pname) {
            $output = shell_exec("pgrep -x " . escapeshellarg($pname) . " 2>/dev/null");
            if (!empty(trim((string)($output ?? '')))) {
                $running    = true;
                $pid        = trim($output);
                // Count number of processes with this name
                $cnt = trim((string)shell_exec("pgrep -c -x " . escapeshellarg($pname) . " 2>/dev/null"));
                $worker_cnt = is_numeric($cnt) ? (int)$cnt : 1;
                break;
            }
        }
        $results[$name] = [
            'running'    => $running,
            'pid'        => $pid,
            'workers'    => $worker_cnt,
        ];
    }
    return $results;
}

function check_disk(string $path): array {
    if (!is_dir($path)) $path = dirname($path);
    if (!is_dir($path)) $path = '/';
    $free  = @disk_free_space($path);
    $total = @disk_total_space($path);
    if (!$total || $total <= 0) return ['used_pct' => 0, 'free_gb' => 0, 'status' => 'unknown'];
    $usedpct = round(($total - $free) / $total * 100, 1);
    $freegb  = round($free / 1024 / 1024 / 1024, 1);
    return [
        'used_pct' => $usedpct,
        'free_gb'  => $freegb,
        'total_gb' => round($total / 1024 / 1024 / 1024, 1),
        'path'     => $path,
        'status'   => $usedpct >= 95 ? 'critical' : ($usedpct >= 85 ? 'warning' : 'ok'),
    ];
}

function check_disk_all_mounts(array $thresholds): array {
    $results = [];
    $warn = $thresholds['disk_warn_pct'] ?? 85;
    $crit = $thresholds['disk_crit_pct'] ?? 95;

    // Read /proc/mounts for all local filesystems
    $skip_types = ['proc', 'sysfs', 'devtmpfs', 'devpts', 'tmpfs', 'cgroup', 'cgroup2',
                   'pstore', 'securityfs', 'debugfs', 'hugetlbfs', 'mqueue', 'fusectl',
                   'configfs', 'tracefs', 'binfmt_misc', 'squashfs', 'overlay', 'aufs'];

    if (is_readable('/proc/mounts')) {
        foreach (file('/proc/mounts') as $line) {
            $parts = preg_split('/\s+/', trim($line));
            $fstype = $parts[2] ?? '';
            $mount  = $parts[1] ?? '';
            if (in_array($fstype, $skip_types)) continue;
            if (empty($mount) || !is_dir($mount)) continue;

            $free  = @disk_free_space($mount);
            $total = @disk_total_space($mount);
            if (!$total || $total <= 0) continue;

            $usedpct = round(($total - $free) / $total * 100, 1);
            $freegb  = round($free / 1024 / 1024 / 1024, 1);
            $results[$mount] = [
                'used_pct' => $usedpct,
                'free_gb'  => $freegb,
                'total_gb' => round($total / 1024 / 1024 / 1024, 1),
                'fstype'   => $fstype,
                'status'   => $usedpct >= $crit ? 'critical' : ($usedpct >= $warn ? 'warning' : 'ok'),
            ];
        }
    } else {
        // Fallback: check common mount points
        foreach (['/', '/var', '/home', '/tmp', '/opt', '/data'] as $mp) {
            if (!is_dir($mp)) continue;
            $free  = @disk_free_space($mp);
            $total = @disk_total_space($mp);
            if (!$total) continue;
            $usedpct = round(($total - $free) / $total * 100, 1);
            $results[$mp] = [
                'used_pct' => $usedpct,
                'free_gb'  => round($free / 1024 / 1024 / 1024, 1),
                'total_gb' => round($total / 1024 / 1024 / 1024, 1),
                'status'   => $usedpct >= $crit ? 'critical' : ($usedpct >= $warn ? 'warning' : 'ok'),
            ];
        }
    }

    return $results;
}

function check_disk_summary(array $thresholds): array {
    $mounts  = check_disk_all_mounts($thresholds);
    $worst   = 0;
    $worst_m = '/';
    foreach ($mounts as $m => $d) {
        if (($d['used_pct'] ?? 0) > $worst) {
            $worst   = $d['used_pct'];
            $worst_m = $m;
        }
    }
    return ['worst_pct' => $worst, 'worst_mount' => $worst_m];
}

function check_inodes_all(array $thresholds): array {
    $results = [];
    $warn = $thresholds['inode_warn_pct'] ?? 85;
    $crit = $thresholds['inode_crit_pct'] ?? 95;

    // Use df -i to get inode usage
    $output = shell_exec("df -i 2>/dev/null");
    if (empty($output)) return $results;

    $lines = array_slice(explode("\n", trim($output)), 1); // skip header
    foreach ($lines as $line) {
        $parts = preg_split('/\s+/', trim($line));
        if (count($parts) < 6) continue;
        $inodes_total = (int)$parts[1];
        $inodes_used  = (int)$parts[2];
        $mount        = $parts[5] ?? '';
        if ($inodes_total <= 0 || empty($mount)) continue;
        $pct = round($inodes_used / $inodes_total * 100, 1);
        if ($pct < 1 && $mount !== '/') continue; // skip tiny/virtual filesystems
        $results[$mount] = [
            'used_pct' => $pct,
            'used'     => $inodes_used,
            'total'    => $inodes_total,
            'status'   => $pct >= $crit ? 'critical' : ($pct >= $warn ? 'warning' : 'ok'),
        ];
    }

    return $results;
}

function check_memory(): array {
    if (!is_readable('/proc/meminfo')) {
        return ['used_pct' => 0, 'available_mb' => 0, 'total_mb' => 0, 'status' => 'unknown'];
    }
    $mem = [];
    foreach (file('/proc/meminfo') as $line) {
        if (preg_match('/^(\w+):\s+(\d+)/', $line, $m)) $mem[$m[1]] = (int)$m[2];
    }
    $total     = $mem['MemTotal']     ?? 0;
    $available = $mem['MemAvailable'] ?? ($mem['MemFree'] ?? 0);
    $buffers   = $mem['Buffers']      ?? 0;
    $cached    = $mem['Cached']       ?? 0;
    $usedpct   = $total > 0 ? round(($total - $available) / $total * 100, 1) : 0;
    return [
        'used_pct'     => $usedpct,
        'available_mb' => (int)round($available / 1024),
        'total_mb'     => (int)round($total / 1024),
        'buffers_mb'   => (int)round($buffers / 1024),
        'cached_mb'    => (int)round($cached / 1024),
        'status'       => $usedpct >= 95 ? 'critical' : ($usedpct >= 85 ? 'warning' : 'ok'),
    ];
}

function check_swap(): array {
    if (!is_readable('/proc/meminfo')) {
        return ['used_pct' => 0, 'used_mb' => 0, 'total_mb' => 0, 'free_gb' => 0, 'status' => 'none'];
    }
    $mem = [];
    foreach (file('/proc/meminfo') as $line) {
        if (preg_match('/^(\w+):\s+(\d+)/', $line, $m)) $mem[$m[1]] = (int)$m[2];
    }
    $total = $mem['SwapTotal'] ?? 0;
    $free  = $mem['SwapFree']  ?? 0;
    if ($total === 0) return ['used_pct' => 0, 'used_mb' => 0, 'total_mb' => 0, 'free_gb' => 0, 'status' => 'none'];
    $used    = $total - $free;
    $usedpct = round($used / $total * 100, 1);
    return [
        'used_pct' => $usedpct,
        'used_mb'  => (int)round($used / 1024),
        'total_mb' => (int)round($total / 1024),
        'free_gb'  => round($free / 1024 / 1024, 2),
        'status'   => $usedpct >= 80 ? 'critical' : ($usedpct >= 50 ? 'warning' : 'ok'),
    ];
}

function check_load(array $thresholds): array {
    $load = sys_getloadavg();
    $avg1 = $load[0] ?? 0;
    $cores = (int)trim((string)shell_exec("nproc 2>/dev/null")) ?: 1;
    $warn = $thresholds['load_warn'] ?? 4.0;
    $crit = $thresholds['load_crit'] ?? 10.0;
    // Normalised load (load per core) — more useful on multi-core servers
    $norm1 = round($avg1 / $cores, 2);
    return [
        'avg1'       => $avg1,
        'avg5'       => $load[1] ?? 0,
        'avg15'      => $load[2] ?? 0,
        'cores'      => $cores,
        'norm1'      => $norm1,   // load per CPU core
        'status'     => $avg1 >= $crit ? 'critical' : ($avg1 >= $warn ? 'warning' : 'ok'),
        'norm_status'=> $norm1 >= 2.0 ? 'critical' : ($norm1 >= 1.0 ? 'warning' : 'ok'),
    ];
}

function check_cpu_stats(): array {
    // Read /proc/stat for CPU steal, iowait (snapshot approach — two reads 500ms apart for accuracy)
    $read_stat = function (): array {
        if (!is_readable('/proc/stat')) return [];
        foreach (file('/proc/stat') as $line) {
            if (strpos($line, 'cpu ') === 0) {
                $parts = preg_split('/\s+/', trim($line));
                // user, nice, system, idle, iowait, irq, softirq, steal, guest, guest_nice
                return [
                    'user'    => (int)($parts[1] ?? 0),
                    'nice'    => (int)($parts[2] ?? 0),
                    'system'  => (int)($parts[3] ?? 0),
                    'idle'    => (int)($parts[4] ?? 0),
                    'iowait'  => (int)($parts[5] ?? 0),
                    'irq'     => (int)($parts[6] ?? 0),
                    'softirq' => (int)($parts[7] ?? 0),
                    'steal'   => (int)($parts[8] ?? 0),
                ];
            }
        }
        return [];
    };

    $s1 = $read_stat();
    usleep(500000); // 0.5 second
    $s2 = $read_stat();

    if (empty($s1) || empty($s2)) {
        return ['steal_pct' => 0, 'iowait_pct' => 0, 'idle_pct' => 0, 'status' => 'unknown'];
    }

    $total1 = array_sum($s1);
    $total2 = array_sum($s2);
    $delta  = $total2 - $total1;

    if ($delta <= 0) {
        return ['steal_pct' => 0, 'iowait_pct' => 0, 'idle_pct' => 100, 'status' => 'ok'];
    }

    $steal_pct  = round(($s2['steal']  - $s1['steal'])  / $delta * 100, 1);
    $iowait_pct = round(($s2['iowait'] - $s1['iowait']) / $delta * 100, 1);
    $idle_pct   = round(($s2['idle']   - $s1['idle'])   / $delta * 100, 1);

    return [
        'steal_pct'  => $steal_pct,
        'iowait_pct' => $iowait_pct,
        'idle_pct'   => $idle_pct,
        'status'     => ($steal_pct >= 10 || $iowait_pct >= 30) ? 'warning' : 'ok',
    ];
}

function check_socket_states(array $thresholds): array {
    $tw  = $thresholds['time_wait_warn']  ?? 500;
    $cw  = $thresholds['close_wait_warn'] ?? 100;

    // Try ss first (modern), fall back to /proc/net/tcp
    $output = shell_exec("ss -s 2>/dev/null");
    if (!empty($output)) {
        $states = [];
        foreach (explode("\n", $output) as $line) {
            // ss -s format: "TIME-WAIT: 123"
            if (preg_match('/([A-Z_\-]+)\s*:\s*(\d+)/', $line, $m)) {
                $states[str_replace('-', '_', $m[1])] = (int)$m[2];
            }
        }
        $time_wait  = $states['TIME_WAIT']   ?? 0;
        $close_wait = $states['CLOSE_WAIT']  ?? 0;
        $established= $states['ESTAB']       ?? $states['ESTABLISHED'] ?? 0;
        $syn_recv   = $states['SYN_RECV']    ?? 0;
    } else {
        // Fallback: parse /proc/net/tcp
        $time_wait = $close_wait = $established = $syn_recv = 0;
        foreach (['/proc/net/tcp', '/proc/net/tcp6'] as $f) {
            if (!is_readable($f)) continue;
            foreach (array_slice(file($f), 1) as $line) {
                $parts = preg_split('/\s+/', trim($line));
                $state = hexdec($parts[3] ?? '0');
                if ($state === 6)  $time_wait++;
                if ($state === 8)  $close_wait++;
                if ($state === 1)  $established++;
                if ($state === 2)  $syn_recv++;
            }
        }
    }

    return [
        'time_wait'   => $time_wait,
        'close_wait'  => $close_wait,
        'established' => $established,
        'syn_recv'    => $syn_recv,
        'tw_status'   => $time_wait  >= $tw ? 'warning' : 'ok',
        'cw_status'   => $close_wait >= $cw ? 'warning' : 'ok',
    ];
}

function check_open_files(array $thresholds): array {
    // /proc/sys/fs/file-nr: open files / free slots / max files
    if (!is_readable('/proc/sys/fs/file-nr')) {
        return ['current' => 0, 'max' => 0, 'used_pct' => 0, 'status' => 'unknown'];
    }
    $parts   = preg_split('/\s+/', trim(file_get_contents('/proc/sys/fs/file-nr')));
    $current = (int)($parts[0] ?? 0);
    $max     = (int)($parts[2] ?? 0);
    $pct     = $max > 0 ? round($current / $max * 100, 1) : 0;
    return [
        'current'  => $current,
        'max'      => $max,
        'used_pct' => $pct,
        'status'   => $pct >= 90 ? 'critical' : ($pct >= 75 ? 'warning' : 'ok'),
    ];
}

function check_uptime(): array {
    if (!is_readable('/proc/uptime')) return ['seconds' => 0, 'days' => 0];
    $raw     = (float)explode(' ', file_get_contents('/proc/uptime'))[0];
    $days    = floor($raw / 86400);
    $hours   = floor(($raw % 86400) / 3600);
    $minutes = floor(($raw % 3600) / 60);
    return [
        'seconds'     => (int)$raw,
        'days'        => (int)$days,
        'hours'       => (int)$hours,
        'minutes'     => (int)$minutes,
        'human'       => "{$days}d {$hours}h {$minutes}m",
        'just_booted' => $raw < 600, // warn if rebooted in last 10 min
    ];
}

function check_oom_events(): array {
    // Check dmesg for OOM killer events in last 24h
    $output = shell_exec("dmesg --ctime 2>/dev/null | grep -i 'oom\\|out of memory\\|killed process' | tail -20");
    if (empty($output)) {
        // Try journalctl if dmesg --ctime fails
        $output = shell_exec("journalctl -k --since='24 hours ago' 2>/dev/null | grep -i 'oom\\|out of memory\\|killed process' | tail -20");
    }
    $lines = empty($output) ? [] : array_filter(array_map('trim', explode("\n", trim($output))));
    return [
        'count'  => count($lines),
        'events' => array_values(array_slice($lines, -5)),
    ];
}

function check_dmesg_disk_errors(): array {
    $output = shell_exec("dmesg 2>/dev/null | grep -iE '(I/O error|disk error|read error|SCSI error|EXT4-fs error|Buffer I/O|bad superblock|filesystem error)' | tail -10");
    if (empty($output)) {
        $output = shell_exec("journalctl -k --since='24 hours ago' 2>/dev/null | grep -iE '(I/O error|disk error|read error)' | tail -10");
    }
    $lines = empty($output) ? [] : array_filter(array_map('trim', explode("\n", trim($output))));
    return [
        'count'  => count($lines),
        'errors' => array_values(array_slice($lines, -5)),
    ];
}

function check_ntp_sync(): array {
    // Try timedatectl (systemd systems)
    $output = shell_exec("timedatectl 2>/dev/null");
    if (!empty($output)) {
        $synced = (
            strpos($output, 'synchronized: yes') !== false ||
            strpos($output, 'NTP synchronized: yes') !== false ||
            strpos($output, 'NTP service: active') !== false
        );
        $offset = null;
        if (preg_match('/offset.*?([+-]?\d+[\.,]\d*)\s*ms/i', $output, $m)) {
            $offset = (float)str_replace(',', '.', $m[1]);
        }
        return ['synced' => $synced, 'offset_ms' => $offset, 'source' => 'timedatectl'];
    }

    // Try ntpstat
    $ntpstat = shell_exec("ntpstat 2>/dev/null");
    if (!empty($ntpstat)) {
        $synced = strpos($ntpstat, 'synchronised') !== false;
        return ['synced' => $synced, 'source' => 'ntpstat'];
    }

    // Try chronyc
    $chrony = shell_exec("chronyc tracking 2>/dev/null");
    if (!empty($chrony)) {
        $synced = strpos($chrony, 'Reference ID') !== false;
        $offset = null;
        if (preg_match('/Last offset\s*:\s*([+-]?[\d.]+)\s*seconds/', $chrony, $m)) {
            $offset = (float)$m[1] * 1000; // convert to ms
        }
        return ['synced' => $synced, 'offset_ms' => $offset, 'source' => 'chrony'];
    }

    return ['synced' => null, 'source' => 'unknown'];
}

function check_zombie_processes(): array {
    $output = shell_exec("ps aux 2>/dev/null | awk '{if ($8 ~ /^Z/) print}' | wc -l");
    $count  = max(0, (int)trim((string)$output) - 0);
    return [
        'count'  => $count,
        'status' => $count >= 20 ? 'critical' : ($count >= 10 ? 'warning' : 'ok'),
    ];
}

function check_ssl_detailed(string $host): array {
    $ctx    = stream_context_create(['ssl' => [
        'capture_peer_cert'    => true,
        'capture_peer_cert_chain' => true,
        'verify_peer'          => false,
        'verify_peer_name'     => false,
    ]]);
    $socket = @stream_socket_client("ssl://{$host}:443", $errno, $errstr, 8, STREAM_CLIENT_CONNECT, $ctx);
    if (!$socket) {
        return [
            'checked'      => true,
            'valid'        => false,
            'expires_days' => -1,
            'status'       => 'critical',
            'error'        => $errstr ?: 'Connection failed',
        ];
    }
    $params = stream_context_get_params($socket);
    $cert   = $params['options']['ssl']['peer_certificate'] ?? null;
    $chain  = $params['options']['ssl']['peer_certificate_chain'] ?? [];
    fclose($socket);

    if (!$cert) {
        return ['checked' => true, 'valid' => false, 'expires_days' => -1, 'status' => 'warning', 'error' => 'No cert captured'];
    }

    $info       = openssl_x509_parse($cert);
    $expiry     = $info['validTo_time_t'] ?? 0;
    $valid_from = $info['validFrom_time_t'] ?? 0;
    $days       = (int)(($expiry - time()) / 86400);
    $subject_cn = $info['subject']['CN'] ?? $host;
    $issuer_cn  = $info['issuer']['CN']  ?? 'Unknown';
    $issuer_o   = $info['issuer']['O']   ?? '';

    // Check if self-signed (subject == issuer)
    $self_signed = ($info['subject'] ?? []) === ($info['issuer'] ?? []);

    // Check SAN / wildcard match
    $sans = [];
    if (!empty($info['extensions']['subjectAltName'])) {
        foreach (explode(',', $info['extensions']['subjectAltName']) as $san) {
            $san = trim($san);
            if (strpos($san, 'DNS:') === 0) $sans[] = substr($san, 4);
        }
    }
    if (empty($sans)) $sans[] = $subject_cn;

    $host_matches = false;
    foreach ($sans as $san) {
        if (strtolower($san) === strtolower($host)) { $host_matches = true; break; }
        // Wildcard match: *.example.com covers sub.example.com
        if (strpos($san, '*.') === 0) {
            $wildcard_base = substr($san, 2);
            $host_base     = implode('.', array_slice(explode('.', $host), 1));
            if (strtolower($wildcard_base) === strtolower($host_base)) { $host_matches = true; break; }
        }
    }

    $status = $days < 0 ? 'critical' : ($days < 7 ? 'critical' : ($days < 21 ? 'warning' : 'ok'));
    if ($self_signed) $status = 'warning';
    if (!$host_matches) $status = 'warning';

    return [
        'checked'       => true,
        'valid'         => $days >= 0,
        'expires_days'  => $days,
        'expires_date'  => $expiry > 0 ? date('d M Y', $expiry) : 'unknown',
        'valid_from'    => $valid_from > 0 ? date('d M Y', $valid_from) : 'unknown',
        'subject'       => $subject_cn,
        'issuer'        => $issuer_cn . (!empty($issuer_o) ? " ({$issuer_o})" : ''),
        'sans'          => $sans,
        'host_matches'  => $host_matches,
        'self_signed'   => $self_signed,
        'chain_length'  => count($chain),
        'status'        => $status,
    ];
}

function check_dns_deep(string $host): array {
    $t0 = microtime(true);
    $records = @dns_get_record($host, DNS_A + DNS_AAAA);
    $dns_ms  = (int)round((microtime(true) - $t0) * 1000);

    if (empty($records)) {
        return ['resolves' => false, 'status' => 'critical', 'ip' => null, 'dns_ms' => $dns_ms];
    }

    $ipv4 = null;
    $ipv6 = null;
    foreach ($records as $r) {
        if (!empty($r['ip']))   $ipv4 = $r['ip'];
        if (!empty($r['ipv6'])) $ipv6 = $r['ipv6'];
    }
    $ip = $ipv4 ?: $ipv6 ?: 'unknown';

    // PTR reverse DNS check
    $ptr = null;
    if ($ipv4) {
        $ptr_records = @dns_get_record($ipv4, DNS_PTR);
        $ptr = $ptr_records[0]['target'] ?? null;
    }

    // Check if www subdomain also resolves (if given bare domain)
    $www_resolves = null;
    if (substr($host, 0, 4) !== 'www.') {
        $www_records = @dns_get_record("www.{$host}", DNS_A + DNS_AAAA);
        $www_resolves = !empty($www_records);
    }

    // Slow DNS warning
    $dns_status = $dns_ms >= 1000 ? 'warning' : 'ok';

    return [
        'resolves'    => true,
        'ip'          => $ip,
        'ipv4'        => $ipv4,
        'ipv6'        => $ipv6,
        'ptr'         => $ptr,
        'www_resolves'=> $www_resolves,
        'dns_ms'      => $dns_ms,
        'status'      => $dns_status,
        'records'     => count($records),
    ];
}

function check_fpm(string $status_url, array $thresholds): array {
    if (empty($status_url)) {
        return ['checked' => false, 'status' => 'unknown'];
    }
    $ch = curl_init($status_url);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 3]);
    $body = curl_exec($ch);
    curl_close($ch);
    if (empty($body)) {
        return ['checked' => false, 'status' => 'unknown', 'message' => 'FPM status endpoint not reachable'];
    }
    $fpm = [];
    foreach (explode("\n", $body) as $line) {
        if (preg_match('/^([^:]+):\s*(.+)$/', trim($line), $m)) {
            $fpm[trim($m[1])] = trim($m[2]);
        }
    }
    $active       = (int)($fpm['active processes']    ?? 0);
    $total        = (int)($fpm['total processes']     ?? 0);
    $maxused      = (int)($fpm['max active processes']?? 0);
    $max_children = (int)($fpm['max children reached']?? 0);
    $slow_req     = (int)($fpm['slow requests']       ?? 0);
    $accepted     = (int)($fpm['accepted conn']        ?? 0);
    $listen_queue = (int)($fpm['listen queue']         ?? 0);
    $full_pct     = $total > 0 ? (int)round($active / $total * 100) : 0;
    $warn_pct     = $thresholds['fpm_pool_warn_pct'] ?? 70;
    $crit_pct     = $thresholds['fpm_pool_crit_pct'] ?? 90;
    $status       = $full_pct >= $crit_pct ? 'critical' : ($full_pct >= $warn_pct ? 'warning' : 'ok');

    return [
        'checked'            => true,
        'active'             => $active,
        'total'              => $total,
        'max_used'           => $maxused,
        'pool_pct'           => $full_pct,
        'max_children_reached' => $max_children,
        'slow_requests'      => $slow_req,
        'accepted_conn'      => $accepted,
        'listen_queue'       => $listen_queue,
        'pool_name'          => $fpm['pool'] ?? 'www',
        'status'             => $status,
    ];
}

function check_php_opcache(string $fpm_status_url): array {
    // Try to get opcache stats from a local PHP file
    // The easiest approach: eval it via php -r
    $output = shell_exec("php -r \"
        if (!function_exists('opcache_get_status')) { echo json_encode(['enabled' => false]); exit; }
        \\\$s = opcache_get_status(false);
        if (!\\\$s) { echo json_encode(['enabled' => false]); exit; }
        \\\$mem   = \\\$s['memory_usage'];
        \\\$total = \\\$mem['used_memory'] + \\\$mem['free_memory'] + \\\$mem['wasted_memory'];
        \\\$hit   = \\\$s['opcache_statistics'];
        echo json_encode([
            'enabled'    => true,
            'hit_rate'   => round(\\\$hit['opcache_hit_rate'] ?? 0, 1),
            'mem_pct'    => \\\$total > 0 ? round(\\\$mem['used_memory'] / \\\$total * 100, 1) : 0,
            'used_mb'    => round(\\\$mem['used_memory'] / 1048576, 1),
            'free_mb'    => round(\\\$mem['free_memory'] / 1048576, 1),
            'wasted_pct' => round(\\\$mem['current_wasted_percentage'] ?? 0, 1),
            'scripts'    => \\\$hit['num_cached_scripts'] ?? 0,
            'jit'        => isset(\\\$s['jit']) && \\\$s['jit']['enabled'],
        ]);
    \" 2>/dev/null");

    if (empty($output)) return ['checked' => false];
    $data = @json_decode(trim($output), true);
    if (!is_array($data)) return ['checked' => false];
    $data['checked'] = true;
    if (!empty($data['enabled'])) {
        $data['status'] = ($data['hit_rate'] ?? 100) < 80 ? 'warning' : 'ok';
    }
    return $data;
}

function check_webserver_status(string $status_url, array $CONFIG): array {
    if (empty($status_url)) return ['checked' => false];

    $ch = curl_init($status_url);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 3]);
    $body = curl_exec($ch);
    curl_close($ch);
    if (empty($body)) return ['checked' => false, 'status' => 'unknown'];

    $ws = $CONFIG['_detected_webserver'] ?? 'nginx';

    if ($ws === 'nginx' && strpos($body, 'Active connections') !== false) {
        // nginx_status format:
        // Active connections: 23
        // server accepts handled requests
        //  12345 12345 12345
        // Reading: 0 Writing: 1 Waiting: 22
        preg_match('/Active connections:\s*(\d+)/', $body, $m1);
        preg_match('/Reading:\s*(\d+)\s*Writing:\s*(\d+)\s*Waiting:\s*(\d+)/', $body, $m2);
        return [
            'checked'     => true,
            'type'        => 'nginx',
            'active_conn' => (int)($m1[1] ?? 0),
            'reading'     => (int)($m2[1] ?? 0),
            'writing'     => (int)($m2[2] ?? 0),
            'waiting'     => (int)($m2[3] ?? 0),
            'status'      => 'ok',
        ];
    } elseif (strpos($body, 'Total Accesses') !== false) {
        // Apache server-status?auto
        $pairs = [];
        foreach (explode("\n", $body) as $line) {
            if (strpos($line, ':') !== false) {
                [$k, $v] = explode(':', $line, 2);
                $pairs[trim($k)] = trim($v);
            }
        }
        return [
            'checked'      => true,
            'type'         => 'apache',
            'total_access' => (int)($pairs['Total Accesses'] ?? 0),
            'busy_workers' => (int)($pairs['BusyWorkers']    ?? 0),
            'idle_workers' => (int)($pairs['IdleWorkers']    ?? 0),
            'req_per_sec'  => (float)($pairs['ReqPerSec']    ?? 0),
            'status'       => 'ok',
        ];
    }

    return ['checked' => true, 'raw' => substr($body, 0, 200)];
}

function check_webserver_config(array $CONFIG): array {
    $ws = $CONFIG['_detected_webserver'] ?? 'nginx';
    if ($ws === 'nginx') {
        $output = shell_exec("nginx -t 2>&1");
        $ok = strpos((string)$output, 'ok') !== false;
        return ['checked' => true, 'ok' => $ok, 'output' => trim((string)$output)];
    } elseif (in_array($ws, ['apache2', 'httpd'])) {
        $cmd    = $ws === 'apache2' ? 'apache2ctl configtest' : 'httpd -t';
        $output = shell_exec("{$cmd} 2>&1");
        $ok = strpos((string)$output, 'Syntax OK') !== false;
        return ['checked' => true, 'ok' => $ok, 'output' => trim((string)$output)];
    }
    return ['checked' => false];
}

function check_redis(array $thresholds): array {
    $result = ['detected' => true, 'reachable' => false];

    // Try redis-cli ping
    $ping = trim((string)shell_exec("redis-cli ping 2>/dev/null"));
    if ($ping !== 'PONG') {
        $result['reachable'] = false;
        $result['status']    = 'critical';
        return $result;
    }
    $result['reachable'] = true;

    // Get INFO stats
    $info_raw = shell_exec("redis-cli info 2>/dev/null");
    if (empty($info_raw)) {
        $result['status'] = 'unknown';
        return $result;
    }

    $info = [];
    foreach (explode("\n", $info_raw) as $line) {
        $line = trim($line);
        if (empty($line) || $line[0] === '#') continue;
        if (strpos($line, ':') !== false) {
            [$k, $v] = explode(':', $line, 2);
            $info[trim($k)] = trim($v);
        }
    }

    $used_mem  = (int)($info['used_memory']         ?? 0);
    $max_mem   = (int)($info['maxmemory']            ?? 0);
    $evicted   = (int)($info['evicted_keys']         ?? 0);
    $hits      = (int)($info['keyspace_hits']        ?? 0);
    $misses    = (int)($info['keyspace_misses']      ?? 0);
    $clients   = (int)($info['connected_clients']    ?? 0);
    $keys_total= 0;
    foreach ($info as $k => $v) {
        if (strpos($k, 'db') === 0 && preg_match('/keys=(\d+)/', $v, $m)) {
            $keys_total += (int)$m[1];
        }
    }

    $mem_mb    = round($used_mem / 1048576, 1);
    $max_mb    = $max_mem > 0 ? round($max_mem / 1048576, 1) : null;
    $mem_pct   = ($max_mem > 0) ? round($used_mem / $max_mem * 100, 1) : 0;
    $hit_rate  = ($hits + $misses) > 0 ? round($hits / ($hits + $misses) * 100, 1) : 100;

    $warn_pct = $thresholds['redis_mem_warn_pct'] ?? 85;
    $status   = ($mem_pct >= $warn_pct || $evicted > 0) ? 'warning' : 'ok';

    $result = array_merge($result, [
        'version'       => $info['redis_version']       ?? '',
        'mode'          => $info['redis_mode']          ?? 'standalone',
        'mem_mb'        => $mem_mb,
        'max_mb'        => $max_mb,
        'mem_pct'       => $mem_pct,
        'clients'       => $clients,
        'evicted_keys'  => $evicted,
        'hit_rate'      => $hit_rate,
        'keys'          => $keys_total,
        'uptime_secs'   => (int)($info['uptime_in_seconds'] ?? 0),
        'status'        => $status,
    ]);

    return $result;
}

function check_mysql_deep(array $CONFIG): array {
    // Only check if mysqladmin is available and credentials are provided
    $mysql_user = $CONFIG['mysql_user'] ?? 'root';
    $mysql_pass = $CONFIG['mysql_pass'] ?? '';
    $mysql_host = $CONFIG['mysql_host'] ?? '127.0.0.1';

    $pass_arg = !empty($mysql_pass) ? "-p" . escapeshellarg($mysql_pass) : '';
    $base_cmd = "mysql -u" . escapeshellarg($mysql_user) . " {$pass_arg} -h" . escapeshellarg($mysql_host)
              . " --connect-timeout=3 --silent 2>/dev/null";

    // Test connection
    $test = shell_exec("{$base_cmd} -e 'SELECT 1' 2>/dev/null");
    if (trim((string)$test) !== '1') {
        // Try without credentials (socket auth)
        $test2 = shell_exec("mysql --defaults-extra-file=/dev/null -u root --connect-timeout=3 --silent -e 'SELECT 1' 2>/dev/null");
        if (trim((string)$test2) !== '1') {
            return ['checked' => false, 'note' => 'Cannot connect — add mysql_user/mysql_pass to config.php if needed'];
        }
        $base_cmd = "mysql -u root --connect-timeout=3 --silent 2>/dev/null";
    }

    $result = ['checked' => true, 'status' => 'ok'];

    // Current connections vs max
    $conn_raw = shell_exec("{$base_cmd} -e \"SHOW STATUS LIKE 'Threads_connected'; SHOW VARIABLES LIKE 'max_connections';\" 2>/dev/null");
    if (!empty($conn_raw)) {
        $conn_data = [];
        foreach (explode("\n", trim($conn_raw)) as $line) {
            $parts = preg_split('/\t/', trim($line));
            if (count($parts) >= 2) $conn_data[$parts[0]] = $parts[1];
        }
        $current  = (int)($conn_data['Threads_connected'] ?? 0);
        $max      = (int)($conn_data['max_connections']   ?? 151);
        $conn_pct = $max > 0 ? round($current / $max * 100, 1) : 0;
        $result['connections'] = ['current' => $current, 'max' => $max, 'pct' => $conn_pct,
            'status' => $conn_pct >= 90 ? 'critical' : ($conn_pct >= 75 ? 'warning' : 'ok')];
    }

    // Threads running (active queries — spike indicates queries piling up)
    $threads_raw = shell_exec("{$base_cmd} -e \"SHOW STATUS LIKE 'Threads_running';\" 2>/dev/null");
    if (!empty($threads_raw) && preg_match('/Threads_running\t(\d+)/', $threads_raw, $m)) {
        $result['threads_running'] = (int)$m[1];
    }

    // InnoDB buffer pool hit rate (should be >95% for good performance)
    $innodb_raw = shell_exec("{$base_cmd} -e \"SHOW STATUS LIKE 'Innodb_buffer_pool_read%';\" 2>/dev/null");
    if (!empty($innodb_raw)) {
        $inno = [];
        foreach (explode("\n", trim($innodb_raw)) as $line) {
            $parts = preg_split('/\t/', trim($line));
            if (count($parts) >= 2) $inno[$parts[0]] = (int)$parts[1];
        }
        $reads    = $inno['Innodb_buffer_pool_reads']         ?? 0;
        $requests = $inno['Innodb_buffer_pool_read_requests'] ?? 0;
        if ($requests > 0) {
            $hit_rate = round((1 - $reads / $requests) * 100, 1);
            $result['innodb_buffer_hit_rate'] = $hit_rate;
            if ($hit_rate < 90) $result['status'] = 'warning';
        }
    }

    // Slow queries count
    $slow_raw = shell_exec("{$base_cmd} -e \"SHOW STATUS LIKE 'Slow_queries';\" 2>/dev/null");
    if (!empty($slow_raw) && preg_match('/Slow_queries\t(\d+)/', $slow_raw, $m)) {
        $result['slow_queries'] = (int)$m[1];
    }

    // Table lock waits
    $lock_raw = shell_exec("{$base_cmd} -e \"SHOW STATUS LIKE 'Table_locks_waited';\" 2>/dev/null");
    if (!empty($lock_raw) && preg_match('/Table_locks_waited\t(\d+)/', $lock_raw, $m)) {
        $result['table_locks_waited'] = (int)$m[1];
    }

    // Aborted connections (indicates auth failures or connection drops)
    $abort_raw = shell_exec("{$base_cmd} -e \"SHOW STATUS LIKE 'Aborted_connects';\" 2>/dev/null");
    if (!empty($abort_raw) && preg_match('/Aborted_connects\t(\d+)/', $abort_raw, $m)) {
        $result['aborted_connects'] = (int)$m[1];
    }

    // Replication lag (if this is a replica)
    $slave_raw = shell_exec("{$base_cmd} -e 'SHOW SLAVE STATUS\\G' 2>/dev/null");
    if (!empty($slave_raw) && strpos($slave_raw, 'Slave_IO_Running') !== false) {
        preg_match('/Seconds_Behind_Master:\s*(\d+)/', $slave_raw, $m);
        $lag = isset($m[1]) ? (int)$m[1] : null;
        $io_run  = strpos($slave_raw, 'Slave_IO_Running: Yes')  !== false;
        $sql_run = strpos($slave_raw, 'Slave_SQL_Running: Yes') !== false;
        $result['replication'] = [
            'is_replica'  => true,
            'io_running'  => $io_run,
            'sql_running' => $sql_run,
            'lag_seconds' => $lag,
            'status'      => (!$io_run || !$sql_run) ? 'critical' : ($lag > 30 ? 'warning' : 'ok'),
        ];
    }

    // MySQL uptime
    $uptime_raw = shell_exec("{$base_cmd} -e \"SHOW STATUS LIKE 'Uptime';\" 2>/dev/null");
    if (!empty($uptime_raw) && preg_match('/Uptime\t(\d+)/', $uptime_raw, $m)) {
        $result['uptime_secs']  = (int)$m[1];
        $result['just_started'] = (int)$m[1] < 300; // warn if restarted in last 5 min
    }

    return $result;
}

function check_moodle_filesystem(array $site): array {
    $root     = $site['moodle_root'] ?? '';
    $dataroot = $site['dataroot']    ?? '';
    $result   = ['checked' => false];

    if (empty($root) && empty($dataroot)) return $result;

    $result['checked'] = true;

    // Moodle root checks
    if (!empty($root)) {
        $config_php = $root . '/config.php';
        $result['config_readable'] = is_readable($config_php);
        if ($result['config_readable']) {
            // Check not world-readable (security risk)
            $perms = fileperms($config_php);
            $result['config_world_readable'] = (bool)($perms & 0004);
            // Check file size is reasonable (not empty or truncated)
            $result['config_size_bytes'] = filesize($config_php);
            $result['config_valid_size']  = (filesize($config_php) > 200);
        }
        $result['version_readable'] = is_readable($root . '/version.php');
    }

    // Dataroot checks
    if (!empty($dataroot) && is_dir($dataroot)) {
        $dirs_to_check = [
            'dataroot_writable' => $dataroot,
            'temp_writable'     => $dataroot . '/temp',
            'cache_writable'    => $dataroot . '/cache',
            'sessions_writable' => $dataroot . '/sessions',
            'filedir_readable'  => $dataroot . '/filedir',
            'trashdir_readable' => $dataroot . '/trashdir',
        ];
        foreach ($dirs_to_check as $key => $path) {
            if (!is_dir($path)) {
                $result[$key] = null; // doesn't exist yet (may be ok for newer installs)
                continue;
            }
            if (strpos($key, 'readable') !== false) {
                $result[$key] = is_readable($path);
            } else {
                $result[$key] = is_writable($path);
            }
        }

        // Maintenance mode check: Moodle creates maintenance.html in dataroot
        $result['maintenance_mode'] = file_exists($dataroot . '/maintenance.html');

        // Upgrade running: Moodle sets a config value (check for lock file)
        $result['upgrade_lock'] = file_exists($dataroot . '/.maintenance');

        // Check if any critical dirs are missing
        $result['has_sessions_dir'] = is_dir($dataroot . '/sessions');
        $result['has_filedir']      = is_dir($dataroot . '/filedir');

        // Cron last run: Moodle writes to a temp file on some configs,
        // but most reliably we check the modification time of the sessions dir
        // as a proxy for recent activity
        if (is_dir($dataroot . '/sessions')) {
            $newest = 0;
            $iter   = new DirectoryIterator($dataroot . '/sessions');
            $count  = 0;
            foreach ($iter as $f) {
                if ($f->isFile()) {
                    if ($f->getMTime() > $newest) $newest = $f->getMTime();
                    $count++;
                    if ($count > 100) break; // don't scan huge dirs
                }
            }
            $result['sessions_last_activity_secs'] = $newest > 0 ? (time() - $newest) : null;
            $result['sessions_file_count']          = $count;
        }
    }

    return $result;
}

function check_moodle_cron(array $site): array {
    $root = $site['moodle_root'] ?? '';

    // Check for stuck cron.php processes
    $cron_proc = shell_exec("ps aux 2>/dev/null | grep '[c]ron.php'");
    $cron_lines = array_values(array_filter(explode("\n", trim((string)$cron_proc))));
    $is_running = !empty($cron_lines);

    // Check how long each cron process has been running
    $stuck = false;
    $longest_runtime_secs = 0;
    foreach ($cron_lines as $line) {
        // ps aux TIME column is minutes:seconds or hours:minutes:seconds
        if (preg_match('/\s(\d+:\d+(?::\d+)?)\s/', $line, $m)) {
            $parts = explode(':', $m[1]);
            $secs  = 0;
            if (count($parts) === 2) $secs = (int)$parts[0] * 60 + (int)$parts[1];
            if (count($parts) === 3) $secs = (int)$parts[0] * 3600 + (int)$parts[1] * 60 + (int)$parts[2];
            if ($secs > $longest_runtime_secs) $longest_runtime_secs = $secs;
        }
    }
    if ($longest_runtime_secs > 1800) $stuck = true; // running > 30 min

    // Count failed scheduled tasks (read from Moodle task_adhoc table if DB accessible)
    // We use the moodle CLI tool if available
    $failed_count = null;
    if (!empty($root) && is_executable($root . '/admin/cli/scheduled_task.php')) {
        $failed_raw = shell_exec("php " . escapeshellarg($root . '/admin/cli/scheduled_task.php') . " --list 2>/dev/null | grep -c FAILED");
        $failed_count = is_numeric(trim((string)$failed_raw)) ? (int)trim((string)$failed_raw) : null;
    }

    return [
        'checked'              => true,
        'running'              => $is_running,
        'processes'            => $cron_lines,
        'stuck'                => $stuck,
        'longest_runtime_secs' => $longest_runtime_secs,
        'failed_tasks'         => $failed_count,
        'status'               => $stuck ? 'critical' : ($is_running ? 'ok' : 'unknown'),
    ];
}

function check_moodle_backup(array $site, array $thresholds): array {
    $dataroot = $site['dataroot'] ?? '';
    if (empty($dataroot) || !is_dir($dataroot . '/backup')) {
        return ['checked' => false, 'note' => 'No dataroot/backup path configured'];
    }

    $backup_dir  = $dataroot . '/backup';
    $newest_time = 0;
    $file_count  = 0;

    try {
        $iter = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($backup_dir, FilesystemIterator::SKIP_DOTS)
        );
        foreach ($iter as $f) {
            if ($f->isFile() && $f->getSize() > 10240) { // at least 10KB
                if ($f->getMTime() > $newest_time) $newest_time = $f->getMTime();
                $file_count++;
            }
        }
    } catch (Exception $e) {
        return ['checked' => false, 'error' => $e->getMessage()];
    }

    if ($newest_time === 0) {
        return ['checked' => true, 'file_count' => 0, 'age_days' => null, 'status' => 'warning',
                'note' => 'No backup files found'];
    }

    $age_days = (int)floor((time() - $newest_time) / 86400);
    $warn = $thresholds['backup_warn_days'] ?? 7;
    $crit = $thresholds['backup_crit_days'] ?? 30;

    return [
        'checked'        => true,
        'file_count'     => $file_count,
        'newest_file_ts' => $newest_time,
        'newest_file'    => date('Y-m-d H:i:s', $newest_time),
        'age_days'       => $age_days,
        'status'         => $age_days >= $crit ? 'critical' : ($age_days >= $warn ? 'warning' : 'ok'),
    ];
}

function check_security(): array {
    $result = [];

    // Fail2ban
    $fb_running = !empty(trim((string)shell_exec("pgrep -x fail2ban-server 2>/dev/null")));
    $fb_status  = '';
    if ($fb_running) {
        $fb_status = shell_exec("fail2ban-client status 2>/dev/null");
    }
    $result['fail2ban'] = [
        'running' => $fb_running,
        'jails'   => $fb_running && !empty($fb_status) ? (int)preg_match_all('/Jail list/', (string)$fb_status) : 0,
    ];

    // Recent SSH auth failures (last hour)
    $auth_failures = 0;
    $auth_log_candidates = ['/var/log/auth.log', '/var/log/secure'];
    foreach ($auth_log_candidates as $log) {
        if (!is_readable($log)) continue;
        $output = shell_exec("grep 'Failed password' " . escapeshellarg($log) . " 2>/dev/null | grep \"$(date +'%b %e')\" | wc -l");
        $auth_failures = (int)trim((string)$output);
        break;
    }
    $result['ssh_failures_today'] = $auth_failures;

    // UFW / iptables active
    $ufw = trim((string)shell_exec("ufw status 2>/dev/null | head -1"));
    $result['ufw_active'] = strpos($ufw, 'active') !== false;

    // iptables has rules (non-empty chain)
    $ipt_lines = (int)trim((string)shell_exec("iptables -L 2>/dev/null | wc -l"));
    $result['iptables_active'] = $ipt_lines > 10;

    return $result;
}

function read_recent_errors(array $log_paths): array {
    $results       = [];
    $logs_to_check = [
        'Web server errors'   => $log_paths['nginx_error'] ?? '',
        'PHP-FPM log'         => $log_paths['php_fpm']     ?? '',
        'PHP error log'       => $log_paths['php_error']   ?? '',
        'Database errors'     => $log_paths['mysql']       ?? '',
    ];
    foreach ($logs_to_check as $label => $path) {
        if (empty($path) || !is_readable($path)) continue;
        $handle = @fopen($path, 'r');
        if (!$handle) continue;
        fseek($handle, 0, SEEK_END);
        $size    = ftell($handle);
        $chunk   = min($size, 65536); // last 64KB
        fseek($handle, -$chunk, SEEK_END);
        $content = fread($handle, $chunk);
        fclose($handle);
        $lines = array_reverse(explode("\n", $content));
        $found = [];
        foreach ($lines as $line) {
            $line = trim($line);
            if (strlen($line) < 10) continue;
            if (!preg_match('/error|fatal|crit|emerg|warn|refused|fail|denied|killed|oom/i', $line)) continue;
            $found[] = $line;
            if (count($found) >= 8) break;
        }
        if (!empty($found)) {
            $results[$label] = $found;
        }
    }
    return $results;
}

// ═══════════════════════════════════════════════════════════════════════════════
// ROOT CAUSE DIAGNOSIS — uses auto-detected service names in fix commands
// ═══════════════════════════════════════════════════════════════════════════════

function diagnose_primary_cause(array $check, array $diag, array $CONFIG): array {
    $errtype    = $check['error_type'] ?? 'UNKNOWN';
    $thresholds = $CONFIG['thresholds'] ?? [];
    $timeout    = $thresholds['check_timeout'] ?? 10;
    $php_fpm    = $CONFIG['_detected_php_fpm']  ?? 'php-fpm';
    $webserver  = $CONFIG['_detected_webserver'] ?? 'nginx';
    $db         = $CONFIG['_detected_db']        ?? 'mysql';

    // ── 1. Redirect loop ──────────────────────────────────────────────────────
    if ($errtype === 'REDIRECT_LOOP') {
        return [
            'title'   => 'Redirect Loop Detected',
            'summary' => 'The site is caught in an infinite redirect chain. Common causes: misconfigured SSL/HTTPS force-redirect, reverse proxy misconfiguration, or Moodle wwwroot mismatch.',
            'actions' => [
                "# Check nginx/Apache config for double-redirect rules",
                "sudo {$webserver} -T 2>&1 | grep -A5 'return 301'",
                "# Verify Moodle config.php \$CFG->wwwroot starts with https://",
                "grep 'wwwroot' /var/www/moodle/config.php",
            ],
        ];
    }

    // ── 2. SSL certificate expired ────────────────────────────────────────────
    if ($errtype === 'SSL_ERROR' || (($diag['ssl']['expires_days'] ?? 999) < 0)) {
        return [
            'title'   => 'SSL Certificate Expired',
            'summary' => 'The SSL/TLS certificate has expired. Browsers and monitoring tools will refuse to connect. Users see a scary browser warning.',
            'actions' => [
                'sudo certbot renew --force-renewal',
                "sudo systemctl reload {$webserver}",
                "openssl s_client -connect YOURDOMAIN:443 2>&1 | grep 'notAfter'",
                "# If Let's Encrypt not set up: sudo apt install certbot python3-certbot-{$webserver}",
            ],
        ];
    }

    // ── 3. SSL near-expiry (< 7 days) ────────────────────────────────────────
    $ssl_days = $diag['ssl']['expires_days'] ?? 999;
    if ($ssl_days >= 0 && $ssl_days < 7) {
        return [
            'title'   => "SSL Expiring in {$ssl_days} Days",
            'summary' => 'Certificate will expire within 7 days. Certbot auto-renewal may be failing. Run renewal immediately.',
            'actions' => [
                'sudo certbot renew --dry-run   # Test first',
                'sudo certbot renew',
                "sudo systemctl reload {$webserver}",
                'sudo systemctl status certbot.timer   # Check if auto-renew timer is active',
            ],
        ];
    }

    // ── 4. DNS failure ────────────────────────────────────────────────────────
    if ($errtype === 'DNS_FAILURE' || ($diag['dns']['resolves'] ?? true) === false) {
        $host = parse_url($check['url_checked'] ?? '', PHP_URL_HOST) ?? '';
        return [
            'title'   => 'DNS Resolution Failure',
            'summary' => 'The domain name is not resolving. The DNS record may be deleted, expired, or propagating after a change.',
            'actions' => [
                "dig A {$host}",
                "dig @8.8.8.8 A {$host}   # Check via Google DNS",
                "whois {$host} | grep -i expir  # Check domain expiry",
                'Log into your DNS provider and verify the A record points to your server IP',
            ],
        ];
    }

    // ── 5. OOM killer fired ───────────────────────────────────────────────────
    if (($diag['oom_events']['count'] ?? 0) > 0) {
        return [
            'title'   => 'OOM Killer Fired — Process(es) Were Killed',
            'summary' => "The Linux OOM killer fired {$diag['oom_events']['count']} time(s). It may have killed PHP-FPM, MySQL, or nginx. Low RAM is the root cause.",
            'actions' => [
                'sudo dmesg | grep -i oom | tail -20   # See what was killed',
                'sudo free -h',
                "sudo systemctl restart {$php_fpm}",
                "sudo systemctl restart {$db}",
                "sudo systemctl restart {$webserver}",
                '# Long-term: add more RAM or add swap space',
                'sudo fallocate -l 2G /swapfile && sudo chmod 600 /swapfile && sudo mkswap /swapfile && sudo swapon /swapfile',
            ],
        ];
    }

    // ── 6. Web server not running ─────────────────────────────────────────────
    $webserver_running = !empty($diag['processes']['webserver']['running']);
    if ($errtype === 'CONNECTION_REFUSED' && !$webserver_running) {
        return [
            'title'   => ucfirst($webserver) . ' Web Server is Down',
            'summary' => ucfirst($webserver) . ' is not running. All connections are being refused.',
            'actions' => [
                "sudo systemctl start {$webserver}",
                "sudo systemctl status {$webserver}   # Check why it failed",
                "sudo {$webserver} -t                  # Check config syntax",
                "sudo journalctl -u {$webserver} -n 50  # Check startup errors",
            ],
        ];
    }

    // ── 7. Connection refused (web server is running — port issue) ────────────
    if ($errtype === 'CONNECTION_REFUSED') {
        return [
            'title'   => 'Connection Refused — Port 443/80 Not Accepting',
            'summary' => ucfirst($webserver) . " is running but not accepting connections on port 80/443. Check firewall or listening ports.",
            'actions' => [
                "sudo ss -tlnp | grep ':443'    # Is nginx listening on 443?",
                "sudo ufw status                 # Is a firewall blocking port 443?",
                "sudo iptables -L | grep 443     # iptables block?",
                "sudo {$webserver} -t            # Config syntax OK?",
                "sudo systemctl restart {$webserver}",
            ],
        ];
    }

    // ── 8. PHP-FPM worker pool exhausted ─────────────────────────────────────
    $fpm = $diag['fpm'] ?? [];
    if (!empty($fpm['checked']) && ($fpm['pool_pct'] ?? 0) >= 90) {
        return [
            'title'   => 'PHP-FPM Worker Pool Exhausted',
            'summary' => "All {$fpm['total']} PHP workers are busy (listen queue: {$fpm['listen_queue']}). Requests are timing out. Max children reached {$fpm['max_children_reached']} time(s).",
            'actions' => [
                "sudo systemctl restart {$php_fpm}   # Immediate fix — clears stuck workers",
                "# Long-term: increase pm.max_children in /etc/php/*/fpm/pool.d/www.conf",
                "grep pm.max_children /etc/php/*/fpm/pool.d/www.conf",
                "sudo systemctl reload {$php_fpm}   # After editing config",
            ],
        ];
    }

    // ── 9. PHP fatal error in response body ───────────────────────────────────
    if ($errtype === 'PHP_FATAL_ERROR') {
        return [
            'title'   => 'PHP Fatal Error in Response',
            'summary' => 'Moodle is loading but returning a PHP fatal error or database connection failure in the page body.',
            'actions' => [
                "sudo tail -50 /var/log/{$webserver}/error.log",
                "sudo journalctl -u {$php_fpm} -n 50",
                "php -l /var/www/moodle/config.php   # Check config syntax",
                "sudo php /var/www/moodle/admin/cli/purge_caches.php",
            ],
        ];
    }

    // ── 10. Database not running ───────────────────────────────────────────────
    $db_running = !empty($diag['processes']['database']['running']);
    if (!$db_running) {
        return [
            'title'   => ucfirst($db) . ' Database is Down',
            'summary' => "The database process ({$db}) is not running. Moodle cannot function without a database.",
            'actions' => [
                "sudo systemctl start {$db}",
                "sudo systemctl status {$db}",
                "sudo journalctl -u {$db} -n 50",
                "sudo tail -50 /var/log/mysql/error.log",
            ],
        ];
    }

    // ── 11. Database connection pool exhausted ────────────────────────────────
    if (isset($diag['mysql']['connections']['pct']) && $diag['mysql']['connections']['pct'] >= 90) {
        $conn = $diag['mysql']['connections'];
        return [
            'title'   => "MySQL Connection Pool Full ({$conn['current']}/{$conn['max']})",
            'summary' => "MySQL is at {$conn['pct']}% of max_connections. PHP cannot get a DB connection so pages time out.",
            'actions' => [
                "sudo mysql -e 'SHOW PROCESSLIST;'   # See what's holding connections",
                "sudo mysql -e 'KILL <pid>;'          # Kill stuck queries",
                "# Increase max_connections in /etc/mysql/mysql.conf.d/mysqld.cnf",
                "sudo systemctl restart {$db}",
            ],
        ];
    }

    // ── 12. Disk full ─────────────────────────────────────────────────────────
    $disk_crit = false;
    $disk_msg  = '';
    foreach ($diag['disk_all'] ?? [$diag['disk'] ?? []] as $mount => $d) {
        if (($d['used_pct'] ?? 0) >= 95) {
            $disk_crit = true;
            $mount_str = is_string($mount) ? $mount : '/var';
            $disk_msg  = "{$mount_str} is {$d['used_pct']}% full ({$d['free_gb']}GB free)";
            break;
        }
    }
    if ($disk_crit || ($diag['disk']['status'] ?? 'ok') === 'critical') {
        if (empty($disk_msg)) {
            $d = $diag['disk'] ?? [];
            $disk_msg = "Disk {$d['used_pct']}% full ({$d['free_gb']}GB free)";
        }
        return [
            'title'   => 'Disk Full',
            'summary' => "{$disk_msg}. PHP cannot write session files, Moodle cannot write to dataroot, database cannot write binlogs.",
            'actions' => [
                'df -h   # Check all mounts',
                'sudo du -sh /var/moodledata/temp/* 2>/dev/null | sort -rh | head -20',
                'sudo rm -rf /var/moodledata/temp/*',
                'sudo rm -rf /var/moodledata/cache/*',
                'sudo journalctl --vacuum-time=7d   # Clean old logs',
                "sudo mysql -e 'PURGE BINARY LOGS BEFORE DATE_SUB(NOW(), INTERVAL 3 DAY);'   # Clean MySQL binlogs",
            ],
        ];
    }

    // ── 13. Inode exhaustion ──────────────────────────────────────────────────
    foreach ($diag['inodes'] ?? [] as $mount => $in) {
        if (($in['used_pct'] ?? 0) >= 95) {
            return [
                'title'   => "Inode Table Full ({$mount})",
                'summary' => "Filesystem {$mount} has {$in['used_pct']}% of inodes used. New files cannot be created even if disk space is free.",
                'actions' => [
                    "df -i   # Show inode usage per filesystem",
                    "find {$mount} -xdev -type f 2>/dev/null | wc -l   # Count files",
                    "find /var/moodledata/sessions -type f 2>/dev/null | wc -l  # Sessions inode usage",
                    "# Clean PHP session files: sudo find /var/lib/php/sessions -type f -delete",
                    "sudo find /var/moodledata/temp -type f -mtime +1 -delete   # Old temp files",
                ],
            ];
        }
    }

    // ── 14. Out of memory ─────────────────────────────────────────────────────
    if (($diag['memory']['status'] ?? 'ok') === 'critical') {
        $avail = $diag['memory']['available_mb'] ?? 0;
        $swap  = $diag['swap']['used_pct'] ?? 0;
        return [
            'title'   => 'Server Out of Memory',
            'summary' => "Only {$avail}MB RAM available. Swap is {$swap}% full. The OOM killer may terminate PHP, MySQL, or nginx.",
            'actions' => [
                'sudo free -h',
                'sudo ps aux --sort=-%mem | head -20',
                'sudo dmesg | grep -i "oom" | tail -20',
                "sudo systemctl restart {$php_fpm}",
                "sudo systemctl restart {$db}",
                '# Add swap: sudo fallocate -l 2G /swapfile && sudo chmod 600 /swapfile && sudo mkswap /swapfile && sudo swapon /swapfile',
            ],
        ];
    }

    // ── 15. Swap exhausted ────────────────────────────────────────────────────
    if (($diag['swap']['status'] ?? 'ok') === 'critical') {
        return [
            'title'   => 'Swap Space Exhausted',
            'summary' => "Swap is {$diag['swap']['used_pct']}% full. System is under severe memory pressure — OOM events likely.",
            'actions' => [
                'sudo free -h',
                'sudo ps aux --sort=-%mem | head -20',
                "sudo systemctl restart {$php_fpm}",
                'sudo sync && echo 3 | sudo tee /proc/sys/vm/drop_caches   # Free caches',
            ],
        ];
    }

    // ── 16. CPU steal (hypervisor throttling) ─────────────────────────────────
    if (($diag['cpu']['steal_pct'] ?? 0) >= 15) {
        $steal = $diag['cpu']['steal_pct'];
        return [
            'title'   => "High CPU Steal ({$steal}%)",
            'summary' => "The hypervisor is throttling this VM — {$steal}% of CPU cycles are being stolen. Common on Vultr/DO/AWS burstable instances during peak times.",
            'actions' => [
                'top   # Observe %st column for steal',
                '# Short-term: nothing you can do — the host is overloaded',
                '# Long-term: upgrade to a dedicated CPU plan or move to a less-loaded host',
                '# Check with your cloud provider if this is sustained',
            ],
        ];
    }

    // ── 17. High I/O wait ─────────────────────────────────────────────────────
    if (($diag['cpu']['iowait_pct'] ?? 0) >= 30) {
        $iowait = $diag['cpu']['iowait_pct'];
        return [
            'title'   => "High Disk I/O Wait ({$iowait}%)",
            'summary' => "Processes are spending {$iowait}% of CPU time waiting for disk. Disk is likely slow or full.",
            'actions' => [
                'iostat -x 1 5   # Identify which disk is bottlenecked',
                'iotop -o        # See which processes are doing the most I/O',
                "sudo systemctl restart {$db}   # MySQL may be doing excessive I/O",
                'sudo php /var/www/moodle/admin/cli/purge_caches.php   # Clear Moodle caches',
            ],
        ];
    }

    // ── 18. Disk hardware errors ──────────────────────────────────────────────
    if (($diag['disk_errors']['count'] ?? 0) > 0) {
        return [
            'title'   => 'Disk Hardware Errors Detected',
            'summary' => "The kernel log shows disk read/write errors. The disk may be failing. Data loss risk.",
            'actions' => [
                'sudo dmesg | grep -iE "I/O error|disk error|read error" | tail -20',
                'sudo smartctl -a /dev/sda   # Check SMART disk health (install: apt install smartmontools)',
                'sudo badblocks -sv /dev/sda   # Scan for bad sectors (takes time)',
                '# URGENT: take a full backup immediately',
            ],
        ];
    }

    // ── 19. TIME_WAIT storm ───────────────────────────────────────────────────
    if (($diag['sockets']['time_wait'] ?? 0) >= ($thresholds['time_wait_warn'] ?? 500)) {
        $tw = $diag['sockets']['time_wait'];
        return [
            'title'   => "TCP TIME_WAIT Storm ({$tw} sockets)",
            'summary' => "Extremely high number of TCP sockets in TIME_WAIT state. This can exhaust ephemeral ports and prevent new connections.",
            'actions' => [
                "sysctl net.ipv4.tcp_tw_reuse   # Should be 1",
                "echo 1 | sudo tee /proc/sys/net/ipv4/tcp_tw_reuse",
                "sysctl net.ipv4.ip_local_port_range   # Should be large, e.g. 10000 65000",
                "echo 'net.ipv4.tcp_tw_reuse = 1' | sudo tee -a /etc/sysctl.conf",
                "sudo sysctl -p",
            ],
        ];
    }

    // ── 20. CLOSE_WAIT leak ───────────────────────────────────────────────────
    if (($diag['sockets']['close_wait'] ?? 0) >= ($thresholds['close_wait_warn'] ?? 100)) {
        $cw = $diag['sockets']['close_wait'];
        return [
            'title'   => "CLOSE_WAIT Socket Leak ({$cw} sockets)",
            'summary' => "{$cw} sockets stuck in CLOSE_WAIT. The application is not closing connections it no longer needs. Often caused by PHP-FPM or MySQL connection pooling issues.",
            'actions' => [
                "ss -s   # Check current socket states",
                "sudo systemctl restart {$php_fpm}   # Clear stuck PHP connections",
                "sudo systemctl restart {$webserver}  # Clear nginx keep-alive sockets",
            ],
        ];
    }

    // ── 21. Moodle maintenance mode ───────────────────────────────────────────
    if (!empty($diag['moodle_fs']['maintenance_mode'])) {
        return [
            'title'   => 'Moodle is in Maintenance Mode',
            'summary' => 'Moodle\'s maintenance mode is active. Only administrators can log in. Users see a "maintenance" page.',
            'actions' => [
                '# Disable via CLI:',
                'sudo php /var/www/moodle/admin/cli/maintenance.php --disable',
                '# Or remove the file:',
                "sudo rm -f {$diag['moodle_fs']['dataroot_writable']}/maintenance.html   # wrong — check actual dataroot",
                '# Or via Moodle admin UI: Site Admin → Server → Maintenance Mode',
            ],
        ];
    }

    // ── 22. Moodle dataroot not writable ──────────────────────────────────────
    if (isset($diag['moodle_fs']['dataroot_writable']) && $diag['moodle_fs']['dataroot_writable'] === false) {
        return [
            'title'   => 'Moodle Dataroot Not Writable',
            'summary' => 'The Moodle data directory is not writable by the web server. File uploads, caching, and sessions will fail.',
            'actions' => [
                "sudo chown -R www-data:www-data /var/moodledata   # Fix ownership",
                "sudo chmod 750 /var/moodledata                     # Fix permissions",
                'df -h /var/moodledata   # Check if disk is full',
            ],
        ];
    }

    // ── 23. Moodle cron stuck ────────────────────────────────────────────────
    if (!empty($diag['moodle_cron']['stuck'])) {
        $runtime = (int)round(($diag['moodle_cron']['longest_runtime_secs'] ?? 0) / 60);
        return [
            'title'   => "Moodle Cron Stuck (running {$runtime} min)",
            'summary' => "A Moodle cron process has been running for {$runtime} minutes. It may be consuming CPU/memory and blocking other tasks.",
            'actions' => [
                'ps aux | grep cron.php   # Find the PID',
                'sudo kill -9 [PID]       # Kill the stuck cron',
                'sudo php /var/www/moodle/admin/cli/cron.php   # Run cron manually to check',
                '# Check what task is hanging: Site Admin → Server → Scheduled Tasks',
            ],
        ];
    }

    // ── 24. Redis unreachable (if used for sessions) ──────────────────────────
    if (!empty($diag['redis']['detected']) && !empty($diag['redis']) &&
        ($diag['redis']['reachable'] ?? true) === false) {
        return [
            'title'   => 'Redis is Down',
            'summary' => 'Redis is not responding. If Moodle uses Redis for sessions or caching, users will not be able to log in.',
            'actions' => [
                'sudo systemctl start redis-server',
                'sudo systemctl status redis-server',
                'redis-cli ping   # Should return PONG',
                "sudo journalctl -u redis-server -n 50",
            ],
        ];
    }

    // ── 25. NTP not synced ────────────────────────────────────────────────────
    if (isset($diag['ntp']['synced']) && $diag['ntp']['synced'] === false) {
        return [
            'title'   => 'NTP Time Sync Not Active',
            'summary' => 'System clock is not synced to NTP. Clock drift can cause Moodle cron issues, session token mismatches, and SSL errors.',
            'actions' => [
                'timedatectl   # Check current sync status',
                'sudo systemctl enable --now systemd-timesyncd',
                'sudo timedatectl set-ntp true',
                '# Or: sudo apt install ntp && sudo systemctl enable ntp',
            ],
        ];
    }

    // ── 26. InnoDB buffer pool hit rate low ───────────────────────────────────
    $innodb_hit = $diag['mysql']['innodb_buffer_hit_rate'] ?? null;
    if ($innodb_hit !== null && $innodb_hit < 90) {
        return [
            'title'   => "MySQL InnoDB Buffer Pool Hit Rate Low ({$innodb_hit}%)",
            'summary' => "InnoDB buffer pool hit rate is {$innodb_hit}% — should be >95%. MySQL is doing excessive disk I/O to satisfy queries. Increase innodb_buffer_pool_size.",
            'actions' => [
                "sudo mysql -e 'SHOW STATUS LIKE \"Innodb_buffer_pool%\";'",
                '# Increase in /etc/mysql/mysql.conf.d/mysqld.cnf:',
                '# innodb_buffer_pool_size = 1G   (use 50-80% of available RAM)',
                "sudo systemctl restart {$db}",
            ],
        ];
    }

    // ── 27. Moodle cron failed tasks ─────────────────────────────────────────
    if (($diag['moodle_cron']['failed_tasks'] ?? 0) > 5) {
        $count = $diag['moodle_cron']['failed_tasks'];
        return [
            'title'   => "Moodle Has {$count} Failed Scheduled Tasks",
            'summary' => "Multiple Moodle scheduled tasks are failing. This can cause grade processing, email delivery, and report generation to stop working.",
            'actions' => [
                'sudo php /var/www/moodle/admin/cli/scheduled_task.php --list   # List all tasks',
                '# Check in Moodle: Site Admin → Server → Scheduled Tasks',
                'sudo php /var/www/moodle/admin/cli/cron.php --verbose   # Run and see errors',
            ],
        ];
    }

    // ── 28. Slow FPM requests ─────────────────────────────────────────────────
    if (($diag['fpm']['slow_requests'] ?? 0) > 0) {
        $slow = $diag['fpm']['slow_requests'];
        return [
            'title'   => "PHP-FPM Slow Requests ({$slow})",
            'summary' => "{$slow} PHP request(s) have been logged as slow. Slow requests consume workers and can cause pool exhaustion.",
            'actions' => [
                "cat /var/log/php-fpm/www.slow.log 2>/dev/null | tail -50",
                'sudo php /var/www/moodle/admin/cli/purge_caches.php',
                "# Check Moodle: Site Admin → Reports → Performance overview",
            ],
        ];
    }

    // ── 29. High load ─────────────────────────────────────────────────────────
    $load = $diag['load']['avg1'] ?? 0;
    $cores= $diag['load']['cores'] ?? 1;
    if ($load >= ($thresholds['load_crit'] ?? 10.0)) {
        return [
            'title'   => "Extreme Server Load ({$load}) — {$cores} CPU cores",
            'summary' => "1-minute load average is {$load} on a {$cores}-core server ({$diag['load']['norm1']} per core). The server is severely overloaded.",
            'actions' => [
                'top   # Identify what is consuming CPU',
                'sudo ps aux --sort=-%cpu | head -20',
                "sudo systemctl restart {$php_fpm}",
            ],
        ];
    }

    // ── 30. HTTP 4xx — server is alive, returning auth/client error ──────────
    // IMPORTANT: This check must come BEFORE the PHP-FPM running check.
    // A 4xx response PROVES the web server (and likely PHP-FPM) is running —
    // so diagnosing "PHP-FPM is not running" for a 401 is always wrong.
    if (substr($errtype, 0, 5) === 'HTTP_') {
        $http_num = (int)substr($errtype, 5);
        if ($http_num >= 400 && $http_num < 500) {
            $code_explanations = [
                401 => 'HTTP 401 Unauthorized — the monitor\'s request was challenged with an authentication requirement. Likely causes: Nginx basic-auth (auth_basic), a WAF / reverse-proxy auth layer, or Moodle guest access disabled. The server and PHP-FPM ARE running.',
                403 => 'HTTP 403 Forbidden — the monitor\'s IP or user-agent is blocked by a WAF rule, Moodle IP restriction, or web server ACL. The server IS running.',
                404 => 'HTTP 404 Not Found — the URL the monitor is checking may have changed, or Moodle is not installed at that path. The server IS running.',
                429 => 'HTTP 429 Too Many Requests — the server is rate-limiting the monitor\'s requests. The server IS running but under load.',
            ];
            $summary = $code_explanations[$http_num]
                ?? "HTTP {$http_num} — the server responded with a client-error code. The web server IS running.";
            return [
                'title'   => "HTTP {$http_num} — Server Is Running",
                'summary' => $summary,
                'actions' => [
                    "# Check if basic-auth is enabled in nginx/Apache config:",
                    "grep -r 'auth_basic' /etc/nginx/sites-enabled/ /etc/apache2/sites-enabled/ 2>/dev/null",
                    "# Check Moodle guest access: Site Admin → Users → Permissions → User policies → Allow guest access",
                    "# Check WAF / Cloudflare / fail2ban isn't blocking the monitor's IP",
                    "curl -I {$check['url']}   # Confirm response from outside the server",
                ],
            ];
        }
    }

    // ── 31. PHP-FPM process not running ──────────────────────────────────────
    // Only reached for hard failures (5xx, timeout, connection refused, etc.) —
    // never for 4xx, which are caught above and prove the server is running.
    $fpm_running = !empty($diag['processes']['php_fpm']['running']);
    if (!$fpm_running) {
        return [
            'title'   => 'PHP-FPM is Not Running',
            'summary' => "The {$php_fpm} process is not running. All PHP requests will fail or return 502 Bad Gateway.",
            'actions' => [
                "sudo systemctl start {$php_fpm}",
                "sudo systemctl status {$php_fpm}",
                "sudo journalctl -u {$php_fpm} -n 50",
            ],
        ];
    }

    // ── 32. HTTP 500 / 502 / 503 ─────────────────────────────────────────────
    if (substr($errtype, 0, 5) === 'HTTP_' && (int)substr($errtype, 5) >= 500) {
        $code = substr($errtype, 5);
        $explanations = [
            '502' => '502 Bad Gateway — nginx cannot reach PHP-FPM (PHP-FPM down or pool exhausted)',
            '503' => '503 Service Unavailable — Moodle maintenance mode or all workers busy',
            '504' => '504 Gateway Timeout — PHP-FPM took too long to respond (slow DB or infinite loop)',
        ];
        $detail = $explanations[$code] ?? "HTTP {$code} — server error";
        return [
            'title'   => "HTTP {$code} Server Error",
            'summary' => $detail,
            'actions' => [
                "sudo tail -50 /var/log/{$webserver}/error.log",
                "sudo journalctl -u {$php_fpm} -n 50",
                "sudo systemctl restart {$php_fpm}",
                'sudo php /var/www/moodle/admin/cli/purge_caches.php',
            ],
        ];
    }

    // ── 32. Timeout ───────────────────────────────────────────────────────────
    if ($errtype === 'TIMEOUT') {
        return [
            'title'   => "Request Timeout (>{$timeout}s)",
            'summary' => 'Moodle is not responding within the timeout limit. PHP, the database, or the server may be overloaded, or a slow Moodle cron task is consuming all resources.',
            'actions' => [
                "sudo systemctl restart {$php_fpm}",
                "sudo systemctl restart {$webserver}",
                "sudo systemctl restart {$db}",
                'sudo php /var/www/moodle/admin/cli/purge_caches.php',
                'ps aux | grep cron.php   # Check for stuck cron',
            ],
        ];
    }

    // ── Fallback ──────────────────────────────────────────────────────────────
    return [
        'title'   => $errtype,
        'summary' => $check['error_detail'] ?? 'Unknown failure',
        'actions' => [
            "sudo systemctl restart {$webserver}",
            "sudo systemctl restart {$php_fpm}",
            "sudo systemctl restart {$db}",
            'sudo php /var/www/moodle/admin/cli/purge_caches.php',
        ],
    ];
}

// ═══════════════════════════════════════════════════════════════════════════════
// EMAIL
// ═══════════════════════════════════════════════════════════════════════════════

function send_down_alert(array $site, array $CONFIG, array $check, array $diag): void {
    $email    = $CONFIG['alert_email'] ?? '';
    $from     = $CONFIG['alert_from']  ?? 'monitor@server';
    $sitename = $site['name'] ?? $site['url'];

    $primary_cause = diagnose_primary_cause($check, $diag, $CONFIG);
    $subject       = "DOWN: {$sitename} -- {$primary_cause['title']}";
    $body          = compose_alert_body($sitename, $site['url'], $check, $diag, $primary_cause, $site, $CONFIG);

    $headers = "From: Site Down Alert <{$from}>\r\n"
             . "Reply-To: {$from}\r\n"
             . "Content-Type: text/plain; charset=UTF-8\r\n"
             . "X-Priority: 1\r\n"
             . "X-Mailer: local_downalert-server-monitor/1.0.6\r\n";

    @mail($email, $subject, $body, $headers);
}

function send_recovery_email(array $site, array $CONFIG, array $check, int $downtime_secs): void {
    $email = $CONFIG['alert_email'] ?? '';
    if (empty($email)) return;
    $from     = $CONFIG['alert_from'] ?? 'monitor@server';
    $sitename = $site['name'] ?? $site['url'];
    $mins     = (int)round($downtime_secs / 60);
    $subject  = "RECOVERED: {$sitename} is back online (was down ~{$mins} min)";
    $body     = "SITE RECOVERED\n" . str_repeat('=', 60) . "\n\n";
    $body    .= "Site:       {$site['url']}\n";
    $body    .= "Recovered:  " . date('D, d M Y H:i:s T') . "\n";
    $body    .= "Downtime:   approximately {$mins} minutes\n";
    $body    .= "HTTP code:  {$check['http_code']} ({$check['duration_ms']}ms)\n";
    $timing   = $check['timing'] ?? [];
    if (!empty($timing['ttfb_ms'])) {
        $body .= "TTFB:       {$timing['ttfb_ms']}ms\n";
    }
    $headers  = "From: Site Down Alert <{$from}>\r\nContent-Type: text/plain; charset=UTF-8\r\n";
    @mail($email, $subject, $body, $headers);
}

function compose_alert_body(
    string $sitename,
    string $siteurl,
    array  $check,
    array  $diag,
    array  $cause,
    array  $site,
    array  $CONFIG
): string {
    $ts   = date('D, d M Y H:i:s T');
    $eq   = str_repeat('=', 64);
    $dash = str_repeat('-', 64);

    $php_fpm   = $CONFIG['_detected_php_fpm']  ?? 'php-fpm';
    $webserver = $CONFIG['_detected_webserver'] ?? 'nginx';
    $db        = $CONFIG['_detected_db']        ?? 'mysql';

    $b  = "SITE DOWN ALERT -- {$sitename}\n{$eq}\n\n";
    $b .= "Site:        {$siteurl}\n";
    $b .= "Time:        {$ts}\n";
    $b .= "Failure:     {$check['error_type']} -- {$check['error_detail']}\n";

    // Timing breakdown
    $t = $check['timing'] ?? [];
    if (!empty($t)) {
        $b .= "Timing:      DNS={$t['dns_ms']}ms  Connect={$t['connect_ms']}ms  SSL={$t['ssl_ms']}ms  TTFB={$t['ttfb_ms']}ms  Total={$t['total_ms']}ms\n";
    }
    $b .= "\n";

    $b .= "PRIMARY CAUSE:\n{$eq}\n";
    $b .= "  {$cause['title']}\n\n";
    $b .= "  {$cause['summary']}\n\n";

    $b .= "IMMEDIATE ACTION -- SSH TO SERVER AND RUN:\n{$dash}\n";
    foreach ($cause['actions'] as $i => $action) {
        $b .= "  " . ($i + 1) . ". {$action}\n";
    }

    // ── Server status overview ────────────────────────────────────────────────
    $b .= "\nSERVER STATUS:\n{$dash}\n";

    // Processes
    foreach ($diag['processes'] ?? [] as $name => $proc) {
        $ok   = !empty($proc['running']);
        $icon = $ok ? '[OK]  ' : '[DOWN]';
        $stat = $ok ? "Running ({$proc['workers']} workers, PID {$proc['pid']})" : 'NOT RUNNING';
        $b   .= "  {$icon} " . str_pad(ucfirst($name), 14) . " {$stat}\n";
    }

    // Load
    $load  = $diag['load'] ?? [];
    $licon = ($load['status'] ?? 'ok') !== 'ok' ? '[WARN]' : '[OK]  ';
    $b    .= "  {$licon} " . str_pad('Load', 14) . " {$load['avg1']} / {$load['avg5']} / {$load['avg15']} (1/5/15 min) — {$load['cores']} cores\n";

    // CPU
    $cpu   = $diag['cpu'] ?? [];
    if (!empty($cpu['steal_pct']) || !empty($cpu['iowait_pct'])) {
        $cicon = ($cpu['status'] ?? 'ok') !== 'ok' ? '[WARN]' : '[OK]  ';
        $b    .= "  {$cicon} " . str_pad('CPU', 14) . " Steal: {$cpu['steal_pct']}%  IO Wait: {$cpu['iowait_pct']}%  Idle: {$cpu['idle_pct']}%\n";
    }

    // Memory
    $mem   = $diag['memory'] ?? [];
    $micon = ($mem['status'] ?? 'ok') !== 'ok' ? '[WARN]' : '[OK]  ';
    $b    .= "  {$micon} " . str_pad('Memory', 14) . " {$mem['used_pct']}% used ({$mem['available_mb']}MB free of {$mem['total_mb']}MB)\n";

    // Swap
    $swap  = $diag['swap'] ?? [];
    if (!empty($swap['total_mb'])) {
        $sicon = ($swap['status'] ?? 'ok') !== 'ok' ? '[WARN]' : '[OK]  ';
        $b    .= "  {$sicon} " . str_pad('Swap', 14) . " {$swap['used_pct']}% used ({$swap['free_gb']}GB free of {$swap['total_mb']}MB)\n";
    }

    // Disk (all mounts with problems)
    foreach ($diag['disk_all'] ?? [] as $mount => $d) {
        $dicon = ($d['status'] ?? 'ok') !== 'ok' ? '[WARN]' : '[OK]  ';
        $b    .= "  {$dicon} " . str_pad("Disk {$mount}", 14) . " {$d['used_pct']}% used ({$d['free_gb']}GB free)\n";
    }

    // Inodes (only show mounts with issues)
    foreach ($diag['inodes'] ?? [] as $mount => $in) {
        if (($in['used_pct'] ?? 0) < 70) continue;
        $iicon = ($in['status'] ?? 'ok') !== 'ok' ? '[WARN]' : '[OK]  ';
        $b    .= "  {$iicon} " . str_pad("Inodes {$mount}", 14) . " {$in['used_pct']}% used\n";
    }

    // Sockets
    $sockets = $diag['sockets'] ?? [];
    if (!empty($sockets)) {
        $sock_issue = ($sockets['tw_status'] ?? 'ok') !== 'ok' || ($sockets['cw_status'] ?? 'ok') !== 'ok';
        $sicon = $sock_issue ? '[WARN]' : '[OK]  ';
        $b    .= "  {$sicon} " . str_pad('Sockets', 14)
               . " ESTABLISHED:{$sockets['established']}  TIME_WAIT:{$sockets['time_wait']}  CLOSE_WAIT:{$sockets['close_wait']}\n";
    }

    // OOM events
    $oom = $diag['oom_events'] ?? [];
    if (($oom['count'] ?? 0) > 0) {
        $b .= "  [WARN] " . str_pad('OOM Killer', 14) . " Fired {$oom['count']} time(s) recently!\n";
    }

    // SSL
    $ssl = $diag['ssl'] ?? [];
    if (isset($ssl['expires_days'])) {
        $sicon = ($ssl['status'] ?? 'ok') !== 'ok' ? '[WARN]' : '[OK]  ';
        $msg   = $ssl['expires_days'] < 0 ? 'EXPIRED' : "valid, expires {$ssl['expires_date']} ({$ssl['expires_days']} days)";
        if (!empty($ssl['self_signed'])) $msg .= ' [SELF-SIGNED]';
        if (isset($ssl['host_matches']) && !$ssl['host_matches']) $msg .= ' [CN MISMATCH]';
        $b    .= "  {$sicon} " . str_pad('SSL', 14) . " {$msg}\n";
    }

    // DNS
    $dns   = $diag['dns'] ?? [];
    $nicon = ($dns['resolves'] ?? true) ? '[OK]  ' : '[FAIL]';
    $ntext = ($dns['resolves'] ?? true)
        ? "Resolves to {$dns['ip']} (DNS: {$dns['dns_ms']}ms)" . (!empty($dns['ptr']) ? "  PTR: {$dns['ptr']}" : '')
        : 'NOT RESOLVING';
    $b    .= "  {$nicon} " . str_pad('DNS', 14) . " {$ntext}\n";

    // PHP-FPM detail
    if (!empty($fpm['checked'])) {
        $fpm   = $diag['fpm'];
        $ficon = ($fpm['status'] ?? 'ok') !== 'ok' ? '[WARN]' : '[OK]  ';
        $b    .= "  {$ficon} " . str_pad('PHP-FPM', 14)
               . " {$fpm['active']}/{$fpm['total']} workers ({$fpm['pool_pct']}%)  queue:{$fpm['listen_queue']}  max_children_hit:{$fpm['max_children_reached']}  slow:{$fpm['slow_requests']}\n";
    }

    // OPcache
    if (!empty($diag['opcache']['enabled'])) {
        $opc   = $diag['opcache'];
        $oicon = ($opc['status'] ?? 'ok') !== 'ok' ? '[WARN]' : '[OK]  ';
        $b    .= "  {$oicon} " . str_pad('OPcache', 14)
               . " hit:{$opc['hit_rate']}%  mem:{$opc['mem_pct']}%  wasted:{$opc['wasted_pct']}%  scripts:{$opc['scripts']}\n";
    }

    // Webserver status
    $ws = $diag['webserver'] ?? [];
    if (!empty($ws['checked'])) {
        $wstype = $ws['type'] ?? 'webserver';
        if ($wstype === 'nginx') {
            $b .= "  [OK]   " . str_pad('Nginx', 14) . " active:{$ws['active_conn']}  reading:{$ws['reading']}  writing:{$ws['writing']}  waiting:{$ws['waiting']}\n";
        } elseif ($wstype === 'apache') {
            $b .= "  [OK]   " . str_pad('Apache', 14) . " busy:{$ws['busy_workers']}  idle:{$ws['idle_workers']}  req/s:{$ws['req_per_sec']}\n";
        }
    }

    // MySQL
    if (!empty($diag['mysql']['checked'])) {
        $sql = $diag['mysql'];
        if (!empty($sql['connections'])) {
            $cicon = $sql['connections']['status'] !== 'ok' ? '[WARN]' : '[OK]  ';
            $b    .= "  {$cicon} " . str_pad('MySQL Conns', 14) . " {$sql['connections']['current']}/{$sql['connections']['max']} ({$sql['connections']['pct']}%)";
            if (!empty($sql['threads_running'])) $b .= "  threads_running:{$sql['threads_running']}";
            $b .= "\n";
        }
        if (isset($sql['innodb_buffer_hit_rate'])) {
            $iicon = $sql['innodb_buffer_hit_rate'] < 95 ? '[WARN]' : '[OK]  ';
            $b    .= "  {$iicon} " . str_pad('InnoDB', 14) . " buffer pool hit rate: {$sql['innodb_buffer_hit_rate']}%\n";
        }
        if (!empty($sql['replication']['is_replica'])) {
            $rep   = $sql['replication'];
            $ricon = $rep['status'] !== 'ok' ? '[WARN]' : '[OK]  ';
            $b    .= "  {$ricon} " . str_pad('Replication', 14) . " IO:" . ($rep['io_running'] ? 'OK' : 'FAIL')
                   . "  SQL:" . ($rep['sql_running'] ? 'OK' : 'FAIL') . "  lag:{$rep['lag_seconds']}s\n";
        }
    }

    // Redis
    if (!empty($diag['redis']['detected']) && !empty($diag['redis']['reachable'])) {
        $r     = $diag['redis'];
        $ricon = ($r['status'] ?? 'ok') !== 'ok' ? '[WARN]' : '[OK]  ';
        $b    .= "  {$ricon} " . str_pad('Redis', 14)
               . " mem:{$r['mem_mb']}MB/{$r['max_mb']}MB ({$r['mem_pct']}%)  clients:{$r['clients']}  hit_rate:{$r['hit_rate']}%  evicted:{$r['evicted_keys']}\n";
    } elseif (!empty($diag['redis']['detected']) && empty($diag['redis']['reachable'])) {
        $b .= "  [FAIL] " . str_pad('Redis', 14) . " NOT REACHABLE\n";
    }

    // Moodle filesystem
    $mfs = $diag['moodle_fs'] ?? [];
    if (!empty($mfs['checked'])) {
        if (isset($mfs['maintenance_mode']) && $mfs['maintenance_mode']) {
            $b .= "  [WARN] " . str_pad('Moodle', 14) . " IN MAINTENANCE MODE\n";
        }
        if (isset($mfs['dataroot_writable']) && !$mfs['dataroot_writable']) {
            $b .= "  [FAIL] " . str_pad('Dataroot', 14) . " NOT WRITABLE\n";
        }
        if (isset($mfs['config_world_readable']) && $mfs['config_world_readable']) {
            $b .= "  [WARN] " . str_pad('config.php', 14) . " IS WORLD-READABLE (security risk)\n";
        }
    }

    // Cron
    $cron = $diag['moodle_cron'] ?? [];
    if (!empty($cron['stuck'])) {
        $mins = (int)round(($cron['longest_runtime_secs'] ?? 0) / 60);
        $b .= "  [WARN] " . str_pad('Cron', 14) . " STUCK — running {$mins} minutes\n";
    }
    if (!empty($cron['failed_tasks'])) {
        $b .= "  [WARN] " . str_pad('Moodle Tasks', 14) . " {$cron['failed_tasks']} FAILED scheduled task(s)\n";
    }

    // Backup recency
    $backup = $diag['moodle_backup'] ?? [];
    if (!empty($backup['checked']) && isset($backup['age_days'])) {
        $bicon = ($backup['status'] ?? 'ok') !== 'ok' ? '[WARN]' : '[OK]  ';
        $b    .= "  {$bicon} " . str_pad('Last Backup', 14) . " {$backup['age_days']} day(s) ago ({$backup['file_count']} backup file(s))\n";
    }

    // Security
    $sec = $diag['security'] ?? [];
    if (!empty($sec['ssh_failures_today'])) {
        $b .= "  [INFO] " . str_pad('SSH Failures', 14) . " {$sec['ssh_failures_today']} failed SSH auth attempts today\n";
    }

    // Uptime
    $up = $diag['uptime'] ?? [];
    if (!empty($up['human'])) {
        $b .= "  [INFO] " . str_pad('Uptime', 14) . " {$up['human']}\n";
    }

    // NTP
    $ntp = $diag['ntp'] ?? [];
    if (isset($ntp['synced'])) {
        $ntpicon = $ntp['synced'] ? '[OK]  ' : '[WARN]';
        $ntpmsg  = $ntp['synced'] ? 'Synced' : 'NOT SYNCED — clock drift risk';
        if (!empty($ntp['offset_ms'])) $ntpmsg .= " (offset: {$ntp['offset_ms']}ms)";
        $b .= "  {$ntpicon} " . str_pad('NTP', 14) . " {$ntpmsg}\n";
    }

    // Moodle ping health
    if (!empty($diag['ping_health']['checks'])) {
        $b .= "\nMOODLE HEALTH (from last successful ping):\n{$dash}\n";
        foreach ($diag['ping_health']['checks'] as $name => $c) {
            $icon = ($c['status'] ?? 'ok') === 'ok' ? '[OK]  ' : '[WARN]';
            $b   .= "  {$icon} " . str_pad(ucfirst($name), 14) . " " . ($c['message'] ?? '') . "\n";
        }
    }

    // Error logs
    if (!empty($diag['error_logs'])) {
        $b .= "\nRECENT SERVER ERRORS (last 64KB of each log):\n{$dash}\n";
        foreach ($diag['error_logs'] as $source => $lines) {
            $b .= "  [{$source}]\n";
            foreach (array_slice($lines, 0, 5) as $line) {
                $b .= "    " . substr($line, 0, 140) . "\n";
            }
            $b .= "\n";
        }
    }

    // Webserver config
    $wsc = $diag['webserver_config'] ?? [];
    if (!empty($wsc['checked']) && !$wsc['ok']) {
        $b .= "\nWEBSERVER CONFIG ERROR:\n{$dash}\n  {$wsc['output']}\n";
    }

    // OOM events
    if (($diag['oom_events']['count'] ?? 0) > 0) {
        $b .= "\nKERNEL OOM EVENTS:\n{$dash}\n";
        foreach ($diag['oom_events']['events'] ?? [] as $e) {
            $b .= "  {$e}\n";
        }
    }

    // Quick-fix SSH reference
    $root = $site['moodle_root'] ?? '/var/www/moodle';
    $b .= "\nQUICK-FIX SSH REFERENCE:\n{$dash}\n";
    $b .= "  Restart web server:    sudo systemctl restart {$webserver}\n";
    $b .= "  Restart PHP-FPM:       sudo systemctl restart {$php_fpm}\n";
    $b .= "  Restart database:      sudo systemctl restart {$db}\n";
    $b .= "  Clear Moodle cache:    sudo php {$root}/admin/cli/purge_caches.php\n";
    $b .= "  Run Moodle cron:       sudo php {$root}/admin/cli/cron.php\n";
    $b .= "  Check disk:            df -h && df -i\n";
    $b .= "  Check memory:          free -h\n";
    $b .= "  Check processes:       ps aux | grep -E 'php|mysql|nginx|redis'\n";
    $b .= "  Check socket states:   ss -s\n";
    $b .= "  Open file desc:        cat /proc/sys/fs/file-nr\n";
    $b .= "  Web server errors:     sudo tail -100 /var/log/{$webserver}/error.log\n";
    $b .= "  PHP-FPM errors:        sudo journalctl -u {$php_fpm} -n 50\n";
    $b .= "  OOM events:            sudo dmesg | grep -i oom | tail -20\n";
    $b .= "  Disk errors:           sudo dmesg | grep -iE 'I/O error|disk error'\n";
    $b .= "  Renew SSL cert:        sudo certbot renew\n";
    $b .= "  Check NTP:             timedatectl\n";
    $b .= "  Moodle maintenance:    sudo php {$root}/admin/cli/maintenance.php --disable\n";
    if (!empty($CONFIG['_detected_redis'])) {
        $b .= "  Redis status:          redis-cli info server | head -20\n";
    }

    $b .= "\n{$dash}\n";
    $b .= "Sent by Site Down Alert Monitor v1.0.6 — cron every 3 minutes\n";
    $b .= "Stack: {$webserver} | {$php_fpm} | {$db} | Server: " . gethostname() . "\n";

    return $b;
}

// ═══════════════════════════════════════════════════════════════════════════════
// STATE MANAGEMENT
// ═══════════════════════════════════════════════════════════════════════════════

function load_state(string $path): array {
    if (!file_exists($path)) return [];
    $data = @json_decode(file_get_contents($path), true);
    return is_array($data) ? $data : [];
}

function save_state(string $path, array $state): void {
    @file_put_contents($path, json_encode($state, JSON_PRETTY_PRINT));
}
