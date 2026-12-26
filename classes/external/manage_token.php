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
use tool_siteguardian\integration\metrics;

/**
 * Creates or deletes the token for monitoring.
 *
 * @package    tool_siteguardian
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class manage_token extends helper {
    /**
     * Parameters.
     *
     * @return external_function_parameters
     */
    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters([
            'delete' => new external_value(PARAM_BOOL, 'True to delete it'),
        ]);
    }

    /**
     * Creates a new token, which replaces the old one, or deletes it.
     *
     * @param bool $delete
     * @return array
     */
    public static function execute(bool $delete): array {
        global $USER;
        ['delete' => $delete] = self::validate_parameters(self::execute_parameters(), ['delete' => $delete]);
        self::check('manageintegrations');
        if ($delete) {
            metrics::revoke_token((int) $USER->id);
            return ['token' => ''];
        }
        return ['token' => metrics::create_token((int) $USER->id)];
    }

    /**
     * Result.
     *
     * @return external_single_structure
     */
    public static function execute_returns(): external_single_structure {
        return new external_single_structure([
            'token' => new external_value(PARAM_ALPHANUM, 'The token, shown only this once'),
        ]);
    }
}
