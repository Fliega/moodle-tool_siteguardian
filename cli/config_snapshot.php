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
 * Writes the configuration to a file for version control, and compares it with such files.
 *
 * @package    tool_siteguardian
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

define('CLI_SCRIPT', true);

// The watch has to come before config.php, which ends with code 1 when the database is not there.
// phpcs:ignore moodle.Files.MoodleInternal.MoodleInternalGlobalState
$startdir = getcwd();
require_once(__DIR__ . '/../classes/cli/early_exit.php');
\tool_siteguardian\cli\early_exit::watch($_SERVER['argv'] ?? [], true);

require(__DIR__ . '/../../../../config.php');
require_once($CFG->libdir . '/clilib.php');

use tool_siteguardian\advice\finding;
use tool_siteguardian\cli\early_exit;
use tool_siteguardian\cli\files;
use tool_siteguardian\cli\gate;
use tool_siteguardian\drift\config_baseline;
use tool_siteguardian\drift\config_diff;
use tool_siteguardian\drift\config_state;

[$options, $names] = cli_get_params(
    [
        'export' => false, 'diff' => '', 'compare' => false, 'pin' => '', 'ignore-keys' => '', 'format' => '', 'strict' => false,
        'help' => false,
    ],
    ['h' => 'help']
);
$modes = array_filter([$options['export'], $options['diff'] !== '', $options['compare'], $options['pin'] !== '']);
if ($options['help'] || !$modes) {
    cli_writeln("Finds changes in settings, roles, plugins that are switched on, services and logins.

Options:
  --export            Print the configuration of this site as JSON
  --diff=FILE         Compare a file with this site
  --diff=approved     Compare the approved configuration with this site
  --compare OLD NEW   Compare two files, for example of a test site and of the live site
  --ignore-keys=LIST  Names that do not matter, with commas between them. * stands for any text
  --pin=current       Approve the present configuration. The nightly scan reports every change from then on
  --pin=FILE          Approve the configuration in a file
  --pin=HASH          Approve a configuration by its SHA-256. You then learn that something changed, but not what
  --format=FORMAT     text, json, github (annotations) or sarif (default: text)
  --strict            Code 1 if there are differences
  -h, --help          This text

Passwords, tokens and keys never appear. Fingerprints take their place, and only this site can compare them. Other values, such
as email addresses of the support, are part of the file: keep it in a private repository.
The formats github and sarif name the settings, but not their values, because many people can read those logs.

Exit codes: 0 done, 1 differences (only with --strict), 3 failed

Examples:
  php admin/tool/siteguardian/cli/config_snapshot.php --export > config-baseline.json
  php admin/tool/siteguardian/cli/config_snapshot.php --diff=config-baseline.json --strict --format=github
  php admin/tool/siteguardian/cli/config_snapshot.php --compare staging.json prod.json --ignore-keys=\"wwwroot,noreplyaddress\"");
    early_exit::finish($options['help'] ? 0 : early_exit::BROKEN);
}
$format = $options['format'] === '' ? ($options['export'] ? 'json' : 'text') : (string) $options['format'];
if (
    count($modes) !== 1 || count($names) !== ($options['compare'] ? 2 : 0) || !in_array($format, gate::FORMATS, true)
    || $options['export'] && $format !== 'json'
) {
    cli_error('These options do not fit together, see --help.', early_exit::BROKEN);
}

$read = fn($path) => config_diff::read(files::read((string) $path, $startdir, config_diff::MAXBYTES));
try {
    if ($options['export']) {
        cli_writeln(gate::json(config_state::capture()));
        early_exit::finish(0);
    }
    if ($options['pin'] !== '') {
        $pin = (string) $options['pin'];
        $state = match (true) {
            $pin === 'current' => config_state::capture(),
            (bool) preg_match('/^[0-9a-f]{64}$/', $pin) => $pin,
            default => $read($pin),
        };
        config_baseline::pin($state, 0);
        cli_writeln('Approved: ' . config_baseline::pinned()['metrics']['hash']);
        early_exit::finish(0);
    }
    $ignore = array_filter(array_map('trim', explode(',', (string) $options['ignore-keys'])));
    if ($options['compare']) {
        [$old, $new] = array_map($read, $names);
    } else if ($options['diff'] === 'approved') {
        $old = config_baseline::pinned()['metrics']['state'] ?? null;
        if (!$old) {
            cli_error('No configuration is approved yet, or only its hash is known.', early_exit::BROKEN);
        }
        $new = config_state::capture();
    } else {
        $old = $read($options['diff']);
        $new = config_state::capture();
    }
    $items = config_diff::compare($old, $new, $ignore);
} catch (\moodle_exception $e) {
    cli_error($e->getMessage(), early_exit::BROKEN);
}

if ($format === 'json') {
    cli_writeln(gate::json([
        'different' => count($items),
        'samekey' => $old['secretkey'] === $new['secretkey'],
        'items' => $items,
    ]));
} else if (in_array($format, ['github', 'sarif'], true)) {
    gate::write(array_map(fn($item) => new finding(
        config_diff::is_right($item) ? 'rights_changed' : 'setting_changed',
        finding::ERROR,
        ['name' => $item->section . ': ' . $item->key, 'change' => get_string('change_' . $item->change, 'tool_siteguardian')]
    ), $items), $format, 'config_snapshot');
} else {
    $marks = ['added' => '+', 'removed' => '-', 'changed' => '~'];
    foreach ($items as $item) {
        $json = fn($value) => json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        $values = match ($item->change) {
            'added' => $json($item->new),
            'removed' => $json($item->old),
            default => $json($item->old) . ' -> ' . $json($item->new),
        };
        $name = trim($json($item->section . ': ' . $item->key), '"');
        cli_writeln($marks[$item->change] . ' ' . $name . ' = ' . $values . ($item->important ? '   (important)' : ''));
    }
    cli_writeln($items ? 'Differences: ' . count($items) : 'No differences.');
    if ($old['secretkey'] !== $new['secretkey']) {
        cli_writeln('These are two sites. Passwords and keys were only compared for being there or not.');
    }
}
early_exit::finish($options['strict'] && $items ? 1 : 0);
