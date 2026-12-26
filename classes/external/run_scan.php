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
use tool_siteguardian\audit\scan_runner;

/**
 * Runs a scan, or all of them.
 *
 * @package    tool_siteguardian
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class run_scan extends helper {
    /** @var int Seconds between two scans of the same kind for people who may only look */
    private const PAUSE = 900;

    /**
     * Parameters.
     *
     * @return external_function_parameters
     */
    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters([
            'section' => new external_value(PARAM_ALPHA, 'Name of the scan, or all'),
            'force' => new external_value(PARAM_BOOL, 'Do not use a result that is seconds old', VALUE_DEFAULT, false),
        ]);
    }

    /**
     * Runs a scan, or all of them.
     *
     * @param string $section
     * @param bool $force Needs the right to run cleanups, because scans can be slow
     * @return array
     */
    public static function execute(string $section, bool $force = false): array {
        ['section' => $section, 'force' => $force] =
            self::validate_parameters(self::execute_parameters(), ['section' => $section, 'force' => $force]);
        self::check();
        // Scans are work for the server, so people who may only look cannot start them again and again.
        $maywork = has_capability('tool/siteguardian:executecleanup', \core\context\system::instance());
        $pause = $maywork ? scan_runner::PAUSE : self::PAUSE;
        $times = [];
        foreach ($section === 'all' ? scan_runner::names() : [$section] as $name) {
            $times[] = scan_runner::run($name, $force && $maywork, $pause)['timecreated'];
        }
        return ['timecreated' => min($times)];
    }

    /**
     * Result.
     *
     * @return external_single_structure
     */
    public static function execute_returns(): external_single_structure {
        return new external_single_structure([
            'timecreated' => new external_value(PARAM_INT, 'Time of the oldest result'),
        ]);
    }
}
