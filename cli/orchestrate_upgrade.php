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
 * Leads an upgrade from the checks to the open site.
 *
 * @package    tool_siteguardian
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

define('CLI_SCRIPT', true);
// Before the upgrade the code is newer than the database, so nothing may get into the caches. The checks at the end need them.
define('CACHE_DISABLE_ALL', !in_array('--verify-only', $_SERVER['argv'] ?? [], true));

// The watch has to come before config.php, which ends with code 1 when the database is not there.
// phpcs:ignore moodle.Files.MoodleInternal.MoodleInternalGlobalState
require_once(__DIR__ . '/../classes/cli/early_exit.php');
\tool_siteguardian\cli\early_exit::watch($_SERVER['argv'] ?? [], true);

require(__DIR__ . '/../../../../config.php');
require_once($CFG->libdir . '/clilib.php');

use tool_siteguardian\audit\plugin_scanner;
use tool_siteguardian\cli\early_exit;
use tool_siteguardian\cli\process;
use tool_siteguardian\upgrade\orchestrator;
use tool_siteguardian\upgrade\preflight;
use tool_siteguardian\upgrade\verifier;

[$options, $unknown] = cli_get_params(
    [
        'target' => '', 'drain-timeout' => '300', 'backup-verified' => false, 'accept' => '', 'check-only' => false,
        'verify-only' => false, 'help' => false,
    ],
    ['h' => 'help', 't' => 'target']
);
if ($options['help'] || $unknown) {
    cli_writeln('Upgrades Moodle in the right order. Put the new code in place first, then run this as the user of the web server.

  1. Checks plugins, tables, requirements and the backup
  2. Closes the site and waits for running tasks
  3. Runs admin/cli/upgrade.php
  4. Empties the caches and checks version, tables, database, caches, locks and data folder
  5. Opens the site, but only if everything has passed

If something is wrong before step 3, nothing was changed and the site is opened again. After that the site stays closed, and
you get the steps to go on or back. The same command can be run again.

Options:
  --target=VERSION     Version of the new code, for example 5.3
  --backup-verified    You confirm that there is a backup that can be restored
  --drain-timeout=N    Wait N seconds for running tasks, 0 to 7200 (default: 300)
  --accept=RULES       Go on in spite of these findings: ' . implode(', ', preflight::ACCEPTABLE) . '
  --check-only         Only step 1 without the backup
  --verify-only        Only the checks of step 4
  -h, --help           This text

Instead of --backup-verified, config.php can name a script that checks the backup and ends with code 0:
  $CFG->tool_siteguardian_backupcheck = \'/usr/local/bin/check-backup\';

Exit codes: 0 done or nothing to do, 1 stopped before any change, 3 wrong options or broken,
4 failed and the site stays closed

Example:
  sudo -u www-data php admin/tool/siteguardian/cli/orchestrate_upgrade.php --target=5.3 --drain-timeout=300 --backup-verified');
    early_exit::finish($unknown ? early_exit::BROKEN : 0);
}
$target = plugin_scanner::parse_target((string) $options['target']);
$timeout = (string) $options['drain-timeout'];
$accepted = array_filter(array_map('trim', explode(',', (string) $options['accept'])), 'strlen');
if ($target === null || !ctype_digit($timeout) || $timeout > 7200 || array_diff($accepted, preflight::ACCEPTABLE)) {
    cli_error('Wrong options, see --help.', early_exit::BROKEN);
}
if ($options['verify-only']) {
    $result = verifier::check($target);
    foreach (['errors' => 'ERROR', 'warnings' => 'Warning'] as $kind => $label) {
        foreach ($result[$kind] as $text) {
            cli_writeln("$label $text");
        }
    }
    early_exit::finish($result['errors'] ? 1 : 0);
}
if ($options['check-only']) {
    $found = preflight::findings($target, $accepted);
    foreach (['errors' => 'ERROR', 'warnings' => 'Warning'] as $kind => $label) {
        foreach ($found[$kind] as $finding) {
            cli_writeln("$label {$finding->rule}: " . $finding->message());
        }
    }
    cli_writeln(count($found['errors']) . ' errors, ' . count($found['warnings']) . ' warnings.');
    early_exit::finish($found['errors'] ? 1 : 0);
}

$journal = orchestrator::folder() . '/upgrade-' . date('Ymd-His') . '.log';
// After the line above, which sets the mask of Moodle again.
$mask = umask(0077);
$handle = fopen($journal, 'a');
umask($mask);
if (!$handle) {
    cli_error("The journal $journal cannot be written.", early_exit::BROKEN);
}
$log = function (string $step, string $message) use ($handle) {
    $line = date('c') . " [$step] $message";
    fwrite($handle, "$line\n");
    cli_writeln($line);
};
$runner = fn(array $command): int => process::run($command, fn(string $line) => $log('output', $line));
$log('start', 'Upgrade to Moodle ' . plugin_scanner::branch_name($target) . ", journal: $journal");
if (function_exists('posix_geteuid') && posix_geteuid() !== fileowner($CFG->dataroot)) {
    $log('start', 'Warning: this is not the user who owns the data folder. New files may not be readable for the web server.');
}
$orchestrator = new orchestrator($target, (int) $timeout, (bool) $options['backup-verified'], $accepted, $runner, $log);
$code = $orchestrator->run();
$log('end', ['Done.', 'Stopped before any change.', 'Failed. The site stays closed.'][$code]);
early_exit::finish($code);
