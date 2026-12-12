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
 * Endpoint used by the standalone server monitor (server-monitor/monitor.php).
 *
 * ?token=...               returns the monitor settings saved on this site (alert email,
 *                            cooldown, thresholds, Moodle folders), so the server needs no config file.
 * ?action=report&token=...  with a POSTed JSON body saves the monitor's latest report to moodledata,
 *                            for the Health report page.
 *
 * @package    local_downalert
 * @copyright  2026 LMS Labs
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

// phpcs:disable moodle.Commenting.InlineComment.NotCapital
// pipeline-no-login: machine endpoint for the server monitor, protected by the secret health token.
// phpcs:enable moodle.Commenting.InlineComment.NotCapital

define('NO_MOODLE_COOKIES', true);
define('AJAX_SCRIPT', true);

require_once(__DIR__ . '/../../config.php');

use local_downalert\local\status_store;

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-cache, no-store');

$token = optional_param('token', '', PARAM_ALPHANUMEXT);
$action = optional_param('action', 'config', PARAM_ALPHA);
if (!status_store::token_matches($token)) {
    http_response_code(403);
    echo json_encode(['error' => get_string('error_badtoken', 'local_downalert')]);
    die();
}

if ($action === 'report') {
    $body = file_get_contents('php://input', false, null, 0, status_store::MAX_BYTES + 1);
    if (!status_store::save((string) $body)) {
        http_response_code(400);
        echo json_encode(['error' => get_string('error_badreport', 'local_downalert')]);
        die();
    }
    echo json_encode(['saved' => true]);
    die();
}

$config = get_config('local_downalert');
$from = !empty($config->alert_from) ? $config->alert_from : ($CFG->noreplyaddress ?? '');
if ($from === '') {
    $from = 'noreply@' . parse_url($CFG->wwwroot, PHP_URL_HOST);
}
echo json_encode([
    'alert_email' => (string) ($config->alert_email ?? ''),
    'alert_from' => (string) $from,
    'alert_cooldown' => (int) ($config->cooldown_minutes ?? 30) * 60,
    'site_name' => format_string($SITE->fullname, true, ['context' => context_system::instance(), 'escape' => false]),
    'moodle_root' => $CFG->dirroot,
    'dataroot' => $CFG->dataroot,
    'thresholds' => [
        'disk_warn_pct' => (int) ($config->disk_warn_pct ?? 85),
        'mem_warn_pct' => (int) ($config->mem_warn_pct ?? 85),
        'db_warn_ms' => (int) ($config->db_warn_ms ?? 500),
    ],
], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
