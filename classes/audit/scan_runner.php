<?php
// This file is part of Moodle - https://moodle.org/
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
// along with Moodle.  If not, see <https://www.gnu.org/licenses/>.

declare(strict_types=1);

namespace tool_siteguardian\audit;

/**
 * Runs scans and stores their results.
 *
 * @package    tool_siteguardian
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class scan_runner {
    /** @var string[] Class of each scan */
    private const SCANS = [
        'storage' => storage_scanner::class,
        'lifecycle' => lifecycle_scanner::class,
        'upgrade' => plugin_scanner::class,
        'database' => db_health::class,
        'security' => security_scanner::class,
        'tasks' => task_scanner::class,
        'cache' => cache_scanner::class,
        'config' => \tool_siteguardian\drift\config_baseline::class,
    ];

    /** @var int Seconds between two scans of the same kind that were started on the page */
    public const PAUSE = 30;

    /**
     * Names of all scans.
     *
     * @return string[]
     */
    public static function names(): array {
        return array_keys(self::SCANS);
    }

    /**
     * Runs one scan. Two at the same time would only do the same work twice, so the second gets the stored result.
     *
     * @param string $name
     * @param bool $force False to use a recent result
     * @param int $pause Seconds in which a result counts as recent
     * @return array The stored result
     */
    public static function run(string $name, bool $force = true, int $pause = self::PAUSE): array {
        if (!isset(self::SCANS[$name])) {
            throw new \invalid_parameter_exception('Unknown scan');
        }
        $latest = snapshot_store::latest($name);
        if (!$force && $latest && $latest['timecreated'] > time() - $pause) {
            return $latest;
        }
        $lock = \core\lock\lock_config::get_lock_factory('tool_siteguardian')->get_lock('scan_' . $name, $latest ? 0 : 60);
        if (!$lock) {
            if ($latest) {
                return $latest;
            }
            throw new \moodle_exception('error_busy', 'tool_siteguardian');
        }
        try {
            \core_php_time_limit::raise();
            raise_memory_limit(MEMORY_HUGE);
            $class = self::SCANS[$name];
            return snapshot_store::save($name, $class::scan());
        } finally {
            $lock->release();
        }
    }
}
