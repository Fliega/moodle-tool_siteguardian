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
 * Looks at the waiting ad hoc tasks and at locks. Uses indexes only, so it can run every few minutes.
 *
 * @package    tool_siteguardian
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class queue_monitor {
    /** @var int Seconds after which a task that is still marked as running has most likely died */
    private const STALE = DAYSECS;

    /** @var int Seconds after which a lock that was left behind is no longer reported, because nobody asks for it any more */
    private const FORGET = WEEKSECS;

    /**
     * Counts.
     *
     * @return int[] "depth" tasks that could run now, "oldest" seconds that the first of them waits, "stale" locks and tasks
     */
    public static function read(): array {
        global $DB;
        $now = time();
        // A task without attempts left never runs again. It is shown as a failed task and must not look like a jam.
        $queue = $DB->get_record_sql(
            'SELECT COUNT(id) AS depth, MIN(nextruntime) AS oldest
               FROM {task_adhoc}
              WHERE nextruntime <= :now AND timestarted IS NULL AND (attemptsavailable IS NULL OR attemptsavailable > 0)',
            ['now' => $now]
        );
        return [
            'depth' => (int) $queue->depth,
            'oldest' => $queue->depth ? max(0, $now - (int) $queue->oldest) : 0,
            'stale' => self::stale($now),
        ];
    }

    /**
     * Tasks that never ended, and locks in the database whose owner is gone.
     *
     * @param int $now
     * @return int
     */
    private static function stale(int $now): int {
        global $DB;
        $count = 0;
        foreach (['task_scheduled', 'task_adhoc'] as $table) {
            $count += $DB->count_records_select($table, 'timestarted > 0 AND timestarted < ?', [$now - self::STALE]);
        }
        return $count + $DB->count_records_select(
            'lock_db',
            'owner IS NOT NULL AND expires < :now AND expires > :forget',
            ['now' => $now, 'forget' => $now - self::FORGET]
        );
    }
}
