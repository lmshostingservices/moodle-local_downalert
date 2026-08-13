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
 * local_downalert file.
 *
 * @package    local_downalert
 * @copyright  2026 LMS-Labs
 * @license    http://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

$string['pluginname']      = 'Site Down Alert';
$string['pluginname_desc'] = 'Monitors site health and emails diagnostics when the site goes down or becomes degraded.';

// ── Section headings ──────────────────────────────────────────────────────────

$string['settings_setup_heading'] = 'Server Monitor Setup';

$string['settings_setup_desc'] = '
<div style="background:#f3f4f6;border:1px solid #d1d5db;border-radius:6px;padding:18px 22px;margin-bottom:8px;">

<p style="font-family:sans-serif;margin:0 0 14px;font-size:0.95em;line-height:1.6;">
The <strong>server monitor</strong> runs on your server every 3 minutes and emails you
the exact cause and fix when a Moodle site goes down — disk full, PHP crashed, SSL expired, and more.
It works on <strong>any Linux server</strong> (Vultr, AWS, DigitalOcean, Hetzner, OVH, Google Cloud, Azure)
and requires no technical configuration. Log paths, web server type, and PHP version are all auto-detected.
</p>

<div style="background:#dbeafe;border:1px solid #93c5fd;border-radius:4px;padding:10px 14px;margin:0 0 16px;font-family:sans-serif;font-size:0.9em;line-height:1.6;">
<strong>How it works:</strong>
This plugin (installed on each Moodle) automatically registers with the AI Grader platform every night.
The server monitor then asks the platform which sites are on <em>this</em> server and checks them.
If your Moodles are on multiple servers, repeat the setup below on each server — same API key.
</div>

<div style="background:#f0fdf4;border:1px solid #86efac;border-radius:4px;padding:10px 14px;margin:0 0 20px;font-family:sans-serif;font-size:0.9em;line-height:1.6;">
<strong>v1.1.0+: No config file needed!</strong>
Fill in your <strong>API Key</strong> and <strong>Alert email</strong> in the settings below, then save.
The crontab command now reads those settings directly from this page — no config.php file required.
This means the config is never lost when you upgrade the plugin.
</div>

<p style="font-family:sans-serif;margin:0 0 8px;font-size:0.95em;"><strong>Step 1 — Fill in your API Key and alert email above, then click Save</strong></p>
<p style="font-family:sans-serif;margin:0 0 16px;font-size:0.88em;color:#4b5563;">
Get your API Key from <strong>lms-labs.com → Settings → API Key</strong>.
The Health endpoint token below is auto-generated — copy it, you\'ll need it in the crontab command.
</p>

<p style="font-family:sans-serif;margin:0 0 8px;font-size:0.95em;"><strong>Step 2 — SSH into your server and test</strong></p>
<p style="font-family:sans-serif;margin:0 0 6px;font-size:0.88em;color:#4b5563;">
Replace the URL and token with your actual values (token is on this page under "Health Endpoint").
</p>
<pre style="background:#1e1e1e;color:#d4d4d4;padding:10px 14px;border-radius:4px;overflow-x:auto;margin:0 0 6px;font-size:0.85em;">php /var/www/moodle/local/downalert/server-monitor/monitor.php \
  --moodle-url=https://moodle.yoursite.com \
  --token=YOUR_HEALTH_TOKEN</pre>
<p style="font-family:sans-serif;margin:0 0 6px;font-size:0.88em;color:#4b5563;">
You should see <code style="background:#e5e7eb;padding:1px 5px;border-radius:3px;">Remote config loaded</code> then
<code style="background:#e5e7eb;padding:1px 5px;border-radius:3px;">Server stack detected: nginx | php8.2-fpm | mysqld</code>
followed by each site being checked.
If you see "0 local site(s)", register immediately:
</p>
<pre style="background:#1e1e1e;color:#d4d4d4;padding:10px 14px;border-radius:4px;overflow-x:auto;margin:0 0 16px;font-size:0.85em;">php /var/www/moodle/admin/cli/scheduled_task.php \
  --execute="\local_downalert\task\register_with_platform"</pre>

<p style="font-family:sans-serif;margin:0 0 8px;font-size:0.95em;"><strong>Step 3 — Add it to crontab as www-data (runs every 3 minutes automatically)</strong></p>
<p style="font-family:sans-serif;margin:0 0 6px;font-size:0.88em;color:#4b5563;">
Open the <strong>www-data</strong> crontab — this is important so the status.json file is written with the correct owner and Moodle can read it.
If asked which editor to use, press <strong>1</strong> then Enter for nano.
</p>
<pre style="background:#1e1e1e;color:#d4d4d4;padding:10px 14px;border-radius:4px;overflow-x:auto;margin:0 0 6px;font-size:0.85em;">sudo crontab -u www-data -e</pre>
<p style="font-family:sans-serif;margin:0 0 6px;font-size:0.88em;color:#4b5563;">
Add this line (replace path, URL, and token with your actual values):
</p>
<pre style="background:#1e1e1e;color:#d4d4d4;padding:10px 14px;border-radius:4px;overflow-x:auto;margin:0 0 6px;font-size:0.85em;">*/3 * * * * php /var/www/moodle/local/downalert/server-monitor/monitor.php --moodle-url=https://moodle.yoursite.com --token=YOUR_HEALTH_TOKEN >> /var/log/sitedown.log 2>&amp;1</pre>
<p style="font-family:sans-serif;margin:0 0 16px;font-size:0.85em;color:#6b7280;">
Save with Ctrl+X → Y → Enter. Confirm: <code style="background:#e5e7eb;padding:1px 5px;border-radius:3px;">sudo crontab -u www-data -l</code>
</p>
<div style="background:#fef2f2;border:1px solid #fca5a5;border-radius:4px;padding:10px 14px;margin:0 0 16px;font-family:sans-serif;font-size:0.88em;line-height:1.6;">
<strong>&#9888; Why www-data?</strong> If you use plain <code>crontab -e</code> as root, the monitor runs as root
and creates <code>status.json</code> owned by root. Moodle (which runs as www-data) then cannot
read or update that file, and the Health Report shows no data. Using
<code>sudo crontab -u www-data -e</code> ensures the file is always written with the correct owner.
</div>

<p style="font-family:sans-serif;margin:0 0 8px;font-size:0.95em;"><strong>Step 4 — Wait 5 minutes, then verify</strong></p>
<pre style="background:#1e1e1e;color:#d4d4d4;padding:10px 14px;border-radius:4px;overflow-x:auto;margin:0 0 16px;font-size:0.85em;">tail -20 /var/log/sitedown.log</pre>
<p style="font-family:sans-serif;margin:0 0 16px;font-size:0.88em;color:#4b5563;">
You should see timestamped lines showing each site being checked. That\'s it — you\'re done.
When you upgrade the plugin in future, just leave the crontab as-is. Settings survive upgrades automatically.
</p>

<div style="background:#fef9c3;border:1px solid #fde68a;border-radius:4px;padding:10px 14px;margin:0 0 6px;font-family:sans-serif;font-size:0.88em;line-height:1.6;">
<strong>Already have a config.php from an earlier version?</strong>
The old local config.php still works as a fallback — just run monitor.php without arguments.
But we recommend switching to the --moodle-url / --token approach so your settings survive upgrades.
</div>

<div style="background:#f0fdf4;border:1px solid #86efac;border-radius:4px;padding:10px 14px;margin:8px 0 16px;font-family:sans-serif;font-size:0.88em;line-height:1.6;">
<strong>Multiple servers?</strong> SSH into each server separately and repeat Steps 2-3.
Use the same API key and token on every server.
Each server automatically detects which Moodles are on its own disk and only checks those — no duplicate alerts.
</div>

<p style="font-family:sans-serif;margin:0 0 8px;font-size:0.95em;"><strong>Troubleshooting — Plugin Install "Write access check" error</strong></p>
<p style="font-family:sans-serif;margin:0 0 6px;font-size:0.88em;color:#4b5563;">
If Moodle\'s plugin installer shows <em>"Write access check [/var/www/moodle/…/local/downalert]"</em> and aborts,
the directory already exists and is owned by root (from a previous manual install or a cron run that created files as root).
Moodle\'s web installer runs as www-data and cannot remove a root-owned directory.
</p>
<p style="font-family:sans-serif;margin:0 0 6px;font-size:0.88em;color:#4b5563;">Fix: SSH in and transfer ownership to www-data, then retry the install from Moodle:</p>
<pre style="background:#1e1e1e;color:#d4d4d4;padding:10px 14px;border-radius:4px;overflow-x:auto;margin:0 0 6px;font-size:0.85em;">sudo chown -R www-data:www-data /var/www/moodle/local/downalert</pre>
<p style="font-family:sans-serif;margin:0 0 16px;font-size:0.85em;color:#6b7280;">
Adjust the path to match your Moodle root (e.g. <code>/var/www/html/moodle/</code> or the path shown in the Moodle error message).
After running this command, go back to <strong>Site Admin → Plugins → Install plugins</strong> and upload the ZIP again — it will succeed.
</p>

</div>';

$string['settings_alert_heading']       = 'Alert Settings';

$string['settings_api_key']      = 'AI Grader API Key (optional override)';
$string['settings_api_key_desc'] = 'Leave blank — the API Key is automatically read from the AI Config plugin (local_aiconfig) which you already set up. Only enter a value here if you want to override the central key for this plugin specifically.';
$string['settings_health_heading']      = 'Health Endpoint';
$string['settings_health_heading_desc'] = 'A secret token is auto-generated when this plugin is installed. It secures the health check endpoint (/local/downalert/ping.php) and is automatically sent to the AI Grader platform so the server monitor can authenticate. You do not need to change this.';
$string['settings_thresholds_heading']  = 'On-Server Warning Thresholds';

// ── Individual settings ───────────────────────────────────────────────────────

$string['settings_email']         = 'Alert email address';
$string['settings_email_desc']    = 'Email address to receive downtime alerts. Leave blank to disable email alerts.';
$string['settings_from']          = 'Alert from address';
$string['settings_from_desc']     = 'The From: address used in alert emails sent by the server monitor.';
$string['settings_cooldown']      = 'Alert cooldown (minutes)';
$string['settings_cooldown_desc'] = 'Minimum number of minutes between repeat alerts for the same site/issue. Prevents inbox flooding during extended outages.';

$string['settings_token']         = 'Health endpoint token';
$string['settings_token_desc']    = 'Auto-generated on install. Used by the server monitor to authenticate its health checks against this Moodle. Only change this if you need to rotate the token — the new value is sent to the platform automatically at 3:30am, or you can trigger it immediately via the scheduled task CLI.';

$string['settings_disk_warn']         = 'Disk warning threshold (%)';
$string['settings_disk_warn_desc']    = 'Include a disk space warning in alert emails when disk usage exceeds this percentage.';
$string['settings_mem_warn']          = 'Memory warning threshold (%)';
$string['settings_mem_warn_desc']     = 'Include a memory warning in alert emails when server memory usage exceeds this percentage.';
$string['settings_db_warn_ms']        = 'Database warning threshold (ms)';
$string['settings_db_warn_ms_desc']   = 'Include a database warning in alert emails when query response time exceeds this value in milliseconds.';

// ── Report page ──────────────────────────────────────────────────────────────

$string['report_title'] = 'Site Down Alert — Health Report';
$string['report_view']  = 'View Health Report';
$string['report_desc']  = 'Live status of all monitored sites on this server, with suggested actions.';

// ── Capabilities ──────────────────────────────────────────────────────────────

$string['downalert:viewhealth']   = 'View site health data';
$string['downalert:manage']       = 'Manage site down alert settings';

// ── Scheduled task names ──────────────────────────────────────────────────────

$string['task_check_health']      = 'Site health check (early warning)';
$string['task_register_platform'] = 'Register site with AI Grader platform (auto-discovery)';

$string['privacy:metadata'] = 'The local_downalert plugin does not store any personal data.';
