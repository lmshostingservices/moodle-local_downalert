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
 * Example settings for the Site Down Alert server monitor (several sites on one server).
 *
 * For one site you don't need this file: run
 *   php monitor.php --moodle-url=https://moodle.example.com --token=HEALTH_TOKEN
 * and the monitor reads its settings from the plugin settings page.
 *
 * For several sites on one server, copy this file to config.php in the same folder,
 * fill in the sites, and run monitor.php without arguments from the web server
 * user's crontab:
 *   (every 3 minutes) php /path/to/moodle/local/downalert/server-monitor/monitor.php
 *
 * Everything not set here is detected when the monitor runs: web server, PHP-FPM,
 * database, Redis, log file paths and the PHP-FPM status URL.
 *
 * @package    local_downalert
 * @copyright  2026 LMS Labs
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

// This settings file is read by the CLI monitor, never by Moodle.
// phpcs:disable moodle.Files.MoodleInternal.MoodleInternalGlobalState

return [
    // Where down alerts and recovery emails go.
    'alert_email' => 'you@example.com',

    // Optional settings.
    'alert_from' => 'monitor@example.com',
    'alert_cooldown' => 1800,

    // The sites on this server. The token is on each site's plugin settings page.
    // With a token, the monitor uses the site's health endpoint and sends the
    // results to the site's health report.
    'sites' => [
        [
            'name' => 'Example Moodle',
            'url' => 'https://moodle.example.com',
            'moodle_root' => '/var/www/moodle',
            'dataroot' => '/var/moodledata',
            'ping_token' => 'HEALTH_TOKEN',
        ],
    ],

    // Optional: log files, when they are not found automatically. Keys: nginx_error,
    // apache_error, php_fpm, php_error and mysql, each with the full path of the log.
    'logs' => [],

    // Optional: mysql_user and mysql_pass give the deeper MySQL or MariaDB checks a login.
    // Without them the monitor tries the root user over the local socket.

    // Optional: PHP-FPM status page, served on 127.0.0.1 only (pm.status_path = /fpm-status).
    'fpm_status_url' => '',

    // Optional: warning levels.
    'thresholds' => [
        'disk_warn_pct' => 85,
        'disk_crit_pct' => 95,
        'mem_warn_pct' => 85,
        'mem_crit_pct' => 95,
        'load_warn' => 4.0,
        'load_crit' => 10.0,
        'ssl_warn_days' => 21,
        'check_timeout' => 10,
    ],
];
