<?php
defined('MOODLE_INTERNAL') || die();

function xmldb_local_downalert_upgrade($oldversion) {
    // v1.0.4: Auto-generate a health token for existing installs that never set one.
    // No Moodle DB schema changes — registrations are stored on the platform side.
    if ($oldversion < 2026052900004) {
        $existing = get_config('local_downalert', 'health_token');
        if (empty($existing)) {
            set_config('health_token', bin2hex(random_bytes(16)), 'local_downalert');
        }
        upgrade_plugin_savepoint(true, 2026052900004, 'local', 'downalert');
    }

    if ($oldversion < 2026053000010) {
        // v1.1.0: Added platform_api_key plugin setting so the server monitor can
        // fetch its config from Moodle's database instead of a local config.php file.
        // Config now survives plugin upgrades — no manual file needed on the server.
        // Added get_config.php web endpoint (token-protected JSON) that monitor.php
        // fetches via --moodle-url / --token CLI arguments.
        // No DB schema changes.
        upgrade_plugin_savepoint(true, 2026053000010, 'local', 'downalert');
    }

    if ($oldversion < 2026053000011) {
        // v1.1.1: get_config.php now auto-reads the API key from local_aiconfig/apikey
        // so admins don't need to enter it twice. The platform_api_key field on the
        // settings page is now an optional override only.
        // No DB schema changes.
        upgrade_plugin_savepoint(true, 2026053000011, 'local', 'downalert');
    }

    if ($oldversion < 2026053000012) {
        // GET-CONFIG-PATH-FIX (v1.1.2): get_config.php had require_once going 4 levels up
        // (../../../../config.php) but server-monitor/ is only 3 levels inside Moodle
        // (local/downalert/server-monitor/), so it overshot the Moodle root and caused a
        // PHP fatal error → HTTP 500 on every call. Fixed path to ../../../config.php.
        // No DB schema changes.
        upgrade_plugin_savepoint(true, 2026053000012, 'local', 'downalert');
    }

    if ($oldversion < 2026053000013) {
        // HTTP-4XX-FIX (v1.1.3): Monitor was treating HTTP 4xx responses (401, 403, 429)
        // as "site is DOWN" and then misdiagnosing "PHP-FPM is Not Running" as root cause.
        // A 4xx response proves the web server IS running. Fixed in monitor.php (server-side
        // script only — no DB schema changes):
        // (1) check_site() marks 4xx as is_soft_fail not a hard failure.
        // (2) Main loop treats is_soft_fail as WARN — no down alert, no down state.
        // (3) diagnose_primary_cause() checks HTTP 4xx BEFORE PHP-FPM running check.
        upgrade_plugin_savepoint(true, 2026053000013, 'local', 'downalert');
    }

    // v1.2.1: SAVEPOINT-BUMP — no-op marker for clean upgrade path. No DB schema changes.
    if ($oldversion < 2026060400021) {
        upgrade_plugin_savepoint(true, 2026060400021, 'local', 'downalert');
    }

    if ($oldversion < 2026072300211) {
        // FIX-API-DOMAIN: Updated all API endpoint URLs from lms-labs.com to lms-labs.com.
        // lms-labs.com has no DNS resolution from Moodle server side; lms-labs.com is the
        // correct working domain. All ajax.php, api_client, unlock_verifier, lib.php calls updated.
        if (function_exists('opcache_invalidate')) {
            $_pluginDir = realpath(__DIR__ . '/..');
            foreach (['version.php', 'db/upgrade.php'] as $_f) {
                $_full = $_pluginDir . '/' . $_f;
                if (file_exists($_full)) {
                    opcache_invalidate($_full, true);
                }
            }
        } elseif (function_exists('opcache_reset')) {
            opcache_reset();
        }
        upgrade_plugin_savepoint(true, 2026072300211, 'local', 'downalert');
    }

    if ($oldversion < 2026072300212) {
        // FIX-API-DOMAIN: Reverted API endpoint to lms-labs.com (correct domain).
        // lms-labs.com was the original single-plugin domain; lms-labs.com is correct.
        if (function_exists('opcache_invalidate')) {
            $_pluginDir = realpath(__DIR__ . '/..');
            foreach (['version.php', 'db/upgrade.php'] as $_f) {
                $_full = $_pluginDir . '/' . $_f;
                if (file_exists($_full)) { opcache_invalidate($_full, true); }
            }
        } elseif (function_exists('opcache_reset')) { opcache_reset(); }
        upgrade_plugin_savepoint(true, 2026072300212, 'local', 'downalert');
    }

    if ($oldversion < 2026072300213) {
        // FIX-DOMAIN: CSS/template references updated from old brand to lms-labs.com.
        if (function_exists('opcache_invalidate')) {
            $_pluginDir = realpath(__DIR__ . '/..');
            foreach (['version.php', 'db/upgrade.php'] as $_f) {
                $_full = $_pluginDir . '/' . $_f;
                if (file_exists($_full)) { opcache_invalidate($_full, true); }
            }
        } elseif (function_exists('opcache_reset')) { opcache_reset(); }
        upgrade_plugin_savepoint(true, 2026072300213, 'local', 'downalert');
    }

    if ($oldversion < 2026072300214) {
        // Domain update: lms-labs.com → lms-labs.com
        if (function_exists('opcache_invalidate')) {
            $_pluginDir = realpath(__DIR__ . '/..');
            foreach (['version.php', 'lib.php', 'db/upgrade.php'] as $_f) {
                $_full = $_pluginDir . '/' . $_f;
                if (file_exists($_full)) { opcache_invalidate($_full, true); }
            }
        } elseif (function_exists('opcache_reset')) { opcache_reset(); }
        upgrade_plugin_savepoint(true, 2026072300214, 'local', 'downalert');
    }

    return true;
}