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
 * Writes policies and limits to a file for version control, compares the site with such a file, or imports it.
 *
 * @package    tool_siteguardian
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

define('CLI_SCRIPT', true);

// Moodle changes the working folder, so the place from which relative paths count is kept.
// The watch has to come before config.php, which ends with code 1 when the database is not there.
// phpcs:ignore moodle.Files.MoodleInternal.MoodleInternalGlobalState
$startdir = getcwd();
// phpcs:ignore moodle.Files.MoodleInternal.MoodleInternalGlobalState
require_once(__DIR__ . '/../classes/cli/early_exit.php');
\tool_siteguardian\cli\early_exit::watch($_SERVER['argv'] ?? []);

require(__DIR__ . '/../../../../config.php');
require_once($CFG->libdir . '/clilib.php');

use tool_siteguardian\cli\early_exit;
use tool_siteguardian\cli\gate;
use tool_siteguardian\lifecycle\policy_file;
use tool_siteguardian\lifecycle\policy_importer;

[$options, $unknown] = cli_get_params(
    [
        'export' => false, 'import' => '', 'dry-run' => false, 'activate' => false, 'user' => '', 'approve' => '',
        'format' => 'text', 'strict' => false, 'fail-on-warn' => false, 'help' => false,
    ],
    ['h' => 'help']
);
if ($unknown) {
    cli_error(get_string('cliunknowoption', 'admin', implode("\n  ", $unknown)), early_exit::BROKEN);
}
if ($options['help'] || !$options['export'] && $options['import'] === '') {
    cli_writeln("Keeps policies and limits in version control.

Options:
  --export          Print the policies and limits of this site as JSON
  --import=FILE     Bring this site to the state of the file. - reads the standard input.
                    New and changed policies are off afterwards
  --dry-run         Only show the differences between the file and this site
  --fail-on-warn    With --dry-run: code 2 if there are differences
  --activate        Show the previews of the policies that are on in the file, and a code
  --approve=CODE    With --activate: switch these policies on. The code works once, for 30 minutes
  --user=USERNAME   With --activate: who takes the decision. Needs the rights to manage policies and to run cleanups
  --format=FORMAT   text or json (default: text)
  -h, --help        This text

Policies that are missing in the file stay on the site. Passwords and tokens are never part of the file.

Exit codes: 0 done, 2 differences (only with --fail-on-warn), 3 refused or failed

Examples:
  php admin/tool/siteguardian/cli/policies.php --export > policies.json
  php admin/tool/siteguardian/cli/policies.php --import=policies.json --dry-run --fail-on-warn
  php admin/tool/siteguardian/cli/policies.php --import=policies.json
  php admin/tool/siteguardian/cli/policies.php --import=policies.json --activate --user=admin");
    early_exit::finish($options['help'] ? 0 : early_exit::BROKEN);
}
if (
    $options['export'] && $options['import'] !== '' || $options['dry-run'] && $options['activate']
    || ($options['approve'] !== '' || $options['user'] !== '') && !$options['activate']
    || $options['activate'] && $options['user'] === '' || !in_array($options['format'], ['text', 'json'], true)
) {
    cli_error('These options do not fit together, see --help.', early_exit::BROKEN);
}

try {
    if ($options['export']) {
        cli_writeln(policy_file::export());
        early_exit::finish(0);
    }

    $path = (string) $options['import'];
    if ($path === '-') {
        $path = 'php://stdin';
    } else if (!str_starts_with($path, '/') && !preg_match('~^[a-z]:[\\\\/]~i', $path)) {
        $path = $startdir . '/' . $path;
    }
    if ($path !== 'php://stdin' && !is_file($path)) {
        cli_error('There is no such file: ' . $path, early_exit::BROKEN);
    }
    // One byte more than allowed is enough to see that the file is too large.
    $importer = new policy_importer(policy_file::read((string) file_get_contents($path, false, null, 0, 1024 * 1024 + 1)));
    $userid = 0;
    if ($options['activate']) {
        $user = \core_user::get_user_by_username((string) $options['user'], '*', null, MUST_EXIST);
        $userid = (int) $user->id;
        \core\session\manager::set_user($user);
    }

    $changes = $importer->changes();
    $result = ['dryrun' => (bool) $options['dry-run'], 'changes' => array_map(
        fn($change) => array_diff_key((array) $change, ['key' => true]),
        $changes
    )];
    if (!$options['dry-run']) {
        $result['applied'] = $importer->apply($userid);
    }
    if ($options['approve'] !== '') {
        $result['activated'] = $importer->approve((string) $options['approve'], $userid);
    } else if ($options['activate'] && $importer->waiting()) {
        $preview = $importer->preview($userid);
        $result['previews'] = array_map(
            fn($row) => ['matching' => $row->total, 'bytes' => $row->totalbytes, 'protected' => array_sum($row->skipped)],
            $preview->previews
        );
        $result['approve'] = $preview->code;
    } else {
        $result['waiting'] = array_map(fn($policy) => $policy->record->name, $importer->waiting());
    }
} catch (\moodle_exception $e) {
    cli_error($e->getMessage(), early_exit::BROKEN);
}

if ($options['format'] === 'json') {
    cli_writeln(gate::json($result));
} else {
    $marks = ['add' => '+', 'change' => '~', 'off' => '-', 'extra' => '?'];
    foreach ($changes as $change) {
        $line = $marks[$change->action] . ' ' . $change->kind . ' "' . $change->name . '"';
        cli_writeln($line . match ($change->action) {
            'off' => ': switched off',
            'extra' => ': not in the file, stays as it is',
            default => '',
        });
        foreach ($change->fields as $field => [$old, $new]) {
            $json = fn($value) => json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            cli_writeln("    $field: " . $json($old) . ' -> ' . $json($new));
        }
    }
    if (!$changes) {
        cli_writeln('The site is the same as the file.');
    } else if ($options['dry-run']) {
        cli_writeln('Nothing was changed.');
    } else {
        cli_writeln("Changes made: {$result['applied']}");
    }
    foreach ($result['waiting'] ?? [] as $name) {
        cli_writeln("Off, but on in the file: \"$name\". Use --activate to see its preview.");
    }
    foreach ($result['previews'] ?? [] as $name => $row) {
        $size = display_size($row['bytes']);
        cli_writeln("Preview of \"$name\": {$row['matching']} items, $size, {$row['protected']} protected");
    }
    if (isset($result['approve'])) {
        cli_writeln("Nothing is switched on yet. These policies will change or delete such items every night.\n"
            . "To switch them on, run the same command again with --approve={$result['approve']}");
    }
    foreach ($result['activated'] ?? [] as $name) {
        cli_writeln("Switched on: \"$name\"");
    }
}
$differs = $options['dry-run'] && ($changes || !empty($result['waiting']));
early_exit::finish($options['fail-on-warn'] && $differs ? 2 : 0);
