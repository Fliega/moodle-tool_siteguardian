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

namespace tool_siteguardian\audit;

/**
 * Counts how often plugins are used. A type that is missing here cannot be measured, which is not the same as unused.
 *
 * @package    tool_siteguardian
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class usage_counter {
    /** @var string[] Query for each type of plugin; the first column is the name, the second the number */
    private const QUERIES = [
        'mod' => 'SELECT m.name, COUNT(cm.id) FROM {modules} m JOIN {course_modules} cm ON cm.module = m.id
                   WHERE cm.deletioninprogress = 0 GROUP BY m.name',
        'block' => 'SELECT blockname, COUNT(id) FROM {block_instances} GROUP BY blockname',
        'qtype' => 'SELECT qtype, COUNT(id) FROM {question} GROUP BY qtype',
        'filter' => 'SELECT filter, COUNT(id) FROM {filter_active} WHERE active = 1 GROUP BY filter',
        'enrol' => 'SELECT enrol, COUNT(id) FROM {enrol} WHERE status = 0 GROUP BY enrol',
        'format' => 'SELECT format, COUNT(id) FROM {course} GROUP BY format',
        'auth' => 'SELECT auth, COUNT(id) FROM {user} WHERE deleted = 0 GROUP BY auth',
        'repository' => 'SELECT r.type, COUNT(ri.id)
                           FROM {repository} r
                           JOIN {repository_instances} ri ON ri.typeid = r.id
                       GROUP BY r.type',
        'customfield' => 'SELECT type, COUNT(id) FROM {customfield_field} GROUP BY type',
        'qbehaviour' => 'SELECT behaviour, COUNT(id) FROM {question_attempts} GROUP BY behaviour',
        'gradingform' => 'SELECT method, COUNT(id) FROM {grading_definitions} GROUP BY method',
    ];

    /** @var int[][] Counts that were read before, by type and name */
    private array $counts = [];

    /**
     * Counts the uses of a plugin.
     *
     * @param string $type
     * @param string $name
     * @return int|null Null if this cannot be measured
     */
    public function count(string $type, string $name): ?int {
        $counts = $this->counts[$type] ??= $this->load($type);
        return $counts === null ? null : (int) ($counts[$name] ?? 0);
    }

    /**
     * Reads the counts of a type.
     *
     * @param string $type
     * @return int[]|null
     */
    private function load(string $type): ?array {
        global $DB;
        if (isset(self::QUERIES[$type])) {
            return $DB->get_records_sql_menu(self::QUERIES[$type]);
        }
        return match ($type) {
            'theme' => $this->themes(),
            'availability' => $this->conditions(),
            'assignsubmission', 'assignfeedback' => $this->assignment($type),
            default => null,
        };
    }

    /**
     * Themes of the site, courses, categories, cohorts and people.
     *
     * @return int[]
     */
    private function themes(): array {
        global $CFG, $DB;
        $counts = [$CFG->theme => 1];
        foreach (['course', 'course_categories', 'cohort', 'user'] as $table) {
            $sql = "SELECT theme, COUNT(id) FROM {{$table}} WHERE theme <> '' GROUP BY theme";
            foreach ($DB->get_records_sql_menu($sql) as $theme => $count) {
                $counts[$theme] = ($counts[$theme] ?? 0) + (int) $count;
            }
        }
        return $counts;
    }

    /**
     * Conditions in the access restrictions of activities and sections.
     *
     * @return int[]
     */
    private function conditions(): array {
        global $DB;
        $counts = [];
        foreach (array_keys(\core_component::get_plugin_list('availability')) as $name) {
            $counts[$name] = 0;
            foreach (['course_modules', 'course_sections'] as $table) {
                $counts[$name] += $DB->count_records_select(
                    $table,
                    $DB->sql_like('availability', ':type'),
                    ['type' => '%"type":"' . $DB->sql_like_escape($name) . '"%']
                );
            }
        }
        return $counts;
    }

    /**
     * Assignments in which a kind of submission or feedback is switched on.
     *
     * @param string $type
     * @return int[]
     */
    private function assignment(string $type): array {
        global $DB;
        return $DB->get_records_sql_menu(
            'SELECT plugin, COUNT(id)
               FROM {assign_plugin_config}
              WHERE subtype = :subtype AND name = :name AND ' . $DB->sql_compare_text('value') . ' = :enabled
           GROUP BY plugin',
            ['subtype' => $type, 'name' => 'enabled', 'enabled' => '1']
        );
    }
}
