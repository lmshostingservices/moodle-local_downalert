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
 * Site Down Alert — Health Report
 *
 * Admin report page showing live status of all monitored sites on this server,
 * with suggested actions for any site that is DOWN or showing warnings.
 *
 * Data is read from the status.json file written by server-monitor/monitor.php
 * after each run. If monitor.php has not yet run, an instructional message
 * is shown instead.
 *
 * @package    local_downalert
 * @copyright  2026 AI Grader
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require_once('../../config.php');
require_login();
require_once($CFG->libdir . '/adminlib.php');

admin_externalpage_setup('local_downalert_report', '', null,
    new moodle_url('/local/downalert/report.php'));

$PAGE->set_title(get_string('report_title', 'local_downalert'));
$PAGE->set_heading(get_string('report_title', 'local_downalert'));

// Read status.json written by monitor.php
$status_file = $CFG->dirroot . '/local/downalert/server-monitor/status.json';
$status      = null;
if (is_readable($status_file)) {
    $raw    = file_get_contents($status_file);
    $status = $raw ? json_decode($raw, true) : null;
}

// ── Helper: status badge HTML ─────────────────────────────────────────────────
function da_status_badge(string $status): string {
    $map = [
        'ok'      => ['label' => 'OK',   'bg' => '#16a34a', 'fg' => '#fff'],
        'warn'    => ['label' => 'WARN', 'bg' => '#d97706', 'fg' => '#fff'],
        'down'    => ['label' => 'DOWN', 'bg' => '#dc2626', 'fg' => '#fff'],
        'unknown' => ['label' => '?',    'bg' => '#6b7280', 'fg' => '#fff'],
    ];
    $s   = $map[$status] ?? $map['unknown'];
    return '<span style="display:inline-block;padding:2px 10px;border-radius:3px;'
         . 'background:' . $s['bg'] . ';color:' . $s['fg'] . ';font-weight:600;'
         . 'font-size:0.78em;letter-spacing:0.05em;">' . $s['label'] . '</span>';
}

// ── Helper: map a warning message to actionable SSH fix commands ──────────────
function da_warn_actions(string $msg): array {
    // Returns ['title' => ..., 'commands' => [...]]
    $m = strtolower($msg);

    if (strpos($m, 'disk') !== false && strpos($m, 'full') !== false) {
        return [
            'title'    => 'Free up disk space',
            'commands' => [
                'df -h                                                   # see all filesystems',
                'du -sh /var/www/moodledata/* 2>/dev/null | sort -rh | head -20  # biggest dirs in moodledata',
                'find /tmp -mtime +7 -delete 2>/dev/null                 # clear old temp files',
                'find /var/log -name "*.gz" -mtime +30 -delete           # clear old compressed logs',
                'apt-get clean 2>/dev/null || yum clean all 2>/dev/null  # clear package cache',
            ],
        ];
    }
    if (strpos($m, 'inode') !== false) {
        return [
            'title'    => 'Fix inode exhaustion',
            'commands' => [
                'df -i                                                   # see inode usage per filesystem',
                'find /tmp -type f -delete 2>/dev/null                   # delete temp files (often millions of small files)',
                'find /var/www/moodledata/sessions -type f -mtime +1 -delete  # clear old Moodle sessions',
                'find /var/spool/postfix -type f | wc -l                 # check for mail queue backlog',
            ],
        ];
    }
    if (strpos($m, 'memory') !== false && strpos($m, 'moodle') === false) {
        return [
            'title'    => 'Reduce memory pressure',
            'commands' => [
                'free -h                                                  # current memory breakdown',
                'ps aux --sort=-%mem | head -15                          # top memory consumers',
                'sudo systemctl restart php8.2-fpm 2>/dev/null || sudo systemctl restart php8.1-fpm 2>/dev/null  # reclaim PHP-FPM memory',
                'sudo systemctl restart apache2 2>/dev/null || sudo systemctl restart nginx 2>/dev/null',
            ],
        ];
    }
    if (strpos($m, 'oom killer') !== false) {
        return [
            'title'    => 'OOM killer fired — processes were killed',
            'commands' => [
                'dmesg | grep -i "killed process" | tail -20             # what was killed and when',
                'free -h                                                  # current available memory',
                'ps aux --sort=-%mem | head -15                          # current top memory users',
                '# Consider adding more RAM, or reducing PHP-FPM workers / MySQL buffer pool size',
            ],
        ];
    }
    if (strpos($m, 'high load') !== false || (strpos($m, 'load') !== false && strpos($m, 'load:') !== false)) {
        return [
            'title'    => 'Diagnose high CPU/load',
            'commands' => [
                'uptime                                                   # 1/5/15-min load averages',
                'top -bn1 | head -25                                     # live process snapshot',
                'ps aux --sort=-%cpu | head -15                          # top CPU consumers',
                'iostat -x 1 3 2>/dev/null || sar -u 1 3                 # CPU I/O wait breakdown',
            ],
        ];
    }
    if (strpos($m, 'cpu steal') !== false) {
        return [
            'title'    => 'CPU stolen by hypervisor — VM is being throttled',
            'commands' => [
                'top -bn1 | grep -i "st,"                                # live steal %',
                '# High steal means your VPS host is over-provisioning. Options:',
                '# 1. Upgrade to a higher-tier plan on Vultr/AWS/DO',
                '# 2. Migrate to a dedicated server or different host',
                '# 3. Contact your host — sustained >10% steal is a billing issue',
            ],
        ];
    }
    if (strpos($m, 'i/o wait') !== false || strpos($m, 'iowait') !== false) {
        return [
            'title'    => 'Disk I/O bottleneck',
            'commands' => [
                'iostat -x 1 5                                           # per-disk utilisation',
                'iotop -bo -n 3 2>/dev/null                              # which process is hammering disk',
                'dmesg | grep -i "I/O error" | tail -10                  # hardware errors',
                '# Consider upgrading to NVMe SSD or adding Redis caching for Moodle',
            ],
        ];
    }
    if (strpos($m, 'time_wait') !== false) {
        return [
            'title'    => 'TIME_WAIT socket storm — conntrack table risk',
            'commands' => [
                'ss -s                                                    # socket state summary',
                'cat /proc/sys/net/netfilter/nf_conntrack_count 2>/dev/null  # current conntrack entries',
                'cat /proc/sys/net/netfilter/nf_conntrack_max 2>/dev/null    # conntrack limit',
                '# Fix: enable tcp_tw_reuse — add to /etc/sysctl.conf:',
                '# net.ipv4.tcp_tw_reuse = 1',
                'sudo sysctl -w net.ipv4.tcp_tw_reuse=1                  # apply immediately (resets on reboot without sysctl.conf)',
            ],
        ];
    }
    if (strpos($m, 'close_wait') !== false) {
        return [
            'title'    => 'CLOSE_WAIT leak — PHP or nginx not closing connections',
            'commands' => [
                'ss -s                                                    # socket state summary',
                'ss -anp | grep CLOSE_WAIT | head -20                    # which process has the leaks',
                'sudo systemctl restart php8.2-fpm 2>/dev/null || sudo systemctl restart php8.1-fpm 2>/dev/null',
                'sudo systemctl restart nginx 2>/dev/null || sudo systemctl restart apache2 2>/dev/null',
            ],
        ];
    }
    if (strpos($m, 'php-fpm pool') !== false) {
        return [
            'title'    => 'PHP-FPM worker pool near saturation',
            'commands' => [
                'sudo systemctl status php8.2-fpm 2>/dev/null || sudo systemctl status php8.1-fpm 2>/dev/null',
                '# Increase pm.max_children in /etc/php/8.x/fpm/pool.d/www.conf',
                '# Current: pm.max_children = (look in your www.conf)',
                '# Rule of thumb: max_children = (RAM_in_MB - 512) / avg_PHP_process_MB',
                'ps aux | grep php-fpm | awk \'{print $6}\' | awk \'NR>1{sum+=$1}END{print sum/NR" KB avg"}\' # avg PHP memory',
                'sudo systemctl reload php8.2-fpm 2>/dev/null            # apply after editing www.conf',
            ],
        ];
    }
    if (strpos($m, 'disk hardware error') !== false) {
        return [
            'title'    => 'Disk hardware errors — disk may be failing',
            'commands' => [
                'dmesg | grep -iE "(I/O error|hard resetting|failed command|ata.*error)" | tail -20',
                'smartctl -a /dev/sda 2>/dev/null || smartctl -a /dev/vda 2>/dev/null  # SMART disk health',
                '# If SMART shows reallocated sectors or pending sectors — BACK UP NOW and replace disk',
            ],
        ];
    }
    if (strpos($m, 'ntp not synced') !== false) {
        return [
            'title'    => 'Fix NTP clock sync (required for Moodle cron and sessions)',
            'commands' => [
                'timedatectl status                                       # current sync status',
                'sudo timedatectl set-ntp true                           # enable NTP',
                'sudo systemctl restart systemd-timesyncd                # restart sync service',
                'sudo systemctl restart chrony 2>/dev/null               # if using chrony instead',
                'timedatectl status                                       # verify synced',
            ],
        ];
    }
    if (strpos($m, 'zombie') !== false) {
        return [
            'title'    => 'Zombie processes — parent may be hung',
            'commands' => [
                'ps aux | grep "Z " | grep -v grep                       # list zombie processes',
                'ps aux | awk \'$8=="Z" {print $2}\'                     # zombie PIDs',
                '# Zombies are reaped when their parent exits — find the parent:',
                'ps -o ppid= -p <zombie_pid>                             # get parent PID',
                'sudo kill -HUP <parent_pid>                             # try to wake parent',
            ],
        ];
    }
    if (strpos($m, 'redis') !== false && strpos($m, 'evicted') !== false) {
        return [
            'title'    => 'Redis evicting keys — out of memory',
            'commands' => [
                'redis-cli INFO memory                                    # maxmemory vs used',
                'redis-cli INFO stats | grep evicted                     # eviction count',
                '# Fix: increase maxmemory in /etc/redis/redis.conf then:',
                'sudo systemctl restart redis-server',
                '# Or switch eviction policy: maxmemory-policy allkeys-lru',
            ],
        ];
    }
    if (strpos($m, 'maintenance mode') !== false) {
        return [
            'title'    => 'Moodle is in maintenance mode',
            'commands' => [
                '# Option 1: disable via Moodle admin UI → Site Admin → Server → Maintenance Mode',
                '# Option 2: remove the maintenance.html file from moodledata:',
                'ls -la /var/www/moodledata/maintenance.html             # confirm it exists',
                'sudo rm /var/www/moodledata/maintenance.html            # remove to exit maintenance',
            ],
        ];
    }
    if (strpos($m, 'php fatal') !== false) {
        return [
            'title'    => 'PHP fatal error in Moodle response',
            'commands' => [
                'sudo tail -50 /var/log/php8.2-fpm.log 2>/dev/null || sudo tail -50 /var/log/php8.1-fpm.log 2>/dev/null',
                'sudo tail -50 /var/log/nginx/error.log 2>/dev/null || sudo tail -50 /var/log/apache2/error.log 2>/dev/null',
                'sudo tail -100 /var/www/moodledata/php_errors.log 2>/dev/null  # Moodle error log',
            ],
        ];
    }
    if (strpos($m, 'ssl expires') !== false) {
        $days = '';
        if (preg_match('/(\d+)\s*day/i', $msg, $mx)) $days = ' (' . $mx[1] . ' days left)';
        return [
            'title'    => 'SSL certificate expiring soon' . $days,
            'commands' => [
                'sudo certbot renew --dry-run                             # test auto-renewal (Let\'s Encrypt)',
                'sudo certbot renew                                       # force renewal if dry-run passes',
                'sudo systemctl reload nginx 2>/dev/null || sudo systemctl reload apache2 2>/dev/null',
                'openssl s_client -connect yourdomain.com:443 2>/dev/null | openssl x509 -noout -dates  # verify new expiry',
            ],
        ];
    }
    if (strpos($m, 'slow ttfb') !== false) {
        return [
            'title'    => 'Slow TTFB — Moodle is taking too long to respond',
            'commands' => [
                'uptime                                                   # check system load',
                'ps aux --sort=-%cpu | head -10                          # top CPU users',
                'mysql -e "SHOW PROCESSLIST;" 2>/dev/null                # long-running DB queries',
                'sudo tail -50 /var/www/moodledata/php_errors.log 2>/dev/null  # Moodle errors',
                '# Also check: Moodle → Site Admin → Server → Performance → Enable caching',
            ],
        ];
    }
    if (strpos($m, 'moodle disk') !== false) {
        return [
            'title'    => 'Moodle dataroot disk is getting full',
            'commands' => [
                'df -h /var/www/moodledata                               # check this filesystem',
                'du -sh /var/www/moodledata/* | sort -rh | head -20     # biggest directories',
                'find /var/www/moodledata/filedir -name "*.tmp" -delete  # clear temp uploads',
                '# Check Moodle → Site Admin → Plugins → Repositories → File system for unused files',
            ],
        ];
    }
    if (strpos($m, 'moodle server memory') !== false) {
        return [
            'title'    => 'Moodle server memory is high (from ping.php)',
            'commands' => [
                'free -h                                                  # current memory breakdown',
                'ps aux --sort=-%mem | head -15                          # top memory consumers',
                'sudo systemctl restart php8.2-fpm 2>/dev/null || sudo systemctl restart php8.1-fpm 2>/dev/null',
            ],
        ];
    }
    // Generic fallback — still show the message clearly
    return ['title' => '', 'commands' => []];
}

// ── Helper: percent bar ───────────────────────────────────────────────────────
function da_pct_bar(float $pct, float $warn = 85, float $crit = 95): string {
    $color = $pct >= $crit ? '#dc2626' : ($pct >= $warn ? '#d97706' : '#16a34a');
    $p     = min(100, max(0, round($pct)));
    return '<div style="background:#e5e7eb;border-radius:3px;height:6px;width:60px;display:inline-block;vertical-align:middle;">'
         . '<div style="background:' . $color . ';border-radius:3px;height:6px;width:' . $p . '%"></div></div>'
         . ' <span style="font-size:0.85em;color:' . ($pct >= $warn ? $color : '#374151') . ';">' . $p . '%</span>';
}

echo $OUTPUT->header();
echo '<style>
.da-stat-card{display:inline-block;min-width:110px;padding:14px 18px;margin:0 8px 8px 0;
  border-radius:6px;text-align:center;vertical-align:top;}
.da-stat-num{display:block;font-size:2em;font-weight:700;line-height:1.1;}
.da-stat-lbl{display:block;font-size:0.78em;text-transform:uppercase;letter-spacing:0.05em;opacity:0.85;}
.da-action-box{background:#fef2f2;border:1px solid #fca5a5;border-radius:6px;padding:14px 18px;margin-bottom:12px;}
.da-action-title{font-weight:700;color:#991b1b;font-size:1.05em;}
.da-action-cause{color:#7f1d1d;margin:6px 0 8px;}
.da-action-cmd{background:#1e1e1e;color:#d4d4d4;font-family:monospace;font-size:0.85em;
  padding:8px 12px;border-radius:4px;margin:4px 0;display:block;white-space:pre;}
.da-warn-box{background:#fffbeb;border:1px solid #fcd34d;border-radius:6px;padding:14px 18px;margin-bottom:12px;}
.da-warn-title{font-weight:700;color:#92400e;font-size:1.05em;}
.da-tbl{width:100%;border-collapse:collapse;font-size:0.9em;}
.da-tbl th{background:#f3f4f6;padding:8px 12px;text-align:left;font-weight:600;
  border-bottom:2px solid #d1d5db;white-space:nowrap;}
.da-tbl td{padding:7px 12px;border-bottom:1px solid #e5e7eb;vertical-align:middle;}
.da-tbl tr:hover td{background:#f9fafb;}
.da-server-bar{background:#f3f4f6;border:1px solid #d1d5db;border-radius:6px;
  padding:10px 16px;margin-bottom:16px;font-size:0.88em;color:#374151;}
.da-server-bar strong{color:#111827;}
.da-diag-grid{display:flex;flex-wrap:wrap;gap:6px;margin-top:6px;}
.da-diag-chip{padding:3px 10px;border-radius:12px;font-size:0.78em;font-weight:600;border:1px solid;}
.da-chip-ok{background:#dcfce7;border-color:#86efac;color:#166534;}
.da-chip-warn{background:#fef9c3;border-color:#fde047;color:#713f12;}
.da-chip-crit{background:#fee2e2;border-color:#fca5a5;color:#991b1b;}
.da-chip-unk{background:#f3f4f6;border-color:#d1d5db;color:#6b7280;}
.da-section-hd{font-size:1.05em;font-weight:700;color:#111827;margin:18px 0 8px;
  padding-bottom:4px;border-bottom:2px solid #e5e7eb;}
.da-no-data{background:#f3f4f6;border:1px solid #d1d5db;border-radius:6px;padding:24px;text-align:center;color:#6b7280;}
</style>';

if (!$status) {
    // ── No data yet ───────────────────────────────────────────────────────────
    echo '<div class="da-no-data">';
    echo '<p style="font-size:1.1em;font-weight:600;color:#374151;margin:0 0 8px;">No monitoring data yet</p>';
    echo '<p style="margin:0 0 12px;">The server monitor has not run on this server, or has not completed its first check.</p>';
    echo '<p style="margin:0;">
        <a href="' . (new moodle_url('/admin/settings.php', ['section' => 'local_downalert']))->out() . '"
           class="btn btn-primary btn-sm">View Setup Instructions</a>
    </p>';
    echo '</div>';
    echo $OUTPUT->footer();
    exit;
}

// ── Header: last check time + refresh ─────────────────────────────────────────
$generated_ts  = $status['generated_ts'] ?? strtotime($status['generated'] ?? '');
$age_secs      = $generated_ts ? (time() - $generated_ts) : null;
$age_str       = '';
if ($age_secs !== null) {
    if ($age_secs < 60)           $age_str = $age_secs . 's ago';
    elseif ($age_secs < 3600)     $age_str = (int)($age_secs/60) . ' min ago';
    else                          $age_str = (int)($age_secs/3600) . 'h ago';
}
$generated_fmt = $status['generated'] ?? 'Unknown';

echo '<div style="display:flex;align-items:center;justify-content:space-between;flex-wrap:wrap;gap:8px;margin-bottom:16px;">';
echo '<div style="color:#6b7280;font-size:0.88em;">';
echo 'Last checked: <strong>' . htmlspecialchars($generated_fmt) . '</strong>';
if ($age_str) echo ' <span style="color:#9ca3af;">(' . htmlspecialchars($age_str) . ')</span>';
if ($age_secs !== null && $age_secs > 300) {
    echo ' <span style="background:#fef9c3;color:#92400e;padding:2px 8px;border-radius:3px;'
       . 'font-size:0.82em;margin-left:6px;">Data may be stale — check crontab is running</span>';
}
echo '</div>';
echo '<a href="' . (new moodle_url('/local/downalert/report.php'))->out() . '" class="btn btn-sm btn-outline-secondary">'
   . 'Refresh</a>';
echo '</div>';

// ── Summary stat cards ────────────────────────────────────────────────────────
$summary = $status['summary'] ?? [];
$total   = (int)($summary['total'] ?? count($status['sites'] ?? []));
$ok_cnt  = (int)($summary['ok']   ?? 0);
$warn_cnt= (int)($summary['warn'] ?? 0);
$down_cnt= (int)($summary['down'] ?? 0);

$cards = [
    ['num' => $total,    'lbl' => 'Total Sites', 'bg' => '#1e40af', 'fg' => '#fff'],
    ['num' => $ok_cnt,   'lbl' => 'Online',      'bg' => '#15803d', 'fg' => '#fff'],
    ['num' => $warn_cnt, 'lbl' => 'Warning',     'bg' => '#b45309', 'fg' => '#fff'],
    ['num' => $down_cnt, 'lbl' => 'Down',        'bg' => '#b91c1c', 'fg' => '#fff'],
];
echo '<div style="margin-bottom:18px;">';
foreach ($cards as $c) {
    echo '<div class="da-stat-card" style="background:' . $c['bg'] . ';color:' . $c['fg'] . ';">';
    echo '<span class="da-stat-num">' . $c['num'] . '</span>';
    echo '<span class="da-stat-lbl">' . $c['lbl'] . '</span>';
    echo '</div>';
}
echo '</div>';

// ── Server info bar ───────────────────────────────────────────────────────────
$srv = $status['server'] ?? [];
if (!empty($srv)) {
    echo '<div class="da-server-bar">';
    echo '<strong>This server:</strong> ';
    if (!empty($srv['hostname']))  echo htmlspecialchars($srv['hostname']) . ' &nbsp;|&nbsp; ';
    if (!empty($srv['webserver'])) echo htmlspecialchars($srv['webserver']) . ' &nbsp;|&nbsp; ';
    if (!empty($srv['php_fpm']))   echo htmlspecialchars($srv['php_fpm']) . ' &nbsp;|&nbsp; ';
    if (!empty($srv['db']))        echo htmlspecialchars($srv['db']) . ' &nbsp;|&nbsp; ';
    if (isset($srv['load_1']))     echo 'Load: ' . $srv['load_1'] . '/' . $srv['load_5'] . '/' . $srv['load_15'] . ' &nbsp;|&nbsp; ';
    if (isset($srv['disk_used_pct'])) echo 'Disk: ' . da_pct_bar((float)$srv['disk_used_pct']) . ' &nbsp;|&nbsp; ';
    if (isset($srv['mem_used_pct']))  echo 'Memory: ' . da_pct_bar((float)$srv['mem_used_pct']);
    echo '</div>';
}

// ── Action Required section ───────────────────────────────────────────────────
$problem_sites = array_filter($status['sites'] ?? [], function ($s) {
    return ($s['status'] ?? 'ok') !== 'ok';
});

if (!empty($problem_sites)) {
    echo '<p class="da-section-hd">';
    if ($down_cnt > 0) {
        echo '<span style="color:#dc2626;">&#9888;</span> Action Required ('
           . $down_cnt . ' site' . ($down_cnt === 1 ? '' : 's') . ' DOWN'
           . ($warn_cnt > 0 ? ', ' . $warn_cnt . ' WARNING' : '') . ')';
    } else {
        echo '<span style="color:#d97706;">&#9888;</span> Warnings (' . $warn_cnt . ' site' . ($warn_cnt === 1 ? '' : 's') . ')';
    }
    echo '</p>';

    foreach ($problem_sites as $site) {
        $is_down = ($site['status'] ?? 'ok') === 'down';
        $box_class = $is_down ? 'da-action-box' : 'da-warn-box';
        $ttl_class = $is_down ? 'da-action-title' : 'da-warn-title';

        echo '<div class="' . $box_class . '">';
        echo '<div class="' . $ttl_class . '">' . da_status_badge($site['status'] ?? 'unknown')
           . ' &nbsp;' . htmlspecialchars($site['name'] ?? $site['url']) . '</div>';
        echo '<div style="font-size:0.85em;color:#6b7280;margin:2px 0 6px;">'
           . htmlspecialchars($site['url']) . '</div>';

        // Error detail
        if (!empty($site['error_detail'])) {
            echo '<div style="color:#7f1d1d;font-size:0.9em;margin-bottom:8px;">'
               . htmlspecialchars($site['error_detail']) . '</div>';
        }

        // Primary cause
        $cause = $site['primary_cause'] ?? null;
        if ($cause) {
            echo '<div class="da-action-cause"><strong>Root cause:</strong> '
               . htmlspecialchars($cause['title'] ?? '') . '</div>';
            if (!empty($cause['summary'])) {
                echo '<div style="color:#78350f;font-size:0.88em;margin-bottom:8px;">'
                   . htmlspecialchars($cause['summary']) . '</div>';
            }
            if (!empty($cause['actions'])) {
                echo '<div style="font-weight:600;font-size:0.88em;margin-bottom:4px;color:#7f1d1d;">Run on server:</div>';
                foreach ($cause['actions'] as $cmd) {
                    echo '<code class="da-action-cmd">' . htmlspecialchars($cmd) . '</code>';
                }
            }
        }

        // Diagnostic chips
        $diag = $site['diag'] ?? null;
        if ($diag) {
            echo '<div class="da-diag-grid" style="margin-top:8px;">';
            // Processes
            foreach ($diag['processes'] ?? [] as $name => $proc) {
                $cls  = $proc['running'] ? 'da-chip-ok' : 'da-chip-crit';
                $lbl  = ucfirst($name) . ': ' . ($proc['running'] ? 'Running' : 'STOPPED');
                echo '<span class="da-diag-chip ' . $cls . '">' . htmlspecialchars($lbl) . '</span>';
            }
            // Disk
            if (isset($diag['disk']['used_pct'])) {
                $pct = $diag['disk']['used_pct'];
                $cls = $pct >= 95 ? 'da-chip-crit' : ($pct >= 85 ? 'da-chip-warn' : 'da-chip-ok');
                echo '<span class="da-diag-chip ' . $cls . '">Disk: ' . $pct . '% ('
                   . $diag['disk']['free_gb'] . 'GB free)</span>';
            }
            // Memory
            if (isset($diag['memory']['used_pct'])) {
                $pct = $diag['memory']['used_pct'];
                $cls = $pct >= 95 ? 'da-chip-crit' : ($pct >= 85 ? 'da-chip-warn' : 'da-chip-ok');
                echo '<span class="da-diag-chip ' . $cls . '">Memory: ' . $pct . '%</span>';
            }
            // SSL
            if (isset($diag['ssl']['expires_days'])) {
                $days = (int)$diag['ssl']['expires_days'];
                $cls  = $days < 0 ? 'da-chip-crit' : ($days < 21 ? 'da-chip-warn' : 'da-chip-ok');
                $lbl  = $days < 0 ? 'SSL: EXPIRED' : 'SSL: ' . $days . ' days';
                echo '<span class="da-diag-chip ' . $cls . '">' . $lbl . '</span>';
            }
            // Load
            if (isset($diag['load']['avg1'])) {
                $load = $diag['load']['avg1'];
                $cls  = $load >= 10 ? 'da-chip-crit' : ($load >= 4 ? 'da-chip-warn' : 'da-chip-ok');
                echo '<span class="da-diag-chip ' . $cls . '">Load: ' . $load . '</span>';
            }
            echo '</div>';
        }

        // ── Warn-only: show warnings list with explanations + fix commands ────
        if (!$is_down) {
            $site_warnings = $site['warnings'] ?? [];

            if (!empty($site_warnings)) {
                echo '<div style="margin:10px 0 6px;">';
                echo '<div style="font-weight:700;font-size:0.9em;color:#92400e;margin-bottom:6px;">&#9888; Why this site is warning:</div>';
                foreach ($site_warnings as $warn_msg) {
                    $action = da_warn_actions($warn_msg);
                    echo '<div style="background:#fff8ed;border:1px solid #fcd34d;border-radius:4px;padding:10px 14px;margin-bottom:8px;">';
                    // Warning message
                    echo '<div style="font-weight:600;color:#78350f;font-size:0.9em;margin-bottom:4px;">&#8226; '
                       . htmlspecialchars($warn_msg) . '</div>';
                    // Fix title + commands
                    if (!empty($action['title'])) {
                        echo '<div style="font-size:0.82em;color:#92400e;font-weight:600;margin:6px 0 3px;">Fix: '
                           . htmlspecialchars($action['title']) . '</div>';
                    }
                    if (!empty($action['commands'])) {
                        foreach ($action['commands'] as $cmd) {
                            if ($cmd[0] === '#') {
                                echo '<div style="font-size:0.8em;color:#78350f;font-style:italic;padding:1px 0;">'
                                   . htmlspecialchars($cmd) . '</div>';
                            } else {
                                echo '<code class="da-action-cmd" style="font-size:0.8em;padding:4px 10px;margin:2px 0;">'
                                   . htmlspecialchars($cmd) . '</code>';
                            }
                        }
                    }
                    echo '</div>';
                }
                echo '</div>';
            }

            // Server metrics snapshot from ping.php (informational)
            if (!empty($site['ping_data'])) {
                $wpd = $site['ping_data'];
                $wpc = $wpd['checks'] ?? [];
                $w_disk = $wpc['disk']['used_pct']        ?? ($wpd['disk_used_pct'] ?? null);
                $w_mem  = $wpc['memory']['used_pct']      ?? ($wpd['mem_used_pct']  ?? null);
                $w_db   = $wpc['database']['response_ms'] ?? ($wpd['db_response_ms'] ?? null);
                if ($w_disk !== null || $w_mem !== null || $w_db !== null) {
                    echo '<div style="font-size:0.78em;color:#92400e;margin:6px 0 3px;font-weight:600;">Live server metrics:</div>';
                    echo '<div class="da-diag-grid">';
                    if ($w_disk !== null) {
                        $pct = (float)$w_disk;
                        $cls = $pct >= 95 ? 'da-chip-crit' : ($pct >= 85 ? 'da-chip-warn' : 'da-chip-ok');
                        echo '<span class="da-diag-chip ' . $cls . '">Disk: ' . round($pct) . '%</span>';
                    }
                    if ($w_mem !== null) {
                        $pct = (float)$w_mem;
                        $cls = $pct >= 95 ? 'da-chip-crit' : ($pct >= 85 ? 'da-chip-warn' : 'da-chip-ok');
                        echo '<span class="da-diag-chip ' . $cls . '">Memory: ' . round($pct) . '%</span>';
                    }
                    if ($w_db !== null) {
                        $ms  = (int)$w_db;
                        $cls = $ms > 1000 ? 'da-chip-crit' : ($ms > 500 ? 'da-chip-warn' : 'da-chip-ok');
                        echo '<span class="da-diag-chip ' . $cls . '">DB: ' . $ms . 'ms</span>';
                    }
                    echo '</div>';
                }
            }
        }

        echo '</div>';
    }
}

// ── Full site table ───────────────────────────────────────────────────────────
$sites = $status['sites'] ?? [];
if (!empty($sites)) {
    echo '<p class="da-section-hd">All Monitored Sites on This Server</p>';
    echo '<div style="overflow-x:auto;">';
    echo '<table class="da-tbl">';
    echo '<thead><tr>';
    echo '<th>Status</th><th>Site</th><th>HTTP</th><th>Response</th>'
       . '<th>Disk</th><th>Memory</th><th>SSL (days)</th><th>DB (ms)</th><th>Checked</th>';
    echo '</tr></thead><tbody>';

    foreach ($sites as $site) {
        $status_val = $site['status'] ?? 'unknown';
        $pd         = $site['ping_data'] ?? [];
        $diag       = $site['diag'] ?? [];

        // ping.php returns {"checks":{"disk":{"used_pct":N},"memory":{"used_pct":N},"database":{"response_ms":N},...}}
        // Fall back to flat keys (older format) then to diag (DOWN sites only).
        $pc       = $pd['checks'] ?? [];
        $disk_pct = $pc['disk']['used_pct']          ?? ($pd['disk_used_pct'] ?? ($diag['disk']['used_pct'] ?? null));
        $mem_pct  = $pc['memory']['used_pct']        ?? ($pd['mem_used_pct']  ?? ($diag['memory']['used_pct'] ?? null));
        $db_ms    = $pc['database']['response_ms']   ?? ($pd['db_response_ms'] ?? null);
        // SSL: stored in site['ssl_check'] for OK sites; only in diag for DOWN sites.
        $ssl_days = $site['ssl_check']['expires_days'] ?? ($diag['ssl']['expires_days'] ?? null);

        echo '<tr>';
        echo '<td>' . da_status_badge($status_val) . '</td>';
        echo '<td style="max-width:280px;">';
        echo '<a href="' . htmlspecialchars($site['url']) . '" target="_blank" style="word-break:break-all;">'
           . htmlspecialchars($site['name'] ?? $site['url']) . '</a>';
        if (!empty($site['name']) && $site['name'] !== $site['url']) {
            echo '<br><span style="font-size:0.78em;color:#9ca3af;">'
               . htmlspecialchars($site['url']) . '</span>';
        }
        echo '</td>';

        // HTTP code
        $http = (int)($site['http_code'] ?? 0);
        $http_color = ($http >= 200 && $http < 400) ? '#16a34a' : '#dc2626';
        echo '<td style="color:' . $http_color . ';font-weight:600;">'
           . ($http > 0 ? $http : '—') . '</td>';

        // Response time
        $ms = $site['response_ms'] ?? null;
        echo '<td>' . ($ms !== null ? $ms . 'ms' : '—') . '</td>';

        // Disk %
        echo '<td>' . ($disk_pct !== null ? da_pct_bar((float)$disk_pct) : '<span style="color:#9ca3af;">—</span>') . '</td>';

        // Memory %
        echo '<td>' . ($mem_pct !== null ? da_pct_bar((float)$mem_pct) : '<span style="color:#9ca3af;">—</span>') . '</td>';

        // SSL days
        if ($ssl_days !== null) {
            $ssl_days = (int)$ssl_days;
            $ssl_color = $ssl_days < 0 ? '#dc2626' : ($ssl_days < 21 ? '#d97706' : '#16a34a');
            echo '<td style="color:' . $ssl_color . ';font-weight:600;">'
               . ($ssl_days < 0 ? 'EXPIRED' : $ssl_days) . '</td>';
        } else {
            echo '<td><span style="color:#9ca3af;">—</span></td>';
        }

        // DB ms
        echo '<td>' . ($db_ms !== null ? $db_ms . 'ms' : '<span style="color:#9ca3af;">—</span>') . '</td>';

        // Last check
        echo '<td style="font-size:0.82em;color:#6b7280;white-space:nowrap;">'
           . htmlspecialchars($site['last_check'] ?? '—') . '</td>';

        echo '</tr>';

        // Inline error detail row
        if (!empty($site['error_detail'])) {
            echo '<tr><td colspan="9" style="background:#fff5f5;padding:4px 12px 8px 12px;'
               . 'font-size:0.82em;color:#7f1d1d;border-bottom:2px solid #fca5a5;">';
            if (!empty($site['primary_cause']['title'])) {
                echo '<strong>' . htmlspecialchars($site['primary_cause']['title']) . ':</strong> ';
            }
            echo htmlspecialchars($site['error_detail']);
            echo '</td></tr>';
        }
    }

    echo '</tbody></table>';
    echo '</div>';
}

// ── Footer tip ────────────────────────────────────────────────────────────────
echo '<div style="margin-top:20px;font-size:0.82em;color:#9ca3af;">';
echo 'Data source: ' . htmlspecialchars($status_file) . ' — updated every 3 minutes by server-monitor/monitor.php.<br>';
echo 'Only sites on <strong>this server\'s disk</strong> appear here. Sites on other servers are monitored by those servers\' own monitor instances.';
echo '</div>';

echo $OUTPUT->footer();
