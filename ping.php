<?php
/**
 * Lightweight health endpoint for Site Down Alert.
 * Called by the standalone server monitor and UptimeRobot.
 * Uses minimal Moodle bootstrap so it responds even under heavy load.
 *
 * Usage: https://yourmoodle.com/local/downalert/ping.php?token=YOUR_TOKEN
 * Returns JSON: {"status":"ok|degraded|critical", "checks":{...}}
 */

define('NO_MOODLE_COOKIES', true);

$start = microtime(true);

require_once(__DIR__ . '/../../config.php');

// Token check (optional but recommended).
$token = get_config('local_downalert', 'health_token');
if (!empty($token)) {
    $supplied = optional_param('token', '', PARAM_ALPHANUMEXT);
    if ($supplied !== $token) {
        http_response_code(401);
        header('Content-Type: application/json');
        echo json_encode(['error' => 'Unauthorised — supply ?token=YOUR_TOKEN']);
        exit;
    }
}

require_once(__DIR__ . '/classes/diagnostics.php');

$checks  = \local_downalert\diagnostics::run_all();
$overall = 'ok';
foreach ($checks as $c) {
    if (($c['status'] ?? 'ok') === 'critical') { $overall = 'critical'; break; }
    if (($c['status'] ?? 'ok') === 'warning')  { $overall = 'degraded'; }
}

$response_ms = round((microtime(true) - $start) * 1000);

header('Content-Type: application/json');
header('Cache-Control: no-cache, no-store');
header('X-Downalert-Version: 1.0.3');

http_response_code($overall === 'critical' ? 503 : 200);

echo json_encode([
    'status'      => $overall,
    'response_ms' => $response_ms,
    'timestamp'   => time(),
    'site'        => [
        'url'     => $CFG->wwwroot,
        'name'    => isset($SITE->fullname) ? $SITE->fullname : '',
        'version' => isset($CFG->version)   ? $CFG->version   : '',
    ],
    'checks'      => $checks,
    'php'         => [
        'version'      => PHP_VERSION,
        'memory_limit' => ini_get('memory_limit'),
        'max_exec'     => ini_get('max_execution_time'),
    ],
], JSON_PRETTY_PRINT);
exit;
