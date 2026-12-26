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
 * Dashboard.
 *
 * @package    tool_siteguardian
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../../config.php');
require_once($CFG->libdir . '/adminlib.php');

$tab = optional_param('tab', 'overview', PARAM_ALPHA);
$page = optional_param('page', 0, PARAM_INT);
$target = optional_param('target', 0, PARAM_INT);
if (!isset(\tool_siteguardian\output\dashboard::TABS[$tab])) {
    $tab = 'overview';
}

// Checks the login and the capability tool/siteguardian:view.
$url = new moodle_url('/admin/tool/siteguardian/index.php', ['tab' => $tab]);
admin_externalpage_setup('tool_siteguardian', '', ['tab' => $tab], $url);
$context = \core\context\system::instance();

if ($target) {
    require_sesskey();
    require_capability('tool/siteguardian:managepolicies', $context);
    if (in_array($target, \tool_siteguardian\audit\plugin_scanner::targets(), true)) {
        set_config('targetbranch', $target, 'tool_siteguardian');
        \tool_siteguardian\audit\scan_runner::run('upgrade');
    }
    redirect($url);
}

$PAGE->set_title(get_string('pluginname', 'tool_siteguardian'));
$PAGE->set_heading(get_string('pluginname', 'tool_siteguardian'));
$PAGE->requires->js_call_amd('tool_siteguardian/dashboard', 'init');
$modules = ['storage' => 'storage_forensics', 'lifecycle' => 'lifecycle_rules', 'triage' => 'ai_triage'];
if (isset($modules[$tab])) {
    $PAGE->requires->js_call_amd('tool_siteguardian/' . $modules[$tab], 'init');
}

$output = $PAGE->get_renderer('tool_siteguardian');
echo $output->header();
echo $output->render(new \tool_siteguardian\output\dashboard($tab, $url, max(0, $page)));
echo $output->footer();
