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

/**
 * Web services.
 *
 * @package    tool_siteguardian
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

$functions = [
    'tool_siteguardian_run_scan' => [
        'classname' => \tool_siteguardian\external\run_scan::class,
        'description' => 'Runs a scan and stores the result',
        'type' => 'read',
        'ajax' => true,
        'capabilities' => 'tool/siteguardian:view',
    ],
    'tool_siteguardian_execute_cleanup' => [
        'classname' => \tool_siteguardian\external\execute_cleanup::class,
        'description' => 'Previews a cleanup, or runs one that was previewed',
        'type' => 'write',
        'ajax' => true,
        'capabilities' => 'tool/siteguardian:executecleanup',
    ],
    'tool_siteguardian_triage_task_log' => [
        'classname' => \tool_siteguardian\external\triage_task_log::class,
        'description' => 'Asks the AI provider of the site to explain a failed task',
        'type' => 'write',
        'ajax' => true,
        'capabilities' => 'tool/siteguardian:useai',
    ],
    'tool_siteguardian_retry_task' => [
        'classname' => \tool_siteguardian\external\retry_task::class,
        'description' => 'Lets a failed task run again at the next cron run',
        'type' => 'write',
        'ajax' => true,
        'capabilities' => 'tool/siteguardian:executecleanup',
    ],
    'tool_siteguardian_manage_token' => [
        'classname' => \tool_siteguardian\external\manage_token::class,
        'description' => 'Creates or deletes the token for monitoring',
        'type' => 'write',
        'ajax' => true,
        'capabilities' => 'tool/siteguardian:manageintegrations',
    ],
    'tool_siteguardian_test_webhook' => [
        'classname' => \tool_siteguardian\external\test_webhook::class,
        'description' => 'Sends a test message',
        'type' => 'write',
        'ajax' => true,
        'capabilities' => 'tool/siteguardian:manageintegrations',
    ],
    'tool_siteguardian_pin_config' => [
        'classname' => \tool_siteguardian\external\pin_config::class,
        'description' => 'Approves the present configuration',
        'type' => 'write',
        'ajax' => true,
        'capabilities' => 'tool/siteguardian:managepolicies, moodle/site:config',
    ],
    'tool_siteguardian_set_policy_state' => [
        'classname' => \tool_siteguardian\external\set_policy_state::class,
        'description' => 'Switches a policy on after its preview, or off',
        'type' => 'write',
        'ajax' => true,
        'capabilities' => 'tool/siteguardian:managepolicies',
    ],
    'tool_siteguardian_delete_policy' => [
        'classname' => \tool_siteguardian\external\delete_policy::class,
        'description' => 'Deletes a policy',
        'type' => 'write',
        'ajax' => true,
        'capabilities' => 'tool/siteguardian:managepolicies',
    ],
    'tool_siteguardian_add_presets' => [
        'classname' => \tool_siteguardian\external\add_presets::class,
        'description' => 'Adds the recommended policies, switched off',
        'type' => 'write',
        'ajax' => true,
        'capabilities' => 'tool/siteguardian:managepolicies',
    ],
    'tool_siteguardian_manage_course' => [
        'classname' => \tool_siteguardian\external\manage_course::class,
        'description' => 'Keeps a course out of all policies, takes it back or shows an archived course again',
        'type' => 'write',
        'ajax' => true,
        'capabilities' => 'tool/siteguardian:managepolicies',
    ],
    'tool_siteguardian_accept_baseline' => [
        'classname' => \tool_siteguardian\external\accept_baseline::class,
        'description' => 'Marks the present assignments of far-reaching rights as expected',
        'type' => 'write',
        'ajax' => true,
        'capabilities' => 'tool/siteguardian:managepolicies',
    ],
    'tool_siteguardian_notify_owner' => [
        'classname' => \tool_siteguardian\external\notify_owner::class,
        'description' => 'Tells the teachers of a course about a very large file',
        'type' => 'write',
        'ajax' => true,
        'capabilities' => 'tool/siteguardian:executecleanup',
    ],
];
