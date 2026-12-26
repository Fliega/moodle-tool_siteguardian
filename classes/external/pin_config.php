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
use tool_siteguardian\drift\config_baseline;
use tool_siteguardian\drift\config_state;

/**
 * Approves the present configuration.
 *
 * @package    tool_siteguardian
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class pin_config extends helper {
    /**
     * Parameters.
     *
     * @return external_function_parameters
     */
    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters([
            'hash' => new external_value(PARAM_ALPHANUM, 'Hash of the configuration that the person has seen'),
        ]);
    }

    /**
     * Approves the present configuration, if it is still the one that the person has seen.
     *
     * @param string $hash
     * @return array
     */
    public static function execute(string $hash): array {
        global $USER;
        ['hash' => $hash] = self::validate_parameters(self::execute_parameters(), ['hash' => $hash]);
        self::check('managepolicies');
        require_capability('moodle/site:config', \core\context\system::instance());
        $state = config_state::capture();
        if (!hash_equals(config_state::hash($state), $hash)) {
            throw new \moodle_exception('error_token', 'tool_siteguardian');
        }
        config_baseline::pin($state, (int) $USER->id);
        return ['timecreated' => scan_runner::run('config')['timecreated']];
    }

    /**
     * Result.
     *
     * @return external_single_structure
     */
    public static function execute_returns(): external_single_structure {
        return new external_single_structure([
            'timecreated' => new external_value(PARAM_INT, 'Time of the approval'),
        ]);
    }
}
