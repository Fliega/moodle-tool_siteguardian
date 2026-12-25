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

namespace tool_siteguardian\output;

use tool_siteguardian\audit\plugin_scanner;
use tool_siteguardian\audit\snapshot_store;
use tool_siteguardian\lifecycle\audit_log;

/**
 * Reports for download.
 *
 * @package    tool_siteguardian
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class csv_report {
    /**
     * Sends a report and ends the request.
     *
     * @param string $report plugins, privacy or log
     */
    public static function download(string $report): void {
        global $CFG;
        require_once($CFG->libdir . '/csvlib.class.php');
        $rows = self::rows($report);
        $csv = new \csv_export_writer();
        $csv->set_filename('siteguardian-' . $report);
        foreach ($rows as $row) {
            $csv->add_data(array_map([self::class, 'cell'], $row));
        }
        $csv->download_file();
    }

    /**
     * Rows of a report, the headings first.
     *
     * @param string $report
     * @return \Generator|array[]
     */
    public static function rows(string $report): \Generator {
        return match ($report) {
            'plugins' => self::plugins(),
            'privacy' => self::privacy(),
            'log' => self::log(),
            default => throw new \invalid_parameter_exception('Unknown report'),
        };
    }

    /**
     * Makes a value harmless for spreadsheets, which run texts that start like a formula.
     *
     * @param mixed $value
     * @return string
     */
    public static function cell($value): string {
        $value = (string) $value;
        return preg_match('/^[=+\-@\t\r]/', $value) && !is_numeric($value) ? "'" . $value : $value;
    }

    /**
     * Headings.
     *
     * @param string ...$names
     * @return string[]
     */
    private static function headings(string ...$names): array {
        return array_map(fn($name) => get_string('column_' . $name, 'tool_siteguardian'), $names);
    }

    /**
     * Additional plugins before an upgrade.
     *
     * @return \Generator|array[]
     */
    private static function plugins(): \Generator {
        $data = snapshot_store::metrics('upgrade');
        yield self::headings('component', 'plugin', 'release', 'usage', 'supported', 'target', 'result', 'update', 'drift');
        foreach ($data['plugins'] ?? [] as $row) {
            yield [
                $row['component'], $row['name'], $row['release'], $row['usage'] ?? get_string('usage_unknown', 'tool_siteguardian'),
                $row['supported'], plugin_scanner::branch_name($data['target']),
                get_string('verdict_' . $row['verdict'], 'tool_siteguardian'),
                get_string($row['update'] ? 'yes' : 'no'), implode(' | ', $row['drift']),
            ];
        }
    }

    /**
     * How all plugins, also those of Moodle itself, declare personal data.
     *
     * @return \Generator|array[]
     */
    private static function privacy(): \Generator {
        yield self::headings('component', 'plugin', 'origin', 'privacy');
        foreach (\core_plugin_manager::instance()->get_plugins() as $plugins) {
            foreach ($plugins as $plugin) {
                yield [
                    $plugin->component, $plugin->displayname,
                    get_string($plugin->is_standard() ? 'origin_core' : 'origin_additional', 'tool_siteguardian'),
                    get_string('privacy_' . plugin_scanner::privacy($plugin->component), 'tool_siteguardian'),
                ];
            }
        }
    }

    /**
     * The audit log.
     *
     * @return \Generator|array[]
     */
    private static function log(): \Generator {
        yield self::headings('time', 'user', 'action', 'dryrun', 'items', 'bytes', 'summary');
        $entries = audit_log::read(0, 0);
        foreach ($entries as $entry) {
            yield [
                userdate($entry->timecreated, '%Y-%m-%d %H:%M:%S', 99, false, false), tab_log::person($entry),
                tab_log::action($entry->actiontype), get_string($entry->isdryrun ? 'yes' : 'no'), $entry->itemcount,
                $entry->bytesreclaimed, $entry->targetsummary,
            ];
        }
        $entries->close();
    }
}
