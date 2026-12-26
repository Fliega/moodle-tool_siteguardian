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
 * Adds the dashboard and the settings to the site administration.
 *
 * @package    tool_siteguardian
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

// The category "server" is there for everybody, so managers without the right to configure the site find the dashboard too.
$ADMIN->add('server', new admin_externalpage(
    'tool_siteguardian',
    new lang_string('pluginname', 'tool_siteguardian'),
    new moodle_url('/admin/tool/siteguardian/index.php'),
    'tool/siteguardian:view'
));

if ($hassiteconfig) {
    $settings = new admin_settingpage('tool_siteguardian_settings', new lang_string('settings', 'tool_siteguardian'));
    if ($ADMIN->fulltree) {
        $number = function (string $name) use ($settings) {
            [$default, $min, $max] = \tool_siteguardian\config::limits($name);
            $settings->add(new \tool_siteguardian\admin_setting_number(
                'tool_siteguardian/' . $name,
                new lang_string('setting_' . $name, 'tool_siteguardian'),
                new lang_string('setting_' . $name . '_desc', 'tool_siteguardian', (object) ['min' => $min, 'max' => $max]),
                $default,
                $min,
                $max
            ));
        };
        $heading = function (string $name) use ($settings) {
            $settings->add(new admin_setting_heading(
                'tool_siteguardian/heading_' . $name,
                new lang_string('tab_' . $name, 'tool_siteguardian'),
                ''
            ));
        };

        $heading('storage');
        $number('draftdays');
        $number('largefilemb');
        $number('scanlimit');
        $number('batchsize');
        $number('storagewarning');

        $heading('lifecycle');
        $number('inactivedays');
        $number('recentdays');
        $number('shelldays');
        $settings->add(new admin_setting_configtextarea(
            'tool_siteguardian/shellnames',
            new lang_string('setting_shellnames', 'tool_siteguardian'),
            new lang_string('setting_shellnames_desc', 'tool_siteguardian'),
            "copy\nsandbox\ntest course",
            PARAM_TEXT
        ));
        $number('coursesperrun');
        $settings->add(new admin_setting_configselect(
            'tool_siteguardian/archivetarget',
            new lang_string('setting_archivetarget', 'tool_siteguardian'),
            new lang_string('setting_archivetarget_desc', 'tool_siteguardian'),
            '',
            \tool_siteguardian\lifecycle\archive_exporter::targets()
        ));
        $number('archivedays');

        $heading('security');
        $settings->add(new admin_setting_configtextarea(...[
            'tool_siteguardian/productionurl',
            new lang_string('setting_productionurl', 'tool_siteguardian'),
            new lang_string('setting_productionurl_desc', 'tool_siteguardian'),
            $CFG->wwwroot, PARAM_RAW_TRIMMED, 60, 3,
        ]));
        $number('dormantdays');
        $settings->add(new admin_setting_configcheckbox(
            'tool_siteguardian/rolealerts',
            new lang_string('setting_rolealerts', 'tool_siteguardian'),
            new lang_string('setting_rolealerts_desc', 'tool_siteguardian'),
            1
        ));

        $heading('triage');
        $number('taskdays');
        $number('alertqueueage');
        $number('alertqueuedepth');
        $settings->add(new admin_setting_configcheckbox(
            'tool_siteguardian/enableai',
            new lang_string('setting_enableai', 'tool_siteguardian'),
            new lang_string('setting_enableai_desc', 'tool_siteguardian'),
            1
        ));

        $heading('exams');
        $number('alertexam');
        $number('examhours');

        $select = function (string $name, string $default, array $values) use ($settings) {
            $settings->add(new admin_setting_configselect(
                'tool_siteguardian/' . $name,
                new lang_string('setting_' . $name, 'tool_siteguardian'),
                new lang_string('setting_' . $name . '_desc', 'tool_siteguardian'),
                $default,
                array_combine($values, array_map(
                    fn($value) => new lang_string('setting_' . $name . '_' . $value, 'tool_siteguardian'),
                    $values
                ))
            ));
        };
        $texts = fn(string $name) => [
            'tool_siteguardian/' . $name,
            new lang_string('setting_' . $name, 'tool_siteguardian'),
            new lang_string('setting_' . $name . '_desc', 'tool_siteguardian'),
        ];
        $heading('upgrade');
        $select('cachenodes', 'auto', ['auto', 'one', 'many']);
        $number('logarchivemonths');
        $number('logkeepmonths');

        $heading('monitoring');
        $settings->add(new admin_setting_configcheckbox(...$texts('metricsenabled'), ...[0]));
        $settings->add(new \tool_siteguardian\admin_setting_addresses(...$texts('metricsips'), ...['']));
        $settings->add(new \tool_siteguardian\admin_setting_secret_https(...$texts('webhookurl')));
        $select('webhookformat', 'json', \tool_siteguardian\integration\webhook::FORMATS);
        $settings->add(new admin_setting_encryptedpassword(...$texts('webhooksecret')));
        $select('alertlevel', 'warning', ['warning', 'error']);
        $number('alertrepeat');
        $settings->add(new admin_setting_configcheckbox(...$texts('saas_enabled'), ...[0]));
        $settings->add(new \tool_siteguardian\admin_setting_https(...$texts('saas_endpoint_url'), ...['', PARAM_URL]));
        $settings->add(new \tool_siteguardian\admin_setting_host_token(...$texts('saas_api_token')));
        $settings->add(new admin_setting_configtext(...$texts('saas_instance_label'), ...['', PARAM_ALPHANUMEXT]));
    }
    $ADMIN->add('server', $settings);
}
$settings = null;
