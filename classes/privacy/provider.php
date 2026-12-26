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

namespace tool_siteguardian\privacy;

use core_privacy\local\metadata\collection;
use core_privacy\local\request\approved_contextlist;
use core_privacy\local\request\approved_userlist;
use core_privacy\local\request\contextlist;
use core_privacy\local\request\transform;
use core_privacy\local\request\userlist;
use core_privacy\local\request\writer;

/**
 * Personal data: who decided something in this plugin, and whose role was removed. Nothing about learners is stored.
 *
 * @package    tool_siteguardian
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class provider implements
    \core_privacy\local\metadata\provider,
    \core_privacy\local\request\core_userlist_provider,
    \core_privacy\local\request\plugin\provider {
    /** @var string[][] Columns with a user id, by table */
    private const COLUMNS = [
        'tool_siteguardian_auditlog' => ['userid', 'relateduserid'],
        'tool_siteguardian_policies' => ['approvedby', 'usermodified'],
        'tool_siteguardian_courses' => ['actionuserid'],
        'tool_siteguardian_previews' => ['userid'],
    ];

    #[\Override]
    public static function get_metadata(collection $collection): collection {
        $fields = [
            'tool_siteguardian_auditlog' => [
                'userid', 'relateduserid', 'actiontype', 'targetid', 'targetsummary', 'itemcount', 'bytesreclaimed', 'isdryrun',
                'timecreated',
            ],
            'tool_siteguardian_policies' => ['approvedby', 'timeapproved', 'usermodified', 'timemodified'],
            'tool_siteguardian_courses' => ['actionuserid', 'courseid', 'stage', 'timemodified'],
            'tool_siteguardian_previews' => ['userid', 'actiontype', 'timecreated'],
        ];
        foreach ($fields as $table => $names) {
            $collection->add_database_table(
                $table,
                array_combine($names, array_map(fn($name) => 'privacy:metadata:' . $name, $names)),
                'privacy:metadata:' . $table
            );
        }
        $collection->add_subsystem_link('core_ai', [], 'privacy:metadata:core_ai');
        $collection->add_subsystem_link('core_message', [], 'privacy:metadata:core_message');
        $collection->add_external_location_link('logfiles', [
            'userid' => 'privacy:metadata:logfiles:userid', 'records' => 'privacy:metadata:logfiles:records',
        ], 'privacy:metadata:logfiles');
        foreach (['webhook', 'telemetry'] as $name) {
            $collection->add_external_location_link($name, ['numbers' => 'privacy:metadata:numbers'], "privacy:metadata:$name");
        }
        return $collection;
    }

    #[\Override]
    public static function get_contexts_for_userid(int $userid): contextlist {
        global $DB;
        $list = new contextlist();
        foreach (self::COLUMNS as $table => $columns) {
            foreach ($columns as $column) {
                if ($DB->record_exists($table, [$column => $userid])) {
                    $list->add_system_context();
                    return $list;
                }
            }
        }
        return $list;
    }

    #[\Override]
    public static function get_users_in_context(userlist $userlist) {
        if (!$userlist->get_context() instanceof \core\context\system) {
            return;
        }
        foreach (self::COLUMNS as $table => $columns) {
            foreach ($columns as $column) {
                $userlist->add_from_sql('userid', "SELECT $column AS userid FROM {{$table}} WHERE $column > 0", []);
            }
        }
    }

    #[\Override]
    public static function export_user_data(approved_contextlist $contextlist) {
        global $DB;
        if (!self::has_system_context($contextlist->get_contexts())) {
            return;
        }
        $userid = (int) $contextlist->get_user()->id;
        $writer = writer::with_context(\core\context\system::instance());
        $path = [get_string('pluginname', 'tool_siteguardian')];
        foreach (self::COLUMNS as $table => $columns) {
            $where = implode(' OR ', array_map(fn($column) => "$column = ?", $columns));
            $records = $DB->get_records_select($table, $where, array_fill(0, count($columns), $userid), 'id');
            if ($records) {
                $rows = array_map(fn($record) => self::export_row($record, $columns, $userid), array_values($records));
                $place = [...$path, get_string('privacy:path:' . $table, 'tool_siteguardian')];
                $writer->export_data($place, (object) ['entries' => $rows]);
            }
        }
    }

    /**
     * Makes a row readable and leaves out other people.
     *
     * @param \stdClass $record
     * @param string[] $columns Columns with a user id
     * @param int $userid
     * @return \stdClass
     */
    private static function export_row(\stdClass $record, array $columns, int $userid): \stdClass {
        unset($record->id, $record->tokenhash, $record->itemsjson);
        foreach ((array) $record as $field => $value) {
            if (in_array($field, $columns, true)) {
                $record->$field = transform::yesno((int) $value === $userid);
            } else if (str_starts_with($field, 'time')) {
                $record->$field = $value ? transform::datetime($value) : '';
            }
        }
        return $record;
    }

    #[\Override]
    public static function delete_data_for_all_users_in_context(\context $context) {
        if ($context instanceof \core\context\system) {
            self::forget('> 0', []);
        }
    }

    #[\Override]
    public static function delete_data_for_user(approved_contextlist $contextlist) {
        if (self::has_system_context($contextlist->get_contexts())) {
            self::forget('= ?', [(int) $contextlist->get_user()->id]);
        }
    }

    #[\Override]
    public static function delete_data_for_users(approved_userlist $userlist) {
        global $DB;
        $userids = $userlist->get_userids();
        if ($userids && $userlist->get_context() instanceof \core\context\system) {
            self::forget(...$DB->get_in_or_equal($userids));
        }
    }

    /**
     * Whether the system context is in a list.
     *
     * @param iterable $contexts
     * @return bool
     */
    private static function has_system_context(iterable $contexts): bool {
        foreach ($contexts as $context) {
            if ($context instanceof \core\context\system) {
                return true;
            }
        }
        return false;
    }

    /**
     * Removes the link to people. The entries themselves stay, because the audit log has to show what happened on the site.
     *
     * A policy loses the person who approved it, so it stops until somebody switches it on again.
     *
     * @param string $condition SQL after the name of the column
     * @param array $params
     */
    private static function forget(string $condition, array $params): void {
        global $DB;
        $DB->delete_records_select('tool_siteguardian_previews', "userid $condition", $params);
        foreach (array_diff_key(self::COLUMNS, ['tool_siteguardian_previews' => true]) as $table => $columns) {
            foreach ($columns as $column) {
                $DB->set_field_select($table, $column, 0, "$column $condition", $params);
            }
        }
    }
}
