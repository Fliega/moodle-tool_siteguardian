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
 * Downloads a report as CSV, or the configuration as JSON.
 *
 * @package    tool_siteguardian
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../../config.php');

$report = required_param('report', PARAM_ALPHA);

require_login(null, false);
require_sesskey();
require_capability('tool/siteguardian:view', \core\context\system::instance());

if ($report === 'config') {
    // Settings are for administrators only. Secrets are replaced before they get here.
    require_capability('moodle/site:config', \core\context\system::instance());
    $state = \tool_siteguardian\drift\config_state::capture();
    send_file(\tool_siteguardian\cli\gate::json($state) . "\n", 'config-baseline.json', 0, 0, true, true, 'application/json');
    die;
}
\tool_siteguardian\output\csv_report::download($report);
