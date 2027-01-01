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

namespace tool_siteguardian\task;

use tool_siteguardian\audit\scan_runner;
use tool_siteguardian\audit\snapshot_store;
use tool_siteguardian\config;
use tool_siteguardian\integration\alerts;
use tool_siteguardian\integration\telemetry;
use tool_siteguardian\lifecycle\notifier;
use tool_siteguardian\lifecycle\steps;
use tool_siteguardian\staging\guard;

/**
 * Runs all scans, so that the dashboard opens at once.
 *
 * @package    tool_siteguardian
 * @copyright  2026 Fliega {@link http://fliega.com}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class daily_hygiene_scan extends \core\task\scheduled_task {
    #[\Override]
    public function get_name() {
        return get_string('task_scan', 'tool_siteguardian');
    }

    #[\Override]
    public function execute() {
        guard::remember();
        snapshot_store::remember_waiting();
        $steps = new steps();
        foreach (scan_runner::names() as $name) {
            $steps->try($name, function () use ($name) {
                $start = microtime(true);
                scan_runner::run($name);
                mtrace("$name: " . round(microtime(true) - $start, 1) . ' s');
            });
        }
        // What follows does not depend on the scans, so a problem in one part must not silence the others.
        $steps->try('Messages about roles', fn() => self::tell_about_roles());
        $steps->try('Telemetry', function () {
            $result = telemetry::push();
            if ($result) {
                // A server that is not there must not make the scan look like a failure.
                mtrace('Telemetry: ' . get_string($result['error'] ?: 'send_ok', 'tool_siteguardian', $result['status']));
            }
        });
        $steps->try('Alerts', function () {
            $message = alerts::run();
            if ($message !== null) {
                mtrace($message);
            }
        });
        $steps->try('Old results', fn() => snapshot_store::prune());
        $steps->finish();
    }

    /**
     * Tells the administrators about new far-reaching rights.
     */
    private static function tell_about_roles(): void {
        if (!config::switched_on('rolealerts')) {
            return;
        }
        [$new, $sent] = notifier::role_news();
        if ($new) {
            mtrace("$new new findings about roles, $sent messages.");
        }
    }
}
