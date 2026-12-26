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

use core\task\database_logger;
use tool_siteguardian\config;

/**
 * Groups failed tasks by class, exception and message, so that the same problem is shown once.
 *
 * @package    tool_siteguardian
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class task_scanner {
    /** @var int Log entries that are read */
    private const ROWS = 2000;

    /** @var int Characters at the end of each log that are read; the exception is there */
    private const TAIL = 6000;

    /** @var int Failures from which a problem is critical */
    private const CRITICAL = 10;

    /**
     * Counts the problems.
     *
     * @return array
     */
    public static function scan(): array {
        $clusters = self::clusters();
        $open = array_filter($clusters, fn($cluster) => !$cluster->resolved);
        return [
            'problems' => count($open),
            'critical' => count(array_filter($open, fn($cluster) => $cluster->critical)),
            'failures' => array_sum(array_column($open, 'count')),
            'stuck' => self::stuck(),
            'classes' => self::by_class($open),
            'days' => config::number('taskdays'),
        ];
    }

    /**
     * Failures of each class, for the monitoring. The number of classes is limited, because each becomes a series of its own.
     *
     * @param \stdClass[] $clusters
     * @return int[]
     */
    private static function by_class(array $clusters): array {
        $classes = [];
        foreach ($clusters as $cluster) {
            $classes[$cluster->classname] = ($classes[$cluster->classname] ?? 0) + $cluster->count;
        }
        arsort($classes);
        return array_slice($classes, 0, 100, true);
    }

    /**
     * Tasks that started more than a day ago and never ended.
     *
     * @return int
     */
    private static function stuck(): int {
        global $DB;
        $count = 0;
        foreach (['task_scheduled', 'task_adhoc'] as $table) {
            $count += $DB->count_records_select($table, 'timestarted > 0 AND timestarted < ?', [time() - DAYSECS]);
        }
        return $count;
    }

    /**
     * All groups, the most frequent open ones first.
     *
     * @return \stdClass[] By key
     */
    public static function clusters(): array {
        global $DB;
        $length = $DB->sql_length('output');
        $start = "CASE WHEN $length > " . self::TAIL . " THEN $length - " . (self::TAIL - 1) . ' ELSE 1 END';
        $tail = $DB->sql_substr('output', $start, self::TAIL);
        $records = $DB->get_records_sql(
            "SELECT id, type, component, classname, timestart, timeend, $tail AS tail
               FROM {task_log}
              WHERE result = 1 AND timestart > :since
           ORDER BY timestart DESC, id DESC",
            ['since' => time() - config::number('taskdays') * DAYSECS],
            0,
            self::ROWS
        );
        $clusters = [];
        foreach ($records as $record) {
            $error = error_signature::from_log((string) $record->tail);
            $key = sha1($record->classname . '|' . $error->exception . '|' . $error->signature);
            $clusters[$key] ??= (object) [
                'key' => $key,
                'logid' => (int) $record->id,
                'classname' => ltrim($record->classname, '\\'),
                'component' => $record->component,
                'adhoc' => (int) $record->type === database_logger::TYPE_ADHOC,
                'exception' => $error->exception,
                'message' => $error->message,
                'count' => 0,
                'last' => (int) $record->timestart,
                'pending' => 0,
            ];
            $clusters[$key]->count++;
        }
        self::add_state($clusters);
        uasort($clusters, fn($a, $b) => [$a->resolved, $b->count, $b->last] <=> [$b->resolved, $a->count, $a->last]);
        return $clusters;
    }

    /**
     * Adds whether a problem is over and whether tasks are waiting for another try.
     *
     * @param \stdClass[] $clusters
     */
    private static function add_state(array $clusters): void {
        global $DB;
        $success = [];
        $waiting = [];
        $classes = array_unique(array_column($clusters, 'classname'));
        foreach (array_chunk($classes, 500) as $chunk) {
            // Class names are stored with and without the leading backslash, depending on the table.
            [$in, $params] = $DB->get_in_or_equal([...$chunk, ...array_map(fn($class) => '\\' . $class, $chunk)]);
            $success += $DB->get_records_sql_menu(
                "SELECT classname, MAX(timestart) FROM {task_log} WHERE timestart > ? AND result = 0 AND classname $in
               GROUP BY classname",
                [min(array_column($clusters, 'last')), ...$params]
            );
            $waiting += $DB->get_records_sql_menu(
                "SELECT classname, COUNT(id) FROM {task_adhoc} WHERE (faildelay > 0 OR attemptsavailable = 0) AND classname $in
               GROUP BY classname",
                $params
            );
            $waiting += $DB->get_records_sql_menu(
                "SELECT classname, COUNT(id) FROM {task_scheduled} WHERE faildelay > 0 AND classname $in GROUP BY classname",
                $params
            );
        }
        foreach ($clusters as $cluster) {
            $names = array_flip([$cluster->classname, '\\' . $cluster->classname]);
            $cluster->pending = (int) array_sum(array_intersect_key($waiting, $names));
            $later = max([0, ...array_values(array_intersect_key($success, $names))]);
            // One ad-hoc task that ends well says nothing about another one that still waits.
            $cluster->resolved = $later > $cluster->last && !$cluster->pending;
            $cluster->critical = !$cluster->resolved && $cluster->count >= self::CRITICAL;
        }
    }

    /**
     * One group.
     *
     * @param string $key
     * @return \stdClass|null
     */
    public static function cluster(string $key): ?\stdClass {
        return self::clusters()[$key] ?? null;
    }

    /**
     * End of the log of a group.
     *
     * @param \stdClass $cluster
     * @return string
     */
    public static function log(\stdClass $cluster): string {
        global $DB;
        return \core_text::substr((string) $DB->get_field('task_log', 'output', ['id' => $cluster->logid]), -self::TAIL);
    }

    /**
     * Lets the tasks of a class run again at the next cron run.
     *
     * @param \stdClass $cluster
     * @return int Number of tasks
     */
    public static function retry(\stdClass $cluster): int {
        global $DB;
        $names = [$cluster->classname, '\\' . $cluster->classname];
        [$in, $params] = $DB->get_in_or_equal($names);
        $table = $cluster->adhoc ? 'task_adhoc' : 'task_scheduled';
        $where = $cluster->adhoc
            ? "classname $in AND (faildelay > 0 OR attemptsavailable = 0) AND timestarted IS NULL"
            : "classname $in AND disabled = 0 AND timestarted IS NULL";
        $tasks = $DB->get_records_select($table, $where, $params, 'id');
        foreach ($tasks as $task) {
            $update = (object) ['id' => $task->id, 'faildelay' => 0, 'nextruntime' => time()];
            if ($cluster->adhoc && $task->attemptsavailable !== null && (int) $task->attemptsavailable < 1) {
                $update->attemptsavailable = 1;
            }
            $DB->update_record($table, $update);
        }
        \core\task\manager::clear_static_caches();
        return count($tasks);
    }
}
