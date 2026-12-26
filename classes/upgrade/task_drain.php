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

namespace tool_siteguardian\upgrade;

/**
 * Waits until running tasks of cron have ended.
 *
 * @package    tool_siteguardian
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class task_drain {
    /**
     * Tells running cron processes to end after their present task.
     */
    public static function ask_to_stop(): void {
        \core\task\manager::clear_static_caches();
    }

    /**
     * Tasks that run now. A task whose process has died keeps its mark, but not its lock, so the lock decides.
     *
     * @return string[] Classes
     */
    public static function running(): array {
        global $DB;
        $factory = \core\lock\lock_config::get_lock_factory('cron');
        $running = [];
        foreach (['task_scheduled', 'task_adhoc'] as $table) {
            foreach ($DB->get_records_select($table, 'timestarted > 0', null, 'id', 'id, classname') as $record) {
                $lock = $factory->get_lock($table === 'task_adhoc' ? 'adhoc_' . $record->id : $record->classname, 0);
                if ($lock) {
                    $lock->release();
                } else {
                    $running[] = $record->classname;
                }
            }
        }
        return $running;
    }

    /**
     * Waits.
     *
     * @param int $timeout Seconds
     * @param callable $progress Gets a message
     * @param int $pause Seconds between two looks
     * @return string[] Tasks that still run at the end
     */
    public static function wait(int $timeout, callable $progress, int $pause = 5): array {
        $end = time() + $timeout;
        while (($running = self::running()) && time() < $end) {
            $progress('Waiting for ' . implode(', ', $running));
            sleep(max(1, min($pause, $end - time())));
        }
        return $running;
    }
}
