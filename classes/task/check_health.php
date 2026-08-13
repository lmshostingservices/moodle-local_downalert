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

namespace local_downalert\task;

defined('MOODLE_INTERNAL') || die();

class check_health extends \core\task\scheduled_task {
    public function get_name(): string {
        return get_string('task_check_health', 'local_downalert');
    }

    public function execute(): void {
        global $CFG, $SITE;

        $email    = get_config('local_downalert', 'alert_email');
        if (empty($email)) {
            mtrace('[local_downalert] No alert email configured — skipping. Set one at Site Admin → Plugins → Local plugins → Site Down Alert.');
            return;
        }
        $from_addr = get_config('local_downalert', 'alert_from') ?: 'noreply@' . parse_url($CFG->wwwroot, PHP_URL_HOST);
        $cooldown = (int)(get_config('local_downalert', 'cooldown_minutes') ?: 30) * 60;
        $sitename = !empty($SITE->fullname) ? $SITE->fullname : $CFG->wwwroot;
        $siteurl  = $CFG->wwwroot;

        $checks = \local_downalert\diagnostics::run_all();

        $alerts = [];
        foreach ($checks as $checkname => $result) {
            if (in_array($result['status'] ?? 'ok', ['warning', 'critical'])) {
                if ($this->should_send_alert($checkname, $cooldown)) {
                    $alerts[$checkname] = $result;
                    $this->record_alert($checkname, $result);
                }
            }
        }

        if (empty($alerts)) {
            return;
        }

        $subject = '⚠️ ' . $sitename . ' — Health Warning';
        $body    = $this->build_email($sitename, $siteurl, $alerts, $checks);

        $this->send_email($email, $from_addr, $subject, $body);
        mtrace('[local_downalert] Sent health warning to ' . $email . ' (' . count($alerts) . ' issues)');
    }

    private function should_send_alert(string $checkname, int $cooldown): bool {
        global $DB;
        $since = time() - $cooldown;
        try {
            return !$DB->record_exists_select(
                'local_downalert_alerts',
                'checkname = ? AND emailsent = 1 AND timecreated > ?',
                [$checkname, $since]
            );
        } catch (\Exception $e) {
            return true;
        }
    }

    private function record_alert(string $checkname, array $result): void {
        global $DB;
        try {
            $DB->insert_record('local_downalert_alerts', (object)[
                'checkname'   => $checkname,
                'status'      => $result['status'],
                'message'     => $result['message'] ?? '',
                'emailsent'   => 1,
                'timecreated' => time(),
            ]);
        } catch (\Exception $e) {}
    }

    private function build_email(string $sitename, string $siteurl, array $alerts, array $all): string {
        $ts   = date('D, d M Y H:i:s T');
        $line = str_repeat('═', 60);
        $thin = str_repeat('─', 60);

        $body  = "⚠️  SITE HEALTH WARNING — {$sitename}\n{$line}\n\n";
        $body .= "Site:    {$siteurl}\n";
        $body .= "Time:    {$ts}\n\n";

        $body .= "ISSUES DETECTED:\n{$line}\n";
        foreach ($alerts as $checkname => $result) {
            $icon   = $result['status'] === 'critical' ? '🔴' : '⚠️';
            $body .= "{$icon} " . strtoupper($checkname) . ": " . ($result['message'] ?? '') . "\n";
            $actions = $this->get_actions($checkname, $result);
            if ($actions) {
                foreach ($actions as $action) {
                    $body .= "   → {$action}\n";
                }
            }
            $body .= "\n";
        }

        $body .= "ALL CHECKS:\n{$thin}\n";
        foreach ($all as $checkname => $result) {
            $st = isset($result['status']) ? $result['status'] : 'ok';
            switch ($st) {
                case 'ok':       $icon = '✓'; break;
                case 'warning':  $icon = '⚠'; break;
                case 'critical': $icon = '✗'; break;
                default:         $icon = '?'; break;
            }
            $body .= "  {$icon} " . str_pad(ucfirst($checkname), 12) . ": " . (isset($result['message']) ? $result['message'] : '') . "\n";
        }

        $body .= "\n{$thin}\n";
        $body .= "Sent by Site Down Alert — Moodle plugin local_downalert v1.0.3\n";
        $body .= "Install the server monitor for downtime diagnosis: local_downalert/server-monitor/monitor.php\n";

        return $body;
    }

    // switch instead of match — match requires PHP 8.0; this runs on PHP 7.4+.
    private function get_actions($checkname, array $result): array {
        $status  = isset($result['status']) ? $result['status'] : 'ok';
        $dataroot = isset($GLOBALS['CFG']->dataroot) ? $GLOBALS['CFG']->dataroot : '/var/moodledata';
        $dirroot  = isset($GLOBALS['CFG']->dirroot)  ? $GLOBALS['CFG']->dirroot  : '/var/www/moodle';
        switch ($checkname) {
            case 'database':
                return $status === 'critical'
                    ? ['Check MySQL is running: sudo systemctl status mysql', 'Restart MySQL: sudo systemctl restart mysql', 'Check Moodle config.php DB credentials']
                    : ['DB is slow — consider adding/tuning DB indexes', 'Enable query caching if not already active'];
            case 'disk':
                return [
                    'Check disk: df -h',
                    'Clear Moodle temp: sudo rm -rf ' . $dataroot . '/temp/*',
                    'Clear Moodle cache: sudo php ' . $dirroot . '/admin/cli/purge_caches.php',
                ];
            case 'memory':
                return [
                    'Check what is using memory: sudo ps aux --sort=-%mem | head -20',
                    'Restart PHP-FPM if workers are leaking: sudo systemctl restart php-fpm',
                    'Consider adding a swap file if server has no swap',
                ];
            case 'cron':
                return [
                    'Run cron manually: sudo php ' . $dirroot . '/admin/cli/cron.php',
                    'Check for stuck tasks in Site Admin → Server → Scheduled tasks',
                    'Check cron is configured: crontab -l | grep cron.php',
                ];
            case 'opcache':
                return [
                    'Enable OPcache in php.ini: opcache.enable=1',
                    'Set memory: opcache.memory_consumption=256',
                    'Restart PHP-FPM after change: sudo systemctl restart php-fpm',
                ];
            default:
                return [];
        }
    }

    private function send_email(string $to, string $from, string $subject, string $body): void {
        $headers = "From: Site Down Alert <{$from}>\r\n"
                 . "Reply-To: {$from}\r\n"
                 . "Content-Type: text/plain; charset=UTF-8\r\n"
                 . "X-Mailer: local_downalert/1.0.3\r\n";
        @mail($to, $subject, $body, $headers);
    }
}
