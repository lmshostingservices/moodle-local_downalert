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

namespace local_downalert\local;

/**
 * Keeps the latest server monitor report in moodledata.
 *
 * The server monitor posts its report to monitor.php after every run. The report is
 * kept as one JSON file in $CFG->dataroot/local_downalert, never in the plugin folder.
 *
 * @package    local_downalert
 * @copyright  2026 LMS Labs
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class status_store {
    /** @var int Largest report accepted, in bytes. */
    const MAX_BYTES = 2097152;

    /**
     * Full path of the report file.
     *
     * @return string
     */
    public static function path(): string {
        global $CFG;
        return $CFG->dataroot . '/local_downalert/status.json';
    }

    /**
     * Checks and saves a report sent by the server monitor.
     *
     * @param string $json The report as JSON.
     * @return bool True when the report was valid and saved.
     */
    public static function save(string $json): bool {
        if ($json === '' || strlen($json) > self::MAX_BYTES) {
            return false;
        }
        $data = json_decode($json, true);
        if (!is_array($data) || !isset($data['sites']) || !is_array($data['sites'])) {
            return false;
        }
        $data['received_ts'] = time();
        $dir = make_writable_directory(dirname(self::path()), false);
        if (!$dir) {
            return false;
        }
        $tmp = self::path() . '.tmp';
        if (file_put_contents($tmp, json_encode($data)) === false) {
            return false;
        }
        return rename($tmp, self::path());
    }

    /**
     * Reads the latest report.
     *
     * @return array|null The report, or null when the monitor has not reported yet.
     */
    public static function load(): ?array {
        $path = self::path();
        if (!is_readable($path)) {
            return null;
        }
        $data = json_decode((string) file_get_contents($path), true);
        return is_array($data) ? $data : null;
    }

    /**
     * Checks a token against the site's health token in constant time.
     *
     * @param string $supplied The token sent with the request.
     * @return bool
     */
    public static function token_matches(string $supplied): bool {
        $token = self::token();
        return $supplied !== '' && hash_equals($token, $supplied);
    }

    /**
     * The site's health token. Creates one when none is set, so the endpoints are never open.
     *
     * @return string
     */
    public static function token(): string {
        $token = (string) get_config('local_downalert', 'health_token');
        if ($token === '') {
            $token = bin2hex(random_bytes(16));
            set_config('health_token', $token, 'local_downalert');
        }
        return $token;
    }
}
