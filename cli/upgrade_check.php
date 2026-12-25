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
 * Checks additional plugins, the database and the requirements before an upgrade.
 *
 * @package    tool_siteguardian
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

define('CLI_SCRIPT', true);

require(__DIR__ . '/../../../../config.php');
require_once($CFG->libdir . '/clilib.php');

use tool_siteguardian\audit\db_health;
use tool_siteguardian\audit\plugin_scanner;

[$options, $unknown] = cli_get_params(
    ['target' => plugin_scanner::branch_name(plugin_scanner::default_target()), 'format' => 'table', 'help' => false],
    ['h' => 'help', 't' => 'target']
);
if ($unknown) {
    cli_error(get_string('cliunknowoption', 'admin', implode("\n  ", $unknown)), 2);
}
$targets = array_map([plugin_scanner::class, 'branch_name'], plugin_scanner::targets());
$target = plugin_scanner::parse_target((string) $options['target']);
if ($options['help']) {
    cli_writeln("Checks whether the site is ready for another version of Moodle. Nothing is changed.

Options:
  --target=VERSION " . implode(', ', $targets) . " (default: "
    . plugin_scanner::branch_name(plugin_scanner::default_target()) . ")
  --format=FORMAT  table or json (default: table)
  -h, --help       This text

Exit codes: 0 ready, 1 something stops the upgrade, 2 wrong options");
    exit(0);
}
if ($target === null || !in_array($options['format'], ['table', 'json'], true)) {
    cli_error('Unknown target or format, see --help.', 2);
}

$report = plugin_scanner::check($target);
$report['database'] = db_health::scan();
$environment = $report['environment'];
$stopped = $report['blockers'] || $environment['known'] && !$environment['passed'];

if ($options['format'] === 'json') {
    cli_writeln(json_encode($report + ['ready' => !$stopped], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    exit($stopped ? 1 : 0);
}
foreach ($report['plugins'] as $row) {
    cli_writeln(sprintf(
        '%-40s %-14s %-12s uses: %-8s privacy: %-9s%s',
        $row['component'],
        $row['verdict'],
        $row['supported'] ?: '-',
        $row['usage'] ?? '?',
        $row['privacy'],
        $row['drift'] ? ' tables differ: ' . count($row['drift']) : ''
    ));
}
cli_writeln('');
\tool_siteguardian\cli_output::table([
    'target' => plugin_scanner::branch_name($report['target']),
    'plugins' => $report['total'],
    'ready' => $report['score'] . ' %',
    'blockers' => $report['blockers'],
    'unused' => $report['unused'],
    'withoutprivacy' => $report['noprivacy'],
    'databaseproblems' => $report['database']['problems'],
    'requirements' => $environment['known'] ? ($environment['passed'] ? 'met' : 'not met') : 'not known to this version of Moodle',
]);
foreach ($environment['problems'] as $problem) {
    $versions = $problem['needed'] === '' ? '' : ': ' . $problem['needed'] . ' needed, ' . ($problem['current'] ?: '-') . ' found';
    cli_writeln('  ' . $problem['name'] . $versions . ($problem['required'] ? '' : ' (recommended)'));
}
exit($stopped ? 1 : 0);
