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

defined('MOODLE_INTERNAL') || die();

/**
 * Scheduled task: register this Moodle site with the AI Grader platform.
 *
 * Reads Site ID and API Key from local_aiconfig (if installed), then POSTs
 * this site's URL, dirroot, dataroot, and ping token to the platform so the
 * server monitor can discover all sites automatically without manual config.
 *
 * Runs once per day. Safe to run on sites without local_aiconfig — it simply
 * skips silently if no credentials are found.
 * @package    local_downalert
 * @copyright  2026 LMS-Labs
 * @license    http://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */
class register_with_platform extends \core\task\scheduled_task {
    const PLATFORM_URL = 'https://lms-labs.com';
    const TIMEOUT_SECS = 10;

    public function get_name(): string {
        return get_string('task_register_platform', 'local_downalert');
    }

    public function execute(): void {
        global $CFG;

        $site_id = get_config('local_aiconfig', 'siteid');
        $api_key = get_config('local_aiconfig', 'apikey');

        if (empty($site_id) || empty($api_key)) {
            mtrace('[local_downalert] local_aiconfig credentials not found — skipping platform registration.');
            mtrace('[local_downalert] Install and configure local_aiconfig with your Site ID and API Key to enable auto-discovery.');
            return;
        }

        $ping_token = get_config('local_downalert', 'health_token') ?: '';
        $site_url   = isset($CFG->wwwroot)  ? $CFG->wwwroot  : '';
        $dirroot    = isset($CFG->dirroot)  ? $CFG->dirroot  : '';
        $dataroot   = isset($CFG->dataroot) ? $CFG->dataroot : '';

        if (empty($site_url)) {
            mtrace('[local_downalert] $CFG->wwwroot is empty — cannot register with platform.');
            return;
        }

        $payload = json_encode([
            'site_id'     => $site_id,
            'api_key'     => $api_key,
            'site_url'    => $site_url,
            'moodle_root' => $dirroot,
            'dataroot'    => $dataroot,
            'ping_token'  => $ping_token,
        ]);

        $endpoint = self::PLATFORM_URL . '/api/downalert/register';

        $ch = curl_init($endpoint);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => $payload,
            CURLOPT_TIMEOUT        => self::TIMEOUT_SECS,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_HTTPHEADER     => [
                'Content-Type: application/json',
                'Content-Length: ' . strlen($payload),
                'User-Agent: local_downalert/1.0.4',
            ],
        ]);

        $body  = curl_exec($ch);
        $code  = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $errno = curl_errno($ch);
        $errmsg = curl_error($ch);
        curl_close($ch);

        if ($errno !== 0) {
            mtrace("[local_downalert] Platform registration failed (curl error {$errno}): {$errmsg}");
            return;
        }

        if ($code === 200) {
            mtrace("[local_downalert] Platform registration successful for {$site_url}");
        } else {
            mtrace("[local_downalert] Platform registration returned HTTP {$code} for {$site_url}: {$body}");
        }
    }
}
