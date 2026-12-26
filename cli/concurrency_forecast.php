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
 * Prints how many learners are expected in quizzes at the same time.
 *
 * @package    tool_siteguardian
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

define('CLI_SCRIPT', true);

// The watch has to come before config.php, which ends with code 1 when the database is not there.
// phpcs:ignore moodle.Files.MoodleInternal.MoodleInternalGlobalState
require_once(__DIR__ . '/../classes/cli/early_exit.php');
\tool_siteguardian\cli\early_exit::watch($_SERVER['argv'] ?? [], true);

require(__DIR__ . '/../../../../config.php');
require_once($CFG->libdir . '/clilib.php');

use tool_siteguardian\audit\exam_forecast;
use tool_siteguardian\cli\early_exit;
use tool_siteguardian\cli\gate;
use tool_siteguardian\config;

[$options, $unknown] = cli_get_params(
    ['hours' => (string) exam_forecast::HOURS, 'format' => 'text', 'threshold' => '', 'strict' => false, 'help' => false],
    ['h' => 'help']
);
if ($options['help']) {
    cli_writeln("Expects how many learners will take a quiz at the same time. Nothing is changed.

Options:
  --hours=N        Look so many hours ahead, 1 to " . exam_forecast::HOURS . " (default: " . exam_forecast::HOURS . ")
  --threshold=N    Learners from which a time counts as busy (default: the setting of the plugin)
  --format=FORMAT  text or json (default: text)
  --strict         Code 1 if a time is busy, for example to add servers
  -h, --help       This text

Exit codes: 0 done, 1 busy times (only with --strict), 3 failed

Example:
  php admin/tool/siteguardian/cli/concurrency_forecast.php --hours=48 --format=json");
    early_exit::finish(0);
}
$hours = (string) $options['hours'];
$limit = $options['threshold'] === '' ? (string) config::number('alertexam') : (string) $options['threshold'];
if (
    $unknown || !ctype_digit($hours) || $hours < 1 || $hours > exam_forecast::HOURS || !ctype_digit($limit)
    || !in_array($options['format'], ['text', 'json'], true)
) {
    cli_error('Wrong options, see --help.', early_exit::BROKEN);
}
$report = exam_forecast::calculate(time(), (int) $hours, (int) $limit);
if ($options['format'] === 'json') {
    $steps = [];
    foreach ($report['buckets'] as $i => $count) {
        $steps[] = ['start' => date('c', $report['start'] + $i * exam_forecast::STEP), 'learners' => $count];
    }
    $moment = fn($row) => array_merge($row, array_map(
        fn($time) => date('c', $time),
        array_intersect_key($row, ['start' => 0, 'from' => 0, 'to' => 0])
    ), ['courses' => (object) $row['courses']]);
    cli_writeln(gate::json([
        'hours' => (int) $hours, 'threshold' => (int) $limit, 'peak' => $moment($report['peak']),
        'windows' => array_map($moment, $report['windows']), 'buckets' => $steps,
    ]));
} else {
    $peak = $report['peak'];
    cli_writeln($peak['count'] ? "Peak: {$peak['count']} learners at " . date('Y-m-d H:i', $peak['start']) : 'No quizzes found.');
    foreach ($report['windows'] as $window) {
        $times = date('Y-m-d H:i', $window['from']) . ' to ' . date('Y-m-d H:i', $window['to']);
        cli_writeln("Busy: $times, {$window['count']}");
    }
}
early_exit::finish($options['strict'] && $report['windows'] ? 1 : 0);
