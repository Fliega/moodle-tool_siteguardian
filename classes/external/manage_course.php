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
use tool_siteguardian\lifecycle\course_archiver;
use tool_siteguardian\lifecycle\course_state;

/**
 * Keeps a course out of all policies, takes it back, stops its deletion or shows an archived course again.
 *
 * @package    tool_siteguardian
 * @copyright  2026 Fliega {@link http://fliega.com}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class manage_course extends helper {
    /**
     * Parameters.
     *
     * @return external_function_parameters
     */
    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters([
            'courseid' => new external_value(PARAM_INT, 'Id of the course'),
            'operation' => new external_value(PARAM_ALPHA, 'exempt, include, cancel or restore'),
        ]);
    }

    /**
     * Keeps a course out of all policies, takes it back, stops its deletion or shows an archived course again.
     *
     * @param int $courseid
     * @param string $operation
     * @return array
     */
    public static function execute(int $courseid, string $operation): array {
        global $DB;
        ['courseid' => $courseid, 'operation' => $operation] =
            self::validate_parameters(self::execute_parameters(), [
                'courseid' => $courseid, 'operation' => $operation,
            ]);
        self::check('managepolicies');
        if ($courseid === (int) SITEID) {
            throw new \invalid_parameter_exception('Not a course');
        }
        if (!$DB->record_exists('course', ['id' => $courseid])) {
            throw new \moodle_exception('error_gone', 'tool_siteguardian');
        }
        match ($operation) {
            'exempt' => course_state::set_exempt($courseid, true),
            'include' => course_state::set_exempt($courseid, false),
            'cancel' => course_state::cancel($courseid),
            'restore' => course_archiver::restore($courseid),
            default => throw new \invalid_parameter_exception('Unknown operation'),
        };
        return ['stage' => course_state::get($courseid)->stage];
    }

    /**
     * Result.
     *
     * @return external_single_structure
     */
    public static function execute_returns(): external_single_structure {
        return new external_single_structure([
            'stage' => new external_value(PARAM_ALPHA, 'Stage of the course now'),
        ]);
    }
}
