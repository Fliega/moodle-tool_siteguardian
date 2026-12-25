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
 * Runs the scans and prints their results, for monitoring and scripts.
 *
 * @package    tool_siteguardian
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

define('CLI_SCRIPT', true);

require(__DIR__ . '/../../../../config.php');
require_once($CFG->libdir . '/clilib.php');

use tool_siteguardian\audit\scan_runner;
use tool_siteguardian\audit\snapshot_store;
use tool_siteguardian\cli_output;

$names = scan_runner::names();
[$options, $unknown] = cli_get_params(
    ['section' => 'all', 'format' => 'table', 'cached' => false, 'help' => false],
    ['h' => 'help']
);
if ($unknown) {
    cli_error(get_string('cliunknowoption', 'admin', implode("\n  ", $unknown)), 2);
}
if ($options['help']) {
    cli_writeln("Scans the site. Nothing is changed.

Options:
  --section=NAME   all, " . implode(', ', $names) . " (default: all)
  --format=FORMAT  table or json (default: table)
  --cached         Print the last results without a new scan
  -h, --help       This text

Exit codes: 0 no findings, 1 findings that need attention, 2 wrong options

Example:
  php admin/tool/siteguardian/cli/audit.php --section=all --format=json");
    exit(0);
}
if (!in_array($options['format'], ['table', 'json'], true) || !in_array($options['section'], ['all', ...$names], true)) {
    cli_error('Unknown section or format, see --help.', 2);
}

$report = ['site' => $CFG->wwwroot, 'moodle' => $CFG->release, 'sections' => []];
foreach ($options['section'] === 'all' ? $names : [$options['section']] as $name) {
    $snapshot = $options['cached'] ? snapshot_store::latest($name) : scan_runner::run($name);
    $report['sections'][$name] = $snapshot
        ? ['time' => date('c', $snapshot['timecreated'])] + $snapshot['metrics']
        : null;
}
$report['summary'] = cli_output::summary($report['sections']);

if ($options['format'] === 'json') {
    cli_writeln(json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
} else {
    cli_output::table($report['summary']);
}
exit($report['summary']['needsattention'] ? 1 : 0);
