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
 * local_downalert file.
 *
 * @package    local_downalert
 * @copyright  2026 LMS-Labs
 * @license    http://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

namespace local_downalert;

defined('MOODLE_INTERNAL') || die();

class diagnostics {
    public static function run_all(): array {
        return [
            'database'   => self::check_database(),
            'disk'       => self::check_disk(),
            'memory'     => self::check_memory(),
            'sessions'   => self::check_sessions(),
            'cron'       => self::check_cron(),
            'opcache'    => self::check_opcache(),
            'php'        => self::check_php(),
            'errors'     => self::check_recent_errors(),
        ];
    }

    public static function check_database(): array {
        global $DB;
        try {
            $start   = microtime(true);
            $DB->get_field_sql('SELECT 1');
            $ms      = round((microtime(true) - $start) * 1000);
            // Use the admin-configured threshold; default 500ms warning, 1000ms critical.
            $warn_ms = (int)(get_config('local_downalert', 'db_warn_ms') ?: 500);
            $status  = $ms > ($warn_ms * 2) ? 'critical' : ($ms > $warn_ms ? 'warning' : 'ok');
            return ['status' => $status, 'response_ms' => $ms, 'message' => "DB responded in {$ms}ms"];
        } catch (\Exception $e) {
            return ['status' => 'critical', 'response_ms' => -1, 'message' => 'DB connection failed: ' . $e->getMessage()];
        }
    }

    public static function check_disk(): array {
        global $CFG;
        $path = !empty($CFG->dataroot) ? $CFG->dataroot : sys_get_temp_dir();
        $free  = disk_free_space($path);
        $total = disk_total_space($path);
        if ($total <= 0) {
            return ['status' => 'unknown', 'used_pct' => 0, 'free_gb' => 0, 'message' => 'Cannot determine disk usage'];
        }
        $usedpct = round(($total - $free) / $total * 100, 1);
        $freegb  = round($free / 1024 / 1024 / 1024, 1);
        $warn    = (int)(get_config('local_downalert', 'disk_warn_pct') ?: 85);
        $status  = $usedpct >= 95 ? 'critical' : ($usedpct >= $warn ? 'warning' : 'ok');
        return ['status' => $status, 'used_pct' => $usedpct, 'free_gb' => $freegb, 'message' => "{$usedpct}% used, {$freegb}GB free"];
    }

    public static function check_memory(): array {
        $used_pct = 0;
        if (is_readable('/proc/meminfo')) {
            $lines = file('/proc/meminfo');
            $mem = [];
            foreach ($lines as $line) {
                if (preg_match('/^(\w+):\s+(\d+)/', $line, $m)) {
                    $mem[$m[1]] = (int)$m[2];
                }
            }
            $total     = $mem['MemTotal'] ?? 0;
            $available = $mem['MemAvailable'] ?? ($mem['MemFree'] ?? 0);
            if ($total > 0) {
                $used_pct = round(($total - $available) / $total * 100, 1);
            }
        }
        $warn   = (int)(get_config('local_downalert', 'mem_warn_pct') ?: 85);
        $status = $used_pct >= 95 ? 'critical' : ($used_pct >= $warn ? 'warning' : 'ok');
        return ['status' => $status, 'used_pct' => $used_pct, 'message' => "{$used_pct}% memory used"];
    }

    public static function check_sessions(): array {
        global $CFG;
        // Use isset() guard — $CFG->session_handler_class may not be set on file-session installs.
        $handler_class = isset($CFG->session_handler_class) ? $CFG->session_handler_class : '';
        if (strpos($handler_class, 'redis') !== false) {
            return ['status' => 'ok', 'type' => 'redis', 'message' => 'Session type: redis (good)'];
        }
        if (strpos($handler_class, 'database') !== false) {
            return ['status' => 'ok', 'type' => 'database', 'message' => 'Session type: database (good)'];
        }
        $session_path = session_save_path() ?: sys_get_temp_dir();
        $count = 0;
        if (is_dir($session_path)) {
            $count = count(glob($session_path . '/sess_*') ?: []);
        }
        $status = $count > 5000 ? 'warning' : 'ok';
        return ['status' => $status, 'type' => 'file', 'session_count' => $count, 'message' => "File sessions: {$count} active"];
    }

    public static function check_cron(): array {
        // CRON-FIX (v1.1.7): Try multiple sources independently so one failure
        // doesn't mask a good result from the others. get_manager() called inside
        // a minimal NO_MOODLE_COOKIES bootstrap can throw; isolate each attempt.
        $lastrun = null;

        // Source 1: core/lastcronstart — simplest, works on all Moodle 4/5.
        try {
            $val = get_config('core', 'lastcronstart');
            if ($val && (int)$val > 0) {
                $lastrun = (int)$val;
            }
        } catch (\Throwable $e) { /* ignore */ }

        // Source 2: task_log table — more granular, exists in Moodle 3.7+.
        if (!$lastrun) {
            try {
                global $DB;
                $val = $DB->get_field_sql("SELECT MAX(timestarted) FROM {task_log} WHERE result = 0");
                if ($val && (int)$val > 0) {
                    $lastrun = (int)$val;
                }
            } catch (\Throwable $e) { /* ignore — table may not exist or query may fail */ }
        }

        if (!$lastrun) {
            return ['status' => 'unknown', 'last_run_minutes_ago' => -1,
                'message' => 'No cron run recorded yet — run Moodle cron at least once'];
        }

        $minsago = round((time() - $lastrun) / 60);
        $status  = $minsago > 60 ? 'critical' : ($minsago > 15 ? 'warning' : 'ok');
        return ['status' => $status, 'last_run_minutes_ago' => $minsago,
            'message' => "Cron last ran {$minsago} minutes ago"];
    }

    public static function check_opcache(): array {
        if (!function_exists('opcache_get_status')) {
            return ['status' => 'warning', 'enabled' => false, 'hit_rate' => 0,
                'message' => 'OPcache not available — significant performance impact'];
        }
        $status = @opcache_get_status(false);
        if (!$status || empty($status['opcache_enabled'])) {
            return ['status' => 'warning', 'enabled' => false, 'hit_rate' => 0,
                'message' => 'OPcache disabled — significant performance impact'];
        }
        $stats    = isset($status['opcache_statistics']) ? $status['opcache_statistics'] : [];
        $hits     = isset($stats['hits'])   ? $stats['hits']   : 0;
        $misses   = isset($stats['misses']) ? $stats['misses'] : 0;
        $total    = $hits + $misses;
        // OPCACHE-FIX (v1.1.7): Don't warn if the cache is still warming up (< 500
        // total requests). A fresh Moodle install or server restart will always show
        // a low hit rate until OPcache has had time to compile and cache PHP files.
        $hit_rate = $total > 0 ? round($hits / $total * 100, 1) : 100;
        if ($total < 500) {
            return ['status' => 'ok', 'enabled' => true, 'hit_rate' => $hit_rate,
                'message' => "OPcache warming up ({$total} requests so far), hit rate {$hit_rate}%"];
        }
        $s = $hit_rate < 80 ? 'warning' : 'ok';
        return ['status' => $s, 'enabled' => true, 'hit_rate' => $hit_rate,
            'message' => "OPcache enabled, hit rate {$hit_rate}%"];
    }

    public static function check_php(): array {
        $limit   = ini_get('memory_limit');
        $maxexec = (int)ini_get('max_execution_time');
        $current = memory_get_usage(true);
        $limitb  = self::parse_memory_limit($limit);
        $pct     = $limitb > 0 ? round($current / $limitb * 100, 1) : 0;
        return [
            'status'          => $pct > 80 ? 'warning' : 'ok',
            'version'         => PHP_VERSION,
            'memory_limit'    => $limit,
            'memory_used_pct' => $pct,
            'max_execution'   => $maxexec,
            'message'         => "PHP " . PHP_VERSION . ", memory {$pct}% of {$limit}",
        ];
    }

    public static function check_recent_errors(): array {
        $errorlog = ini_get('error_log');
        if (!$errorlog || !is_readable($errorlog)) {
            // ERROR-LOG-FIX (v1.1.7): Return 'ok' not 'unknown'. www-data cannot read
            // the system PHP error log on most servers — this is normal and expected.
            // Returning 'unknown' was causing admin confusion without indicating a real issue.
            return ['status' => 'ok', 'count' => 0, 'recent' => [],
                'message' => 'PHP error log not accessible (normal on most servers)'];
        }
        $cutoff = time() - 3600;
        $lines  = [];
        $handle = @fopen($errorlog, 'r');
        if ($handle) {
            fseek($handle, 0, SEEK_END);
            $pos  = ftell($handle);
            $chunk = min($pos, 32768);
            fseek($handle, -$chunk, SEEK_END);
            $content = fread($handle, $chunk);
            fclose($handle);
            $all = array_reverse(explode("\n", $content));
            foreach ($all as $line) {
                if (strlen(trim($line)) > 0) {
                    $lines[] = trim($line);
                    if (count($lines) >= 5) break;
                }
            }
        }
        return ['status' => 'ok', 'count' => count($lines), 'recent' => $lines, 'message' => count($lines) . ' recent log entries'];
    }

    // No PHP 8.0 type hints here — runs on PHP 7.4+ (Moodle 4.1 minimum).
    private static function parse_memory_limit($limit) {
        $limit = strtolower(trim((string)$limit));
        if ($limit === '-1') {
            return PHP_INT_MAX;
        }
        $unit = substr($limit, -1);
        $val  = (int)$limit;
        // switch instead of match — match requires PHP 8.0.
        switch ($unit) {
            case 'g': return $val * 1024 * 1024 * 1024;
            case 'm': return $val * 1024 * 1024;
            case 'k': return $val * 1024;
            default:  return $val;
        }
    }
}
