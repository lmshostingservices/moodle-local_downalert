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
 * Upgrade steps for Site Down Alert.
 *
 * @package    local_downalert
 * @copyright  2026 LMS Labs
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

/**
 * Runs the upgrade steps.
 *
 * @param int $oldversion The version being upgraded from.
 * @return bool
 */
function xmldb_local_downalert_upgrade($oldversion) {
    global $CFG;

    if ($oldversion < 2026121200) {
        // 1.3.0 removed the lms-labs.com auto-discovery: forget its API key setting.
        unset_config('platform_api_key', 'local_downalert');

        // Older releases saved a placeholder From address. Empty means the site's no-reply address.
        if (get_config('local_downalert', 'alert_from') === 'noreply@moodle.example.com') {
            set_config('alert_from', '', 'local_downalert');
        }

        // Every site needs a token now, because the health and monitor endpoints refuse requests without one.
        if (empty(get_config('local_downalert', 'health_token'))) {
            set_config('health_token', bin2hex(random_bytes(16)), 'local_downalert');
        }

        // The monitor used to write status.json inside the plugin folder. Copy the last one to moodledata.
        $old = $CFG->dirroot . '/local/downalert/server-monitor/status.json';
        if (is_readable($old)) {
            $json = file_get_contents($old);
            if ($json !== false && is_array(json_decode($json, true))) {
                \local_downalert\local\status_store::save($json);
            }
        }

        upgrade_plugin_savepoint(true, 2026121200, 'local', 'downalert');
    }

    return true;
}
