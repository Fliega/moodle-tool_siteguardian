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
use tool_siteguardian\advice\finding;
use tool_siteguardian\integration\alerts;
use tool_siteguardian\integration\webhook;
use tool_siteguardian\lifecycle\audit_log;

/**
 * Sends a test message.
 *
 * @package    tool_siteguardian
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class test_webhook extends helper {
    /**
     * Parameters.
     *
     * @return external_function_parameters
     */
    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters([]);
    }

    /**
     * Sends a test message to the address that is set.
     *
     * @return array
     */
    public static function execute(): array {
        global $USER;
        self::check('manageintegrations');
        if (!webhook::is_ready()) {
            throw new \moodle_exception('send_noaddress', 'tool_siteguardian');
        }
        // Somebody with this right could otherwise use the site to flood another server.
        if ((int) get_config('tool_siteguardian', 'lasttest') > time() - 10) {
            throw new \moodle_exception('error_wait', 'tool_siteguardian');
        }
        set_config('lasttest', time(), 'tool_siteguardian');
        $result = webhook::send([alerts::event(new finding('webhook_test', finding::NOTICE), 'test')]);
        $summary = 'Test message: ' . ($result['ok'] ? 'delivered' : 'not delivered');
        audit_log::add('webhook_test', $summary, 0, 0, false, (int) $USER->id);
        return [
            'ok' => $result['ok'],
            'message' => get_string($result['error'] ?: 'send_ok', 'tool_siteguardian', $result['status']),
        ];
    }

    /**
     * Result.
     *
     * @return external_single_structure
     */
    public static function execute_returns(): external_single_structure {
        return new external_single_structure([
            'ok' => new external_value(PARAM_BOOL, 'Whether it was accepted'),
            'message' => new external_value(PARAM_TEXT, 'What happened'),
        ]);
    }
}
