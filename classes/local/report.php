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

namespace local_downalert\local;

/**
 * Builds the Health report page from the server monitor's latest report.
 *
 * @package    local_downalert
 * @copyright  2026 LMS Labs
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class report {
    /**
     * Fix suggestions for warnings the monitor reports, matched on words in the message.
     *
     * Each entry: words that must all appear (lower case), the lang string for the title,
     * and server commands. Lines starting with # are notes, not commands.
     *
     * @return array
     */
    public static function warning_fixes(): array {
        return [
            [['disk', 'full'], 'fix_disk', [
                'df -h',
                'du -sh /var/www/moodledata/* 2>/dev/null | sort -rh | head -20',
                'find /tmp -mtime +7 -delete 2>/dev/null',
                'apt-get clean 2>/dev/null || yum clean all 2>/dev/null',
            ]],
            [['inode'], 'fix_inode', [
                'df -i',
                'find /var/www/moodledata/sessions -type f -mtime +1 -delete',
                'find /var/spool/postfix -type f | wc -l',
            ]],
            [['oom killer'], 'fix_oom', [
                'dmesg | grep -i "killed process" | tail -20',
                'free -h',
                '# Add RAM, or reduce PHP-FPM workers or the database buffer pool.',
            ]],
            [['cpu steal'], 'fix_steal', [
                'top -bn1 | grep -i "st,"',
                '# Sustained steal above 10% means the host is overloaded: move to a bigger plan or host.',
            ]],
            [['i/o wait'], 'fix_iowait', [
                'iostat -x 1 5',
                'iotop -bo -n 3 2>/dev/null',
                'dmesg | grep -i "I/O error" | tail -10',
            ]],
            [['time_wait'], 'fix_timewait', [
                'ss -s',
                'sudo sysctl -w net.ipv4.tcp_tw_reuse=1',
                '# Add net.ipv4.tcp_tw_reuse = 1 to /etc/sysctl.conf to keep it after a reboot.',
            ]],
            [['close_wait'], 'fix_closewait', [
                'ss -anp | grep CLOSE_WAIT | head -20',
                'sudo systemctl restart php8.3-fpm 2>/dev/null || sudo systemctl restart php8.2-fpm',
            ]],
            [['php-fpm pool'], 'fix_fpmpool', [
                '# Raise pm.max_children in /etc/php/8.x/fpm/pool.d/www.conf, then reload PHP-FPM.',
                'sudo systemctl reload php8.3-fpm 2>/dev/null || sudo systemctl reload php8.2-fpm',
            ]],
            [['disk hardware error'], 'fix_diskhw', [
                'dmesg | grep -iE "(I/O error|hard resetting|failed command)" | tail -20',
                'smartctl -a /dev/sda 2>/dev/null || smartctl -a /dev/vda',
                '# If SMART shows reallocated or pending sectors, back up now and replace the disk.',
            ]],
            [['ntp not synced'], 'fix_ntp', [
                'timedatectl status',
                'sudo timedatectl set-ntp true',
            ]],
            [['zombie'], 'fix_zombie', [
                'ps -eo pid,ppid,stat,cmd | awk \'$3 ~ /^Z/\'',
                '# Restart the parent process (PPID) of the zombies.',
            ]],
            [['redis', 'evicted'], 'fix_redis', [
                'redis-cli INFO memory',
                '# Raise maxmemory in /etc/redis/redis.conf, then: sudo systemctl restart redis-server',
            ]],
            [['maintenance mode'], 'fix_maintenance', [
                'sudo -u www-data php /path/to/moodle/admin/cli/maintenance.php --disable',
            ]],
            [['php fatal'], 'fix_phpfatal', [
                'sudo tail -50 /var/log/nginx/error.log 2>/dev/null || sudo tail -50 /var/log/apache2/error.log',
            ]],
            [['ssl expires'], 'fix_ssl', [
                'sudo certbot renew --dry-run',
                'sudo certbot renew',
                'sudo systemctl reload nginx 2>/dev/null || sudo systemctl reload apache2',
            ]],
            [['slow ttfb'], 'fix_ttfb', [
                'uptime',
                'ps aux --sort=-%cpu | head -10',
            ]],
            [['memory'], 'fix_memory', [
                'free -h',
                'ps aux --sort=-%mem | head -15',
            ]],
            [['load'], 'fix_load', [
                'uptime',
                'top -bn1 | head -25',
            ]],
        ];
    }

    /**
     * Finds the fix suggestion for one warning message.
     *
     * @param string $message Warning text from the monitor.
     * @return array|null ['title' => string, 'commands' => array] or null.
     */
    public static function fix_for(string $message): ?array {
        $lower = \core_text::strtolower($message);
        foreach (self::warning_fixes() as [$words, $stringid, $commands]) {
            $matches = true;
            foreach ($words as $word) {
                if (strpos($lower, $word) === false) {
                    $matches = false;
                    break;
                }
            }
            if ($matches) {
                return ['title' => get_string($stringid, 'local_downalert'), 'commands' => self::commands($commands)];
            }
        }
        return null;
    }

    /**
     * Turns a list of command lines into template rows.
     *
     * @param array $lines Commands; lines starting with # are notes.
     * @return array
     */
    protected static function commands(array $lines): array {
        $rows = [];
        foreach ($lines as $line) {
            $line = (string) $line;
            $isnote = strpos($line, '#') === 0;
            $rows[] = ['text' => $isnote ? ltrim($line, '# ') : $line, 'isnote' => $isnote];
        }
        return $rows;
    }

    /**
     * Status level to a Bootstrap colour.
     *
     * @param string $status ok, warn, down or unknown.
     * @return array
     */
    protected static function badge(string $status): array {
        $map = ['ok' => 'success', 'warn' => 'warning', 'down' => 'danger'];
        $key = isset($map[$status]) ? $status : 'unknown';
        return [
            'label' => get_string('status_' . $key, 'local_downalert'),
            'colour' => $map[$status] ?? 'secondary',
        ];
    }

    /**
     * Percentage to a template meter.
     *
     * @param mixed $pct Percentage or null.
     * @param float $warn Warning level.
     * @param float $crit Critical level.
     * @return array|null
     */
    protected static function meter($pct, float $warn = 85, float $crit = 95): ?array {
        if ($pct === null || $pct === '') {
            return null;
        }
        $pct = (float) $pct;
        return [
            'pct' => (int) round(min(100, max(0, $pct))),
            'colour' => $pct >= $crit ? 'danger' : ($pct >= $warn ? 'warning' : 'success'),
        ];
    }

    /**
     * Builds the template context.
     *
     * @param array|null $status Report from status_store::load().
     * @param int $now Current time.
     * @return array
     */
    public static function export(?array $status, int $now): array {
        $settingsurl = (new \moodle_url('/admin/settings.php', ['section' => 'local_downalert']))->out(false);
        if (!$status) {
            return ['hasdata' => false, 'settingsurl' => $settingsurl];
        }

        $generated = (int) ($status['generated_ts'] ?? ($status['received_ts'] ?? 0));
        $sites = [];
        $problems = [];
        $counts = ['ok' => 0, 'warn' => 0, 'down' => 0];
        foreach ((array) ($status['sites'] ?? []) as $site) {
            if (!is_array($site) || empty($site['url'])) {
                continue;
            }
            $row = self::export_site($site);
            $sites[] = $row;
            if (isset($counts[$row['status']])) {
                $counts[$row['status']]++;
            }
            if ($row['status'] !== 'ok') {
                $problems[] = $row;
            }
        }

        $server = (array) ($status['server'] ?? []);
        $serverparts = [];
        foreach (['hostname', 'webserver', 'php_fpm', 'db'] as $key) {
            if (!empty($server[$key]) && is_scalar($server[$key])) {
                $serverparts[] = ['text' => (string) $server[$key]];
            }
        }

        return [
            'hasdata' => true,
            'settingsurl' => $settingsurl,
            'refreshurl' => (new \moodle_url('/local/downalert/report.php'))->out(false),
            'generated' => $generated ? userdate($generated, get_string('strftimedatetimeshort', 'langconfig')) : '',
            'age' => $generated ? format_time($now - $generated) : '',
            'stale' => $generated && ($now - $generated) > 600,
            'cards' => [
                ['label' => get_string('card_total', 'local_downalert'), 'num' => count($sites), 'colour' => 'primary'],
                ['label' => get_string('card_online', 'local_downalert'), 'num' => $counts['ok'], 'colour' => 'success'],
                ['label' => get_string('card_warning', 'local_downalert'), 'num' => $counts['warn'], 'colour' => 'warning'],
                ['label' => get_string('card_down', 'local_downalert'), 'num' => $counts['down'], 'colour' => 'danger'],
            ],
            'hasserver' => !empty($serverparts),
            'serverparts' => $serverparts,
            'serverload' => isset($server['load_1']) ? implode(
                ' / ',
                [round((float) $server['load_1'], 2), round((float) ($server['load_5'] ?? 0), 2),
                round((float) ($server['load_15'] ?? 0), 2)]
            ) : '',
            'serverdisk' => self::meter($server['disk_used_pct'] ?? null),
            'servermem' => self::meter($server['mem_used_pct'] ?? null),
            'hasproblems' => !empty($problems),
            'problems' => $problems,
            'sites' => $sites,
        ];
    }

    /**
     * Builds one site row.
     *
     * @param array $site Site entry from the report.
     * @return array
     */
    protected static function export_site(array $site): array {
        $status = in_array($site['status'] ?? '', ['ok', 'warn', 'down']) ? $site['status'] : 'unknown';
        $ping = (array) ($site['ping_data'] ?? []);
        $checks = (array) ($ping['checks'] ?? []);
        $diag = (array) ($site['diag'] ?? []);
        $ssldays = $site['ssl_check']['expires_days'] ?? ($diag['ssl']['expires_days'] ?? null);
        $httpcode = (int) ($site['http_code'] ?? 0);

        $warnings = [];
        foreach ((array) ($site['warnings'] ?? []) as $message) {
            if (!is_scalar($message)) {
                continue;
            }
            $fix = self::fix_for((string) $message);
            $warnings[] = [
                'message' => (string) $message,
                'hasfix' => $fix !== null,
                'fixtitle' => $fix['title'] ?? '',
                'commands' => $fix['commands'] ?? [],
            ];
        }

        $cause = (array) ($site['primary_cause'] ?? []);
        $chips = [];
        foreach ((array) ($diag['processes'] ?? []) as $name => $proc) {
            $running = !empty($proc['running']);
            $chips[] = [
                'text' => get_string($running ? 'chip_running' : 'chip_stopped', 'local_downalert', (string) $name),
                'colour' => $running ? 'success' : 'danger',
            ];
        }

        $url = clean_param((string) $site['url'], PARAM_URL);
        return [
            'status' => $status,
            'badge' => self::badge($status),
            'isdown' => $status === 'down',
            'name' => (string) ($site['name'] ?? $url),
            'url' => $url,
            'showurl' => !empty($site['name']) && $site['name'] !== $site['url'],
            'http' => $httpcode > 0 ? $httpcode : '',
            'httpok' => $httpcode >= 200 && $httpcode < 400,
            'responsems' => isset($site['response_ms']) ? (int) $site['response_ms'] : '',
            'disk' => self::meter($checks['disk']['used_pct'] ?? ($diag['disk']['used_pct'] ?? null)),
            'memory' => self::meter($checks['memory']['used_pct'] ?? ($diag['memory']['used_pct'] ?? null)),
            'dbms' => isset($checks['database']['response_ms']) ? (int) $checks['database']['response_ms'] : '',
            'hasssl' => $ssldays !== null,
            'ssldays' => (int) $ssldays,
            'sslexpired' => $ssldays !== null && (int) $ssldays < 0,
            'sslcolour' => $ssldays === null ? '' : ((int) $ssldays < 0 ? 'danger' : ((int) $ssldays < 21 ? 'warning' : 'success')),
            'lastcheck' => (string) ($site['last_check'] ?? ''),
            'errordetail' => (string) ($site['error_detail'] ?? ''),
            'hascause' => !empty($cause['title']),
            'causetitle' => (string) ($cause['title'] ?? ''),
            'causesummary' => (string) ($cause['summary'] ?? ''),
            'causeactions' => self::commands(array_filter((array) ($cause['actions'] ?? []), 'is_scalar')),
            'haswarnings' => !empty($warnings),
            'warnings' => $warnings,
            'chips' => $chips,
        ];
    }
}
