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
 * Site Down Alert standalone server monitor.
 *
 * This script runs from the server's crontab (every 3 minutes), NOT inside Moodle,
 * so it keeps working and can send an alert when Moodle itself is down. For that
 * reason it does not load Moodle's config.php or use Moodle APIs: it uses PHP's
 * curl extension and mail(), and reads system information with read-only commands
 * (df, pgrep, ss, nginx -t, redis-cli info and similar).
 *
 * Usage, one site (settings are read from the site's plugin settings and cached):
 *   php monitor.php --moodle-url=https://moodle.example.com --token=HEALTH_TOKEN
 * Usage, several sites on one server: copy config.example.php to config.php, then
 *   php monitor.php
 *
 * What it checks: HTTP status and timing, response body (maintenance mode, PHP
 * errors), SSL certificate, DNS, disk and inodes on every mount, memory, swap, load,
 * CPU steal and I/O wait, sockets, open files, web server, PHP-FPM, database,
 * Redis, the Moodle data folder, cron, backups, firewall and clock sync. When a
 * site is down it works out the most likely cause and emails it with the fix.
 *
 * @package    local_downalert
 * @copyright  2026 LMS Labs
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

// This is a CLI tool that must run without Moodle, so it has no MOODLE_INTERNAL check.
// phpcs:disable moodle.Files.MoodleInternal.MoodleInternalGlobalState
// phpcs:disable moodle.Files.RequireLogin.Missing

namespace local_downalert\server_monitor;

if (php_sapi_name() !== 'cli') {
    http_response_code(403);
    exit('CLI only');
}

/** @var string Monitor version, sent in the User-Agent header and the results. */
const MONITOR_VERSION = '1.3.0';
/** @var string Plugin endpoint for settings and results. */
const API_PATH = '/local/downalert/monitor_api.php';
/** @var string Plugin health endpoint. */
const PING_PATH = '/local/downalert/ping.php';

$opts = getopt('', ['moodle-url:', 'token:', 'help']);
if (isset($opts['help'])) {
    echo "Usage:\n  php monitor.php --moodle-url=https://moodle.example.com --token=HEALTH_TOKEN\n"
        . "  php monitor.php            (reads the sites from config.php next to this file)\n";
    exit(0);
}
$moodleurl = isset($opts['moodle-url']) ? rtrim($opts['moodle-url'], '/') : null;
$remotetoken = $opts['token'] ?? null;

if ($moodleurl && $remotetoken) {
    // One site: read its settings from the plugin, keep a copy for when the site is down.
    $config = load_remote_config($moodleurl, $remotetoken);
    $sites = [[
        'name' => $config['site_name'] ?? $moodleurl,
        'url' => $moodleurl,
        'moodle_root' => $config['moodle_root'] ?? '',
        'dataroot' => $config['dataroot'] ?? '',
        'ping_path' => PING_PATH,
        'ping_token' => $remotetoken,
    ]];
} else {
    $configfile = __DIR__ . '/config.php';
    if (!file_exists($configfile)) {
        echo "[ERROR] No --moodle-url/--token given and no config.php next to this script.\n";
        echo "  One site:      php monitor.php --moodle-url=https://moodle.example.com --token=HEALTH_TOKEN\n";
        echo "                 (the token is on the plugin settings page in Moodle)\n";
        echo "  Several sites: copy config.example.php to config.php and list the sites in it.\n";
        exit(1);
    }
    $config = require($configfile);
    $sites = [];
    foreach ((array) ($config['sites'] ?? []) as $site) {
        if (empty($site['url'])) {
            continue;
        }
        $site['url'] = rtrim($site['url'], '/');
        if (!empty($site['ping_token']) && empty($site['ping_path'])) {
            $site['ping_path'] = PING_PATH;
        }
        $sites[] = $site;
    }
}

if (empty($sites)) {
    logline("No sites to monitor. Add sites to config.php, or use --moodle-url and --token.");
    exit(0);
}

$config = auto_detect_and_merge($config);

logline("Server stack detected: " . $config['_detected_webserver'] . " | " . $config['_detected_php_fpm']
    . " | " . $config['_detected_db'] . (!empty($config['_detected_redis']) ? " | Redis" : ""));


// PRE-LOOP: comprehensive server-level health (collected once, shared by all sites).

$serverhealth = collect_server_health($config);
echo "[" . date('Y-m-d H:i:s') . "] Server health: "
    . "disk=" . $serverhealth['disk_summary']['worst_pct'] . "% "
    . "mem=" . $serverhealth['memory']['used_pct'] . "% "
    . "swap=" . $serverhealth['swap']['used_pct'] . "% "
    . "load=" . $serverhealth['load']['avg1'] . " "
    . "steal=" . $serverhealth['cpu']['steal_pct'] . "% "
    . "iowait=" . $serverhealth['cpu']['iowait_pct'] . "%\n";

// MAIN LOOP — check each site.

$state       = load_state($config['state_file'] ?? state_dir() . '/state.json');
$runresults = [];

foreach ($sites as $i => $site) {
    echo "[" . date('Y-m-d H:i:s') . "] Checking: {$site['url']}\n";

    $result = check_site($site, $config['thresholds'] ?? []);

    // Build per-site result record for status.json.
    $siteresult = [
        'url'               => $site['url'],
        'name'              => $site['name'] ?? $site['url'],
        'status'            => 'ok',
        'http_code'         => $result['http_code'],
        'response_ms'       => $result['duration_ms'],
        'timing'            => $result['timing'] ?? [],
        'body_check'        => $result['body_check'] ?? [],
        'sec_headers'       => $result['sec_headers'] ?? [],
        'ssl_check'         => $result['ssl_check'] ?? [],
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

        // Collect warnings from ping data.
        if (!empty($result['ping_data'])) {
            $pd = $result['ping_data'];
            $siteresult['ping_data'] = $pd;
        }

        // Collect warnings from body check.
        $bc = $result['body_check'] ?? [];
        if (!empty($bc['in_maintenance'])) {
            $siteresult['warnings'][] = 'Site is in Moodle maintenance mode';
            $siteresult['status'] = 'warn';
        }
        if (!empty($bc['has_error'])) {
            $siteresult['warnings'][] = 'PHP fatal error detected in response body';
            $siteresult['status'] = 'warn';
        }
        if (!empty($bc['response_too_small'])) {
            $siteresult['warnings'][] = 'Response body suspiciously small (possible blank page)';
            $siteresult['status'] = 'warn';
        }
        if (!empty($bc['no_https_redirect'])) {
            $siteresult['warnings'][] = 'HTTP does not redirect to HTTPS';
        }

        // SSL near-expiry warning.
        $ssl = $result['ssl_check'] ?? [];
        if (!empty($ssl['expires_days']) && $ssl['expires_days'] < 21 && $ssl['expires_days'] >= 0) {
            $siteresult['warnings'][] = "SSL expires in {$ssl['expires_days']} days";
            $siteresult['status'] = 'warn';
        }

        // Slow TTFB warning.
        $ttfb = $result['timing']['ttfb_ms'] ?? 0;
        if ($ttfb > 3000) {
            $siteresult['warnings'][] = "Slow TTFB: {$ttfb}ms (Moodle may be struggling)";
            $siteresult['status'] = 'warn';
        }

        // Server-level warnings (disk, memory, swap, CPU from pre-loop health).
        foreach (check_server_warnings($serverhealth, $config['thresholds'] ?? []) as $w) {
            $siteresult['warnings'][] = $w;
            if ($siteresult['status'] === 'ok') {
                $siteresult['status'] = 'warn';
            }
        }

        // Ping endpoint health warnings.
        if (!empty($result['ping_data'])) {
            $pd = $result['ping_data'];
            if (isset($pd['disk_used_pct']) && $pd['disk_used_pct'] >= 85) {
                $siteresult['warnings'][] = "Moodle disk: {$pd['disk_used_pct']}% full";
                $siteresult['status'] = 'warn';
            }
            if (isset($pd['mem_used_pct']) && $pd['mem_used_pct'] >= 85) {
                $siteresult['warnings'][] = "Moodle server memory: {$pd['mem_used_pct']}% used";
                $siteresult['status'] = 'warn';
            }
        }

        $runresults[$i] = $siteresult;

        if (!empty($state[$site['url']]['down'])) {
            $downtime = time() - ($state[$site['url']]['down_since'] ?? time());
            $sent = send_recovery_email($site, $config, $result, $downtime);
            echo $sent ? "  Recovery email sent\n" : "  [WARN] Recovery email could not be sent (check PHP mail()/sendmail)\n";
        }

        if (!empty($siteresult['warnings'])) {
            echo "  WARN: " . implode(', ', $siteresult['warnings']) . "\n";
        }

        $state[$site['url']]['down'] = false;
        continue;
    }

    // Site returned 4xx (server IS alive — treat as WARN, not DOWN)
    // A 4xx response requires a running web server (and often PHP-FPM) to produce.
    // Common causes: basic auth, WAF, Moodle guest access disabled, rate-limiting.
    // Do NOT send a "site is down" alert for these — they are configuration
    // or access issues, not outages. Show a warning on the health report instead.
    if (!empty($result['is_soft_fail'])) {
        $httpcode = $result['http_code'];
        $codemsgs = [
            401 => 'HTTP 401 — site requires authentication (basic auth, WAF, or Moodle guest access '
                . 'disabled). The server IS running.',
            403 => 'HTTP 403 — access denied by WAF, IP block, or Moodle permissions. The server IS running.',
            429 => 'HTTP 429 — rate-limiting active. The server IS running but throttling requests.',
        ];
        $warnmsg = $codemsgs[$httpcode] ?? "HTTP {$httpcode} — server responded with a client error. The server IS running.";
        $siteresult['status']   = 'warn';
        $siteresult['warnings'][] = $warnmsg;
        $runresults[$i] = $siteresult;
        echo "  WARN (HTTP {$httpcode} — server is alive): {$warnmsg}\n";
        // Clear any previous down state — site is responding.
        $state[$site['url']]['down'] = false;
        continue;
    }

    // Site is DOWN.
    echo "  FAIL {$result['error_type']}: {$result['error_detail']}\n";
    $siteresult['status'] = 'down';

    $cooldown   = $config['alert_cooldown'] ?? 600;
    $lastalert = $state[$site['url']]['last_alert'] ?? 0;

    echo "  Running server diagnostics...\n";
    $diag = run_server_diagnostics($site, $config, $result, $serverhealth);
    $primarycause = diagnose_primary_cause($result, $diag, $config);

    $state[$site['url']]['last_diag']          = $diag;
    $state[$site['url']]['last_primary_cause'] = $primarycause;

    $siteresult['diag']          = $diag;
    $siteresult['primary_cause'] = $primarycause;
    $runresults[$i] = $siteresult;

    if ((time() - $lastalert) < $cooldown) {
        $remaining = $cooldown - (time() - $lastalert);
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

    if (empty($config['alert_email'])) {
        echo "  [WARN] alert_email not set in config.php — skipping email.\n";
        continue;
    }

    $sent = send_down_alert($site, $config, $result, $diag);
    echo $sent ? "  Alert email sent to {$config['alert_email']}\n"
        : "  [WARN] Alert email to {$config['alert_email']} could not be sent (check PHP mail()/sendmail)\n";
}

save_state($config['state_file'] ?? state_dir() . '/state.json', $state);

// Send each site its own results, for the Moodle health report page.
$summary = ['ok' => 0, 'warn' => 0, 'down' => 0];
foreach ($runresults as $r) {
    $summary[$r['status']] = ($summary[$r['status']] ?? 0) + 1;
}
$serverinfo = [
    'hostname' => (string) (gethostname() ?: ''),
    'webserver' => $config['_detected_webserver'] ?? '',
    'php_fpm' => $config['_detected_php_fpm'] ?? '',
    'db' => $config['_detected_db'] ?? '',
    'redis' => $config['_detected_redis'] ?? '',
    'load_1' => $serverhealth['load']['avg1'] ?? 0,
    'load_5' => $serverhealth['load']['avg5'] ?? 0,
    'load_15' => $serverhealth['load']['avg15'] ?? 0,
    'disk_used_pct' => $serverhealth['disk_summary']['worst_pct'] ?? 0,
    'mem_used_pct' => $serverhealth['memory']['used_pct'] ?? 0,
    'swap_used_pct' => $serverhealth['swap']['used_pct'] ?? 0,
    'cpu_steal_pct' => $serverhealth['cpu']['steal_pct'] ?? 0,
    'cpu_iowait_pct' => $serverhealth['cpu']['iowait_pct'] ?? 0,
    'uptime_days' => $serverhealth['uptime']['days'] ?? null,
    'ntp_synced' => $serverhealth['ntp']['synced'] ?? null,
];
foreach ($sites as $i => $site) {
    if (empty($site['ping_token']) || !isset($runresults[$i]) || $runresults[$i]['status'] === 'down') {
        continue;
    }
    $report = [
        'generated' => date('Y-m-d H:i:s'),
        'generated_ts' => time(),
        'monitor_version' => MONITOR_VERSION,
        'server' => $serverinfo,
        'summary' => ['total' => 1] + $summary,
        'sites' => [$runresults[$i]],
    ];
    $sent = post_report($site['url'], $site['ping_token'], $report);
    logline("Results sent to {$site['url']}: " . ($sent ? 'saved' : 'FAILED'));
}
logline("Done. ({$summary['ok']} OK, {$summary['warn']} warn, {$summary['down']} down)");

/**
 * Prints a timestamped log line.
 *
 * @param string $message Text to print.
 */
function logline(string $message): void {
    echo '[' . date('Y-m-d H:i:s') . '] ' . $message . "\n";
}

/**
 * Folder for the monitor's state and settings cache, outside the Moodle code folder.
 *
 * @return string
 */
function state_dir(): string {
    $dir = rtrim(sys_get_temp_dir(), '/') . '/local_downalert_monitor';
    if (!is_dir($dir)) {
        @mkdir($dir, 0700, true);
    }
    return $dir;
}

/**
 * Reads the monitor settings from the site, or from the last cached copy when the site is down.
 *
 * @param string $moodleurl Site URL.
 * @param string $token Health token.
 * @return array Settings.
 */
function load_remote_config(string $moodleurl, string $token): array {
    $cache = state_dir() . '/config-' . md5($moodleurl) . '.json';
    $ch = curl_init($moodleurl . API_PATH . '?token=' . urlencode($token));
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 10,
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_USERAGENT => 'SiteDownAlert-Monitor/' . MONITOR_VERSION,
    ]);
    $raw = curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    $config = $code === 200 ? json_decode((string) $raw, true) : null;
    if (is_array($config)) {
        @file_put_contents($cache, json_encode($config));
        @chmod($cache, 0600);
        logline("Settings loaded from Moodle (alert email: " . ($config['alert_email'] ?: 'none') . ").");
        return $config;
    }
    if ($code === 403) {
        logline("[ERROR] Moodle refused the token (HTTP 403). Copy the health token from the plugin settings.");
        exit(1);
    }
    $cached = is_readable($cache) ? json_decode((string) file_get_contents($cache), true) : null;
    if (is_array($cached)) {
        logline("Moodle did not answer (HTTP {$code}): using the settings saved on the last run.");
        return $cached;
    }
    logline("[WARN] Moodle did not answer (HTTP {$code}) and no saved settings exist yet: checking without email alerts.");
    return [];
}

/**
 * Sends one site's results to the site's monitor endpoint.
 *
 * @param string $url Site URL.
 * @param string $token Health token.
 * @param array $report Results.
 * @return bool True when the site saved them.
 */
function post_report(string $url, string $token, array $report): bool {
    $ch = curl_init($url . API_PATH . '?action=report&token=' . urlencode($token));
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => json_encode($report, JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR),
        CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
        CURLOPT_TIMEOUT => 15,
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_USERAGENT => 'SiteDownAlert-Monitor/' . MONITOR_VERSION,
    ]);
    curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    return $code === 200;
}


// AUTO-DETECTION — detects server stack, fills gaps in user config.

/**
 * Auto detect and merge.
 *
 * @param array $config
 * @return array
 */
function auto_detect_and_merge(array $config): array {
    // PHP version & FPM.
    $phpfpmservice = 'php-fpm';
    $phpfpmnames   = [];
    $fpmlog         = '';

    $phpver = trim((string)shell_exec('php -r "echo PHP_MAJOR_VERSION.\'.\'.PHP_MINOR_VERSION;" 2>/dev/null'));
    if (preg_match('/^\d+\.\d+$/', $phpver)) {
        $versioned = "php{$phpver}-fpm";
        $phpfpmservice = $versioned;
        $phpfpmnames   = [$versioned, 'php-fpm'];
        if (is_readable("/var/log/php{$phpver}-fpm.log")) {
            $fpmlog = "/var/log/php{$phpver}-fpm.log";
        }
    } else {
        $phpfpmnames = ['php-fpm'];
    }

    if (empty($fpmlog) && is_readable('/var/log/php-fpm/error.log')) {
        $fpmlog = '/var/log/php-fpm/error.log';
    }
    if (empty($fpmlog) && is_readable('/var/log/php-fpm.log')) {
        $fpmlog = '/var/log/php-fpm.log';
    }

    // PHP error log.
    $phperrorlog = '';
    $phperrorlogcandidates = [
        '/var/log/php/error.log',
        '/var/log/php_errors.log',
        '/var/log/apache2/php_errors.log',
        '/tmp/php_errors.log',
    ];
    // Also try to get it from php.ini.
    $inierrorlog = trim((string)shell_exec('php -r "echo ini_get(\'error_log\');" 2>/dev/null'));
    if (!empty($inierrorlog) && is_readable($inierrorlog)) {
        $phperrorlog = $inierrorlog;
    } else {
        foreach ($phperrorlogcandidates as $p) {
            if (is_readable($p)) {
                $phperrorlog = $p;
                break;
            }
        }
    }

    // Web server.
    $webserverservice = 'nginx';
    $webservernames   = [];
    $webserverlog     = '';
    $webserveraccess  = '';
    $webserverstatusurl = '';

    foreach (['nginx' => 'nginx', 'apache2' => 'apache2', 'httpd' => 'httpd'] as $proc => $service) {
        $pid = trim((string)shell_exec("pgrep -x " . escapeshellarg($proc) . " 2>/dev/null"));
        if (!empty($pid)) {
            $webserverservice = $service;
            $webservernames   = [$proc];
            break;
        }
    }
    foreach (['nginx', 'apache2', 'httpd'] as $ws) {
        if (!in_array($ws, $webservernames)) {
            $webservernames[] = $ws;
        }
    }

    $wserrorcandidates = [
        '/var/log/nginx/error.log',
        '/var/log/apache2/error.log',
        '/var/log/httpd/error_log',
    ];
    foreach ($wserrorcandidates as $p) {
        if (is_readable($p)) {
            $webserverlog = $p;
            break;
        }
    }

    $wsaccesscandidates = [
        '/var/log/nginx/access.log',
        '/var/log/apache2/access.log',
        '/var/log/httpd/access_log',
    ];
    foreach ($wsaccesscandidates as $p) {
        if (is_readable($p)) {
            $webserveraccess = $p;
            break;
        }
    }

    // Web server status endpoint auto-detect.
    if ($webserverservice === 'nginx') {
        foreach (['http://127.0.0.1/nginx_status', 'http://localhost/nginx_status'] as $try) {
            $ch = curl_init($try);
            curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 2]);
            $body = curl_exec($ch);
            curl_close($ch);
            if ($body && strpos($body, 'Active connections') !== false) {
                $webserverstatusurl = $try;
                break;
            }
        }
    } else if (in_array($webserverservice, ['apache2', 'httpd'])) {
        foreach (['http://127.0.0.1/server-status?auto', 'http://localhost/server-status?auto'] as $try) {
            $ch = curl_init($try);
            curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 2]);
            $body = curl_exec($ch);
            curl_close($ch);
            if ($body && strpos($body, 'Total Accesses') !== false) {
                $webserverstatusurl = $try;
                break;
            }
        }
    }

    // Database.
    $dbservice = 'mysql';
    $dbnames   = [];
    $dblog     = '';

    foreach (['mysqld', 'mariadbd', 'mariadb', 'postgres'] as $proc) {
        $pid = trim((string)shell_exec("pgrep -x " . escapeshellarg($proc) . " 2>/dev/null"));
        if (!empty($pid)) {
            $dbservice = $proc;
            $dbnames   = [$proc];
            break;
        }
    }
    foreach (['mysqld', 'mariadbd', 'mariadb', 'postgres'] as $db) {
        if (!in_array($db, $dbnames)) {
            $dbnames[] = $db;
        }
    }

    $dblogcandidates = [
        '/var/log/mysql/error.log',
        '/var/log/mysqld.log',
        '/var/log/mariadb/mariadb.log',
        '/var/log/mysql.log',
    ];
    foreach ($dblogcandidates as $p) {
        if (is_readable($p)) {
            $dblog = $p;
            break;
        }
    }

    // Redis.
    $redisdetected = '';
    $redispid = trim((string)shell_exec("pgrep -x redis-server 2>/dev/null"));
    if (!empty($redispid)) {
        $redisdetected = 'redis-server';
    }

    // PHP-FPM status URL.
    $fpmstatusurl = '';
    if (empty($config['fpm_status_url'])) {
        foreach (
            ['http://127.0.0.1/fpm-status', 'http://localhost/fpm-status',
                  'http://127.0.0.1/php-fpm-status', 'http://localhost/php-fpm-status'] as $tryurl
        ) {
            $ch = curl_init($tryurl);
            curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 2, CURLOPT_CONNECTTIMEOUT => 1]);
            $body = curl_exec($ch);
            $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
            curl_close($ch);
            if ($code === 200 && strpos((string)$body, 'active processes') !== false) {
                $fpmstatusurl = $tryurl;
                break;
            }
        }
    }

    // Merge: user config wins; auto-detect fills gaps.
    if (empty($config['processes'])) {
        $config['processes'] = [];
    }
    if (empty($config['processes']['webserver'])) {
        $config['processes']['webserver'] = $webservernames;
    }
    if (empty($config['processes']['php_fpm'])) {
        $config['processes']['php_fpm']   = $phpfpmnames;
    }
    if (empty($config['processes']['database'])) {
        $config['processes']['database']  = $dbnames;
    }

    // Redis process entry (optional — only if detected).
    if (!empty($redisdetected) && empty($config['processes']['redis'])) {
        $config['processes']['redis'] = ['redis-server'];
    }

    $autologs = [];
    if (!empty($webserverlog)) {
        $autologs['nginx_error']  = $webserverlog;
    }
    if (!empty($webserveraccess)) {
        $autologs['nginx_access'] = $webserveraccess;
    }
    if (!empty($fpmlog)) {
        $autologs['php_fpm']      = $fpmlog;
    }
    if (!empty($phperrorlog)) {
        $autologs['php_error']    = $phperrorlog;
    }
    if (!empty($dblog)) {
        $autologs['mysql']        = $dblog;
    }

    if (empty($config['logs'])) {
        $config['logs'] = $autologs;
    } else {
        foreach ($autologs as $key => $path) {
            if (empty($config['logs'][$key])) {
                $config['logs'][$key] = $path;
            }
        }
    }

    if (empty($config['fpm_status_url']) && !empty($fpmstatusurl)) {
        $config['fpm_status_url'] = $fpmstatusurl;
    }

    if (empty($config['webserver_status_url']) && !empty($webserverstatusurl)) {
        $config['webserver_status_url'] = $webserverstatusurl;
    }

    $defaultthresholds = [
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
        $config['thresholds'] = $defaultthresholds;
    } else {
        foreach ($defaultthresholds as $k => $v) {
            if (!isset($config['thresholds'][$k])) {
                $config['thresholds'][$k] = $v;
            }
        }
    }

    $config['_detected_webserver'] = $webserverservice;
    $config['_detected_php_fpm']   = $phpfpmservice;
    $config['_detected_db']        = $dbservice;
    $config['_detected_redis']     = $redisdetected;

    return $config;
}

// PLATFORM AUTO-DISCOVERY.

/**
 * Check site.
 *
 * @param array $site
 * @param array $thresholds
 * @return array
 */
function check_site(array $site, array $thresholds): array {
    $timeout = $thresholds['check_timeout'] ?? 10;

    $pingurl = '';
    if (!empty($site['ping_path'])) {
        $pingurl = rtrim($site['url'], '/') . $site['ping_path'];
        if (!empty($site['ping_token'])) {
            $pingurl .= '?token=' . urlencode($site['ping_token']);
        }
    }

    // GUEST-DISABLED-FIX (v1.1.8): When no ping_path is configured, use the Moodle
    // login page instead of the homepage as the liveness check. The login page always
    // returns HTTP 200 when Moodle is running, regardless of guest access settings.
    // The homepage returns 401 when guest access is disabled, causing a false WARN
    // on every monitor cycle — enabling guest mode just for monitoring is wrong.
    $loginurl    = rtrim($site['url'], '/') . '/login/index.php';
    $urltocheck = !empty($pingurl) ? $pingurl : $loginurl;

    $ch = curl_init($urltocheck);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => $timeout,
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_MAXREDIRS      => 5,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
        CURLOPT_USERAGENT      => 'SiteDownAlert-Monitor/' . MONITOR_VERSION,
        CURLOPT_HTTPHEADER     => ['Accept: application/json, text/html', 'Accept-Encoding: gzip, deflate'],
        CURLOPT_ENCODING       => '', // Let curl decode gzip.
        CURLOPT_HEADER         => true, // Include response headers in output.
    ]);

    $t0       = microtime(true);
    $response = curl_exec($ch);
    $duration = microtime(true) - $t0;
    $info     = curl_getinfo($ch);
    $errno    = curl_errno($ch);
    $errmsg   = curl_error($ch);
    curl_close($ch);

    // Separate headers from body.
    $headersize = $info['header_size'] ?? 0;
    $headersraw = substr((string)$response, 0, $headersize);
    $body        = substr((string)$response, $headersize);

    // Parse response headers into associative array.
    $respheaders = [];
    foreach (explode("\r\n", $headersraw) as $line) {
        if (strpos($line, ':') !== false) {
            [$k, $v] = explode(':', $line, 2);
            $respheaders[strtolower(trim($k))] = trim($v);
        }
    }

    // Timing breakdown in milliseconds.
    $timing = [
        'dns_ms'         => (int)round(($info['namelookup_time'] ?? 0) * 1000),
        'connect_ms'     => (int)round(($info['connect_time'] ?? 0) * 1000),
        'ssl_ms'         => (int)round((($info['pretransfer_time'] ?? 0) - ($info['connect_time'] ?? 0)) * 1000),
        'ttfb_ms'        => (int)round(($info['starttransfer_time'] ?? 0) * 1000),
        'total_ms'       => (int)round($duration * 1000),
        'redirect_count' => (int)($info['redirect_count'] ?? 0),
        'download_bytes' => (int)strlen($body),
    ];

    // SSL details (captured from curl).
    $sslcheck = [];
    $host = parse_url($urltocheck, PHP_URL_HOST);
    if (!empty($host) && strpos($urltocheck, 'https://') === 0) {
        $sslcheck = check_ssl_detailed($host);
    }

    // Security headers analysis.
    $secheaders = [
        'hsts'             => !empty($respheaders['strict-transport-security']),
        'x_frame_options'  => !empty($respheaders['x-frame-options']),
        'x_content_type'   => !empty($respheaders['x-content-type-options']),
        'referrer_policy'  => !empty($respheaders['referrer-policy']),
        'csp'              => !empty($respheaders['content-security-policy']),
        'compression'      => in_array($respheaders['content-encoding'] ?? '', ['gzip', 'br', 'deflate']),
        'server_header'    => $respheaders['server'] ?? '',
        'powered_by'       => $respheaders['x-powered-by'] ?? '',
        'cache_control'    => $respheaders['cache-control'] ?? '',
    ];

    // Body analysis (only for homepage, not ping endpoint).
    $bodycheck = [];
    if (!empty($body)) {
        $bodylower = strtolower(substr($body, 0, 8192)); // Only check first 8KB.
        $bodylen   = strlen($body);

        $bodycheck['response_size_bytes'] = $bodylen;
        $bodycheck['response_too_small']  = ($bodylen < 200 && ($info['http_code'] ?? 0) === 200);

        if (empty($site['ping_path'])) {
            // Homepage body checks.
            $bodycheck['in_maintenance'] = (
                strpos($bodylower, 'in maintenance') !== false ||
                strpos($bodylower, 'under maintenance') !== false ||
                strpos($bodylower, 'site is currently undergoing') !== false ||
                strpos($bodylower, 'maintenance mode') !== false ||
                strpos($bodylower, 'back soon') !== false
            );
            $bodycheck['has_moodle_content'] = (
                strpos($bodylower, 'moodle') !== false ||
                strpos($bodylower, 'logintoken') !== false ||
                strpos($bodylower, 'username') !== false
            );
            $bodycheck['has_php_error'] = (
                strpos($bodylower, 'fatal error') !== false ||
                strpos($bodylower, 'parse error') !== false ||
                strpos($bodylower, 'call to undefined') !== false ||
                strpos($bodylower, 'uncaught exception') !== false ||
                strpos($bodylower, 'database error') !== false ||
                strpos($bodylower, 'connection refused') !== false
            );
            $bodycheck['has_db_error'] = (
                strpos($bodylower, 'mysql_connect') !== false ||
                strpos($bodylower, 'connection to server') !== false ||
                strpos($bodylower, 'moodle database') !== false ||
                strpos($bodylower, 'error in query') !== false
            );
            // Detect if it's a 200 but looks like an error page (Moodle error box).
            $bodycheck['moodle_error_page'] = (
                strpos($bodylower, 'error</h2>') !== false ||
                strpos($bodylower, 'class="errorbox"') !== false ||
                strpos($bodylower, 'class="alert-danger"') !== false
            );
        } else {
            // Ping endpoint checks.
            $parsed = json_decode($body, true);
            if (is_array($parsed)) {
                $bodycheck['ping_valid_json']   = true;
                $bodycheck['ping_status']       = $parsed['status'] ?? 'unknown';
                $bodycheck['ping_moodle_ok']    = ($parsed['status'] ?? '') === 'ok';
            } else {
                $bodycheck['ping_valid_json']    = false;
            }
        }
    }

    // HTTP → HTTPS redirect check (if URL starts with http://).
    $bodycheck['no_https_redirect'] = false;
    if (strpos($site['url'], 'http://') === 0) {
        $httpsurl = 'https://' . substr($site['url'], 7);
        $ch2 = curl_init($site['url']);
        curl_setopt_array($ch2, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => 5,
            CURLOPT_NOBODY         => true,
            CURLOPT_FOLLOWLOCATION => false,
        ]);
        curl_exec($ch2);
        $redircode = curl_getinfo($ch2, CURLINFO_HTTP_CODE);
        $redirloc  = curl_getinfo($ch2, CURLINFO_REDIRECT_URL);
        curl_close($ch2);
        if (
            !in_array($redircode, [301, 302, 307, 308]) ||
            strpos((string)$redirloc, 'https://') !== 0
        ) {
            $bodycheck['no_https_redirect'] = true;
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
        'url_checked'    => $urltocheck,
        'timeout_secs'   => $timeout,
        'final_url'      => $info['url'] ?? $urltocheck,
        'body_check'     => $bodycheck,
        'sec_headers'    => $secheaders,
        'ssl_check'      => $sslcheck,
        'redirect_count' => $timing['redirect_count'],
    ];

    // Parse ping endpoint JSON response.
    if (!empty($body) && !empty($site['ping_path'])) {
        $parsed = @json_decode($body, true);
        if (is_array($parsed) && isset($parsed['status'])) {
            $result['ping_data'] = $parsed;
        }
    }

    // Error classification.
    if ($errno === CURLE_OPERATION_TIMEOUTED) {
        $result['error_type']   = 'TIMEOUT';
        $result['error_detail'] = "No response after {$timeout} seconds";
    } else if ($errno === CURLE_COULDNT_CONNECT) {
        $result['error_type']   = 'CONNECTION_REFUSED';
        $result['error_detail'] = 'Connection refused on port 80/443';
    } else if (in_array($errno, [CURLE_SSL_CONNECT_ERROR, CURLE_SSL_CERTPROBLEM, CURLE_SSL_CIPHER, CURLE_SSL_CACERT])) {
        $result['error_type']   = 'SSL_ERROR';
        $result['error_detail'] = "SSL handshake failed: {$errmsg}";
    } else if ($errno === CURLE_COULDNT_RESOLVE_HOST) {
        $result['error_type']   = 'DNS_FAILURE';
        $result['error_detail'] = 'DNS could not resolve hostname';
    } else if ($errno === CURLE_TOO_MANY_REDIRECTS) {
        $result['error_type']   = 'REDIRECT_LOOP';
        $result['error_detail'] = 'Too many redirects — redirect loop detected';
    } else if ($errno !== 0) {
        $result['error_type']   = 'CURL_ERROR_' . $errno;
        $result['error_detail'] = $errmsg;
    } else if (($info['http_code'] ?? 0) >= 500) {
        $result['error_type']   = 'HTTP_' . $info['http_code'];
        $result['error_detail'] = "Server returned HTTP {$info['http_code']}";
        // Check body for specific Moodle error.
        if (!empty($bodycheck['has_db_error'])) {
            $result['error_detail'] .= ' (database connection error detected in body)';
        }
    } else if (($info['http_code'] ?? 0) === 0) {
        $result['error_type']   = 'NO_RESPONSE';
        $result['error_detail'] = 'No HTTP response received';
    } else if (($info['http_code'] ?? 0) >= 400 && ($info['http_code'] ?? 0) < 500) {
        // 4xx — the server IS alive and responding. This is NOT a "site is down"
        // event; it is a soft/warn condition. Common legitimate cases:
        // 401 — basic auth, WAF auth, or Moodle guest access disabled
        // 403 — WAF rule, IP block, or Moodle locked-out
        // 429 — rate-limiting (server overloaded but running)
        // Mark is_soft_fail so the main loop treats this as WARN, not DOWN.
        $result['error_type']    = 'HTTP_' . ($info['http_code'] ?? 0);
        $result['error_detail']  = "Unexpected HTTP " . ($info['http_code'] ?? 0);
        $result['is_soft_fail']  = true;   // Server is alive — do NOT send down alert.
        // LOGIN-FALLBACK (v1.1.9): Any 4xx from the primary URL check triggers a
        // secondary liveness check against /login/index.php. The login page always
        // returns HTTP 200 on a working Moodle — regardless of guest-access settings,
        // WAF rules, or ping.php token configuration. If login returns 200 the site
        // is alive and the dashboard should show OK, not WARN.
        // This runs unconditionally (ping_path not required).
        $chlg = curl_init($loginurl);
        curl_setopt_array($chlg, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => 5,
            CURLOPT_NOBODY         => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS      => 3,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
        ]);
        curl_exec($chlg);
        $logincode = (int)curl_getinfo($chlg, CURLINFO_HTTP_CODE);
        curl_close($chlg);
        if ($logincode === 200) {
            // Login page is accessible — site is alive. Promote to OK.
            $result['ok']                   = true;
            $result['is_soft_fail']         = false;
            $result['error_type']           = null;
            $result['error_detail']         = null;
            $result['site_alive_via_login'] = true;
        }
    } else if (($info['http_code'] ?? 0) >= 200 && ($info['http_code'] ?? 0) < 400) {
        // Site responded — check if body indicates a problem.
        if (!empty($bodycheck['has_php_error'])) {
            // PHP fatal error visible in page — still "down" from user perspective.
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

// PRE-LOOP SERVER HEALTH — comprehensive server-level checks (run once per cycle).

/**
 * Collect server health.
 *
 * @param array $config
 * @return array
 */
function collect_server_health(array $config): array {
    $thresholds = $config['thresholds'] ?? [];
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
        'processes'    => check_processes($config['processes'] ?? []),
        'fpm'          => check_fpm($config['fpm_status_url'] ?? '', $thresholds),
        'opcache'      => check_php_opcache($config['fpm_status_url'] ?? ''),
        'webserver'    => check_webserver_status($config['webserver_status_url'] ?? '', $config),
        'redis'        => !empty($config['_detected_redis']) ? check_redis($thresholds) : ['detected' => false],
        'security'     => check_security(),
    ];
}

/**
 * Returns an array of human-readable warning strings for things that are
 * degraded at the server level — used to flag OK sites as 'warn'.
 *
 * @param array $health
 * @param array $thresholds
 * @return array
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

    // Disk.
    foreach ($health['disk_all'] ?? [] as $mount => $d) {
        if (($d['used_pct'] ?? 0) >= $t['disk_warn_pct']) {
            $warnings[] = "Disk {$mount}: {$d['used_pct']}% full ({$d['free_gb']}GB free)";
        }
    }
    // Inodes.
    foreach ($health['inodes'] ?? [] as $mount => $in) {
        if (($in['used_pct'] ?? 0) >= $t['inode_warn_pct']) {
            $warnings[] = "Inodes {$mount}: {$in['used_pct']}% used";
        }
    }
    // Memory.
    if (($health['memory']['used_pct'] ?? 0) >= $t['mem_warn_pct']) {
        $warnings[] = "Memory: {$health['memory']['used_pct']}% used ({$health['memory']['available_mb']}MB free)";
    }
    // Swap: deliberately not checked — swap usage is not a reliable signal
    // for Moodle site health (OS uses swap for cold pages; site can be fully
    // responsive even at 80%+ swap). Removed per operator preference.
    // Load.
    if (($health['load']['avg1'] ?? 0) >= $t['load_warn']) {
        $warnings[] = "High load: {$health['load']['avg1']} (5min: {$health['load']['avg5']})";
    }
    // CPU steal.
    if (($health['cpu']['steal_pct'] ?? 0) >= $t['steal_warn_pct']) {
        $warnings[] = "CPU steal: {$health['cpu']['steal_pct']}% — hypervisor is throttling this VM";
    }
    // I/O wait.
    if (($health['cpu']['iowait_pct'] ?? 0) >= $t['iowait_warn_pct']) {
        $warnings[] = "I/O wait: {$health['cpu']['iowait_pct']}% — disk bottleneck";
    }
    // Socket states.
    if (($health['sockets']['time_wait'] ?? 0) >= $t['time_wait_warn']) {
        $warnings[] = "TIME_WAIT sockets: {$health['sockets']['time_wait']} (possible conntrack exhaustion)";
    }
    if (($health['sockets']['close_wait'] ?? 0) >= $t['close_wait_warn']) {
        $warnings[] = "CLOSE_WAIT sockets: {$health['sockets']['close_wait']} (PHP/nginx connection leak)";
    }
    // OOM events.
    if (($health['oom_events']['count'] ?? 0) > 0) {
        $warnings[] = "OOM killer fired {$health['oom_events']['count']} time(s) recently — processes were killed";
    }
    // Disk errors.
    if (($health['disk_errors']['count'] ?? 0) > 0) {
        $warnings[] = "Disk hardware errors detected in kernel log — disk may be failing";
    }
    // NTP.
    if (isset($health['ntp']['synced']) && !$health['ntp']['synced']) {
        $warnings[] = "NTP not synced — clock drift can cause Moodle cron and session issues";
    }
    // Zombies.
    if (($health['zombies']['count'] ?? 0) >= 10) {
        $warnings[] = "Zombie processes: {$health['zombies']['count']} (parent process may be stuck)";
    }
    // FPM pool near-full.
    if (($health['fpm']['pool_pct'] ?? 0) >= ($t['fpm_pool_warn_pct'] ?? 70)) {
        $warnings[] = "PHP-FPM pool: {$health['fpm']['pool_pct']}% workers busy";
    }
    // Redis.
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

// SERVER DIAGNOSTICS — deep dive called when a site is DOWN.

/**
 * Run server diagnostics.
 *
 * @param array $site
 * @param array $config
 * @param array $checkresult
 * @param array $serverhealth
 * @return array
 */
function run_server_diagnostics(array $site, array $config, array $checkresult, array $serverhealth): array {
    $diag = [];

    // Reuse pre-collected server health.
    $diag['processes']   = $serverhealth['processes'] ?? check_processes($config['processes'] ?? []);
    $diag['load']        = $serverhealth['load'] ?? check_load($config['thresholds'] ?? []);
    $diag['memory']      = $serverhealth['memory'] ?? check_memory();
    $diag['swap']        = $serverhealth['swap'] ?? check_swap();
    $diag['cpu']         = $serverhealth['cpu'] ?? check_cpu_stats();
    $diag['fpm']         = $serverhealth['fpm'] ?? check_fpm($config['fpm_status_url'] ?? '', $config['thresholds'] ?? []);
    $diag['opcache']     = $serverhealth['opcache'] ?? check_php_opcache($config['fpm_status_url'] ?? '');
    $diag['webserver']   = $serverhealth['webserver'] ?? check_webserver_status($config['webserver_status_url'] ?? '', $config);
    $diag['sockets']     = $serverhealth['sockets'] ?? check_socket_states($config['thresholds'] ?? []);
    $diag['open_files']  = $serverhealth['open_files'] ?? check_open_files($config['thresholds'] ?? []);
    $diag['oom_events']  = $serverhealth['oom_events'] ?? check_oom_events();
    $diag['disk_errors'] = $serverhealth['disk_errors'] ?? check_dmesg_disk_errors();
    $diag['zombies']     = $serverhealth['zombies'] ?? check_zombie_processes();
    $diag['uptime']      = $serverhealth['uptime'] ?? check_uptime();
    $diag['ntp']         = $serverhealth['ntp'] ?? check_ntp_sync();
    $diag['redis']       = $serverhealth['redis'] ?? (['detected' => false]);
    $diag['security']    = $serverhealth['security'] ?? check_security();

    // Per-site disk check (on moodle_root and dataroot mount).
    $diskpath = !empty($site['dataroot']) ? $site['dataroot']
               : (!empty($site['moodle_root']) ? $site['moodle_root'] : '/var');
    $diag['disk']      = check_disk($diskpath);
    $diag['disk_all']  = $serverhealth['disk_all'] ?? check_disk_all_mounts($config['thresholds'] ?? []);
    $diag['inodes']    = $serverhealth['inodes'] ?? check_inodes_all($config['thresholds'] ?? []);

    // SSL check.
    $host = parse_url($site['url'], PHP_URL_HOST);
    $ishttps = stripos($site['url'], 'https://') === 0;
    $diag['ssl'] = (!empty($host) && $ishttps) ? check_ssl_detailed($host)
                 : ['checked' => false, 'status' => 'unknown'];

    // DNS deep check.
    $diag['dns'] = !empty($host) ? check_dns_deep($host)
                 : ['resolves' => false, 'status' => 'unknown'];

    // Error logs (web server, PHP-FPM, PHP error log, MySQL).
    $diag['error_logs'] = read_recent_errors($config['logs'] ?? []);

    // Moodle-specific checks (only if we have a moodle_root).
    $diag['moodle_fs']      = check_moodle_filesystem($site);
    $diag['moodle_cron']    = check_moodle_cron($site);
    $diag['moodle_backup']  = check_moodle_backup($site, $config['thresholds'] ?? []);

    // MySQL deep check.
    $diag['mysql'] = check_mysql_deep($config);

    // Webserver config test.
    $diag['webserver_config'] = check_webserver_config($config);

    // Previous ping data if available.
    if (!empty($checkresult['ping_data'])) {
        $diag['ping_health'] = $checkresult['ping_data'];
    }

    return $diag;
}

// CHECK FUNCTIONS — processes, disk, memory, load, SSL, DNS, FPM, logs, cron.

/**
 * Check processes.
 *
 * @param array $processgroups
 * @return array
 */
function check_processes(array $processgroups): array {
    $results = [];
    foreach ($processgroups as $name => $pnames) {
        $running    = false;
        $pid        = null;
        $workercnt = 0;
        foreach ((array)$pnames as $pname) {
            $output = shell_exec("pgrep -x " . escapeshellarg($pname) . " 2>/dev/null");
            if (!empty(trim((string)($output ?? '')))) {
                $running    = true;
                // The first PID is enough; pgrep prints one per line.
                $pid        = strtok(trim($output), "\n");
                // Count number of processes with this name.
                $cnt = trim((string)shell_exec("pgrep -c -x " . escapeshellarg($pname) . " 2>/dev/null"));
                $workercnt = is_numeric($cnt) ? (int)$cnt : 1;
                break;
            }
        }
        $results[$name] = [
            'running'    => $running,
            'pid'        => $pid,
            'workers'    => $workercnt,
        ];
    }
    return $results;
}

/**
 * Check disk.
 *
 * @param string $path
 * @return array
 */
function check_disk(string $path): array {
    if (!is_dir($path)) {
        $path = dirname($path);
    }
    if (!is_dir($path)) {
        $path = '/';
    }
    $free  = @disk_free_space($path);
    $total = @disk_total_space($path);
    if (!$total || $total <= 0) {
        return ['used_pct' => 0, 'free_gb' => 0, 'status' => 'unknown'];
    }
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

/**
 * Check disk all mounts.
 *
 * @param array $thresholds
 * @return array
 */
function check_disk_all_mounts(array $thresholds): array {
    $results = [];
    $warn = $thresholds['disk_warn_pct'] ?? 85;
    $crit = $thresholds['disk_crit_pct'] ?? 95;

    // Read /proc/mounts for all local filesystems.
    $skiptypes = ['proc', 'sysfs', 'devtmpfs', 'devpts', 'tmpfs', 'cgroup', 'cgroup2',
                   'pstore', 'securityfs', 'debugfs', 'hugetlbfs', 'mqueue', 'fusectl',
                   'configfs', 'tracefs', 'binfmt_misc', 'squashfs', 'overlay', 'aufs'];

    if (is_readable('/proc/mounts')) {
        foreach (file('/proc/mounts') as $line) {
            $parts = preg_split('/\s+/', trim($line));
            $fstype = $parts[2] ?? '';
            $mount  = $parts[1] ?? '';
            if (in_array($fstype, $skiptypes)) {
                continue;
            }
            if (empty($mount) || !is_dir($mount)) {
                continue;
            }

            $free  = @disk_free_space($mount);
            $total = @disk_total_space($mount);
            if (!$total || $total <= 0) {
                continue;
            }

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
        // Fallback: check common mount points.
        foreach (['/', '/var', '/home', '/tmp', '/opt', '/data'] as $mp) {
            if (!is_dir($mp)) {
                continue;
            }
            $free  = @disk_free_space($mp);
            $total = @disk_total_space($mp);
            if (!$total) {
                continue;
            }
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

/**
 * Check disk summary.
 *
 * @param array $thresholds
 * @return array
 */
function check_disk_summary(array $thresholds): array {
    $mounts  = check_disk_all_mounts($thresholds);
    $worst   = 0;
    $worstm = '/';
    foreach ($mounts as $m => $d) {
        if (($d['used_pct'] ?? 0) > $worst) {
            $worst   = $d['used_pct'];
            $worstm = $m;
        }
    }
    return ['worst_pct' => $worst, 'worst_mount' => $worstm];
}

/**
 * Check inodes all.
 *
 * @param array $thresholds
 * @return array
 */
function check_inodes_all(array $thresholds): array {
    $results = [];
    $warn = $thresholds['inode_warn_pct'] ?? 85;
    $crit = $thresholds['inode_crit_pct'] ?? 95;

    // Use df -i to get inode usage.
    $output = shell_exec("df -i 2>/dev/null");
    if (empty($output)) {
        return $results;
    }

    $lines = array_slice(explode("\n", trim($output)), 1); // Skip header.
    foreach ($lines as $line) {
        $parts = preg_split('/\s+/', trim($line));
        if (count($parts) < 6) {
            continue;
        }
        $inodestotal = (int)$parts[1];
        $inodesused  = (int)$parts[2];
        $mount        = $parts[5] ?? '';
        if ($inodestotal <= 0 || empty($mount)) {
            continue;
        }
        $pct = round($inodesused / $inodestotal * 100, 1);
        if ($pct < 1 && $mount !== '/') {
            continue; // Skip tiny/virtual filesystems.
        }
        $results[$mount] = [
            'used_pct' => $pct,
            'used'     => $inodesused,
            'total'    => $inodestotal,
            'status'   => $pct >= $crit ? 'critical' : ($pct >= $warn ? 'warning' : 'ok'),
        ];
    }

    return $results;
}

/**
 * Check memory.
 *
 * @return array
 */
function check_memory(): array {
    if (!is_readable('/proc/meminfo')) {
        return ['used_pct' => 0, 'available_mb' => 0, 'total_mb' => 0, 'status' => 'unknown'];
    }
    $mem = [];
    foreach (file('/proc/meminfo') as $line) {
        if (preg_match('/^(\w+):\s+(\d+)/', $line, $m)) {
            $mem[$m[1]] = (int)$m[2];
        }
    }
    $total     = $mem['MemTotal'] ?? 0;
    $available = $mem['MemAvailable'] ?? ($mem['MemFree'] ?? 0);
    $buffers   = $mem['Buffers'] ?? 0;
    $cached    = $mem['Cached'] ?? 0;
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

/**
 * Check swap.
 *
 * @return array
 */
function check_swap(): array {
    if (!is_readable('/proc/meminfo')) {
        return ['used_pct' => 0, 'used_mb' => 0, 'total_mb' => 0, 'free_gb' => 0, 'status' => 'none'];
    }
    $mem = [];
    foreach (file('/proc/meminfo') as $line) {
        if (preg_match('/^(\w+):\s+(\d+)/', $line, $m)) {
            $mem[$m[1]] = (int)$m[2];
        }
    }
    $total = $mem['SwapTotal'] ?? 0;
    $free  = $mem['SwapFree'] ?? 0;
    if ($total === 0) {
        return ['used_pct' => 0, 'used_mb' => 0, 'total_mb' => 0, 'free_gb' => 0, 'status' => 'none'];
    }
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

/**
 * Check load.
 *
 * @param array $thresholds
 * @return array
 */
function check_load(array $thresholds): array {
    $load = sys_getloadavg();
    $avg1 = $load[0] ?? 0;
    $cores = (int)trim((string)shell_exec("nproc 2>/dev/null")) ?: 1;
    $warn = $thresholds['load_warn'] ?? 4.0;
    $crit = $thresholds['load_crit'] ?? 10.0;
    // Normalised load (load per core) — more useful on multi-core servers.
    $norm1 = round($avg1 / $cores, 2);
    return [
        'avg1'       => $avg1,
        'avg5'       => $load[1] ?? 0,
        'avg15'      => $load[2] ?? 0,
        'cores'      => $cores,
        'norm1'      => $norm1, // Load per CPU core.
        'status'     => $avg1 >= $crit ? 'critical' : ($avg1 >= $warn ? 'warning' : 'ok'),
        'norm_status' => $norm1 >= 2.0 ? 'critical' : ($norm1 >= 1.0 ? 'warning' : 'ok'),
    ];
}

/**
 * Check cpu stats.
 *
 * @return array
 */
function check_cpu_stats(): array {
    // Read /proc/stat for CPU steal, iowait (snapshot approach — two reads 500ms apart for accuracy).
    $readstat = function (): array {
        if (!is_readable('/proc/stat')) {
            return [];
        }
        foreach (file('/proc/stat') as $line) {
            if (strpos($line, 'cpu ') === 0) {
                $parts = preg_split('/\s+/', trim($line));
                // User, nice, system, idle, iowait, irq, softirq, steal, guest, guest_nice.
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

    $s1 = $readstat();
    usleep(500000); // 0.5 second.
    $s2 = $readstat();

    if (empty($s1) || empty($s2)) {
        return ['steal_pct' => 0, 'iowait_pct' => 0, 'idle_pct' => 0, 'status' => 'unknown'];
    }

    $total1 = array_sum($s1);
    $total2 = array_sum($s2);
    $delta  = $total2 - $total1;

    if ($delta <= 0) {
        return ['steal_pct' => 0, 'iowait_pct' => 0, 'idle_pct' => 100, 'status' => 'ok'];
    }

    $stealpct  = round(($s2['steal'] - $s1['steal']) / $delta * 100, 1);
    $iowaitpct = round(($s2['iowait'] - $s1['iowait']) / $delta * 100, 1);
    $idlepct   = round(($s2['idle'] - $s1['idle']) / $delta * 100, 1);

    return [
        'steal_pct'  => $stealpct,
        'iowait_pct' => $iowaitpct,
        'idle_pct'   => $idlepct,
        'status'     => ($stealpct >= 10 || $iowaitpct >= 30) ? 'warning' : 'ok',
    ];
}

/**
 * Check socket states.
 *
 * @param array $thresholds
 * @return array
 */
function check_socket_states(array $thresholds): array {
    $tw  = $thresholds['time_wait_warn'] ?? 500;
    $cw  = $thresholds['close_wait_warn'] ?? 100;

    // Try ss first (modern), fall back to /proc/net/tcp.
    $output = shell_exec("ss -s 2>/dev/null");
    if (!empty($output)) {
        $states = [];
        foreach (explode("\n", $output) as $line) {
            // Ss -s format: "TIME-WAIT: 123".
            if (preg_match('/([A-Z_\-]+)\s*:\s*(\d+)/', $line, $m)) {
                $states[str_replace('-', '_', $m[1])] = (int)$m[2];
            }
        }
        $timewait  = $states['TIME_WAIT'] ?? 0;
        $closewait = $states['CLOSE_WAIT'] ?? 0;
        $established = $states['ESTAB'] ?? $states['ESTABLISHED'] ?? 0;
        $synrecv   = $states['SYN_RECV'] ?? 0;
    } else {
        // Fallback: parse /proc/net/tcp.
        $timewait = $closewait = $established = $synrecv = 0;
        foreach (['/proc/net/tcp', '/proc/net/tcp6'] as $f) {
            if (!is_readable($f)) {
                continue;
            }
            foreach (array_slice(file($f), 1) as $line) {
                $parts = preg_split('/\s+/', trim($line));
                $state = hexdec($parts[3] ?? '0');
                if ($state === 6) {
                    $timewait++;
                }
                if ($state === 8) {
                    $closewait++;
                }
                if ($state === 1) {
                    $established++;
                }
                if ($state === 2) {
                    $synrecv++;
                }
            }
        }
    }

    return [
        'time_wait'   => $timewait,
        'close_wait'  => $closewait,
        'established' => $established,
        'syn_recv'    => $synrecv,
        'tw_status'   => $timewait >= $tw ? 'warning' : 'ok',
        'cw_status'   => $closewait >= $cw ? 'warning' : 'ok',
    ];
}

/**
 * Check open files.
 *
 * @param array $thresholds
 * @return array
 */
function check_open_files(array $thresholds): array {
    // The file /proc/sys/fs/file-nr holds: open files / free slots / max files.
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

/**
 * Check uptime.
 *
 * @return array
 */
function check_uptime(): array {
    if (!is_readable('/proc/uptime')) {
        return ['seconds' => 0, 'days' => 0];
    }
    $raw     = (int)explode(' ', file_get_contents('/proc/uptime'))[0];
    $days    = floor($raw / 86400);
    $hours   = floor(($raw % 86400) / 3600);
    $minutes = floor(($raw % 3600) / 60);
    return [
        'seconds'     => (int)$raw,
        'days'        => (int)$days,
        'hours'       => (int)$hours,
        'minutes'     => (int)$minutes,
        'human'       => "{$days}d {$hours}h {$minutes}m",
        'just_booted' => $raw < 600, // Warn if rebooted in last 10 min.
    ];
}

/**
 * Check oom events.
 *
 * @return array
 */
function check_oom_events(): array {
    // Check dmesg for OOM killer events in last 24h.
    $output = shell_exec("dmesg --ctime 2>/dev/null | grep -i 'oom\\|out of memory\\|killed process' | tail -20");
    if (empty($output)) {
        // Try journalctl if dmesg --ctime fails.
        $output = shell_exec("journalctl -k --since='24 hours ago' 2>/dev/null | grep -i 'oom\\|out of "
            . "memory\\|killed process' | tail -20");
    }
    $lines = empty($output) ? [] : array_filter(array_map('trim', explode("\n", trim($output))));
    return [
        'count'  => count($lines),
        'events' => array_values(array_slice($lines, -5)),
    ];
}

/**
 * Check dmesg disk errors.
 *
 * @return array
 */
function check_dmesg_disk_errors(): array {
    $output = shell_exec("dmesg 2>/dev/null | grep -iE '(I/O error|disk error|read error|SCSI error|EXT4-fs "
        . "error|Buffer I/O|bad superblock|filesystem error)' | tail -10");
    if (empty($output)) {
        $output = shell_exec("journalctl -k --since='24 hours ago' 2>/dev/null | grep -iE '(I/O error|disk "
            . "error|read error)' | tail -10");
    }
    $lines = empty($output) ? [] : array_filter(array_map('trim', explode("\n", trim($output))));
    return [
        'count'  => count($lines),
        'errors' => array_values(array_slice($lines, -5)),
    ];
}

/**
 * Check ntp sync.
 *
 * @return array
 */
function check_ntp_sync(): array {
    // Try timedatectl (systemd systems).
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

    // Try ntpstat.
    $ntpstat = shell_exec("ntpstat 2>/dev/null");
    if (!empty($ntpstat)) {
        $synced = strpos($ntpstat, 'synchronised') !== false;
        return ['synced' => $synced, 'source' => 'ntpstat'];
    }

    // Try chronyc.
    $chrony = shell_exec("chronyc tracking 2>/dev/null");
    if (!empty($chrony)) {
        $synced = strpos($chrony, 'Reference ID') !== false;
        $offset = null;
        if (preg_match('/Last offset\s*:\s*([+-]?[\d.]+)\s*seconds/', $chrony, $m)) {
            $offset = (float)$m[1] * 1000; // Convert to ms.
        }
        return ['synced' => $synced, 'offset_ms' => $offset, 'source' => 'chrony'];
    }

    return ['synced' => null, 'source' => 'unknown'];
}

/**
 * Check zombie processes.
 *
 * @return array
 */
function check_zombie_processes(): array {
    $output = shell_exec("ps aux 2>/dev/null | awk '{if ($8 ~ /^Z/) print}' | wc -l");
    $count  = max(0, (int)trim((string)$output) - 0);
    return [
        'count'  => $count,
        'status' => $count >= 20 ? 'critical' : ($count >= 10 ? 'warning' : 'ok'),
    ];
}

/**
 * Check ssl detailed.
 *
 * @param string $host
 * @return array
 */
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
    $validfrom = $info['validFrom_time_t'] ?? 0;
    $days       = (int)(($expiry - time()) / 86400);
    $subjectcn = $info['subject']['CN'] ?? $host;
    $issuercn  = $info['issuer']['CN'] ?? 'Unknown';
    $issuero   = $info['issuer']['O'] ?? '';

    // Check if self-signed (subject == issuer).
    $selfsigned = ($info['subject'] ?? []) === ($info['issuer'] ?? []);

    // Check SAN / wildcard match.
    $sans = [];
    if (!empty($info['extensions']['subjectAltName'])) {
        foreach (explode(',', $info['extensions']['subjectAltName']) as $san) {
            $san = trim($san);
            if (strpos($san, 'DNS:') === 0) {
                $sans[] = substr($san, 4);
            }
        }
    }
    if (empty($sans)) {
        $sans[] = $subjectcn;
    }

    $hostmatches = false;
    foreach ($sans as $san) {
        if (strtolower($san) === strtolower($host)) {
            $hostmatches = true;
            break;
        }
        // Wildcard match: *.example.com covers sub.example.com.
        if (strpos($san, '*.') === 0) {
            $wildcardbase = substr($san, 2);
            $hostbase     = implode('.', array_slice(explode('.', $host), 1));
            if (strtolower($wildcardbase) === strtolower($hostbase)) {
                $hostmatches = true;
                break;
            }
        }
    }

    $status = $days < 0 ? 'critical' : ($days < 7 ? 'critical' : ($days < 21 ? 'warning' : 'ok'));
    if ($selfsigned) {
        $status = 'warning';
    }
    if (!$hostmatches) {
        $status = 'warning';
    }

    return [
        'checked'       => true,
        'valid'         => $days >= 0,
        'expires_days'  => $days,
        'expires_date'  => $expiry > 0 ? date('d M Y', $expiry) : 'unknown',
        'valid_from'    => $validfrom > 0 ? date('d M Y', $validfrom) : 'unknown',
        'subject'       => $subjectcn,
        'issuer'        => $issuercn . (!empty($issuero) ? " ({$issuero})" : ''),
        'sans'          => $sans,
        'host_matches'  => $hostmatches,
        'self_signed'   => $selfsigned,
        'chain_length'  => count($chain),
        'status'        => $status,
    ];
}

/**
 * Check dns deep.
 *
 * @param string $host
 * @return array
 */
function check_dns_deep(string $host): array {
    $t0 = microtime(true);
    $records = @dns_get_record($host, DNS_A + DNS_AAAA);
    $dnsms  = (int)round((microtime(true) - $t0) * 1000);

    if (empty($records)) {
        // Names from /etc/hosts or a local resolver don't show up in DNS queries.
        $hostip = gethostbyname($host);
        if ($hostip === $host) {
            return ['resolves' => false, 'status' => 'critical', 'ip' => null, 'dns_ms' => $dnsms];
        }
        $records = [['ip' => $hostip]];
    }

    $ipv4 = null;
    $ipv6 = null;
    foreach ($records as $r) {
        if (!empty($r['ip'])) {
            $ipv4 = $r['ip'];
        }
        if (!empty($r['ipv6'])) {
            $ipv6 = $r['ipv6'];
        }
    }
    $ip = $ipv4 ?: $ipv6 ?: 'unknown';

    // PTR reverse DNS check.
    $ptr = null;
    if ($ipv4) {
        $ptrrecords = @dns_get_record($ipv4, DNS_PTR);
        $ptr = $ptrrecords[0]['target'] ?? null;
    }

    // Check if www subdomain also resolves (if given bare domain).
    $wwwresolves = null;
    if (substr($host, 0, 4) !== 'www.') {
        $wwwrecords = @dns_get_record("www.{$host}", DNS_A + DNS_AAAA);
        $wwwresolves = !empty($wwwrecords);
    }

    // Slow DNS warning.
    $dnsstatus = $dnsms >= 1000 ? 'warning' : 'ok';

    return [
        'resolves'    => true,
        'ip'          => $ip,
        'ipv4'        => $ipv4,
        'ipv6'        => $ipv6,
        'ptr'         => $ptr,
        'www_resolves' => $wwwresolves,
        'dns_ms'      => $dnsms,
        'status'      => $dnsstatus,
        'records'     => count($records),
    ];
}

/**
 * Check fpm.
 *
 * @param string $statusurl
 * @param array $thresholds
 * @return array
 */
function check_fpm(string $statusurl, array $thresholds): array {
    if (empty($statusurl)) {
        return ['checked' => false, 'status' => 'unknown'];
    }
    $ch = curl_init($statusurl);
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
    $active       = (int)($fpm['active processes'] ?? 0);
    $total        = (int)($fpm['total processes'] ?? 0);
    $maxused      = (int)($fpm['max active processes'] ?? 0);
    $maxchildren = (int)($fpm['max children reached'] ?? 0);
    $slowreq     = (int)($fpm['slow requests'] ?? 0);
    $accepted     = (int)($fpm['accepted conn'] ?? 0);
    $listenqueue = (int)($fpm['listen queue'] ?? 0);
    $fullpct     = $total > 0 ? (int)round($active / $total * 100) : 0;
    $warnpct     = $thresholds['fpm_pool_warn_pct'] ?? 70;
    $critpct     = $thresholds['fpm_pool_crit_pct'] ?? 90;
    $status       = $fullpct >= $critpct ? 'critical' : ($fullpct >= $warnpct ? 'warning' : 'ok');

    return [
        'checked'            => true,
        'active'             => $active,
        'total'              => $total,
        'max_used'           => $maxused,
        'pool_pct'           => $fullpct,
        'max_children_reached' => $maxchildren,
        'slow_requests'      => $slowreq,
        'accepted_conn'      => $accepted,
        'listen_queue'       => $listenqueue,
        'pool_name'          => $fpm['pool'] ?? 'www',
        'status'             => $status,
    ];
}

/**
 * Check php opcache.
 *
 * @param string $fpmstatusurl
 * @return array
 */
function check_php_opcache(string $fpmstatusurl): array {
    // OPcache is per PHP process, so the CLI cannot see the web server's cache.
    // The web server's OPcache status comes from ping.php instead.
    return ['checked' => false, 'note' => 'Reported by ping.php'];
}

/**
 * Check webserver status.
 *
 * @param string $statusurl
 * @param array $config
 * @return array
 */
function check_webserver_status(string $statusurl, array $config): array {
    if (empty($statusurl)) {
        return ['checked' => false];
    }

    $ch = curl_init($statusurl);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 3]);
    $body = curl_exec($ch);
    curl_close($ch);
    if (empty($body)) {
        return ['checked' => false, 'status' => 'unknown'];
    }

    $ws = $config['_detected_webserver'] ?? 'nginx';

    if ($ws === 'nginx' && strpos($body, 'Active connections') !== false) {
        // Nginx_status format:
        // Active connections: 23
        // server accepts handled requests
        // 12345 12345 12345
        // Reading: 0 Writing: 1 Waiting: 22.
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
    } else if (strpos($body, 'Total Accesses') !== false) {
        // Apache server-status?auto.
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
            'busy_workers' => (int)($pairs['BusyWorkers'] ?? 0),
            'idle_workers' => (int)($pairs['IdleWorkers'] ?? 0),
            'req_per_sec'  => (float)($pairs['ReqPerSec'] ?? 0),
            'status'       => 'ok',
        ];
    }

    return ['checked' => true, 'raw' => substr($body, 0, 200)];
}

/**
 * Check webserver config.
 *
 * @param array $config
 * @return array
 */
function check_webserver_config(array $config): array {
    $ws = $config['_detected_webserver'] ?? 'nginx';
    if ($ws === 'nginx') {
        $cmd = 'nginx -t';
        $okword = 'successful';
    } else if (in_array($ws, ['apache2', 'httpd'])) {
        $cmd = $ws === 'apache2' ? 'apache2ctl configtest' : 'httpd -t';
        $okword = 'Syntax OK';
    } else {
        return ['checked' => false];
    }
    $output = trim((string) shell_exec("{$cmd} 2>&1"));
    // Without the command, or without root, the test can't run: that is not a config error.
    if ($output === '' || stripos($output, 'not found') !== false || stripos($output, 'permission denied') !== false) {
        return ['checked' => false, 'output' => $output];
    }
    return ['checked' => true, 'ok' => strpos($output, $okword) !== false, 'output' => $output];
}

/**
 * Check redis.
 *
 * @param array $thresholds
 * @return array
 */
function check_redis(array $thresholds): array {
    $result = ['detected' => true, 'reachable' => false];

    // Try redis-cli ping.
    $ping = trim((string)shell_exec("redis-cli ping 2>/dev/null"));
    if ($ping !== 'PONG') {
        $result['reachable'] = false;
        $result['status']    = 'critical';
        return $result;
    }
    $result['reachable'] = true;

    // Get INFO stats.
    $inforaw = shell_exec("redis-cli info 2>/dev/null");
    if (empty($inforaw)) {
        $result['status'] = 'unknown';
        return $result;
    }

    $info = [];
    foreach (explode("\n", $inforaw) as $line) {
        $line = trim($line);
        if (empty($line) || $line[0] === '#') {
            continue;
        }
        if (strpos($line, ':') !== false) {
            [$k, $v] = explode(':', $line, 2);
            $info[trim($k)] = trim($v);
        }
    }

    $usedmem  = (int)($info['used_memory'] ?? 0);
    $maxmem   = (int)($info['maxmemory'] ?? 0);
    $evicted   = (int)($info['evicted_keys'] ?? 0);
    $hits      = (int)($info['keyspace_hits'] ?? 0);
    $misses    = (int)($info['keyspace_misses'] ?? 0);
    $clients   = (int)($info['connected_clients'] ?? 0);
    $keystotal = 0;
    foreach ($info as $k => $v) {
        if (strpos($k, 'db') === 0 && preg_match('/keys=(\d+)/', $v, $m)) {
            $keystotal += (int)$m[1];
        }
    }

    $memmb    = round($usedmem / 1048576, 1);
    $maxmb    = $maxmem > 0 ? round($maxmem / 1048576, 1) : null;
    $mempct   = ($maxmem > 0) ? round($usedmem / $maxmem * 100, 1) : 0;
    $hitrate  = ($hits + $misses) > 0 ? round($hits / ($hits + $misses) * 100, 1) : 100;

    $warnpct = $thresholds['redis_mem_warn_pct'] ?? 85;
    $status   = ($mempct >= $warnpct || $evicted > 0) ? 'warning' : 'ok';

    $result = array_merge($result, [
        'version'       => $info['redis_version'] ?? '',
        'mode'          => $info['redis_mode'] ?? 'standalone',
        'mem_mb'        => $memmb,
        'max_mb'        => $maxmb,
        'mem_pct'       => $mempct,
        'clients'       => $clients,
        'evicted_keys'  => $evicted,
        'hit_rate'      => $hitrate,
        'keys'          => $keystotal,
        'uptime_secs'   => (int)($info['uptime_in_seconds'] ?? 0),
        'status'        => $status,
    ]);

    return $result;
}

/**
 * Check mysql deep.
 *
 * @param array $config
 * @return array
 */
function check_mysql_deep(array $config): array {
    // Only check if mysqladmin is available and credentials are provided.
    $mysqluser = $config['mysql_user'] ?? 'root';
    $mysqlpass = $config['mysql_pass'] ?? '';
    $mysqlhost = $config['mysql_host'] ?? '127.0.0.1';

    $passarg = !empty($mysqlpass) ? "-p" . escapeshellarg($mysqlpass) : '';
    $basecmd = "mysql -u" . escapeshellarg($mysqluser) . " {$passarg} -h" . escapeshellarg($mysqlhost)
              . " --connect-timeout=3 --silent 2>/dev/null";

    // Test connection.
    $test = shell_exec("{$basecmd} -e 'SELECT 1' 2>/dev/null");
    if (trim((string)$test) !== '1') {
        // Try without credentials (socket auth).
        $test2 = shell_exec("mysql --defaults-extra-file=/dev/null -u root --connect-timeout=3 --silent -e "
            . "'SELECT 1' 2>/dev/null");
        if (trim((string)$test2) !== '1') {
            return ['checked' => false, 'note' => 'Cannot connect — add mysql_user/mysql_pass to config.php if needed'];
        }
        $basecmd = "mysql -u root --connect-timeout=3 --silent 2>/dev/null";
    }

    $result = ['checked' => true, 'status' => 'ok'];

    // Current connections vs max.
    $connraw = shell_exec("{$basecmd} -e \"SHOW STATUS LIKE 'Threads_connected'; SHOW VARIABLES LIKE "
        . "'max_connections';\" 2>/dev/null");
    if (!empty($connraw)) {
        $conndata = [];
        foreach (explode("\n", trim($connraw)) as $line) {
            $parts = preg_split('/\t/', trim($line));
            if (count($parts) >= 2) {
                $conndata[$parts[0]] = $parts[1];
            }
        }
        $current  = (int)($conndata['Threads_connected'] ?? 0);
        $max      = (int)($conndata['max_connections'] ?? 151);
        $connpct = $max > 0 ? round($current / $max * 100, 1) : 0;
        $result['connections'] = ['current' => $current, 'max' => $max, 'pct' => $connpct,
            'status' => $connpct >= 90 ? 'critical' : ($connpct >= 75 ? 'warning' : 'ok')];
    }

    // Threads running (active queries — spike indicates queries piling up).
    $threadsraw = shell_exec("{$basecmd} -e \"SHOW STATUS LIKE 'Threads_running';\" 2>/dev/null");
    if (!empty($threadsraw) && preg_match('/Threads_running\t(\d+)/', $threadsraw, $m)) {
        $result['threads_running'] = (int)$m[1];
    }

    // InnoDB buffer pool hit rate (should be >95% for good performance).
    $innodbraw = shell_exec("{$basecmd} -e \"SHOW STATUS LIKE 'Innodb_buffer_pool_read%';\" 2>/dev/null");
    if (!empty($innodbraw)) {
        $inno = [];
        foreach (explode("\n", trim($innodbraw)) as $line) {
            $parts = preg_split('/\t/', trim($line));
            if (count($parts) >= 2) {
                $inno[$parts[0]] = (int)$parts[1];
            }
        }
        $reads    = $inno['Innodb_buffer_pool_reads'] ?? 0;
        $requests = $inno['Innodb_buffer_pool_read_requests'] ?? 0;
        if ($requests > 0) {
            $hitrate = round((1 - $reads / $requests) * 100, 1);
            $result['innodb_buffer_hit_rate'] = $hitrate;
            if ($hitrate < 90) {
                $result['status'] = 'warning';
            }
        }
    }

    // Slow queries count.
    $slowraw = shell_exec("{$basecmd} -e \"SHOW STATUS LIKE 'Slow_queries';\" 2>/dev/null");
    if (!empty($slowraw) && preg_match('/Slow_queries\t(\d+)/', $slowraw, $m)) {
        $result['slow_queries'] = (int)$m[1];
    }

    // Table lock waits.
    $lockraw = shell_exec("{$basecmd} -e \"SHOW STATUS LIKE 'Table_locks_waited';\" 2>/dev/null");
    if (!empty($lockraw) && preg_match('/Table_locks_waited\t(\d+)/', $lockraw, $m)) {
        $result['table_locks_waited'] = (int)$m[1];
    }

    // Aborted connections (indicates auth failures or connection drops).
    $abortraw = shell_exec("{$basecmd} -e \"SHOW STATUS LIKE 'Aborted_connects';\" 2>/dev/null");
    if (!empty($abortraw) && preg_match('/Aborted_connects\t(\d+)/', $abortraw, $m)) {
        $result['aborted_connects'] = (int)$m[1];
    }

    // Replication lag (if this is a replica).
    $slaveraw = shell_exec("{$basecmd} -e 'SHOW SLAVE STATUS\\G' 2>/dev/null");
    if (!empty($slaveraw) && strpos($slaveraw, 'Slave_IO_Running') !== false) {
        preg_match('/Seconds_Behind_Master:\s*(\d+)/', $slaveraw, $m);
        $lag = isset($m[1]) ? (int)$m[1] : null;
        $iorun  = strpos($slaveraw, 'Slave_IO_Running: Yes') !== false;
        $sqlrun = strpos($slaveraw, 'Slave_SQL_Running: Yes') !== false;
        $result['replication'] = [
            'is_replica'  => true,
            'io_running'  => $iorun,
            'sql_running' => $sqlrun,
            'lag_seconds' => $lag,
            'status'      => (!$iorun || !$sqlrun) ? 'critical' : ($lag > 30 ? 'warning' : 'ok'),
        ];
    }

    // MySQL uptime.
    $uptimeraw = shell_exec("{$basecmd} -e \"SHOW STATUS LIKE 'Uptime';\" 2>/dev/null");
    if (!empty($uptimeraw) && preg_match('/Uptime\t(\d+)/', $uptimeraw, $m)) {
        $result['uptime_secs']  = (int)$m[1];
        $result['just_started'] = (int)$m[1] < 300; // Warn if restarted in last 5 min.
    }

    return $result;
}

/**
 * Check moodle filesystem.
 *
 * @param array $site
 * @return array
 */
function check_moodle_filesystem(array $site): array {
    $root     = $site['moodle_root'] ?? '';
    $dataroot = $site['dataroot'] ?? '';
    $result   = ['checked' => false];

    if (empty($root) && empty($dataroot)) {
        return $result;
    }

    $result['checked'] = true;

    // Moodle root checks.
    if (!empty($root)) {
        $configphp = $root . '/config.php';
        $result['config_readable'] = is_readable($configphp);
        if ($result['config_readable']) {
            // Check not world-readable (security risk).
            $perms = fileperms($configphp);
            $result['config_world_readable'] = (bool)($perms & 0004);
            // Check file size is reasonable (not empty or truncated).
            $result['config_size_bytes'] = filesize($configphp);
            $result['config_valid_size']  = (filesize($configphp) > 200);
        }
        $result['version_readable'] = is_readable($root . '/version.php');
    }

    // Dataroot checks.
    if (!empty($dataroot) && is_dir($dataroot)) {
        $dirstocheck = [
            'dataroot_writable' => $dataroot,
            'temp_writable'     => $dataroot . '/temp',
            'cache_writable'    => $dataroot . '/cache',
            'sessions_writable' => $dataroot . '/sessions',
            'filedir_readable'  => $dataroot . '/filedir',
            'trashdir_readable' => $dataroot . '/trashdir',
        ];
        foreach ($dirstocheck as $key => $path) {
            if (!is_dir($path)) {
                $result[$key] = null; // Doesn't exist yet (may be ok for newer installs).
                continue;
            }
            if (strpos($key, 'readable') !== false) {
                $result[$key] = is_readable($path);
            } else {
                $result[$key] = is_writable($path);
            }
        }

        // Maintenance mode check: Moodle creates maintenance.html in dataroot.
        $result['maintenance_mode'] = file_exists($dataroot . '/maintenance.html');

        // Upgrade running: Moodle sets a config value (check for lock file).
        $result['upgrade_lock'] = file_exists($dataroot . '/.maintenance');

        // Check if any critical dirs are missing.
        $result['has_sessions_dir'] = is_dir($dataroot . '/sessions');
        $result['has_filedir']      = is_dir($dataroot . '/filedir');

        // Cron last run: Moodle writes to a temp file on some configs,
        // but most reliably we check the modification time of the sessions dir
        // as a proxy for recent activity.
        if (is_dir($dataroot . '/sessions')) {
            $newest = 0;
            $iter   = new \DirectoryIterator($dataroot . '/sessions');
            $count  = 0;
            foreach ($iter as $f) {
                if ($f->isFile()) {
                    if ($f->getMTime() > $newest) {
                        $newest = $f->getMTime();
                    }
                    $count++;
                    if ($count > 100) {
                        break; // Don't scan huge dirs.
                    }
                }
            }
            $result['sessions_last_activity_secs'] = $newest > 0 ? (time() - $newest) : null;
            $result['sessions_file_count']          = $count;
        }
    }

    return $result;
}

/**
 * Check moodle cron.
 *
 * @param array $site
 * @return array
 */
function check_moodle_cron(array $site): array {
    $root = $site['moodle_root'] ?? '';

    // Check for stuck cron.php processes.
    $cronproc = shell_exec("ps aux 2>/dev/null | grep '[c]ron.php'");
    $cronlines = array_values(array_filter(explode("\n", trim((string)$cronproc))));
    $isrunning = !empty($cronlines);

    // Check how long each cron process has been running.
    $stuck = false;
    $longestruntimesecs = 0;
    foreach ($cronlines as $line) {
        // Ps aux TIME column is minutes:seconds or hours:minutes:seconds.
        if (preg_match('/\s(\d+:\d+(?::\d+)?)\s/', $line, $m)) {
            $parts = explode(':', $m[1]);
            $secs  = 0;
            if (count($parts) === 2) {
                $secs = (int)$parts[0] * 60 + (int)$parts[1];
            }
            if (count($parts) === 3) {
                $secs = (int)$parts[0] * 3600 + (int)$parts[1] * 60 + (int)$parts[2];
            }
            if ($secs > $longestruntimesecs) {
                $longestruntimesecs = $secs;
            }
        }
    }
    if ($longestruntimesecs > 1800) {
        $stuck = true; // Running > 30 min.
    }

    // Count failed scheduled tasks (read from Moodle task_adhoc table if DB accessible)
    // We use the moodle CLI tool if available.
    $failedcount = null;
    if (!empty($root) && is_readable($root . '/admin/cli/scheduled_task.php')) {
        $tasklist = escapeshellarg($root . '/admin/cli/scheduled_task.php');
        $failedraw = shell_exec("php {$tasklist} --list 2>/dev/null | grep -c FAILED");
        $failedcount = is_numeric(trim((string)$failedraw)) ? (int)trim((string)$failedraw) : null;
    }

    return [
        'checked'              => true,
        'running'              => $isrunning,
        'processes'            => $cronlines,
        'stuck'                => $stuck,
        'longest_runtime_secs' => $longestruntimesecs,
        'failed_tasks'         => $failedcount,
        'status'               => $stuck ? 'critical' : ($isrunning ? 'ok' : 'unknown'),
    ];
}

/**
 * Check moodle backup.
 *
 * @param array $site
 * @param array $thresholds
 * @return array
 */
function check_moodle_backup(array $site, array $thresholds): array {
    $dataroot = $site['dataroot'] ?? '';
    if (empty($dataroot) || !is_dir($dataroot . '/backup')) {
        return ['checked' => false, 'note' => 'No dataroot/backup path configured'];
    }

    $backupdir  = $dataroot . '/backup';
    $newesttime = 0;
    $filecount  = 0;

    try {
        $iter = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($backupdir, \FilesystemIterator::SKIP_DOTS)
        );
        foreach ($iter as $f) {
            // Backups are at least 10 KB.
            if ($f->isFile() && $f->getSize() > 10240) {
                if ($f->getMTime() > $newesttime) {
                    $newesttime = $f->getMTime();
                }
                $filecount++;
            }
        }
    } catch (\Exception $e) {
        return ['checked' => false, 'error' => $e->getMessage()];
    }

    if ($newesttime === 0) {
        return ['checked' => true, 'file_count' => 0, 'age_days' => null, 'status' => 'warning',
                'note' => 'No backup files found'];
    }

    $agedays = (int)floor((time() - $newesttime) / 86400);
    $warn = $thresholds['backup_warn_days'] ?? 7;
    $crit = $thresholds['backup_crit_days'] ?? 30;

    return [
        'checked'        => true,
        'file_count'     => $filecount,
        'newest_file_ts' => $newesttime,
        'newest_file'    => date('Y-m-d H:i:s', $newesttime),
        'age_days'       => $agedays,
        'status'         => $agedays >= $crit ? 'critical' : ($agedays >= $warn ? 'warning' : 'ok'),
    ];
}

/**
 * Check security.
 *
 * @return array
 */
function check_security(): array {
    $result = [];

    // Fail2ban.
    $fbrunning = !empty(trim((string)shell_exec("pgrep -x fail2ban-server 2>/dev/null")));
    $fbstatus  = '';
    if ($fbrunning) {
        $fbstatus = shell_exec("fail2ban-client status 2>/dev/null");
    }
    $result['fail2ban'] = [
        'running' => $fbrunning,
        'jails'   => $fbrunning && !empty($fbstatus) ? (int)preg_match_all('/Jail list/', (string)$fbstatus) : 0,
    ];

    // Recent SSH auth failures (last hour).
    $authfailures = 0;
    $authlogcandidates = ['/var/log/auth.log', '/var/log/secure'];
    foreach ($authlogcandidates as $log) {
        if (!is_readable($log)) {
            continue;
        }
        $output = shell_exec("grep 'Failed password' "
            . "" . escapeshellarg($log) . " 2>/dev/null | grep \"$(date +'%b %e')\" | wc -l");
        $authfailures = (int)trim((string)$output);
        break;
    }
    $result['ssh_failures_today'] = $authfailures;

    // UFW / iptables active.
    $ufw = trim((string)shell_exec("ufw status 2>/dev/null | head -1"));
    $result['ufw_active'] = strpos($ufw, 'active') !== false;

    // Iptables has rules (non-empty chain).
    $iptlines = (int)trim((string)shell_exec("iptables -L 2>/dev/null | wc -l"));
    $result['iptables_active'] = $iptlines > 10;

    return $result;
}

/**
 * Read recent errors.
 *
 * @param array $logpaths
 * @return array
 */
function read_recent_errors(array $logpaths): array {
    $results       = [];
    $logstocheck = [
        'Web server errors'   => $logpaths['nginx_error'] ?? '',
        'PHP-FPM log'         => $logpaths['php_fpm'] ?? '',
        'PHP error log'       => $logpaths['php_error'] ?? '',
        'Database errors'     => $logpaths['mysql'] ?? '',
    ];
    foreach ($logstocheck as $label => $path) {
        if (empty($path) || !is_readable($path)) {
            continue;
        }
        $handle = @fopen($path, 'r');
        if (!$handle) {
            continue;
        }
        fseek($handle, 0, SEEK_END);
        $size    = ftell($handle);
        $chunk   = min($size, 65536); // Last 64KB.
        fseek($handle, -$chunk, SEEK_END);
        $content = fread($handle, $chunk);
        fclose($handle);
        $lines = array_reverse(explode("\n", $content));
        $found = [];
        foreach ($lines as $line) {
            $line = trim($line);
            if (strlen($line) < 10) {
                continue;
            }
            if (!preg_match('/error|fatal|crit|emerg|warn|refused|fail|denied|killed|oom/i', $line)) {
                continue;
            }
            $found[] = $line;
            if (count($found) >= 8) {
                break;
            }
        }
        if (!empty($found)) {
            $results[$label] = $found;
        }
    }
    return $results;
}

// ROOT CAUSE DIAGNOSIS — uses auto-detected service names in fix commands.

/**
 * Diagnose primary cause.
 *
 * @param array $check
 * @param array $diag
 * @param array $config
 * @return array
 */
function diagnose_primary_cause(array $check, array $diag, array $config): array {
    $errtype    = $check['error_type'] ?? 'UNKNOWN';
    $thresholds = $config['thresholds'] ?? [];
    $timeout    = $thresholds['check_timeout'] ?? 10;
    $phpfpm    = $config['_detected_php_fpm'] ?? 'php-fpm';
    $webserver  = $config['_detected_webserver'] ?? 'nginx';
    $db         = $config['_detected_db'] ?? 'mysql';

    // 1. Redirect loop.
    if ($errtype === 'REDIRECT_LOOP') {
        return [
            'title'   => 'Redirect Loop Detected',
            'summary' => 'The site is caught in an infinite redirect chain. Common causes: misconfigured '
                . 'SSL/HTTPS force-redirect, reverse proxy misconfiguration, or Moodle wwwroot mismatch.',
            'actions' => [
                "# Check nginx/Apache config for double-redirect rules",
                "sudo {$webserver} -T 2>&1 | grep -A5 'return 301'",
                "# Verify Moodle config.php \$CFG->wwwroot starts with https://",
                "grep 'wwwroot' /var/www/moodle/config.php",
            ],
        ];
    }

    // 2. SSL certificate expired.
    if ($errtype === 'SSL_ERROR' || (($diag['ssl']['expires_days'] ?? 999) < 0)) {
        return [
            'title'   => 'SSL Certificate Expired',
            'summary' => 'The SSL/TLS certificate has expired. Browsers and monitoring tools will refuse to '
                . 'connect. Users see a scary browser warning.',
            'actions' => [
                'sudo certbot renew --force-renewal',
                "sudo systemctl reload {$webserver}",
                "openssl s_client -connect YOURDOMAIN:443 2>&1 | grep 'notAfter'",
                "# If Let's Encrypt not set up: sudo apt install certbot python3-certbot-{$webserver}",
            ],
        ];
    }

    // 3. SSL near-expiry (< 7 days).
    $ssldays = $diag['ssl']['expires_days'] ?? 999;
    if ($ssldays >= 0 && $ssldays < 7) {
        return [
            'title'   => "SSL Expiring in {$ssldays} Days",
            'summary' => 'Certificate will expire within 7 days. Certbot auto-renewal may be failing. Run renewal immediately.',
            'actions' => [
                'sudo certbot renew --dry-run   # Test first',
                'sudo certbot renew',
                "sudo systemctl reload {$webserver}",
                'sudo systemctl status certbot.timer   # Check if auto-renew timer is active',
            ],
        ];
    }

    // 4. DNS failure.
    if ($errtype === 'DNS_FAILURE' || ($diag['dns']['resolves'] ?? true) === false) {
        $host = parse_url($check['url_checked'] ?? '', PHP_URL_HOST) ?? '';
        return [
            'title'   => 'DNS Resolution Failure',
            'summary' => 'The domain name is not resolving. The DNS record may be deleted, expired, or '
                . 'propagating after a change.',
            'actions' => [
                "dig A {$host}",
                "dig @8.8.8.8 A {$host}   # Check via Google DNS",
                "whois {$host} | grep -i expir  # Check domain expiry",
                'Log into your DNS provider and verify the A record points to your server IP',
            ],
        ];
    }

    // 5. OOM killer fired.
    if (($diag['oom_events']['count'] ?? 0) > 0) {
        return [
            'title'   => 'OOM Killer Fired — Process(es) Were Killed',
            'summary' => "The Linux OOM killer fired {$diag['oom_events']['count']} time(s). It may have "
                . "killed PHP-FPM, MySQL, or nginx. Low RAM is the root cause.",
            'actions' => [
                'sudo dmesg | grep -i oom | tail -20   # See what was killed',
                'sudo free -h',
                "sudo systemctl restart {$phpfpm}",
                "sudo systemctl restart {$db}",
                "sudo systemctl restart {$webserver}",
                '# Long-term: add more RAM or add swap space',
                'sudo fallocate -l 2G /swapfile && sudo chmod 600 /swapfile && sudo mkswap /swapfile && sudo swapon /swapfile',
            ],
        ];
    }

    // 6. Web server not running.
    $webserverrunning = !empty($diag['processes']['webserver']['running']);
    if ($errtype === 'CONNECTION_REFUSED' && !$webserverrunning) {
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

    // 7. Connection refused (web server is running — port issue).
    if ($errtype === 'CONNECTION_REFUSED') {
        return [
            'title'   => 'Connection Refused — Port 443/80 Not Accepting',
            'summary' => ucfirst($webserver) . " is running but not accepting connections on port 80/443. "
                . "Check firewall or listening ports.",
            'actions' => [
                "sudo ss -tlnp | grep ':443'    # Is nginx listening on 443?",
                "sudo ufw status                 # Is a firewall blocking port 443?",
                "sudo iptables -L | grep 443     # iptables block?",
                "sudo {$webserver} -t            # Config syntax OK?",
                "sudo systemctl restart {$webserver}",
            ],
        ];
    }

    // 8. PHP-FPM worker pool exhausted.
    $fpm = $diag['fpm'] ?? [];
    if (!empty($fpm['checked']) && ($fpm['pool_pct'] ?? 0) >= 90) {
        return [
            'title'   => 'PHP-FPM Worker Pool Exhausted',
            'summary' => "All {$fpm['total']} PHP workers are busy (listen queue: {$fpm['listen_queue']}). "
                . "Requests are timing out. Max children reached {$fpm['max_children_reached']} time(s).",
            'actions' => [
                "sudo systemctl restart {$phpfpm}   # Immediate fix — clears stuck workers",
                "# Long-term: increase pm.max_children in /etc/php/*/fpm/pool.d/www.conf",
                "grep pm.max_children /etc/php/*/fpm/pool.d/www.conf",
                "sudo systemctl reload {$phpfpm}   # After editing config",
            ],
        ];
    }

    // 9. PHP fatal error in response body.
    if ($errtype === 'PHP_FATAL_ERROR') {
        return [
            'title'   => 'PHP Fatal Error in Response',
            'summary' => 'Moodle is loading but returning a PHP fatal error or database connection failure in the page body.',
            'actions' => [
                "sudo tail -50 /var/log/{$webserver}/error.log",
                "sudo journalctl -u {$phpfpm} -n 50",
                "php -l /var/www/moodle/config.php   # Check config syntax",
                "sudo php /var/www/moodle/admin/cli/purge_caches.php",
            ],
        ];
    }

    // 10. Database not running.
    $dbrunning = !empty($diag['processes']['database']['running']);
    if (!$dbrunning) {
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

    // 11. Database connection pool exhausted.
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

    // 12. Disk full.
    $diskcrit = false;
    $diskmsg  = '';
    foreach ($diag['disk_all'] ?? [$diag['disk'] ?? []] as $mount => $d) {
        if (($d['used_pct'] ?? 0) >= 95) {
            $diskcrit = true;
            $mountstr = is_string($mount) ? $mount : '/var';
            $diskmsg  = "{$mountstr} is {$d['used_pct']}% full ({$d['free_gb']}GB free)";
            break;
        }
    }
    if ($diskcrit || ($diag['disk']['status'] ?? 'ok') === 'critical') {
        if (empty($diskmsg)) {
            $d = $diag['disk'] ?? [];
            $diskmsg = "Disk {$d['used_pct']}% full ({$d['free_gb']}GB free)";
        }
        return [
            'title'   => 'Disk Full',
            'summary' => "{$diskmsg}. PHP cannot write session files, Moodle cannot write to dataroot, "
                . "database cannot write binlogs.",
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

    // 13. Inode exhaustion.
    foreach ($diag['inodes'] ?? [] as $mount => $in) {
        if (($in['used_pct'] ?? 0) >= 95) {
            return [
                'title'   => "Inode Table Full ({$mount})",
                'summary' => "Filesystem {$mount} has {$in['used_pct']}% of inodes used. New files cannot be "
                    . "created even if disk space is free.",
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

    // 14. Out of memory.
    if (($diag['memory']['status'] ?? 'ok') === 'critical') {
        $avail = $diag['memory']['available_mb'] ?? 0;
        $swap  = $diag['swap']['used_pct'] ?? 0;
        return [
            'title'   => 'Server Out of Memory',
            'summary' => "Only {$avail}MB RAM available. Swap is {$swap}% full. The OOM killer may terminate "
                . "PHP, MySQL, or nginx.",
            'actions' => [
                'sudo free -h',
                'sudo ps aux --sort=-%mem | head -20',
                'sudo dmesg | grep -i "oom" | tail -20',
                "sudo systemctl restart {$phpfpm}",
                "sudo systemctl restart {$db}",
                '# Add swap: sudo fallocate -l 2G /swapfile && sudo chmod 600 /swapfile && sudo mkswap '
                    . '/swapfile && sudo swapon /swapfile',
            ],
        ];
    }

    // 15. Swap exhausted.
    if (($diag['swap']['status'] ?? 'ok') === 'critical') {
        return [
            'title'   => 'Swap Space Exhausted',
            'summary' => "Swap is {$diag['swap']['used_pct']}% full. System is under severe memory pressure — OOM events likely.",
            'actions' => [
                'sudo free -h',
                'sudo ps aux --sort=-%mem | head -20',
                "sudo systemctl restart {$phpfpm}",
                'sudo sync && echo 3 | sudo tee /proc/sys/vm/drop_caches   # Free caches',
            ],
        ];
    }

    // 16. CPU steal (hypervisor throttling).
    if (($diag['cpu']['steal_pct'] ?? 0) >= 15) {
        $steal = $diag['cpu']['steal_pct'];
        return [
            'title'   => "High CPU Steal ({$steal}%)",
            'summary' => "The hypervisor is throttling this VM — {$steal}% of CPU cycles are being stolen. "
                . "Common on Vultr/DO/AWS burstable instances during peak times.",
            'actions' => [
                'top   # Observe %st column for steal',
                '# Short-term: nothing you can do — the host is overloaded',
                '# Long-term: upgrade to a dedicated CPU plan or move to a less-loaded host',
                '# Check with your cloud provider if this is sustained',
            ],
        ];
    }

    // 17. High I/O wait.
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

    // 18. Disk hardware errors.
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

    // 19. TIME_WAIT storm.
    if (($diag['sockets']['time_wait'] ?? 0) >= ($thresholds['time_wait_warn'] ?? 500)) {
        $tw = $diag['sockets']['time_wait'];
        return [
            'title'   => "TCP TIME_WAIT Storm ({$tw} sockets)",
            'summary' => "Extremely high number of TCP sockets in TIME_WAIT state. This can exhaust ephemeral "
                . "ports and prevent new connections.",
            'actions' => [
                "sysctl net.ipv4.tcp_tw_reuse   # Should be 1",
                "echo 1 | sudo tee /proc/sys/net/ipv4/tcp_tw_reuse",
                "sysctl net.ipv4.ip_local_port_range   # Should be large, e.g. 10000 65000",
                "echo 'net.ipv4.tcp_tw_reuse = 1' | sudo tee -a /etc/sysctl.conf",
                "sudo sysctl -p",
            ],
        ];
    }

    // 20. CLOSE_WAIT leak.
    if (($diag['sockets']['close_wait'] ?? 0) >= ($thresholds['close_wait_warn'] ?? 100)) {
        $cw = $diag['sockets']['close_wait'];
        return [
            'title'   => "CLOSE_WAIT Socket Leak ({$cw} sockets)",
            'summary' => "{$cw} sockets stuck in CLOSE_WAIT. The application is not closing connections it no "
                . "longer needs. Often caused by PHP-FPM or MySQL connection pooling issues.",
            'actions' => [
                "ss -s   # Check current socket states",
                "sudo systemctl restart {$phpfpm}   # Clear stuck PHP connections",
                "sudo systemctl restart {$webserver}  # Clear nginx keep-alive sockets",
            ],
        ];
    }

    // 21. Moodle maintenance mode.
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

    // 22. Moodle dataroot not writable.
    if (isset($diag['moodle_fs']['dataroot_writable']) && $diag['moodle_fs']['dataroot_writable'] === false) {
        return [
            'title'   => 'Moodle Dataroot Not Writable',
            'summary' => 'The Moodle data directory is not writable by the web server. File uploads, caching, '
                . 'and sessions will fail.',
            'actions' => [
                "sudo chown -R www-data:www-data /var/moodledata   # Fix ownership",
                "sudo chmod 750 /var/moodledata                     # Fix permissions",
                'df -h /var/moodledata   # Check if disk is full',
            ],
        ];
    }

    // 23. Moodle cron stuck.
    if (!empty($diag['moodle_cron']['stuck'])) {
        $runtime = (int)round(($diag['moodle_cron']['longest_runtime_secs'] ?? 0) / 60);
        return [
            'title'   => "Moodle Cron Stuck (running {$runtime} min)",
            'summary' => "A Moodle cron process has been running for {$runtime} minutes. It may be consuming "
                . "CPU/memory and blocking other tasks.",
            'actions' => [
                'ps aux | grep cron.php   # Find the PID',
                'sudo kill -9 [PID]       # Kill the stuck cron',
                'sudo php /var/www/moodle/admin/cli/cron.php   # Run cron manually to check',
                '# Check what task is hanging: Site Admin → Server → Scheduled Tasks',
            ],
        ];
    }

    // 24. Redis unreachable (if used for sessions).
    if (
        !empty($diag['redis']['detected']) && !empty($diag['redis']) &&
        ($diag['redis']['reachable'] ?? true) === false
    ) {
        return [
            'title'   => 'Redis is Down',
            'summary' => 'Redis is not responding. If Moodle uses Redis for sessions or caching, users will '
                . 'not be able to log in.',
            'actions' => [
                'sudo systemctl start redis-server',
                'sudo systemctl status redis-server',
                'redis-cli ping   # Should return PONG',
                "sudo journalctl -u redis-server -n 50",
            ],
        ];
    }

    // 25. NTP not synced.
    if (isset($diag['ntp']['synced']) && $diag['ntp']['synced'] === false) {
        return [
            'title'   => 'NTP Time Sync Not Active',
            'summary' => 'System clock is not synced to NTP. Clock drift can cause Moodle cron issues, '
                . 'session token mismatches, and SSL errors.',
            'actions' => [
                'timedatectl   # Check current sync status',
                'sudo systemctl enable --now systemd-timesyncd',
                'sudo timedatectl set-ntp true',
                '# Or: sudo apt install ntp && sudo systemctl enable ntp',
            ],
        ];
    }

    // 26. InnoDB buffer pool hit rate low.
    $innodbhit = $diag['mysql']['innodb_buffer_hit_rate'] ?? null;
    if ($innodbhit !== null && $innodbhit < 90) {
        return [
            'title'   => "MySQL InnoDB Buffer Pool Hit Rate Low ({$innodbhit}%)",
            'summary' => "InnoDB buffer pool hit rate is {$innodbhit}% — should be >95%. MySQL is doing "
                . "excessive disk I/O to satisfy queries. Increase innodb_buffer_pool_size.",
            'actions' => [
                "sudo mysql -e 'SHOW STATUS LIKE \"Innodb_buffer_pool%\";'",
                '# Increase in /etc/mysql/mysql.conf.d/mysqld.cnf:',
                '# innodb_buffer_pool_size = 1G   (use 50-80% of available RAM)',
                "sudo systemctl restart {$db}",
            ],
        ];
    }

    // 27. Moodle cron failed tasks.
    if (($diag['moodle_cron']['failed_tasks'] ?? 0) > 5) {
        $count = $diag['moodle_cron']['failed_tasks'];
        return [
            'title'   => "Moodle Has {$count} Failed Scheduled Tasks",
            'summary' => "Multiple Moodle scheduled tasks are failing. This can cause grade processing, email "
                . "delivery, and report generation to stop working.",
            'actions' => [
                'sudo php /var/www/moodle/admin/cli/scheduled_task.php --list   # List all tasks',
                '# Check in Moodle: Site Admin → Server → Scheduled Tasks',
                'sudo php /var/www/moodle/admin/cli/cron.php --verbose   # Run and see errors',
            ],
        ];
    }

    // 28. Slow FPM requests.
    if (($diag['fpm']['slow_requests'] ?? 0) > 0) {
        $slow = $diag['fpm']['slow_requests'];
        return [
            'title'   => "PHP-FPM Slow Requests ({$slow})",
            'summary' => "{$slow} PHP request(s) have been logged as slow. Slow requests consume workers and "
                . "can cause pool exhaustion.",
            'actions' => [
                "cat /var/log/php-fpm/www.slow.log 2>/dev/null | tail -50",
                'sudo php /var/www/moodle/admin/cli/purge_caches.php',
                "# Check Moodle: Site Admin → Reports → Performance overview",
            ],
        ];
    }

    // 29. High load.
    $load = $diag['load']['avg1'] ?? 0;
    $cores = $diag['load']['cores'] ?? 1;
    if ($load >= ($thresholds['load_crit'] ?? 10.0)) {
        return [
            'title'   => "Extreme Server Load ({$load}) — {$cores} CPU cores",
            'summary' => "1-minute load average is {$load} on a {$cores}-core server "
                . "({$diag['load']['norm1']} per core). The server is severely overloaded.",
            'actions' => [
                'top   # Identify what is consuming CPU',
                'sudo ps aux --sort=-%cpu | head -20',
                "sudo systemctl restart {$phpfpm}",
            ],
        ];
    }

    // 30. HTTP 4xx — server is alive, returning auth/client error
    // IMPORTANT: This check must come BEFORE the PHP-FPM running check.
    // A 4xx response PROVES the web server (and likely PHP-FPM) is running —
    // so diagnosing "PHP-FPM is not running" for a 401 is always wrong.
    if (substr($errtype, 0, 5) === 'HTTP_') {
        $httpnum = (int)substr($errtype, 5);
        if ($httpnum >= 400 && $httpnum < 500) {
            $codeexplanations = [
                401 => 'HTTP 401 Unauthorized — the monitor\'s request was challenged with an authentication '
                    . 'requirement. Likely causes: Nginx basic-auth (auth_basic), a WAF / reverse-proxy auth '
                        . 'layer, or Moodle guest access disabled. The server and PHP-FPM ARE running.',
                403 => 'HTTP 403 Forbidden — the monitor\'s IP or user-agent is blocked by a WAF rule, Moodle '
                    . 'IP restriction, or web server ACL. The server IS running.',
                404 => 'HTTP 404 Not Found — the URL the monitor is checking may have changed, or Moodle is '
                    . 'not installed at that path. The server IS running.',
                429 => 'HTTP 429 Too Many Requests — the server is rate-limiting the monitor\'s requests. The '
                    . 'server IS running but under load.',
            ];
            $summary = $codeexplanations[$httpnum]
                ?? "HTTP {$httpnum} — the server responded with a client-error code. The web server IS running.";
            return [
                'title'   => "HTTP {$httpnum} — Server Is Running",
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

    // 31. PHP-FPM process not running
    // Only reached for hard failures (5xx, timeout, connection refused, etc.) —
    // never for 4xx, which are caught above and prove the server is running.
    $fpmrunning = !empty($diag['processes']['php_fpm']['running']);
    if (!$fpmrunning) {
        return [
            'title'   => 'PHP-FPM is Not Running',
            'summary' => "The {$phpfpm} process is not running. All PHP requests will fail or return 502 Bad Gateway.",
            'actions' => [
                "sudo systemctl start {$phpfpm}",
                "sudo systemctl status {$phpfpm}",
                "sudo journalctl -u {$phpfpm} -n 50",
            ],
        ];
    }

    // 32. HTTP 500 / 502 / 503.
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
                "sudo journalctl -u {$phpfpm} -n 50",
                "sudo systemctl restart {$phpfpm}",
                'sudo php /var/www/moodle/admin/cli/purge_caches.php',
            ],
        ];
    }

    // 32. Timeout.
    if ($errtype === 'TIMEOUT') {
        return [
            'title'   => "Request Timeout (>{$timeout}s)",
            'summary' => 'Moodle is not responding within the timeout limit. PHP, the database, or the server '
                . 'may be overloaded, or a slow Moodle cron task is consuming all resources.',
            'actions' => [
                "sudo systemctl restart {$phpfpm}",
                "sudo systemctl restart {$webserver}",
                "sudo systemctl restart {$db}",
                'sudo php /var/www/moodle/admin/cli/purge_caches.php',
                'ps aux | grep cron.php   # Check for stuck cron',
            ],
        ];
    }

    // Fallback.
    return [
        'title'   => $errtype,
        'summary' => $check['error_detail'] ?? 'Unknown failure',
        'actions' => [
            "sudo systemctl restart {$webserver}",
            "sudo systemctl restart {$phpfpm}",
            "sudo systemctl restart {$db}",
            'sudo php /var/www/moodle/admin/cli/purge_caches.php',
        ],
    ];
}

// EMAIL.

/**
 * Removes line breaks, so a value can't add email headers.
 *
 * @param string $value Header value.
 * @return string
 */
function header_safe(string $value): string {
    return trim(str_replace(["\r", "\n"], ' ', $value));
}

/**
 * Send down alert.
 *
 * @param array $site
 * @param array $config
 * @param array $check
 * @param array $diag
 * @return bool True when PHP accepted the email.
 */
function send_down_alert(array $site, array $config, array $check, array $diag): bool {
    $email    = $config['alert_email'] ?? '';
    $from     = header_safe($config['alert_from'] ?? 'monitor@server');
    $sitename = header_safe($site['name'] ?? $site['url']);

    $primarycause = diagnose_primary_cause($check, $diag, $config);
    $subject       = header_safe("DOWN: {$sitename} -- {$primarycause['title']}");
    $body          = compose_alert_body($sitename, $site['url'], $check, $diag, $primarycause, $site, $config);

    $headers = "From: Site Down Alert <{$from}>\r\n"
             . "Reply-To: {$from}\r\n"
             . "Content-Type: text/plain; charset=UTF-8\r\n"
             . "X-Priority: 1\r\n"
             . "X-Mailer: local_downalert-server-monitor/" . MONITOR_VERSION . "\r\n";

    return @mail($email, $subject, $body, $headers);
}

/**
 * Send recovery email.
 *
 * @param array $site
 * @param array $config
 * @param array $check
 * @param int $downtimesecs
 * @return bool True when PHP accepted the email.
 */
function send_recovery_email(array $site, array $config, array $check, int $downtimesecs): bool {
    $email = $config['alert_email'] ?? '';
    if (empty($email)) {
        return false;
    }
    $from     = header_safe($config['alert_from'] ?? 'monitor@server');
    $sitename = header_safe($site['name'] ?? $site['url']);
    $mins     = (int)round($downtimesecs / 60);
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
    return @mail($email, $subject, $body, $headers);
}

/**
 * Compose alert body.
 *
 * @param string $sitename
 * @param string $siteurl
 * @param array $check
 * @param array $diag
 * @param array $cause
 * @param array $site
 * @param array $config
 * @return string
 */
function compose_alert_body(
    string $sitename,
    string $siteurl,
    array $check,
    array $diag,
    array $cause,
    array $site,
    array $config
): string {
    $ts   = date('D, d M Y H:i:s T');
    $eq   = str_repeat('=', 64);
    $dash = str_repeat('-', 64);

    $phpfpm   = $config['_detected_php_fpm'] ?? 'php-fpm';
    $webserver = $config['_detected_webserver'] ?? 'nginx';
    $db        = $config['_detected_db'] ?? 'mysql';

    $b  = "SITE DOWN ALERT -- {$sitename}\n{$eq}\n\n";
    $b .= "Site:        {$siteurl}\n";
    $b .= "Time:        {$ts}\n";
    $b .= "Failure:     {$check['error_type']} -- {$check['error_detail']}\n";

    // Timing breakdown.
    $t = $check['timing'] ?? [];
    if (!empty($t)) {
        $b .= "Timing:      DNS={$t['dns_ms']}ms  Connect={$t['connect_ms']}ms  SSL={$t['ssl_ms']}ms  "
            . "TTFB={$t['ttfb_ms']}ms  Total={$t['total_ms']}ms\n";
    }
    $b .= "\n";

    $b .= "PRIMARY CAUSE:\n{$eq}\n";
    $b .= "  {$cause['title']}\n\n";
    $b .= "  {$cause['summary']}\n\n";

    $b .= "IMMEDIATE ACTION -- SSH TO SERVER AND RUN:\n{$dash}\n";
    foreach ($cause['actions'] as $i => $action) {
        $b .= "  " . ($i + 1) . ". {$action}\n";
    }

    // Server status overview.
    $b .= "\nSERVER STATUS:\n{$dash}\n";

    // Processes.
    foreach ($diag['processes'] ?? [] as $name => $proc) {
        $ok   = !empty($proc['running']);
        $icon = $ok ? '[OK]  ' : '[DOWN]';
        $stat = $ok ? "Running ({$proc['workers']} workers, PID {$proc['pid']})" : 'NOT RUNNING';
        $b   .= "  {$icon} " . str_pad(ucfirst($name), 14) . " {$stat}\n";
    }

    // Load.
    $load  = $diag['load'] ?? [];
    $licon = ($load['status'] ?? 'ok') !== 'ok' ? '[WARN]' : '[OK]  ';
    $loads = implode(' / ', array_map(function ($v) {
        return round((float) $v, 2);
    }, [$load['avg1'] ?? 0, $load['avg5'] ?? 0, $load['avg15'] ?? 0]));
    $b    .= "  {$licon} " . str_pad('Load', 14) . " {$loads} "
        . "(1/5/15 min) — {$load['cores']} cores\n";

    // CPU.
    $cpu   = $diag['cpu'] ?? [];
    if (!empty($cpu['steal_pct']) || !empty($cpu['iowait_pct'])) {
        $cicon = ($cpu['status'] ?? 'ok') !== 'ok' ? '[WARN]' : '[OK]  ';
        $b    .= "  {$cicon} " . str_pad('CPU', 14) . " Steal: {$cpu['steal_pct']}%  IO Wait: "
            . "{$cpu['iowait_pct']}%  Idle: {$cpu['idle_pct']}%\n";
    }

    // Memory.
    $mem   = $diag['memory'] ?? [];
    $micon = ($mem['status'] ?? 'ok') !== 'ok' ? '[WARN]' : '[OK]  ';
    $b    .= "  {$micon} " . str_pad('Memory', 14) . " {$mem['used_pct']}% used ({$mem['available_mb']}MB "
        . "free of {$mem['total_mb']}MB)\n";

    // Swap.
    $swap  = $diag['swap'] ?? [];
    if (!empty($swap['total_mb'])) {
        $sicon = ($swap['status'] ?? 'ok') !== 'ok' ? '[WARN]' : '[OK]  ';
        $b    .= "  {$sicon} " . str_pad('Swap', 14) . " {$swap['used_pct']}% used ({$swap['free_gb']}GB free "
            . "of {$swap['total_mb']}MB)\n";
    }

    // Disk (all mounts with problems).
    foreach ($diag['disk_all'] ?? [] as $mount => $d) {
        $dicon = ($d['status'] ?? 'ok') !== 'ok' ? '[WARN]' : '[OK]  ';
        $b    .= "  {$dicon} " . str_pad("Disk {$mount}", 14) . " {$d['used_pct']}% used ({$d['free_gb']}GB free)\n";
    }

    // Inodes (only show mounts with issues).
    foreach ($diag['inodes'] ?? [] as $mount => $in) {
        if (($in['used_pct'] ?? 0) < 70) {
            continue;
        }
        $iicon = ($in['status'] ?? 'ok') !== 'ok' ? '[WARN]' : '[OK]  ';
        $b    .= "  {$iicon} " . str_pad("Inodes {$mount}", 14) . " {$in['used_pct']}% used\n";
    }

    // Sockets.
    $sockets = $diag['sockets'] ?? [];
    if (!empty($sockets)) {
        $sockissue = ($sockets['tw_status'] ?? 'ok') !== 'ok' || ($sockets['cw_status'] ?? 'ok') !== 'ok';
        $sicon = $sockissue ? '[WARN]' : '[OK]  ';
        $b    .= "  {$sicon} " . str_pad('Sockets', 14)
               . " ESTABLISHED:{$sockets['established']}  TIME_WAIT:{$sockets['time_wait']}  "
                   . "CLOSE_WAIT:{$sockets['close_wait']}\n";
    }

    // OOM events.
    $oom = $diag['oom_events'] ?? [];
    if (($oom['count'] ?? 0) > 0) {
        $b .= "  [WARN] " . str_pad('OOM Killer', 14) . " Fired {$oom['count']} time(s) recently!\n";
    }

    // SSL.
    $ssl = $diag['ssl'] ?? [];
    if (isset($ssl['expires_days'])) {
        $sicon = ($ssl['status'] ?? 'ok') !== 'ok' ? '[WARN]' : '[OK]  ';
        $msg   = $ssl['expires_days'] < 0 ? 'EXPIRED' : "valid, expires {$ssl['expires_date']} ({$ssl['expires_days']} days)";
        if (!empty($ssl['self_signed'])) {
            $msg .= ' [SELF-SIGNED]';
        }
        if (isset($ssl['host_matches']) && !$ssl['host_matches']) {
            $msg .= ' [CN MISMATCH]';
        }
        $b    .= "  {$sicon} " . str_pad('SSL', 14) . " {$msg}\n";
    }

    // DNS.
    $dns   = $diag['dns'] ?? [];
    $nicon = ($dns['resolves'] ?? true) ? '[OK]  ' : '[FAIL]';
    $ntext = ($dns['resolves'] ?? true)
        ? "Resolves to {$dns['ip']} (DNS: {$dns['dns_ms']}ms)" . (!empty($dns['ptr']) ? "  PTR: {$dns['ptr']}" : '')
        : 'NOT RESOLVING';
    $b    .= "  {$nicon} " . str_pad('DNS', 14) . " {$ntext}\n";

    // PHP-FPM detail.
    if (!empty($fpm['checked'])) {
        $fpm   = $diag['fpm'];
        $ficon = ($fpm['status'] ?? 'ok') !== 'ok' ? '[WARN]' : '[OK]  ';
        $b    .= "  {$ficon} " . str_pad('PHP-FPM', 14)
               . " {$fpm['active']}/{$fpm['total']} workers ({$fpm['pool_pct']}%)  "
                   . "queue:{$fpm['listen_queue']}  max_children_hit:{$fpm['max_children_reached']}  "
                       . "slow:{$fpm['slow_requests']}\n";
    }

    // OPcache.
    if (!empty($diag['opcache']['enabled'])) {
        $opc   = $diag['opcache'];
        $oicon = ($opc['status'] ?? 'ok') !== 'ok' ? '[WARN]' : '[OK]  ';
        $b    .= "  {$oicon} " . str_pad('OPcache', 14)
               . " hit:{$opc['hit_rate']}%  mem:{$opc['mem_pct']}%  wasted:{$opc['wasted_pct']}%  scripts:{$opc['scripts']}\n";
    }

    // Webserver status.
    $ws = $diag['webserver'] ?? [];
    if (!empty($ws['checked'])) {
        $wstype = $ws['type'] ?? 'webserver';
        if ($wstype === 'nginx') {
            $b .= "  [OK]   " . str_pad('Nginx', 14) . " active:{$ws['active_conn']}  "
                . "reading:{$ws['reading']}  writing:{$ws['writing']}  waiting:{$ws['waiting']}\n";
        } else if ($wstype === 'apache') {
            $b .= "  [OK]   " . str_pad('Apache', 14) . " busy:{$ws['busy_workers']}  "
                . "idle:{$ws['idle_workers']}  req/s:{$ws['req_per_sec']}\n";
        }
    }

    // MySQL.
    if (!empty($diag['mysql']['checked'])) {
        $sql = $diag['mysql'];
        if (!empty($sql['connections'])) {
            $cicon = $sql['connections']['status'] !== 'ok' ? '[WARN]' : '[OK]  ';
            $conn = $sql['connections'];
            $b    .= "  {$cicon} " . str_pad('MySQL Conns', 14) . " {$conn['current']}/{$conn['max']} ({$conn['pct']}%)";
            if (!empty($sql['threads_running'])) {
                $b .= "  threads_running:{$sql['threads_running']}";
            }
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

    // Redis.
    if (!empty($diag['redis']['detected']) && !empty($diag['redis']['reachable'])) {
        $r     = $diag['redis'];
        $ricon = ($r['status'] ?? 'ok') !== 'ok' ? '[WARN]' : '[OK]  ';
        $b    .= "  {$ricon} " . str_pad('Redis', 14)
               . " mem:{$r['mem_mb']}MB/{$r['max_mb']}MB ({$r['mem_pct']}%)  clients:{$r['clients']}  "
                   . "hit_rate:{$r['hit_rate']}%  evicted:{$r['evicted_keys']}\n";
    } else if (!empty($diag['redis']['detected']) && empty($diag['redis']['reachable'])) {
        $b .= "  [FAIL] " . str_pad('Redis', 14) . " NOT REACHABLE\n";
    }

    // Moodle filesystem.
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

    // Cron.
    $cron = $diag['moodle_cron'] ?? [];
    if (!empty($cron['stuck'])) {
        $mins = (int)round(($cron['longest_runtime_secs'] ?? 0) / 60);
        $b .= "  [WARN] " . str_pad('Cron', 14) . " STUCK — running {$mins} minutes\n";
    }
    if (!empty($cron['failed_tasks'])) {
        $b .= "  [WARN] " . str_pad('Moodle Tasks', 14) . " {$cron['failed_tasks']} FAILED scheduled task(s)\n";
    }

    // Backup recency.
    $backup = $diag['moodle_backup'] ?? [];
    if (!empty($backup['checked']) && isset($backup['age_days'])) {
        $bicon = ($backup['status'] ?? 'ok') !== 'ok' ? '[WARN]' : '[OK]  ';
        $b    .= "  {$bicon} " . str_pad('Last Backup', 14) . " {$backup['age_days']} day(s) ago "
            . "({$backup['file_count']} backup file(s))\n";
    }

    // Security.
    $sec = $diag['security'] ?? [];
    if (!empty($sec['ssh_failures_today'])) {
        $b .= "  [INFO] " . str_pad('SSH Failures', 14) . " {$sec['ssh_failures_today']} failed SSH auth attempts today\n";
    }

    // Uptime.
    $up = $diag['uptime'] ?? [];
    if (!empty($up['human'])) {
        $b .= "  [INFO] " . str_pad('Uptime', 14) . " {$up['human']}\n";
    }

    // NTP.
    $ntp = $diag['ntp'] ?? [];
    if (isset($ntp['synced'])) {
        $ntpicon = $ntp['synced'] ? '[OK]  ' : '[WARN]';
        $ntpmsg  = $ntp['synced'] ? 'Synced' : 'NOT SYNCED — clock drift risk';
        if (!empty($ntp['offset_ms'])) {
            $ntpmsg .= " (offset: {$ntp['offset_ms']}ms)";
        }
        $b .= "  {$ntpicon} " . str_pad('NTP', 14) . " {$ntpmsg}\n";
    }

    // Moodle ping health.
    if (!empty($diag['ping_health']['checks'])) {
        $b .= "\nMOODLE HEALTH (from last successful ping):\n{$dash}\n";
        foreach ($diag['ping_health']['checks'] as $name => $c) {
            $icon = ($c['status'] ?? 'ok') === 'ok' ? '[OK]  ' : '[WARN]';
            $b   .= "  {$icon} " . str_pad(ucfirst($name), 14) . " " . ($c['message'] ?? '') . "\n";
        }
    }

    // Error logs.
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

    // Webserver config.
    $wsc = $diag['webserver_config'] ?? [];
    if (!empty($wsc['checked']) && !$wsc['ok']) {
        $b .= "\nWEBSERVER CONFIG ERROR:\n{$dash}\n  {$wsc['output']}\n";
    }

    // OOM events.
    if (($diag['oom_events']['count'] ?? 0) > 0) {
        $b .= "\nKERNEL OOM EVENTS:\n{$dash}\n";
        foreach ($diag['oom_events']['events'] ?? [] as $e) {
            $b .= "  {$e}\n";
        }
    }

    // Quick-fix SSH reference.
    $root = $site['moodle_root'] ?? '/var/www/moodle';
    $b .= "\nQUICK-FIX SSH REFERENCE:\n{$dash}\n";
    $b .= "  Restart web server:    sudo systemctl restart {$webserver}\n";
    $b .= "  Restart PHP-FPM:       sudo systemctl restart {$phpfpm}\n";
    $b .= "  Restart database:      sudo systemctl restart {$db}\n";
    $b .= "  Clear Moodle cache:    sudo php {$root}/admin/cli/purge_caches.php\n";
    $b .= "  Run Moodle cron:       sudo php {$root}/admin/cli/cron.php\n";
    $b .= "  Check disk:            df -h && df -i\n";
    $b .= "  Check memory:          free -h\n";
    $b .= "  Check processes:       ps aux | grep -E 'php|mysql|nginx|redis'\n";
    $b .= "  Check socket states:   ss -s\n";
    $b .= "  Open file desc:        cat /proc/sys/fs/file-nr\n";
    $b .= "  Web server errors:     sudo tail -100 /var/log/{$webserver}/error.log\n";
    $b .= "  PHP-FPM errors:        sudo journalctl -u {$phpfpm} -n 50\n";
    $b .= "  OOM events:            sudo dmesg | grep -i oom | tail -20\n";
    $b .= "  Disk errors:           sudo dmesg | grep -iE 'I/O error|disk error'\n";
    $b .= "  Renew SSL cert:        sudo certbot renew\n";
    $b .= "  Check NTP:             timedatectl\n";
    $b .= "  Moodle maintenance:    sudo php {$root}/admin/cli/maintenance.php --disable\n";
    if (!empty($config['_detected_redis'])) {
        $b .= "  Redis status:          redis-cli info server | head -20\n";
    }

    $b .= "\n{$dash}\n";
    $b .= "Sent by Site Down Alert server monitor " . MONITOR_VERSION . "\n";
    $b .= "Stack: {$webserver} | {$phpfpm} | {$db} | Server: " . gethostname() . "\n";

    return $b;
}

// STATE MANAGEMENT.

/**
 * Load state.
 *
 * @param string $path
 * @return array
 */
function load_state(string $path): array {
    if (!file_exists($path)) {
        return [];
    }
    $data = @json_decode(file_get_contents($path), true);
    return is_array($data) ? $data : [];
}

/**
 * Save state.
 *
 * @param string $path
 * @param array $state
 */
function save_state(string $path, array $state): void {
    @file_put_contents($path, json_encode($state, JSON_PRETTY_PRINT));
}
