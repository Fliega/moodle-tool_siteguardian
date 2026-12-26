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
 * Checks the tables of the database and the size of the log.
 *
 * @package    tool_siteguardian
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class db_health {
    /** @var int Rows of the log from which a limit is recommended */
    private const LOGROWS = 5000000;

    /** @var int Up to this number the rows of the log are counted, above it the number is an estimate */
    private const COUNTROWS = 100000;

    /** @var int Longest recommended time for the log, in days */
    public const LOGDAYS = 365;

    /**
     * Checks.
     *
     * @param int|null $target Branch of the next version, null for the one that is chosen on the dashboard
     * @return array
     */
    public static function scan(?int $target = null): array {
        global $DB;
        $report = match ($DB->get_dbfamily()) {
            'mysql' => self::mysql(),
            'postgres' => self::postgres(),
            default => ['supported' => false, 'tables' => [], 'wrongengine' => [], 'wrongcollation' => [], 'encoding' => ''],
        };
        usort($report['tables'], fn($a, $b) => $b['bytes'] <=> $a['bytes']);
        $report['tablecount'] = count($report['tables']);
        $report['bytes'] = array_sum(array_column($report['tables'], 'bytes'));
        $report['log'] = self::log($report['tables']);
        $report['large'] = upgrade_load::check($report['tables'], $target ?? plugin_scanner::default_target());
        $report['tables'] = array_slice($report['tables'], 0, 10);
        $report['family'] = $DB->get_dbfamily();
        $report['problems'] = count($report['wrongengine']) + count($report['wrongcollation'])
            + (int) $report['log']['advice'];
        return $report;
    }

    /**
     * Engine and collation of the tables in MySQL and MariaDB.
     *
     * @return array
     */
    private static function mysql(): array {
        global $CFG, $DB;
        $records = $DB->get_records_sql(
            'SELECT t.table_name AS name, t.engine AS storageengine, t.table_collation AS tablecollation,
                    t.table_rows AS estimate, COALESCE(t.data_length, 0) + COALESCE(t.index_length, 0) AS bytes
               FROM information_schema.tables t
              WHERE t.table_schema = DATABASE() AND ' . $DB->sql_like('t.table_name', ':prefix') . "
                    AND t.table_type = 'BASE TABLE'",
            ['prefix' => $DB->sql_like_escape($CFG->prefix) . '%']
        );
        $expected = $DB->get_dbcollation();
        $report = ['supported' => true, 'tables' => [], 'wrongengine' => [], 'wrongcollation' => [], 'encoding' => $expected];
        foreach ($records as $record) {
            $name = substr($record->name, strlen($CFG->prefix));
            $report['tables'][] = ['name' => $name, 'rows' => (int) $record->estimate, 'bytes' => (int) $record->bytes];
            if (strcasecmp((string) $record->storageengine, 'InnoDB') !== 0) {
                $report['wrongengine'][] = $name . ' (' . $record->storageengine . ')';
            }
            if ($record->tablecollation !== $expected || !str_starts_with((string) $record->tablecollation, 'utf8mb4')) {
                $report['wrongcollation'][] = $name . ' (' . $record->tablecollation . ')';
            }
        }
        return $report;
    }

    /**
     * Encoding and sizes in PostgreSQL. It has only one storage engine.
     *
     * @return array
     */
    private static function postgres(): array {
        global $CFG, $DB;
        $records = $DB->get_records_sql(
            'SELECT c.relname AS name, c.reltuples AS estimate, pg_total_relation_size(c.oid) AS bytes
               FROM pg_class c
              WHERE c.relkind = :kind AND pg_table_is_visible(c.oid) AND ' . $DB->sql_like('c.relname', ':prefix'),
            ['kind' => 'r', 'prefix' => $DB->sql_like_escape($CFG->prefix) . '%']
        );
        $encoding = (string) $DB->get_field_sql(
            'SELECT pg_encoding_to_char(encoding) FROM pg_database WHERE datname = current_database()'
        );
        $report = ['supported' => true, 'tables' => [], 'wrongengine' => [], 'wrongcollation' => [], 'encoding' => $encoding];
        foreach ($records as $record) {
            $report['tables'][] = [
                'name' => substr($record->name, strlen($CFG->prefix)),
                // The value is -1 for a table that was never analysed.
                'rows' => max(0, (int) $record->estimate),
                'bytes' => (int) $record->bytes,
            ];
        }
        if ($encoding !== 'UTF8') {
            $report['wrongcollation'][] = $encoding;
        }
        return $report;
    }

    /**
     * Size and retention of the standard log. The number of rows is an estimate of the database on large tables.
     *
     * @param array[] $tables
     * @return array
     */
    private static function log(array $tables): array {
        global $DB;
        $table = current(array_filter($tables, fn($table) => $table['name'] === 'logstore_standard_log'));
        $rows = $table ? $table['rows'] : 0;
        if ($rows < self::COUNTROWS) {
            // The database may never have analysed the table, so a low estimate says little. The ids tell if counting is quick.
            $range = $DB->get_record_sql('SELECT MIN(id) AS lowest, MAX(id) AS highest FROM {logstore_standard_log}');
            $span = $range->highest ? $range->highest - $range->lowest + 1 : 0;
            $rows = $span <= self::COUNTROWS ? $DB->count_records('logstore_standard_log') : max($rows, $span);
        }
        $lifetime = (int) get_config('logstore_standard', 'loglifetime');
        return [
            'rows' => $rows,
            'bytes' => $table ? $table['bytes'] : 0,
            'oldest' => (int) $DB->get_field_sql('SELECT MIN(timecreated) FROM {logstore_standard_log}'),
            'lifetime' => $lifetime,
            'advice' => $rows >= self::LOGROWS && ($lifetime === 0 || $lifetime > self::LOGDAYS),
        ];
    }
}
