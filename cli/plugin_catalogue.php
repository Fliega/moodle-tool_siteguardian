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
 * Hands over the release dates of plugins to a site without access to the internet.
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

use tool_siteguardian\audit\plugin_catalogue;
use tool_siteguardian\cli\early_exit;
use tool_siteguardian\cli\files;
use tool_siteguardian\cli\gate;

[$options, $unknown] = cli_get_params(['export' => false, 'import' => '', 'help' => false], ['h' => 'help']);
if ($options['help'] || $unknown || $options['export'] === ($options['import'] !== '')) {
    cli_writeln('Hands over what one site knows about plugins to another site that has no access to the internet.

Options:
  --export       Print the last release of each additional plugin as JSON
  --import=FILE  Use such a file for the risk score of plugins
  -h, --help     This text

Each entry has the date of the last release and, if you know it, a note that the plugin is no longer developed:
  {"format": "siteguardian-plugins", "version": 1,
   "plugins": {"mod_example": {"released": "2023-05-01", "deprecated": true}}}

Exit codes: 0 done, 3 failed');
    early_exit::finish($options['help'] ? 0 : early_exit::BROKEN);
}
try {
    if ($options['export']) {
        cli_writeln(gate::json(plugin_catalogue::export()));
    } else {
        $entries = plugin_catalogue::read(files::read((string) $options['import'], $startdir, plugin_catalogue::MAXBYTES));
        plugin_catalogue::import($entries);
        cli_writeln(count($entries) . ' plugins imported.');
    }
} catch (\moodle_exception $e) {
    cli_error($e->getMessage(), early_exit::BROKEN);
}
early_exit::finish(0);
