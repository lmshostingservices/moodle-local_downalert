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
 * Health endpoint for Site Down Alert.
 *
 * The server monitor and outside uptime services call this page. It answers with a
 * small JSON health summary. It needs the site's health token, so nobody else can
 * read it: https://example.com/local/downalert/ping.php?token=YOUR_TOKEN
 *
 * @package    local_downalert
 * @copyright  2026 LMS Labs
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

// phpcs:disable moodle.Commenting.InlineComment.NotCapital
// pipeline-no-login: machine endpoint for uptime monitors, protected by the secret health token.
// phpcs:enable moodle.Commenting.InlineComment.NotCapital

define('NO_MOODLE_COOKIES', true);

require_once(__DIR__ . '/../../config.php');

$start = microtime(true);

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-cache, no-store');

$token = optional_param('token', '', PARAM_ALPHANUMEXT);
if (!\local_downalert\local\status_store::token_matches($token)) {
    http_response_code(401);
    echo json_encode(['error' => get_string('error_badtoken', 'local_downalert')]);
    die();
}

$checks = \local_downalert\diagnostics::run_all();
$overall = \local_downalert\diagnostics::overall($checks);

http_response_code($overall === 'critical' ? 503 : 200);

echo json_encode([
    'status' => $overall,
    'response_ms' => (int) round((microtime(true) - $start) * 1000),
    'timestamp' => time(),
    'site' => [
        'url' => $CFG->wwwroot,
        'name' => format_string($SITE->fullname, true, ['context' => context_system::instance(), 'escape' => false]),
        'version' => $CFG->version,
    ],
    'checks' => $checks,
    'php' => [
        'version' => PHP_VERSION,
        'memory_limit' => ini_get('memory_limit'),
        'max_exec' => ini_get('max_execution_time'),
    ],
], JSON_PRETTY_PRINT);
