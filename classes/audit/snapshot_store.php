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
 * Keeps the results of scans. The latest of each kind is cached for the dashboard.
 *
 * @package    tool_siteguardian
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class snapshot_store {
    /** @var string Table */
    public const TABLE = 'tool_siteguardian_snapshots';

    /** @var int Seconds after which old results are removed */
    private const LIFETIME = 180 * DAYSECS;

    /**
     * Stores a result.
     *
     * @param string $type Kind of scan
     * @param array $metrics Must not contain personal data
     * @return array The stored result with the time in "timecreated"
     */
    public static function save(string $type, array $metrics): array {
        global $DB;
        $now = time();
        $json = json_encode($metrics, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE);
        $DB->insert_record(self::TABLE, (object) ['scantype' => $type, 'metricsjson' => $json, 'timecreated' => $now]);
        $snapshot = ['timecreated' => $now, 'metrics' => json_decode($json, true)];
        self::cache()->set($type, $snapshot);
        return $snapshot;
    }

    /**
     * The latest result of a scan.
     *
     * @param string $type
     * @return array|null With "timecreated" and "metrics", or null if this scan never ran
     */
    public static function latest(string $type): ?array {
        global $DB;
        $snapshot = self::cache()->get($type);
        if (is_array($snapshot)) {
            return $snapshot;
        }
        $records = $DB->get_records(self::TABLE, ['scantype' => $type], 'timecreated DESC, id DESC', '*', 0, 1);
        $record = reset($records);
        if (!$record) {
            return null;
        }
        $snapshot = [
            'timecreated' => (int) $record->timecreated,
            'metrics' => (array) json_decode($record->metricsjson, true),
        ];
        self::cache()->set($type, $snapshot);
        return $snapshot;
    }

    /**
     * Notes since when a scan waits for its first result. Called at the start of the nightly scan.
     */
    public static function remember_waiting(): void {
        $known = self::waiting();
        $waiting = [];
        foreach (scan_runner::names() as $name) {
            if (!self::latest($name)) {
                $waiting[$name] = $known[$name] ?? time();
            }
        }
        set_config('scanwaiting', json_encode($waiting), 'tool_siteguardian');
    }

    /**
     * Scans that have never succeeded although a day has passed since the nightly scan tried them first.
     *
     * @return int[] Time of the first attempt by name
     */
    public static function overdue(): array {
        return array_filter(
            self::waiting(),
            fn($time, $name) => $time < time() - DAYSECS && in_array($name, scan_runner::names(), true) && !self::latest($name),
            ARRAY_FILTER_USE_BOTH
        );
    }

    /**
     * What remember_waiting() has noted.
     *
     * @return int[] Time by name
     */
    private static function waiting(): array {
        return (array) json_decode((string) get_config('tool_siteguardian', 'scanwaiting'), true);
    }

    /**
     * Time from which on all results are at least as new. One scan that fails every night leaves an old result behind.
     *
     * @param bool $overdue True to count a scan that has never succeeded from its first attempt on
     * @return int|null Null if no scan ever ran
     */
    public static function oldest(bool $overdue = false): ?int {
        $times = $overdue ? array_values(self::overdue()) : [];
        foreach (scan_runner::names() as $name) {
            $latest = self::latest($name);
            if ($latest) {
                $times[] = $latest['timecreated'];
            }
        }
        return $times ? min($times) : null;
    }

    /**
     * The values of the latest result, empty if this scan never ran.
     *
     * @param string $type
     * @return array
     */
    public static function metrics(string $type): array {
        return self::latest($type)['metrics'] ?? [];
    }

    /**
     * Removes old results, but never the latest of a kind. Of each past day, only the last result of a kind stays.
     */
    public static function prune(): void {
        global $DB;
        $latest = $DB->get_fieldset_sql('SELECT MAX(id) FROM {' . self::TABLE . '} GROUP BY scantype');
        if (!$latest) {
            return;
        }
        [$notin, $params] = $DB->get_in_or_equal($latest, SQL_PARAMS_NAMED, 'id', false);
        $params['cutoff'] = time() - self::LIFETIME;
        $DB->delete_records_select(self::TABLE, "id $notin AND timecreated < :cutoff", $params);
        $seen = [];
        $extra = [];
        $recordset = $DB->get_recordset(self::TABLE, null, 'timecreated DESC, id DESC', 'id, scantype, timecreated');
        foreach ($recordset as $record) {
            $key = $record->scantype . ' ' . intdiv((int) $record->timecreated, DAYSECS);
            if (isset($seen[$key])) {
                $extra[] = (int) $record->id;
            }
            $seen[$key] = true;
        }
        $recordset->close();
        foreach (array_chunk(array_diff($extra, $latest), 1000) as $ids) {
            $DB->delete_records_list(self::TABLE, 'id', $ids);
        }
    }

    /**
     * The cache.
     *
     * @return \cache
     */
    private static function cache(): \cache {
        return \cache::make('tool_siteguardian', 'snapshots');
    }
}
