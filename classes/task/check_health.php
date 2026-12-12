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

namespace local_downalert\task;

use local_downalert\diagnostics;

/**
 * Early-warning task: runs the health checks every five minutes and emails the alert
 * address when something is at warning or critical level.
 *
 * @package    local_downalert
 * @copyright  2026 LMS Labs
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class check_health extends \core\task\scheduled_task {
    /**
     * Task name shown in Scheduled tasks.
     *
     * @return string
     */
    public function get_name(): string {
        return get_string('task_check_health', 'local_downalert');
    }

    /**
     * Runs the checks and sends one email listing new problems.
     */
    public function execute(): void {
        global $CFG, $SITE;

        $email = (string) get_config('local_downalert', 'alert_email');
        if ($email === '') {
            mtrace(get_string('task_noemail', 'local_downalert'));
            return;
        }
        $cooldown = (int) (get_config('local_downalert', 'cooldown_minutes') ?: 30) * 60;
        $checks = diagnostics::run_all();

        $alerts = [];
        foreach ($checks as $name => $result) {
            if (in_array($result['status'] ?? 'ok', ['warning', 'critical']) && $this->should_send_alert($name, $cooldown)) {
                $alerts[$name] = $result;
            }
        }
        if (!$alerts) {
            return;
        }

        $sitename = format_string($SITE->fullname, true, ['context' => \context_system::instance(), 'escape' => false]);
        $subject = get_string('email_subject', 'local_downalert', $sitename);
        $body = self::build_email($sitename, $CFG->wwwroot, $alerts, $checks);

        if ($this->send_email($email, $subject, $body)) {
            foreach ($alerts as $name => $result) {
                $this->record_alert($name, $result);
            }
            mtrace(get_string('task_sent', 'local_downalert', ['email' => $email, 'count' => count($alerts)]));
        } else {
            mtrace(get_string('task_sendfailed', 'local_downalert', $email));
        }
    }

    /**
     * Is the check outside its cooldown window?
     *
     * @param string $checkname Check name.
     * @param int $cooldown Cooldown in seconds.
     * @return bool
     */
    protected function should_send_alert(string $checkname, int $cooldown): bool {
        global $DB;
        return !$DB->record_exists_select(
            'local_downalert_alerts',
            'checkname = ? AND emailsent = 1 AND timecreated > ?',
            [$checkname, time() - $cooldown]
        );
    }

    /**
     * Records that an alert was emailed.
     *
     * @param string $checkname Check name.
     * @param array $result Check result.
     */
    protected function record_alert(string $checkname, array $result): void {
        global $DB;
        $DB->insert_record('local_downalert_alerts', (object) [
            'checkname' => $checkname,
            'status' => $result['status'],
            'message' => $result['message'] ?? '',
            'emailsent' => 1,
            'timecreated' => time(),
        ]);
    }

    /**
     * Builds the plain-text email.
     *
     * @param string $sitename Site name.
     * @param string $siteurl Site URL.
     * @param array $alerts Checks that need attention.
     * @param array $all All check results.
     * @return string
     */
    public static function build_email(string $sitename, string $siteurl, array $alerts, array $all): string {
        global $CFG;
        $line = str_repeat('=', 60);
        $body = get_string('email_intro', 'local_downalert', ['site' => $sitename, 'url' => $siteurl,
            'time' => userdate(time(), get_string('strftimedatetime', 'langconfig'))]) . "\n\n";
        $body .= get_string('email_issues', 'local_downalert') . "\n{$line}\n";
        foreach ($alerts as $name => $result) {
            $body .= '[' . strtoupper($result['status']) . '] ' . $name . ': ' . ($result['message'] ?? '') . "\n";
            foreach (self::get_actions($name, $result['status'], $CFG->dataroot, $CFG->dirroot) as $action) {
                $body .= "   - {$action}\n";
            }
            $body .= "\n";
        }
        $body .= get_string('email_allchecks', 'local_downalert') . "\n{$line}\n";
        foreach ($all as $name => $result) {
            $body .= '  [' . strtoupper($result['status'] ?? 'ok') . '] ' . $name . ': ' . ($result['message'] ?? '') . "\n";
        }
        $body .= "\n" . get_string('email_footer', 'local_downalert') . "\n";
        return $body;
    }

    /**
     * Suggested server commands for a failing check.
     *
     * @param string $checkname Check name.
     * @param string $status Check status.
     * @param string $dataroot Moodle data folder.
     * @param string $dirroot Moodle code folder.
     * @return string[]
     */
    public static function get_actions(string $checkname, string $status, string $dataroot, string $dirroot): array {
        switch ($checkname) {
            case 'database':
                return $status === 'critical'
                    ? ['sudo systemctl status mysql postgresql', get_string('action_db_credentials', 'local_downalert')]
                    : [get_string('action_db_slow', 'local_downalert')];
            case 'disk':
                return [
                    'df -h',
                    'sudo -u www-data php ' . $dirroot . '/admin/cli/purge_caches.php',
                    'du -sh ' . $dataroot . '/* | sort -rh | head',
                ];
            case 'memory':
                return ['ps aux --sort=-%mem | head -20', 'free -h'];
            case 'cron':
                return ['sudo -u www-data php ' . $dirroot . '/admin/cli/cron.php',
                    get_string('action_cron_tasks', 'local_downalert')];
            case 'opcache':
                return [get_string('action_opcache', 'local_downalert')];
            default:
                return [];
        }
    }

    /**
     * Sends the email through Moodle's mail settings.
     *
     * @param string $to Recipient address.
     * @param string $subject Subject.
     * @param string $body Plain-text body.
     * @return bool
     */
    protected function send_email(string $to, string $subject, string $body): bool {
        $recipient = \core_user::get_noreply_user();
        $recipient->id = -99;
        $recipient->email = $to;
        $recipient->firstname = get_string('pluginname', 'local_downalert');
        $recipient->lastname = '';
        $recipient->mailformat = 0;
        $recipient->emailstop = 0;
        return (bool) email_to_user($recipient, \core_user::get_noreply_user(), $subject, $body);
    }
}
