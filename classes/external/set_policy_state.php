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
use tool_siteguardian\lifecycle\policy;
use tool_siteguardian\lifecycle\preview_store;

/**
 * Switches a policy on after its preview, or off.
 *
 * @package    tool_siteguardian
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class set_policy_state extends helper {
    /**
     * Parameters.
     *
     * @return external_function_parameters
     */
    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters([
            'policyid' => new external_value(PARAM_INT, 'Id of the policy'),
            'enabled' => new external_value(PARAM_BOOL, 'On or off'),
            'token' => new external_value(PARAM_ALPHANUM, 'Token of the preview, to switch it on', VALUE_DEFAULT, ''),
        ]);
    }

    /**
     * Switches a policy on after its preview, or off.
     *
     * @param int $policyid
     * @param bool $enabled
     * @param string $token
     * @return array
     */
    public static function execute(int $policyid, bool $enabled, string $token = ''): array {
        ['policyid' => $policyid, 'enabled' => $enabled, 'token' => $token] =
            self::validate_parameters(self::execute_parameters(), [
                'policyid' => $policyid, 'enabled' => $enabled, 'token' => $token,
            ]);
        global $USER;
        // A policy deletes without asking again, so switching it on needs the right to delete.
        self::check('managepolicies', ...($enabled ? ['executecleanup'] : []));
        $policy = policy::get($policyid);
        if ($enabled) {
            preview_store::take($token, $policy->action(), $policyid, (int) $USER->id);
            $policy->enable((int) $USER->id);
        } else {
            $policy->disable();
        }
        return ['enabled' => $enabled];
    }

    /**
     * Result.
     *
     * @return external_single_structure
     */
    public static function execute_returns(): external_single_structure {
        return new external_single_structure([
            'enabled' => new external_value(PARAM_BOOL, 'Whether it is on now'),
        ]);
    }
}
