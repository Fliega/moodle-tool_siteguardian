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
use tool_siteguardian\audit\task_scanner;
use tool_siteguardian\event\task_retried;
use tool_siteguardian\lifecycle\audit_log;

/**
 * Lets the failed tasks of a problem run again at the next cron run.
 *
 * @package    tool_siteguardian
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class retry_task extends helper {
    /**
     * Parameters.
     *
     * @return external_function_parameters
     */
    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters([
            'key' => new external_value(PARAM_ALPHANUM, 'Key of the problem'),
        ]);
    }

    /**
     * Lets the failed tasks of a problem run again at the next cron run.
     *
     * @param string $key
     * @return array
     */
    public static function execute(string $key): array {
        ['key' => $key] = self::validate_parameters(self::execute_parameters(), ['key' => $key]);
        global $USER;
        self::check('executecleanup');
        $cluster = task_scanner::cluster($key);
        if (!$cluster) {
            throw new \moodle_exception('error_gone', 'tool_siteguardian');
        }
        $count = task_scanner::retry($cluster);
        if ($count) {
            audit_log::add('retry_task', $cluster->classname, $count, 0, false, (int) $USER->id);
            task_retried::fire($cluster->classname, $count);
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
            'count' => new external_value(PARAM_INT, 'Number of tasks'),
        ]);
    }
}
