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
 * Moves old rows of the logs from the database into compressed files.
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
use tool_siteguardian\lifecycle\log_archiver;

[$options, $unknown] = cli_get_params(
    ['table' => 'all', 'months' => '12', 'batch' => '1000', 'execute' => false, 'verify' => false, 'help' => false],
    ['h' => 'help']
);
$tables = array_keys(log_archiver::TABLES);
if ($options['help']) {
    cli_writeln("Moves old rows of the logs into compressed files with checksums. Without --execute nothing is changed.

Options:
  --table=NAME   all, " . implode(', ', $tables) . " (default: all)
  --months=N     Move rows that are older than N months, at least " . log_archiver::MINMONTHS . " (default: 12)
  --batch=N      Rows that are deleted at once, 1 to 5000 (default: 1000)
  --execute      Move the rows
  --verify       Read all files again and compare them with their checksums
  -h, --help     This text

A row is deleted only after its file was written, closed, read again and compared. A run that was interrupted can be started again.
The files are in " . ($CFG->tool_siteguardian_archivedir ?? $CFG->dataroot . '/siteguardian_archive') . "
They hold personal data of the log: protect and delete them like a backup. Reports no longer show the moved rows.

Exit codes: 0 done, 3 failed

Example:
  php admin/tool/siteguardian/cli/archive_logs.php --months=12 --execute");
    early_exit::finish(0);
}
$chosen = $options['table'] === 'all' ? $tables : [$options['table']];
$months = (string) $options['months'];
$batch = (string) $options['batch'];
if (
    $unknown || array_diff($chosen, $tables) || !ctype_digit($months) || $months < log_archiver::MINMONTHS || $months > 600
    || !ctype_digit($batch) || $batch < 1 || $batch > 5000
) {
    cli_error('Wrong options, see --help.', early_exit::BROKEN);
}
try {
    if ($options['verify']) {
        foreach (array_keys(log_archiver::files()) as $name) {
            cli_writeln("$name: " . log_archiver::verify($name)['rows'] . ' rows, unchanged');
        }
        early_exit::finish(0);
    }
    foreach ($chosen as $table) {
        $archiver = new log_archiver($table, time() - (int) $months * 30 * DAYSECS, (int) $batch, log_archiver::ROWS);
        if (!$options['execute']) {
            cli_writeln("$table: " . $archiver->count() . ' rows would be moved. Add --execute to do it.');
            continue;
        }
        $result = $archiver->run(0, 'cli_writeln');
        cli_writeln("$table: {$result['rows']} rows in {$result['files']} files, " . display_size($result['bytes']));
    }
} catch (\Exception $e) {
    cli_error($e->getMessage(), early_exit::BROKEN);
}
early_exit::finish(0);
