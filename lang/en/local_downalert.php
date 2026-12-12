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
 * English strings for Site Down Alert.
 *
 * @package    local_downalert
 * @copyright  2026 LMS Labs
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

$string['action_cron_tasks'] = 'Check for failed or stuck tasks in Site administration > Server > Tasks > Scheduled tasks.';
$string['action_db_credentials'] = 'Check that the database server is running and the credentials in config.php are right.';
$string['action_db_slow'] = 'The database is slow: check server load and long-running queries.';
$string['action_opcache'] = 'Turn on OPcache in php.ini (opcache.enable=1, opcache.memory_consumption=256), then restart PHP-FPM.';
$string['card_down'] = 'Down';
$string['card_online'] = 'Online';
$string['card_total'] = 'Sites';
$string['card_warning'] = 'Warning';
$string['check_cron_never'] = 'No cron run recorded yet. Run Moodle cron at least once.';
$string['check_cron_ok'] = 'Cron last ran {$a} minutes ago';
$string['check_db_failed'] = 'Database connection failed: {$a}';
$string['check_db_ok'] = 'Database responded in {$a} ms';
$string['check_disk_ok'] = '{$a->pct}% used, {$a->free} GB free';
$string['check_disk_unknown'] = 'Cannot read disk usage';
$string['check_errors_count'] = '{$a} recent PHP error log lines';
$string['check_errors_noaccess'] = 'PHP error log not readable by the web server (normal on most servers)';
$string['check_memory_ok'] = '{$a}% memory used';
$string['check_opcache_off'] = 'OPcache is off. Pages are much slower without it.';
$string['check_opcache_ok'] = 'OPcache on, hit rate {$a}%';
$string['check_opcache_warming'] = 'OPcache warming up, hit rate {$a}%';
$string['check_php_ok'] = 'PHP {$a->version}, memory {$a->pct}% of {$a->limit}';
$string['check_sessions_file'] = 'File sessions: {$a} session files';
$string['check_sessions_type'] = 'Sessions stored in {$a}';
$string['chip_running'] = '{$a}: running';
$string['chip_stopped'] = '{$a}: stopped';
$string['col_checked'] = 'Checked';
$string['col_db'] = 'Database';
$string['col_disk'] = 'Disk';
$string['col_http'] = 'HTTP';
$string['col_memory'] = 'Memory';
$string['col_response'] = 'Response';
$string['col_site'] = 'Site';
$string['col_ssl'] = 'SSL days left';
$string['email_allchecks'] = 'All checks';
$string['email_footer'] = 'Sent by the Site Down Alert plugin (local_downalert). For alerts while the site is down, set up the server monitor: see the plugin settings.';
$string['email_intro'] = 'Site health warning for {$a->site}
Site: {$a->url}
Time: {$a->time}';
$string['email_issues'] = 'Needs attention';
$string['email_subject'] = 'Health warning: {$a}';
$string['error_badreport'] = 'The report was empty, too large or not valid JSON.';
$string['error_badtoken'] = 'Missing or wrong token.';
$string['fix_closewait'] = 'Find connections that are not being closed';
$string['fix_disk'] = 'Free up disk space';
$string['fix_diskhw'] = 'Check the disk: it may be failing';
$string['fix_fpmpool'] = 'Give PHP-FPM more workers';
$string['fix_inode'] = 'Free up inodes (too many small files)';
$string['fix_iowait'] = 'Find what is slowing the disk';
$string['fix_load'] = 'Find what is using the CPU';
$string['fix_maintenance'] = 'Turn off maintenance mode';
$string['fix_memory'] = 'Reduce memory use';
$string['fix_ntp'] = 'Turn on clock sync';
$string['fix_oom'] = 'The kernel stopped processes to free memory';
$string['fix_phpfatal'] = 'Read the web server error log';
$string['fix_redis'] = 'Give Redis more memory';
$string['fix_ssl'] = 'Renew the SSL certificate';
$string['fix_steal'] = 'The host is taking CPU from this server';
$string['fix_timewait'] = 'Reuse closed connections faster';
$string['fix_ttfb'] = 'Find out why pages are slow';
$string['fix_zombie'] = 'Clear zombie processes';
$string['ms'] = '{$a} ms';
$string['pluginname'] = 'Site Down Alert';
$string['pluginname_desc'] = 'Checks site health and emails the cause and the fix when the site is degraded or down.';
$string['privacy:metadata'] = 'Site Down Alert stores no personal data. It keeps server health results and the alert email address that an administrator enters in the settings.';
$string['report_ago'] = '{$a} ago';
$string['report_allsites'] = 'All sites checked by this server';
$string['report_attention'] = 'Needs attention';
$string['report_cause'] = 'Likely cause:';
$string['report_desc'] = 'Latest results from the server monitor, with suggested fixes.';
$string['report_fix'] = 'Fix: {$a}';
$string['report_footer'] = 'The server monitor sends these results after every run (every 3 minutes when set up as in the plugin settings). Only sites checked by the monitor on this server appear here.';
$string['report_lastchecked'] = 'Last checked: {$a}';
$string['report_load'] = 'Load {$a}';
$string['report_nodata'] = 'No results from the server monitor yet';
$string['report_nodata_desc'] = 'The server monitor has not sent results to this site yet. Set it up with the steps on the settings page; results appear here after its first run.';
$string['report_runonserver'] = 'Run on the server:';
$string['report_setup'] = 'Setup steps';
$string['report_sslexpired'] = 'Expired';
$string['report_stale'] = 'Results are more than 10 minutes old: check that the monitor cron job is running';
$string['report_thisserver'] = 'This server:';
$string['report_title'] = 'Site Down Alert health report';
$string['report_view'] = 'View health report';
$string['settings_alert_heading'] = 'Alerts';
$string['settings_cooldown'] = 'Alert cooldown (minutes)';
$string['settings_cooldown_desc'] = 'Least time between repeat alerts for the same site and problem, so a long outage does not flood the inbox.';
$string['settings_db_warn_ms'] = 'Database warning level (ms)';
$string['settings_db_warn_ms_desc'] = 'Warn when a simple database query takes longer than this. Twice this value counts as critical.';
$string['settings_disk_warn'] = 'Disk warning level (%)';
$string['settings_disk_warn_desc'] = 'Warn when the disk that holds moodledata is fuller than this.';
$string['settings_email'] = 'Alert email address';
$string['settings_email_desc'] = 'Where health warnings and down alerts are sent. Leave empty to send no email.';
$string['settings_from'] = 'Alert from address';
$string['settings_from_desc'] = 'From address of the emails the server monitor sends. Leave empty to use the site\'s no-reply address. Warnings sent from inside Moodle always use Moodle\'s outgoing mail settings.';
$string['settings_health_heading'] = 'Health token';
$string['settings_health_heading_desc'] = 'The token protects the health endpoint (/local/downalert/ping.php) and the monitor endpoint (/local/downalert/monitor_api.php). It is created when the plugin is installed. Requests without it are refused.';
$string['settings_mem_warn'] = 'Memory warning level (%)';
$string['settings_mem_warn_desc'] = 'Warn when server memory use is higher than this.';
$string['settings_setup_desc'] = '<p>Moodle cannot email you when it is down itself. The <strong>server monitor</strong> is a small PHP script that runs on the server from cron every 3 minutes. It checks the site from outside Moodle and, when the site is down, emails the likely cause (disk full, web server or PHP-FPM stopped, database down, SSL expired and more) with the commands to fix it.</p>
<p><strong>Step 1.</strong> Enter the alert email address below and save. Copy the health token.</p>
<p><strong>Step 2.</strong> On the server, run the monitor once as the web server user to test it:</p>
<pre>sudo -u www-data php {$a->monitor} --moodle-url={$a->url} --token=YOUR_HEALTH_TOKEN</pre>
<p>You should see "Settings loaded from Moodle", then the site being checked.</p>
<p><strong>Step 3.</strong> Add it to the web server user\'s crontab with <code>sudo crontab -u www-data -e</code>:</p>
<pre>*/3 * * * * php {$a->monitor} --moodle-url={$a->url} --token=YOUR_HEALTH_TOKEN &gt;&gt; /tmp/sitedown.log 2&gt;&amp;1</pre>
<p>The monitor keeps a copy of these settings on the server, so it can still send alerts when Moodle is down. Results appear in the health report after the first run.</p>
<p><strong>Several sites on one server?</strong> Add one cron line per site, or list them in server-monitor/config.php (copy config.example.php). See the README for details.</p>
<p>The monitor only reads system information (disk, memory, processes, logs, SSL). It runs read-only system commands such as <code>df</code>, <code>pgrep</code>, <code>ss</code> and <code>nginx -t</code>, and sends nothing anywhere except the alert email and the results to this site.</p>';
$string['settings_setup_heading'] = 'Server monitor setup';
$string['settings_thresholds_heading'] = 'Warning levels';
$string['settings_token'] = 'Health token';
$string['settings_token_desc'] = 'Letters, numbers, - and _ only. If you change it, update the token in the monitor\'s cron line too.';
$string['status_down'] = 'Down';
$string['status_ok'] = 'OK';
$string['status_unknown'] = 'Unknown';
$string['status_warn'] = 'Warning';
$string['task_check_health'] = 'Site health check (early warning)';
$string['task_noemail'] = 'Site Down Alert: no alert email set, so no email was sent.';
$string['task_sendfailed'] = 'Site Down Alert: could not send the health warning to {$a}.';
$string['task_sent'] = 'Site Down Alert: sent a health warning to {$a->email} ({$a->count} problems).';
