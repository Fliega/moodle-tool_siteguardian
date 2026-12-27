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
 * Takes the people, the secrets and the ways out of a copy of a site.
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

use tool_siteguardian\cli\early_exit;
use tool_siteguardian\cli\gate;
use tool_siteguardian\lifecycle\audit_log;
use tool_siteguardian\staging\guard;
use tool_siteguardian\staging\sanitizer;

[$options, $unknown] = cli_get_params(
    [
        'target-wwwroot' => '', 'source-wwwroot' => '', 'confirm-non-prod' => false, 'allowlist-users' => '', 'dry-run' => false,
        'help' => false,
    ],
    ['h' => 'help']
);
if ($options['help'] || $unknown) {
    cli_writeln('Changes a copy of a site into one for tests: other names, no secrets, no way out. This cannot be undone.

Run it on the copy only, before anybody opens it and before cron runs:
  1. Import the database. In config.php of the copy set its own database, address and data folder, its own Redis or Memcached,
     and $CFG->noemailever = true; Copy the data folder without cache, localcache, sessions, temp and trashdir.
  2. Run this script with --dry-run, read the list, then run it without.

Options:
  --target-wwwroot=URL    Address of the copy, exactly as in its config.php
  --confirm-non-prod      You confirm that this is not the real site
  --allowlist-users=LIST  Usernames that stay as they are, with their passwords, separated by commas: your testers
  --source-wwwroot=URL    Old address in texts (default: the addresses of the real site from the settings)
  --dry-run               Count only, change nothing
  -h, --help              This text

It refuses to run on the real site: if the address is that of the real site, if SITEGUARDIAN_PROD=1 or
$CFG->tool_siteguardian_production = true is set, or if somebody used the database in the last 10 minutes.

What stays: files, and what people have written into courses, such as posts, submissions and comments. They can hold names.
Backups of courses with users stay too. The copy still needs protection.

Exit codes: 0 done, 3 refused or failed

Example:
  php admin/tool/siteguardian/cli/sanitize_for_staging.php --target-wwwroot=https://staging.example.edu --confirm-non-prod \
    --allowlist-users=admin,tester');
    early_exit::finish($unknown ? early_exit::BROKEN : 0);
}
$dryrun = (bool) $options['dry-run'];
$problems = guard::problems((string) $options['target-wwwroot'], time());
if (!$dryrun && $options['confirm-non-prod'] !== true) {
    $problems[] = '--confirm-non-prod is missing.';
}
$source = rtrim((string) $options['source-wwwroot'], '/');
if ($source !== '' && !preg_match('~^https?://[^\s*]{4,}$~', $source)) {
    $problems[] = '--source-wwwroot is not an address.';
}
if ($problems) {
    cli_error("Nothing was changed:\n- " . implode("\n- ", $problems), early_exit::BROKEN);
}
$sources = $source !== '' ? [$source] : preg_grep('~^https?://[^\s*]{4,}$~', guard::production());
try {
    $names = array_filter(array_map('trim', explode(',', (string) $options['allowlist-users'])), 'strlen');
    $sanitizer = new sanitizer($names);
    $total = $idle = 0;
    foreach ($sanitizer->run($dryrun, $sources) as $step => $count) {
        if (!$count) {
            $idle++;
            continue;
        }
        cli_writeln(str_pad(number_format($count, 0, '.', ' '), 14, ' ', STR_PAD_LEFT) . "  $step");
        $total += $count;
    }
} catch (\Throwable $e) {
    cli_error($e->getMessage() . "\nNot finished. Repair the cause and run the script again.", early_exit::BROKEN);
}
cli_writeln("$idle more steps had nothing to do.\n");
if (!$names) {
    cli_writeln('No tester was named, so nobody can log in. Use: php admin/cli/reset_password.php');
}
foreach (sanitizer::forced_secrets() as $name) {
    cli_writeln('config.php still holds a secret, change it there: ' . gate::line($name));
}
foreach (sanitizer::unknown_columns() as $name) {
    cli_writeln("Column of an additional plugin, look at it yourself: $name");
}
foreach (sanitizer::personal_folders() as $name) {
    cli_writeln("Folder of the data folder that can hold names of people, empty it before the site is opened: $name");
}
foreach ($sources as $address) {
    if (str_contains($CFG->wwwroot, $address)) {
        cli_writeln("Texts still hold this address, because the new address contains it: $address");
    }
}
cli_writeln('Files, posts, submissions and other texts of people were not changed. Protect this copy.');
if ($dryrun) {
    cli_writeln('Dry run: nothing was changed.');
    early_exit::finish(0);
}
audit_log::add('sanitize', 'Copy for tests', $total, 0, false, 0);
if (empty($CFG->config_php_settings['noemailever'])) {
    cli_writeln('E-mail is switched off in the database. Also add $CFG->noemailever = true; to config.php, so that it stays off.');
}
early_exit::finish(0);
