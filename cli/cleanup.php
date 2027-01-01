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
 * Previews a cleanup or runs it.
 *
 * @package    tool_siteguardian
 * @copyright  2026 Fliega {@link http://fliega.com}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

define('CLI_SCRIPT', true);

require(__DIR__ . '/../../../../config.php');
require_once($CFG->libdir . '/clilib.php');

use tool_siteguardian\cli\gate;
use tool_siteguardian\lifecycle\cleanup_executor;
use tool_siteguardian\lifecycle\policy;

[$options, $unknown] = cli_get_params(
    ['policy' => '', 'dry-run' => false, 'force' => false, 'limit' => 0, 'format' => 'table', 'help' => false],
    ['h' => 'help', 'p' => 'policy']
);
if ($unknown) {
    cli_error(get_string('cliunknowoption', 'admin', implode("\n  ", $unknown)), 2);
}
$simple = ['orphaned_drafts', 'expired_recyclebin', 'missing_files'];
if ($options['help'] || $options['policy'] === '') {
    cli_writeln("Previews a cleanup, or runs it with --force.

Options:
  --policy=NAME    " . implode(', ', $simple) . ",
                   or the number of a policy from the dashboard
  --dry-run        Only show what would be done (this is the default)
  --force          Do it
  --limit=N        At most this many changes (default: the setting for one run)
  --format=FORMAT  table or json (default: table)
  -h, --help       This text

Exit codes: 0 done, 1 something could not be changed, 2 wrong options

Policies:");
    foreach (policy::all() as $policy) {
        cli_writeln("  {$policy->record->id}  " . gate::line($policy->record->name) . ' (' . $policy->record->actionstage . ', '
            . ($policy->is_effective() ? 'on' : 'off') . ')');
    }
    exit($options['help'] ? 0 : 2);
}
if ($options['dry-run'] && $options['force']) {
    cli_error('Use either --dry-run or --force.', 2);
}
$limit = (string) $options['limit'];
if (!in_array($options['format'], ['table', 'json'], true) || !ctype_digit($limit)) {
    cli_error('Unknown format or limit, see --help.', 2);
}

$policy = null;
$name = (string) $options['policy'];
if (ctype_digit($name)) {
    $policy = policy::find((int) $name);
    if (!$policy) {
        cli_error('There is no policy with this number.', 2);
    }
    $name = $policy->action();
} else if (!in_array($name, $simple, true)) {
    cli_error('Unknown policy, see --help.', 2);
}
if ($options['force'] && $policy && !$policy->is_effective()) {
    cli_error('This policy is switched off. Switch it on in the dashboard after its preview.', 2);
}

$limit = (int) $options['limit'];
if ($options['force']) {
    $result = cleanup_executor::run($name, $policy, $limit);
    $values = [
        'policy' => $name, 'dryrun' => false, 'done' => $result->done, 'failed' => $result->failed, 'freedbytes' => $result->bytes,
    ];
    foreach ($result->errors as $error) {
        cli_problem(gate::line($error));
    }
} else {
    $preview = cleanup_executor::preview($name, $policy, 0, null, $limit);
    $values = [
        'policy' => $name, 'dryrun' => true, 'matching' => $preview->total, 'matchingbytes' => $preview->totalbytes,
        'nextrun' => count($preview->candidates), 'nextrunbytes' => $preview->bytes, 'protected' => array_sum($preview->skipped),
    ];
}
if ($options['format'] === 'json') {
    cli_writeln(json_encode($values, JSON_PRETTY_PRINT));
} else {
    \tool_siteguardian\cli_output::table($values);
}
exit(empty($values['failed']) ? 0 : 1);
