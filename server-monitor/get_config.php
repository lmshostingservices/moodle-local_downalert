<?php
/**
 * Site Down Alert — Remote Config Endpoint v1.1.0
 * ================================================
 * Returns all server-monitor settings as JSON so that monitor.php can fetch
 * its config from Moodle's database instead of reading a local config.php.
 *
 * This endpoint is intentionally placed inside server-monitor/ so that
 * monitor.php can derive its URL from the Moodle URL it is given.
 *
 * Authentication: GET ?token=<health_token>
 * The token must match get_config('local_downalert', 'health_token').
 *
 * Usage (called internally by monitor.php — not for humans):
 *   https://moodle.example.com/local/downalert/server-monitor/get_config.php?token=xxx
 */

// This file is called as a web request — must NOT be CLI.
if (php_sapi_name() === 'cli') {
    exit('Web only');
}

define('NO_MOODLE_COOKIES', true);
define('AJAX_SCRIPT', true);

// Moodle root is 3 levels up from server-monitor/:
//   server-monitor/ → downalert/ → local/ → <moodle_root>/
require_once(__DIR__ . '/../../../config.php');

header('Content-Type: application/json; charset=utf-8');

// ── Token auth ────────────────────────────────────────────────────────────────
$token = required_param('token', PARAM_ALPHANUMEXT);
$stored_token = get_config('local_downalert', 'health_token');

if (empty($stored_token) || !hash_equals($stored_token, $token)) {
    http_response_code(403);
    echo json_encode(['error' => 'Invalid token']);
    exit;
}

// ── Build config from Moodle plugin settings ──────────────────────────────────
// API key: prefer any value set explicitly on this plugin's settings page,
// but fall back automatically to local_aiconfig (the central AI Grader key store)
// so admins don't need to enter the key twice.
$api_key = (string) (get_config('local_downalert', 'platform_api_key') ?? '');
if (empty($api_key)) {
    $api_key = (string) (get_config('local_aiconfig', 'apikey') ?? '');
}

$cfg = [
    'alert_email'      => (string) (get_config('local_downalert', 'alert_email')      ?? ''),
    'alert_from'       => (string) (get_config('local_downalert', 'alert_from')       ?? ''),
    'alert_cooldown'   => (int)    (get_config('local_downalert', 'cooldown_minutes') ?? 30) * 60,
    'platform_api_key' => $api_key,
    // health_token is returned so monitor.php can pass it as the ping_token
    // when checking ping.php on auto-discovered sites (the same token that
    // authenticated this config request also authenticates ping.php).
    'health_token'     => $stored_token,
    'thresholds'       => [
        'disk_warn_pct' => (int) (get_config('local_downalert', 'disk_warn_pct') ?? 85),
        'mem_warn_pct'  => (int) (get_config('local_downalert', 'mem_warn_pct')  ?? 85),
        'db_warn_ms'    => (int) (get_config('local_downalert', 'db_warn_ms')    ?? 500),
    ],
];

echo json_encode($cfg, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
