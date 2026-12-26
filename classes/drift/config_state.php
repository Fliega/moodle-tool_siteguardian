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

declare(strict_types=1);

namespace tool_siteguardian\drift;

/**
 * The configuration of the site in a form that can be kept in version control: settings, roles, and what is switched on.
 *
 * The same configuration always gives the same text. Numbers of roles and categories are replaced by their names, because they
 * differ from site to site.
 *
 * @package    tool_siteguardian
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class config_state {
    /** @var string Kind of file */
    public const FORMAT = 'siteguardian-config';

    /** @var int Version of the format */
    public const VERSION = 1;

    /** @var string[] Parts of the state */
    public const SECTIONS = ['config', 'plugins', 'roles', 'filters', 'modules', 'blocks', 'services', 'oauth2'];

    /** @var string[] Settings of Moodle that contain numbers of roles */
    private const ROLESETTINGS = [
        'defaultuserroleid', 'guestroleid', 'notloggedinroleid', 'defaultfrontpageroleid', 'creatornewroleid', 'restorernewroleid',
        'gradebookroles', 'profileroles', 'coursecontact',
    ];

    /** @var string[] Names of the permissions */
    private const PERMISSIONS = [CAP_ALLOW => 'allow', CAP_PREVENT => 'prevent', CAP_PROHIBIT => 'prohibit'];

    /** @var redactor Hides secrets */
    private readonly redactor $redactor;

    /** @var string[] Short names of the roles by id */
    private readonly array $roles;

    /**
     * Constructor.
     */
    private function __construct() {
        global $DB;
        $this->redactor = new redactor();
        $this->roles = $DB->get_records_menu('role', null, 'id', 'id, shortname');
    }

    /**
     * The present state.
     *
     * @return array
     */
    public static function capture(): array {
        $state = new self();
        $result = ['format' => self::FORMAT, 'version' => self::VERSION, 'secretkey' => $state->redactor->key_id()];
        foreach (self::SECTIONS as $section) {
            $result[$section] = $state->$section();
        }
        // As it is after it was written to a file and read again, so that both have the same hash.
        return json_decode(json_encode($result, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE), true);
    }

    /**
     * Tells two states apart. States of two sites always differ.
     *
     * @param array $state
     * @return string
     */
    public static function hash(array $state): string {
        return hash('sha256', json_encode($state, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE));
    }

    /**
     * Settings of Moodle.
     *
     * @return string[]
     */
    private function config(): array {
        global $DB;
        return $this->settings('', $DB->get_records_menu('config', null, '', 'name, value'));
    }

    /**
     * Settings of plugins.
     *
     * @return string[][]
     */
    private function plugins(): array {
        global $DB;
        $values = [];
        $recordset = $DB->get_recordset('config_plugins', null, '', 'id, plugin, name, value');
        foreach ($recordset as $record) {
            $values[$record->plugin][$record->name] = $record->value;
        }
        $recordset->close();
        $result = [];
        foreach ($values as $plugin => $settings) {
            $result[$plugin] = $this->settings((string) $plugin, $settings);
        }
        ksort($result, SORT_STRING);
        return array_filter($result);
    }

    /**
     * Cleans a list of settings.
     *
     * @param string $plugin
     * @param array $settings
     * @return string[]
     */
    private function settings(string $plugin, array $settings): array {
        $result = [];
        foreach ($settings as $name => $value) {
            $name = (string) $name;
            if (redactor::is_volatile($plugin, $name, (string) $value)) {
                continue;
            }
            $value = str_replace("\r\n", "\n", (string) $value);
            $isrole = $plugin === ''
                ? in_array($name, self::ROLESETTINGS, true)
                : str_starts_with($plugin, 'enrol_') && $name === 'roleid';
            if ($isrole) {
                $value = implode(',', array_map(fn($id) => $this->roles[$id] ?? $id, explode(',', $value)));
            }
            if ($plugin === '' && $name === 'siteadmins') {
                $admins = explode(',', $value);
                sort($admins, SORT_NUMERIC);
                $value = implode(',', $admins);
            }
            $result[$name] = $this->redactor->value($name, $value);
        }
        ksort($result, SORT_STRING);
        return $result;
    }

    /**
     * Roles with everything that they allow in the site and in categories.
     *
     * @return array[]
     */
    private function roles(): array {
        global $DB;
        $result = [];
        foreach ($DB->get_records('role', null, 'shortname', 'id, shortname, name, archetype') as $role) {
            $result[$role->shortname] = ['name' => $role->name, 'archetype' => $role->archetype, 'contextlevels' => []];
            foreach (['assign', 'override', 'switch', 'view'] as $kind) {
                $result[$role->shortname][$kind] = [];
            }
            $result[$role->shortname]['permissions'] = [];
        }
        foreach ($DB->get_records('role_context_levels', null, 'contextlevel', 'id, roleid, contextlevel') as $record) {
            if (isset($this->roles[$record->roleid])) {
                $result[$this->roles[$record->roleid]]['contextlevels'][] = (int) $record->contextlevel;
            }
        }
        foreach (['assign', 'override', 'switch', 'view'] as $kind) {
            foreach ($DB->get_records('role_allow_' . $kind, null, '', "id, roleid, allow$kind AS other") as $record) {
                if (isset($this->roles[$record->roleid], $this->roles[$record->other])) {
                    $result[$this->roles[$record->roleid]][$kind][] = $this->roles[$record->other];
                }
            }
        }
        $recordset = $DB->get_recordset_sql(
            'SELECT rc.id, rc.roleid, rc.capability, rc.permission, ctx.contextlevel, ctx.instanceid
               FROM {role_capabilities} rc
               JOIN {context} ctx ON ctx.id = rc.contextid
              WHERE ctx.contextlevel IN (:system, :category) AND rc.permission <> :inherit',
            ['system' => CONTEXT_SYSTEM, 'category' => CONTEXT_COURSECAT, 'inherit' => CAP_INHERIT]
        );
        $places = [];
        foreach ($recordset as $record) {
            if (!isset($this->roles[$record->roleid])) {
                continue;
            }
            $id = (int) $record->contextlevel === CONTEXT_SYSTEM ? 0 : (int) $record->instanceid;
            $places[$id] ??= $id ? 'category ' . self::category($id) : 'system';
            $result[$this->roles[$record->roleid]]['permissions'][$places[$id]][$record->capability] =
                self::PERMISSIONS[$record->permission] ?? (string) $record->permission;
        }
        $recordset->close();
        foreach ($result as &$role) {
            foreach (['assign', 'override', 'switch', 'view'] as $kind) {
                sort($role[$kind], SORT_STRING);
            }
            ksort($role['permissions'], SORT_STRING);
            foreach ($role['permissions'] as &$permissions) {
                ksort($permissions, SORT_STRING);
            }
            unset($permissions);
        }
        unset($role);
        ksort($result, SORT_STRING);
        return $result;
    }

    /**
     * Name of a category that means the same on another site.
     *
     * @param int $id
     * @return string
     */
    private static function category(int $id): string {
        global $DB;
        $record = $DB->get_record('course_categories', ['id' => $id], 'id, idnumber, path');
        if (!$record) {
            return '#' . $id;
        }
        if ((string) $record->idnumber !== '') {
            return '[' . $record->idnumber . ']';
        }
        [$in, $params] = $DB->get_in_or_equal(array_filter(explode('/', $record->path)) ?: [$id]);
        return implode(' / ', $DB->get_fieldset_select('course_categories', 'name', "id $in ORDER BY depth", $params));
    }

    /**
     * Filters of the whole site in their order.
     *
     * @return array[]
     */
    private function filters(): array {
        global $DB;
        $names = [TEXTFILTER_ON => 'on', TEXTFILTER_OFF => 'off', TEXTFILTER_DISABLED => 'disabled'];
        $result = [];
        $records = $DB->get_records('filter_active', ['contextid' => SYSCONTEXTID], 'sortorder, filter', 'id, filter, active');
        $position = 0;
        foreach ($records as $record) {
            $result[$record->filter] = ['state' => $names[$record->active] ?? (string) $record->active, 'position' => ++$position];
        }
        ksort($result, SORT_STRING);
        return $result;
    }

    /**
     * Activities that are switched on.
     *
     * @return string[]
     */
    private function modules(): array {
        return self::visible('modules');
    }

    /**
     * Blocks that are switched on.
     *
     * @return string[]
     */
    private function blocks(): array {
        return self::visible('block');
    }

    /**
     * State of each row of a table with plugins.
     *
     * @param string $table
     * @return string[]
     */
    private static function visible(string $table): array {
        global $DB;
        $result = array_map(fn($visible) => $visible ? 'on' : 'off', $DB->get_records_menu($table, null, '', 'name, visible'));
        ksort($result, SORT_STRING);
        return $result;
    }

    /**
     * External services. The functions are listed for services that people have made; the others come with a plugin.
     *
     * @return array[]
     */
    private function services(): array {
        global $DB;
        $result = [];
        foreach ($DB->get_records('external_services', null, 'id') as $record) {
            $functions = $record->component ? [] : $DB->get_fieldset_select(
                'external_services_functions',
                'functionname',
                'externalserviceid = ?',
                [$record->id]
            );
            sort($functions, SORT_STRING);
            $result[$record->shortname ?: $record->name] = [
                'enabled' => (bool) $record->enabled,
                'component' => (string) $record->component,
                'requiredcapability' => (string) $record->requiredcapability,
                'restrictedusers' => (bool) $record->restrictedusers,
                'downloadfiles' => (bool) $record->downloadfiles,
                'uploadfiles' => (bool) $record->uploadfiles,
                'functions' => $functions,
            ];
        }
        ksort($result, SORT_STRING);
        return $result;
    }

    /**
     * Services with which people can log in.
     *
     * @return array[]
     */
    private function oauth2(): array {
        global $DB;
        $result = [];
        foreach ($DB->get_records('oauth2_issuer', null, 'id') as $record) {
            $endpoints = $DB->get_records_menu('oauth2_endpoint', ['issuerid' => $record->id], 'name', 'name, url');
            $row = array_map(
                fn($value) => (string) $value,
                array_diff_key((array) $record, array_flip([
                    'id', 'name', 'timecreated', 'timemodified', 'usermodified', 'sortorder', 'image',
                ]))
            );
            foreach ($row as $name => $value) {
                $row[$name] = $this->redactor->value($name, $value);
            }
            ksort($row, SORT_STRING);
            foreach ($endpoints as $name => $url) {
                $endpoints[$name] = $this->redactor->value($name === 'token_endpoint' ? 'endpoint' : $name, (string) $url);
            }
            $result[$record->name] = $row + ['endpoints' => $endpoints];
        }
        ksort($result, SORT_STRING);
        return $result;
    }
}
