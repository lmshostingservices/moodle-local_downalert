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

namespace local_downalert;

use local_downalert\local\report;
use local_downalert\local\status_store;

#[\PHPUnit\Framework\Attributes\CoversClass(diagnostics::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(status_store::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(report::class)]
/**
 * Tests for the health checks, the report store and the report page data.
 *
 * @package    local_downalert
 * @copyright  2026 LMS Labs
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \local_downalert\diagnostics
 * @covers     \local_downalert\local\status_store
 * @covers     \local_downalert\local\report
 */
final class downalert_test extends \advanced_testcase {
    /**
     * Every check returns a status and a message.
     */
    public function test_run_all(): void {
        $this->resetAfterTest();
        $checks = diagnostics::run_all();
        $expected = ['database', 'disk', 'memory', 'sessions', 'cron', 'opcache', 'php', 'errors'];
        $this->assertSame($expected, array_keys($checks));
        $this->assertNotSame('critical', $checks['database']['status']);
        foreach ($checks as $check) {
            $this->assertContains($check['status'], ['ok', 'warning', 'critical', 'unknown']);
            $this->assertNotEmpty($check['message']);
        }
    }

    /**
     * Overall status follows the worst check.
     */
    public function test_overall(): void {
        $this->assertSame('ok', diagnostics::overall(['a' => ['status' => 'ok']]));
        $this->assertSame('degraded', diagnostics::overall(['a' => ['status' => 'ok'], 'b' => ['status' => 'warning']]));
        $this->assertSame('critical', diagnostics::overall(['a' => ['status' => 'warning'], 'b' => ['status' => 'critical']]));
    }

    /**
     * Memory limits from php.ini convert to bytes.
     */
    public function test_parse_memory_limit(): void {
        $this->assertSame(256 * 1024 * 1024, diagnostics::parse_memory_limit('256M'));
        $this->assertSame(2 * 1024 * 1024 * 1024, diagnostics::parse_memory_limit('2G'));
        $this->assertSame(PHP_INT_MAX, diagnostics::parse_memory_limit('-1'));
    }

    /**
     * The token check refuses empty and wrong tokens.
     */
    public function test_token_matches(): void {
        $this->resetAfterTest();
        set_config('health_token', 'abc123', 'local_downalert');
        $this->assertTrue(status_store::token_matches('abc123'));
        $this->assertFalse(status_store::token_matches('abc124'));
        $this->assertFalse(status_store::token_matches(''));
        set_config('health_token', '', 'local_downalert');
        $this->assertFalse(status_store::token_matches(''));
        $this->assertMatchesRegularExpression('/^[0-9a-f]{32}$/', get_config('local_downalert', 'health_token'));
    }

    /**
     * Reports are saved to moodledata, and bad reports are refused.
     */
    public function test_status_store(): void {
        global $CFG;
        $this->resetAfterTest();
        $this->assertNull(status_store::load());
        $this->assertFalse(status_store::save('not json'));
        $this->assertFalse(status_store::save(json_encode(['nosites' => true])));
        $this->assertTrue(status_store::save(json_encode(['generated_ts' => 100, 'sites' => []])));
        $this->assertStringStartsWith($CFG->dataroot, status_store::path());
        $loaded = status_store::load();
        $this->assertSame(100, $loaded['generated_ts']);
        $this->assertArrayHasKey('received_ts', $loaded);
    }

    /**
     * The report page data counts sites and finds fix suggestions.
     */
    public function test_report_export(): void {
        $this->resetAfterTest();
        $this->assertFalse(report::export(null, time())['hasdata']);

        $status = [
            'generated_ts' => 1000,
            'server' => ['hostname' => 'web1', 'load_1' => 0.5, 'disk_used_pct' => 40],
            'sites' => [
                ['url' => 'https://a.example.com', 'name' => 'A', 'status' => 'ok', 'http_code' => 200],
                ['url' => 'https://b.example.com', 'name' => 'B', 'status' => 'warn',
                    'warnings' => ['SSL expires in 9 days', 'Something new']],
                ['url' => 'https://c.example.com', 'status' => 'down',
                    'primary_cause' => ['title' => 'Disk full', 'actions' => ['df -h', '# A note']]],
                ['name' => 'no url, skipped'],
            ],
        ];
        $data = report::export($status, 1300);
        $this->assertTrue($data['hasdata']);
        $this->assertCount(3, $data['sites']);
        $this->assertCount(2, $data['problems']);
        $this->assertSame([3, 1, 1, 1], array_column($data['cards'], 'num'));
        $this->assertFalse($data['stale']);
        $this->assertTrue(report::export($status, 5000)['stale']);

        $warnings = $data['problems'][0]['warnings'];
        $this->assertTrue($warnings[0]['hasfix']);
        $this->assertSame(get_string('fix_ssl', 'local_downalert'), $warnings[0]['fixtitle']);
        $this->assertFalse($warnings[1]['hasfix']);

        $actions = $data['problems'][1]['causeactions'];
        $this->assertFalse($actions[0]['isnote']);
        $this->assertTrue($actions[1]['isnote']);
        $this->assertSame('A note', $actions[1]['text']);
    }

    /**
     * The report page renders with data.
     */
    public function test_report_renders(): void {
        global $OUTPUT;
        $this->resetAfterTest();
        $status = ['generated_ts' => time(), 'sites' => [['url' => 'https://a.example.com', 'status' => 'ok']]];
        $html = $OUTPUT->render_from_template('local_downalert/report', report::export($status, time()));
        $this->assertStringContainsString('https://a.example.com', $html);
    }

    /**
     * The early-warning email lists the problems and the suggested commands.
     */
    public function test_build_email(): void {
        $this->resetAfterTest();
        $alerts = ['disk' => ['status' => 'warning', 'message' => '90% used']];
        $body = task\check_health::build_email('Demo', 'https://example.com', $alerts, $alerts);
        $this->assertStringContainsString('[WARNING] disk: 90% used', $body);
        $this->assertStringContainsString('df -h', $body);
    }

    /**
     * The task emails a warning once, then waits for the cooldown.
     */
    public function test_task_sends_email_once(): void {
        global $DB;
        $this->resetAfterTest();
        set_config('alert_email', 'alerts@example.com', 'local_downalert');
        set_config('disk_warn_pct', 1, 'local_downalert');
        $sink = $this->redirectEmails();
        $task = new task\check_health();

        ob_start();
        $task->execute();
        $task->execute();
        ob_end_clean();

        $messages = $sink->get_messages();
        $sink->close();
        $this->assertCount(1, $messages);
        $this->assertSame('alerts@example.com', $messages[0]->to);
        $this->assertTrue($DB->record_exists('local_downalert_alerts', ['checkname' => 'disk', 'emailsent' => 1]));
    }

    /**
     * Without an alert email the task sends nothing.
     */
    public function test_task_without_email(): void {
        $this->resetAfterTest();
        set_config('disk_warn_pct', 1, 'local_downalert');
        $sink = $this->redirectEmails();
        ob_start();
        (new task\check_health())->execute();
        ob_end_clean();
        $this->assertCount(0, $sink->get_messages());
        $sink->close();
    }
}
