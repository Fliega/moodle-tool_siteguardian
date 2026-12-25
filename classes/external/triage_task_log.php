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
use core_external\external_multiple_structure;
use core_external\external_single_structure;
use core_external\external_value;
use tool_siteguardian\ai\availability;
use tool_siteguardian\ai\log_triage;
use tool_siteguardian\audit\task_scanner;

/**
 * Asks the AI provider of the site to explain a failed task.
 *
 * @package    tool_siteguardian
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class triage_task_log extends helper {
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
     * Asks the AI provider of the site to explain a failed task.
     *
     * @param string $key
     * @return array
     */
    public static function execute(string $key): array {
        ['key' => $key] = self::validate_parameters(self::execute_parameters(), ['key' => $key]);
        global $USER;
        self::check('useai');
        if (!availability::is_available()) {
            throw new \moodle_exception('error_noai', 'tool_siteguardian');
        }
        if (!availability::policy_accepted((int) $USER->id)) {
            throw new \moodle_exception('error_policy', 'tool_siteguardian');
        }
        $cluster = task_scanner::cluster($key);
        if (!$cluster) {
            throw new \moodle_exception('error_gone', 'tool_siteguardian');
        }
        // An answer can take longer than a minute; other pages of the same person must not wait for it.
        \core\session\manager::write_close();
        return log_triage::diagnose($cluster, (int) $USER->id);
    }

    /**
     * Result.
     *
     * @return external_single_structure
     */
    public static function execute_returns(): external_single_structure {
        return new external_single_structure([
            'summary' => new external_value(PARAM_RAW, 'Cause, plain text'),
            'fixes' => new external_multiple_structure(new external_value(PARAM_RAW, 'Step, plain text')),
            'settings' => new external_multiple_structure(new external_value(PARAM_RAW, 'Setting, plain text')),
            'commands' => new external_multiple_structure(new external_value(PARAM_RAW, 'Command, plain text')),
        ]);
    }
}
