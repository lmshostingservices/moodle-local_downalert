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
 * Site Down Alert — Server Monitor Configuration
 * ===============================================
 * Copy this file to config.php, then set ONLY these two values:
 *
 *   alert_email      — where to send alerts
 *   platform_api_key — your AI Grader API Key (auto-discovers all Moodle sites)
 *
 * Everything else is AUTO-DETECTED at runtime:
 *   - Web server (nginx / Apache / httpd)
 *   - PHP version and FPM process name
 *   - Database (MySQL / MariaDB / PostgreSQL)
 *   - Log file paths for your OS and distro
 *   - PHP-FPM status URL (if enabled)
 *
 * Works on ANY Linux hosting provider:
 *   Vultr, AWS, DigitalOcean, Hetzner, OVH, Google Cloud, Azure, etc.
 * Requirement: PHP 7.4+ CLI with curl extension (already on any Moodle server).
 *
 * Crontab (add via: crontab -e):
 *   * /3 * * * * php /path/to/server-monitor/monitor.php >> /var/log/sitedown.log 2>&1
 * @package    local_downalert
 * @copyright  2026 LMS-Labs
 * @license    http://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

return [

    // ── REQUIRED ─────────────────────────────────────────────────────────────

    // Where to send down alerts and recovery emails
    'alert_email' => 'you@yourdomain.com',

    // Your AI Grader API Key — get it from https://lms-labs.com → Settings → API Key
    // Leave empty '' to disable auto-discovery and use the manual 'sites' list below instead.
    'platform_api_key' => '',   // e.g. 'ak_xxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxx'

    // ── OPTIONAL — override auto-detected values only if needed ───────────────

    // 'alert_from'     => 'monitor@yourdomain.com',   // From: address in alert emails
    // 'alert_cooldown' => 600,                         // Seconds between repeat alerts (default 10 min)
    // 'state_file'     => '/tmp/sitedown_state.json',  // Where to store alert state

    // Override the platform URL (leave commented for production)
    // 'platform_url'   => 'https://lms-labs.com',

    // ── MANUAL SITE LIST (optional) ───────────────────────────────────────────
    // Only needed for sites NOT using local_downalert v1.0.4+ (no auto-registration).
    // Sites discovered via platform_api_key are merged in automatically.
    'sites' => [
        // [
        //     'name'        => 'Client Moodle',
        //     'url'         => 'https://moodle.clientsite.edu.au',
        //     'moodle_root' => '/var/www/moodle',
        //     'dataroot'    => '/var/moodledata',
        //     'ping_path'   => '/local/downalert/ping.php',
        //     'ping_token'  => 'secrettoken123',
        // ],
    ],

    // ── OVERRIDE LOG PATHS (optional — auto-detected from your OS by default) ─
    // Uncomment and set ONLY the logs that aren't being found automatically.
    // 'logs' => [
    //     'nginx_error' => '/var/log/nginx/error.log',    // nginx (any distro)
    //     'php_fpm'     => '/var/log/php8.2-fpm.log',     // Ubuntu/Debian
    //     // 'php_fpm'  => '/var/log/php-fpm/error.log',  // CentOS/RHEL
    //     'mysql'       => '/var/log/mysql/error.log',     // Ubuntu/Debian
    //     // 'mysql'    => '/var/log/mysqld.log',          // CentOS/RHEL
    // ],

    // ── OVERRIDE PROCESS NAMES (optional — auto-detected by default) ──────────
    // Uncomment only if your distro uses non-standard process names.
    // 'processes' => [
    //     'webserver' => ['nginx', 'apache2', 'httpd'],
    //     'php_fpm'   => ['php8.2-fpm', 'php-fpm'],
    //     'database'  => ['mysqld', 'mariadbd', 'postgres'],
    // ],

    // ── OVERRIDE FPM STATUS URL (optional — auto-detected by default) ─────────
    // Uncomment if your FPM status page uses a non-standard URL.
    // Enable in FPM pool config: pm.status_path = /fpm-status
    // Then serve it on 127.0.0.1 only in your nginx/apache config.
    // 'fpm_status_url' => 'http://127.0.0.1/fpm-status',

    // ── OVERRIDE THRESHOLDS (optional) ────────────────────────────────────────
    // 'thresholds' => [
    //     'disk_warn_pct' => 85,    // warn at 85% disk usage
    //     'disk_crit_pct' => 95,    // critical at 95%
    //     'mem_warn_pct'  => 85,    // warn at 85% memory usage
    //     'mem_crit_pct'  => 95,
    //     'load_warn'     => 4.0,   // 1-min load average warning
    //     'load_crit'     => 10.0,
    //     'ssl_warn_days' => 21,    // warn if SSL expires within 21 days
    //     'check_timeout' => 10,    // seconds to wait for site response
    // ],
];
