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

/**
 * Health checks that run inside Moodle (health endpoint and the early-warning task).
 *
 * Each check returns an array with at least 'status' (ok, warning, critical or unknown)
 * and 'message'.
 *
 * @package    local_downalert
 * @copyright  2026 LMS Labs
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class diagnostics {
    /**
     * Runs every check.
     *
     * @return array Check results keyed by check name.
     */
    public static function run_all(): array {
        return [
            'database' => self::check_database(),
            'disk' => self::check_disk(),
            'memory' => self::check_memory(),
            'sessions' => self::check_sessions(),
            'cron' => self::check_cron(),
            'opcache' => self::check_opcache(),
            'php' => self::check_php(),
            'errors' => self::check_recent_errors(),
        ];
    }

    /**
     * Works out the overall status from a set of check results.
     *
     * @param array $checks Results from run_all().
     * @return string ok, degraded or critical.
     */
    public static function overall(array $checks): string {
        $overall = 'ok';
        foreach ($checks as $check) {
            $status = $check['status'] ?? 'ok';
            if ($status === 'critical') {
                return 'critical';
            }
            if ($status === 'warning') {
                $overall = 'degraded';
            }
        }
        return $overall;
    }

    /**
     * Times a trivial database query.
     *
     * @return array
     */
    public static function check_database(): array {
        global $DB;
        try {
            $start = microtime(true);
            $DB->get_field_sql('SELECT 1');
            $ms = (int) round((microtime(true) - $start) * 1000);
            $warnms = (int) (get_config('local_downalert', 'db_warn_ms') ?: 500);
            $status = $ms > ($warnms * 2) ? 'critical' : ($ms > $warnms ? 'warning' : 'ok');
            return [
                'status' => $status,
                'response_ms' => $ms,
                'message' => get_string('check_db_ok', 'local_downalert', $ms),
            ];
        } catch (\Throwable $e) {
            return [
                'status' => 'critical',
                'response_ms' => -1,
                'message' => get_string('check_db_failed', 'local_downalert', $e->getMessage()),
            ];
        }
    }

    /**
     * Checks free space on the disk that holds moodledata.
     *
     * @return array
     */
    public static function check_disk(): array {
        global $CFG;
        $path = !empty($CFG->dataroot) ? $CFG->dataroot : sys_get_temp_dir();
        $free = @disk_free_space($path);
        $total = @disk_total_space($path);
        if (empty($total) || $free === false) {
            return [
                'status' => 'unknown',
                'used_pct' => 0,
                'free_gb' => 0,
                'message' => get_string('check_disk_unknown', 'local_downalert'),
            ];
        }
        $usedpct = round(($total - $free) / $total * 100, 1);
        $freegb = round($free / 1024 / 1024 / 1024, 1);
        $warn = (int) (get_config('local_downalert', 'disk_warn_pct') ?: 85);
        $status = $usedpct >= 95 ? 'critical' : ($usedpct >= $warn ? 'warning' : 'ok');
        return [
            'status' => $status,
            'used_pct' => $usedpct,
            'free_gb' => $freegb,
            'message' => get_string('check_disk_ok', 'local_downalert', ['pct' => $usedpct, 'free' => $freegb]),
        ];
    }

    /**
     * Reads server memory use from /proc/meminfo (Linux only).
     *
     * @return array
     */
    public static function check_memory(): array {
        $usedpct = 0;
        if (is_readable('/proc/meminfo')) {
            $mem = [];
            foreach ((array) file('/proc/meminfo') as $line) {
                if (preg_match('/^(\w+):\s+(\d+)/', $line, $m)) {
                    $mem[$m[1]] = (int) $m[2];
                }
            }
            $total = $mem['MemTotal'] ?? 0;
            $available = $mem['MemAvailable'] ?? ($mem['MemFree'] ?? 0);
            if ($total > 0) {
                $usedpct = round(($total - $available) / $total * 100, 1);
            }
        }
        $warn = (int) (get_config('local_downalert', 'mem_warn_pct') ?: 85);
        $status = $usedpct >= 95 ? 'critical' : ($usedpct >= $warn ? 'warning' : 'ok');
        return [
            'status' => $status,
            'used_pct' => $usedpct,
            'message' => get_string('check_memory_ok', 'local_downalert', $usedpct),
        ];
    }

    /**
     * Reports the session handler and, for file sessions, how many session files exist.
     *
     * @return array
     */
    public static function check_sessions(): array {
        global $CFG;
        $handler = isset($CFG->session_handler_class) ? (string) $CFG->session_handler_class : '';
        foreach (['redis', 'database', 'memcached'] as $type) {
            if (stripos($handler, $type) !== false) {
                return [
                    'status' => 'ok',
                    'type' => $type,
                    'message' => get_string('check_sessions_type', 'local_downalert', $type),
                ];
            }
        }
        $count = 0;
        $dir = $CFG->dataroot . '/sessions';
        if (is_dir($dir)) {
            $count = count(glob($dir . '/sess_*') ?: []);
        }
        return [
            'status' => $count > 5000 ? 'warning' : 'ok',
            'type' => 'file',
            'session_count' => $count,
            'message' => get_string('check_sessions_file', 'local_downalert', $count),
        ];
    }

    /**
     * Checks when cron last ran.
     *
     * @return array
     */
    public static function check_cron(): array {
        global $DB;
        $lastrun = (int) get_config('tool_task', 'lastcronstart');
        if (!$lastrun) {
            try {
                $lastrun = (int) $DB->get_field_sql('SELECT MAX(timestart) FROM {task_log}');
            } catch (\Throwable $e) {
                $lastrun = 0;
            }
        }
        if (!$lastrun) {
            return [
                'status' => 'unknown',
                'last_run_minutes_ago' => -1,
                'message' => get_string('check_cron_never', 'local_downalert'),
            ];
        }
        $minsago = (int) round((time() - $lastrun) / 60);
        $status = $minsago > 60 ? 'critical' : ($minsago > 15 ? 'warning' : 'ok');
        return [
            'status' => $status,
            'last_run_minutes_ago' => $minsago,
            'message' => get_string('check_cron_ok', 'local_downalert', $minsago),
        ];
    }

    /**
     * Checks that OPcache is on and working well.
     *
     * @return array
     */
    public static function check_opcache(): array {
        $status = function_exists('opcache_get_status') ? @opcache_get_status(false) : false;
        if (!$status || empty($status['opcache_enabled'])) {
            return [
                'status' => 'warning',
                'enabled' => false,
                'hit_rate' => 0,
                'message' => get_string('check_opcache_off', 'local_downalert'),
            ];
        }
        $stats = $status['opcache_statistics'] ?? [];
        $hits = (int) ($stats['hits'] ?? 0);
        $total = $hits + (int) ($stats['misses'] ?? 0);
        $hitrate = $total > 0 ? round($hits / $total * 100, 1) : 100;
        if ($total < 500) {
            // A fresh cache always has a low hit rate, so don't warn yet.
            return [
                'status' => 'ok',
                'enabled' => true,
                'hit_rate' => $hitrate,
                'message' => get_string('check_opcache_warming', 'local_downalert', $hitrate),
            ];
        }
        return [
            'status' => $hitrate < 80 ? 'warning' : 'ok',
            'enabled' => true,
            'hit_rate' => $hitrate,
            'message' => get_string('check_opcache_ok', 'local_downalert', $hitrate),
        ];
    }

    /**
     * Reports PHP version and memory use of this request.
     *
     * @return array
     */
    public static function check_php(): array {
        $limit = (string) ini_get('memory_limit');
        $limitbytes = self::parse_memory_limit($limit);
        $pct = $limitbytes > 0 ? round(memory_get_usage(true) / $limitbytes * 100, 1) : 0;
        return [
            'status' => $pct > 80 ? 'warning' : 'ok',
            'version' => PHP_VERSION,
            'memory_limit' => $limit,
            'memory_used_pct' => $pct,
            'max_execution' => (int) ini_get('max_execution_time'),
            'message' => get_string(
                'check_php_ok',
                'local_downalert',
                ['version' => PHP_VERSION, 'pct' => $pct, 'limit' => $limit]
            ),
        ];
    }

    /**
     * Counts the last lines of the PHP error log, when PHP can read it.
     *
     * @return array
     */
    public static function check_recent_errors(): array {
        $errorlog = (string) ini_get('error_log');
        if ($errorlog === '' || !is_readable($errorlog) || !is_file($errorlog)) {
            // The web server user usually can't read the system log. That is normal.
            return [
                'status' => 'ok',
                'count' => 0,
                'message' => get_string('check_errors_noaccess', 'local_downalert'),
            ];
        }
        $count = 0;
        $handle = @fopen($errorlog, 'r');
        if ($handle) {
            $size = (int) (fstat($handle)['size'] ?? 0);
            $chunk = min($size, 32768);
            if ($chunk > 0) {
                fseek($handle, -$chunk, SEEK_END);
                $lines = array_filter(array_map('trim', explode("\n", (string) fread($handle, $chunk))));
                $count = min(5, count($lines));
            }
            fclose($handle);
        }
        return [
            'status' => 'ok',
            'count' => $count,
            'message' => get_string('check_errors_count', 'local_downalert', $count),
        ];
    }

    /**
     * Converts a php.ini size such as 256M into bytes.
     *
     * @param string $limit The ini value.
     * @return int Bytes, or PHP_INT_MAX for no limit.
     */
    public static function parse_memory_limit(string $limit): int {
        $limit = strtolower(trim($limit));
        if ($limit === '-1') {
            return PHP_INT_MAX;
        }
        $value = (int) $limit;
        switch (substr($limit, -1)) {
            case 'g':
                return $value * 1024 * 1024 * 1024;
            case 'm':
                return $value * 1024 * 1024;
            case 'k':
                return $value * 1024;
            default:
                return $value;
        }
    }
}
