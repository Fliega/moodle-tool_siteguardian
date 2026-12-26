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

// Has to come before config.php, which ends with code 1 when the database is not there.
// phpcs:ignore moodle.Files.MoodleInternal.MoodleInternalGlobalState
require_once(__DIR__ . '/../classes/cli/early_exit.php');
\tool_siteguardian\cli\early_exit::watch($_SERVER['argv'] ?? []);

require(__DIR__ . '/../../../../config.php');
require_once($CFG->libdir . '/clilib.php');

use tool_siteguardian\advice\advisor;
use tool_siteguardian\audit\queue_monitor;
use tool_siteguardian\audit\scan_runner;
use tool_siteguardian\audit\snapshot_store;
use tool_siteguardian\cli\early_exit;
use tool_siteguardian\cli\gate;
use tool_siteguardian\cli_output;

$names = scan_runner::names();
[$options, $unknown] = cli_get_params(
    [
        'section' => 'all', 'format' => 'text', 'cached' => false, 'strict' => false, 'fail-on-warn' => false,
        'max-missing-files' => '0', 'help' => false,
    ],
    ['h' => 'help']
);
if ($unknown) {
    cli_error(get_string('cliunknowoption', 'admin', implode("\n  ", $unknown)), 2);
}
if ($options['help']) {
    cli_writeln("Scans the site. Nothing is changed.

Options:
  --section=NAME   all, " . implode(', ', $names) . " (default: all)
  --format=FORMAT  text, json, github (annotations) or sarif (default: text)
  --cached         Print the last results without a new scan
  --strict         Use the exit codes for pipelines, see below
  --fail-on-warn   Like --strict, but warnings give code 2
  --max-missing-files=N  Accept so many files that are missing on the disk (default: 0)
  -h, --help       This text

Exit codes: 0 no findings, 1 findings that need attention, 2 wrong options
With --strict: 0 passed, 1 errors, 2 warnings (only with --fail-on-warn), 3 the script could not do its work

Example:
  php admin/tool/siteguardian/cli/audit.php --section=all --format=json
  php admin/tool/siteguardian/cli/audit.php --cached --strict --format=github");
    early_exit::finish(0);
}
$strict = $options['strict'] || $options['fail-on-warn'];
$maxmissing = (string) $options['max-missing-files'];
if (
    !in_array($options['format'], gate::FORMATS, true) || !in_array($options['section'], ['all', ...$names], true)
    || !ctype_digit($maxmissing)
) {
    cli_error('Unknown section, format or number, see --help.', 2);
}

$report = ['site' => $CFG->wwwroot, 'moodle' => $CFG->release, 'sections' => []];
foreach ($options['section'] === 'all' ? $names : [$options['section']] as $name) {
    $snapshot = $options['cached'] ? snapshot_store::latest($name) : scan_runner::run($name);
    if ($strict && !$snapshot) {
        // A gate must not pass because nothing was looked at.
        cli_error("There is no result for '$name' yet. Run the script without --cached first.", early_exit::BROKEN);
    }
    $report['sections'][$name] = $snapshot
        ? ['time' => date('c', $snapshot['timecreated'])] + $snapshot['metrics']
        : null;
}
$report['summary'] = cli_output::summary($report['sections']);
$findings = advisor::from_sections($report['sections'], (int) $maxmissing);
if ($options['section'] === 'all') {
    array_unshift($findings, ...advisor::copy());
}
if (isset($report['sections']['tasks'])) {
    array_push($findings, ...advisor::queue(queue_monitor::read()));
}
$report['findings'] = gate::rows($findings);

if (in_array($options['format'], ['github', 'sarif'], true)) {
    gate::write($findings, $options['format'], 'audit');
} else if ($options['format'] === 'json') {
    cli_writeln(gate::json($report));
} else {
    cli_output::table($report['summary']);
    cli_writeln($findings ? "\n" . gate::text($findings) : '');
}
early_exit::finish($strict
    ? gate::exit_code($findings, (bool) $options['fail-on-warn'])
    : (int) $report['summary']['needsattention']);
