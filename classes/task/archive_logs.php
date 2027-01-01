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

use tool_siteguardian\config;
use tool_siteguardian\lifecycle\log_archiver;
use tool_siteguardian\lifecycle\steps;

/**
 * Moves old rows of the logs into files, if an administrator has switched this on.
 *
 * @package    tool_siteguardian
 * @copyright  2026 Fliega {@link http://fliega.com}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class archive_logs extends \core\task\scheduled_task {
    /** @var int Files in one night, so that a large log is moved over several nights */
    private const FILES = 20;

    #[\Override]
    public function get_name() {
        return get_string('task_archive', 'tool_siteguardian');
    }

    #[\Override]
    public function execute() {
        $months = config::number('logarchivemonths');
        if (!$months) {
            return;
        }
        $cutoff = time() - max($months, log_archiver::MINMONTHS) * 30 * DAYSECS;
        $steps = new steps();
        foreach (array_keys(log_archiver::TABLES) as $table) {
            $steps->try($table, fn() => (new log_archiver($table, $cutoff, 1000, log_archiver::ROWS))->run(self::FILES, 'mtrace'));
        }
        $steps->try('Old files', function () {
            $count = log_archiver::expire(config::number('logkeepmonths'));
            if ($count) {
                mtrace("$count old files deleted.");
            }
        });
        $steps->finish();
    }
}
