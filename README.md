# Site Down Alert (local_downalert)

## Summary

Site Down Alert tells you when your Moodle™ site is in trouble or down, why, and how to fix it.

## Description

Moodle can't send an email when it is down itself, so the plugin has two parts:

1. **Inside Moodle**: a scheduled task checks the database, disk, memory, sessions, cron, OPcache and PHP every five minutes and emails an early warning when something reaches its warning level. A token-protected health endpoint (`/local/downalert/ping.php`) answers uptime monitors with a JSON health summary.
2. **On the server**: a small PHP script (`server-monitor/monitor.php`) runs from the server's crontab every three minutes, outside Moodle. It checks the site the way a visitor would. When the site is down it looks at the server (web server, PHP-FPM, database, disk, memory, SSL, DNS and more), works out the most likely cause from 32 rules, and emails the cause with the commands to fix it. It emails again when the site is back.

The **Health report** (Site administration > Reports > Site Down Alert health report) shows the monitor's latest results for the site, with a suggested fix for every warning.

## Requirements

- Moodle 4.5 to 5.3.
- For the server monitor: a Linux server you can reach over SSH, PHP CLI with the curl extension, and PHP `mail()` able to send email (most servers have a mail transfer agent such as Postfix or msmtp). The monitor works without root; some checks (firewall, kernel log) show less detail when not run as root.
- No outside service, account or API key is needed.

## Installation

1. Install the plugin from Site administration > Plugins > Install plugins, or unzip it into `local/downalert`.
2. Go to Site administration > Plugins > Local plugins > Site Down Alert and enter the **Alert email address**. A **health token** is created when the plugin is installed.
3. Set up the server monitor (below). The settings page shows the exact commands for your site.

## Server monitor setup

Test it once as the web server user:

```
sudo -u www-data php /path/to/moodle/local/downalert/server-monitor/monitor.php \
  --moodle-url=https://moodle.example.com --token=YOUR_HEALTH_TOKEN
```

Then add it to that user's crontab (`sudo crontab -u www-data -e`):

```
*/3 * * * * php /path/to/moodle/local/downalert/server-monitor/monitor.php --moodle-url=https://moodle.example.com --token=YOUR_HEALTH_TOKEN >> /tmp/sitedown.log 2>&1
```

The monitor reads its settings (alert email, cooldown, warning levels) from the plugin settings and keeps a copy in the system temp folder, so it can still alert you when Moodle is down. After each run it sends the results to the site, which keeps them in moodledata for the Health report.

**Several sites on one server:** add one cron line per site, or copy `server-monitor/config.example.php` to `server-monitor/config.php`, list the sites with their tokens, and run `monitor.php` without arguments.

## What the server monitor runs

The monitor only reads information. It does not change anything on the server. It uses PHP's curl extension for the HTTP, SSL and DNS checks and runs these read-only commands when they exist: `pgrep`, `ps`, `df`, `nproc`, `ss`, `dmesg`, `journalctl`, `timedatectl`, `ntpstat`, `chronyc`, `nginx -t`, `apache2ctl configtest`, `redis-cli info`, `mysql` (status queries only, with the login in config.php or over the local socket), `fail2ban-client status`, `ufw status`, `iptables -L` and Moodle's `admin/cli/scheduled_task.php --list`. It reads `/proc` and the web server, PHP-FPM, database and auth logs. The commands it suggests in alert emails are for you to run; the monitor never runs them.

## Privacy

The plugin stores no personal data. It keeps health check results and the alert history (check name, status, message and time) in the `local_downalert_alerts` table, and the monitor's latest results in `moodledata/local_downalert/status.json`. The alert email address is a site setting entered by an administrator. Nothing is sent to LMS Labs or any other outside service: emails go to the alert address you set, and the monitor talks only to your own site.

## Support

- Issues: https://github.com/lmshostingservices/moodle-local_downalert/issues
- Documentation: https://lms-labs.com/docs/site-down-alert
- Website: https://lms-labs.com

## Licence

GNU GPL v3 or later. Copyright 2026 LMS Labs.

Moodle™ is a registered trademark of Moodle Pty Ltd.
