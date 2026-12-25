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

namespace tool_siteguardian\external;

use core_external\external_function_parameters;
use core_external\external_single_structure;
use core_external\external_value;
use tool_siteguardian\audit\storage_scanner;
use tool_siteguardian\lifecycle\audit_log;
use tool_siteguardian\lifecycle\notifier;

/**
 * Tells the teachers of a course about a very large file, at most once in 30 days.
 *
 * @package    tool_siteguardian
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class notify_owner extends helper {
    /**
     * Parameters.
     *
     * @return external_function_parameters
     */
    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters([
            'fileid' => new external_value(PARAM_INT, 'Id of the file'),
        ]);
    }

    /**
     * Tells the teachers of a course about a very large file, at most once in 30 days.
     *
     * @param int $fileid
     * @return array
     */
    public static function execute(int $fileid): array {
        ['fileid' => $fileid] = self::validate_parameters(self::execute_parameters(), ['fileid' => $fileid]);
        global $USER;
        self::check('executecleanup');
        $file = storage_scanner::large_files(1, $fileid)[$fileid] ?? null;
        if (!$file) {
            throw new \moodle_exception('error_gone', 'tool_siteguardian');
        }
        if (audit_log::last('notify_owner', $fileid) > time() - 30 * DAYSECS) {
            throw new \moodle_exception('error_notified', 'tool_siteguardian');
        }
        $count = notifier::large_file($file);
        if ($count) {
            $summary = 'File ' . $fileid . ', course ' . $file->courseid;
            audit_log::add('notify_owner', $summary, $count, 0, false, (int) $USER->id, $fileid);
        }
        return ['count' => $count];
    }

    /**
     * Result.
     *
     * @return external_single_structure
     */
    public static function execute_returns(): external_single_structure {
        return new external_single_structure([
            'count' => new external_value(PARAM_INT, 'Number of messages'),
        ]);
    }
}
