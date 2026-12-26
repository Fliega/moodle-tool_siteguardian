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

// Has to come before config.php, which ends with code 1 when the database is not there.
// phpcs:ignore moodle.Files.MoodleInternal.MoodleInternalGlobalState
require_once(__DIR__ . '/../classes/cli/early_exit.php');
\tool_siteguardian\cli\early_exit::watch($_SERVER['argv'] ?? []);

require(__DIR__ . '/../../../../config.php');
require_once($CFG->libdir . '/clilib.php');

use tool_siteguardian\advice\advisor;
use tool_siteguardian\audit\db_health;
use tool_siteguardian\audit\plugin_risk;
use tool_siteguardian\audit\plugin_scanner;
use tool_siteguardian\cli\early_exit;
use tool_siteguardian\cli\gate;

[$options, $unknown] = cli_get_params(
    [
        'target' => plugin_scanner::branch_name(plugin_scanner::default_target()), 'format' => 'text', 'strict' => false,
        'fail-on-warn' => false, 'max-risk' => (string) (plugin_risk::LEVELS['high'] - 1), 'help' => false,
    ],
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
  --format=FORMAT  text, json, github (annotations) or sarif (default: text)
  --strict         Use the exit codes for pipelines, see below
  --fail-on-warn   Like --strict, but warnings give code 2
  --max-risk=N     Highest risk score of a plugin that does not stop a pipeline, 0 to 100 (default: 49)
  -h, --help       This text

Exit codes: 0 ready, 1 something stops the upgrade, 2 wrong options
With --strict: 0 passed, 1 errors (also tables that differ), 2 warnings (only with --fail-on-warn),
3 the script could not do its work

Example:
  php admin/tool/siteguardian/cli/upgrade_check.php --target=5.3 --strict --format=github");
    early_exit::finish(0);
}
$maxrisk = (string) $options['max-risk'];
if ($target === null || !in_array($options['format'], gate::FORMATS, true) || !ctype_digit($maxrisk) || $maxrisk > 100) {
    cli_error('Unknown target, format or number, see --help.', 2);
}

$report = plugin_scanner::check($target);
$report['database'] = db_health::scan($target);
$environment = $report['environment'];
$findings = advisor::from_sections(['upgrade' => $report, 'database' => $report['database']]);
$findings = array_values(array_filter(
    $findings,
    fn($finding) => $finding->rule !== 'plugin_risk' || $finding->values['score'] > (int) $maxrisk
));
$stopped = $report['blockers'] || $environment['known'] && !$environment['passed'];
$code = $options['strict'] || $options['fail-on-warn']
    ? gate::exit_code($findings, (bool) $options['fail-on-warn'])
    : (int) $stopped;

if (in_array($options['format'], ['github', 'sarif'], true)) {
    gate::write($findings, $options['format'], 'upgrade_check');
    early_exit::finish($code);
}
if ($options['format'] === 'json') {
    cli_writeln(gate::json($report + ['ready' => !$stopped, 'findings' => gate::rows($findings)]));
    early_exit::finish($code);
}
foreach ($report['plugins'] as $row) {
    cli_writeln(sprintf(
        '%-40s %-14s %-12s uses: %-8s privacy: %-9s risk: %-3d %-9s%s',
        $row['component'],
        $row['verdict'],
        $row['supported'] ?: '-',
        $row['usage'] ?? '?',
        $row['privacy'],
        $row['risk']['score'],
        $row['risk']['level'],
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
if ($findings) {
    cli_writeln("\n" . gate::text($findings));
}
early_exit::finish($code);
