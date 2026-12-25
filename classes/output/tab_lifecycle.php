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

namespace tool_siteguardian\output;

use renderer_base;
use tool_siteguardian\config;
use tool_siteguardian\lifecycle\archive_exporter;
use tool_siteguardian\lifecycle\course_finder;
use tool_siteguardian\lifecycle\course_state;
use tool_siteguardian\lifecycle\policy;

/**
 * Tab about old courses and backups.
 *
 * @package    tool_siteguardian
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class tab_lifecycle extends tab {
    #[\Override]
    public function export_for_template(renderer_base $output): array {
        $policies = self::policies();
        [$shells, $more] = self::shells();
        $courses = self::courses();
        return [
            'policies' => $policies,
            'haspolicies' => (bool) $policies,
            'shells' => $shells,
            'hasshells' => (bool) $shells,
            'moreshells' => $more ? get_string('morerows', 'tool_siteguardian', self::ROWS) : '',
            'shelldays' => config::number('shelldays'),
            'courses' => $courses,
            'hascourses' => (bool) $courses,
            'archives' => self::archives(),
        ];
    }

    /**
     * Policies in plain words.
     *
     * @return array[]
     */
    private static function policies(): array {
        global $DB;
        $rows = [];
        foreach (policy::all() as $policy) {
            $rule = $policy->record;
            $category = $rule->categoryid ? $DB->get_field('course_categories', 'name', ['id' => $rule->categoryid]) : '';
            $conditions = [match (true) {
                !$rule->categoryid => get_string('allcategories', 'tool_siteguardian'),
                $category === false => get_string('nocategory', 'tool_siteguardian'),
                default => self::plain($category),
            }];
            if ($rule->policytype === policy::BACKUP) {
                $conditions[] = get_string('rule_backup', 'tool_siteguardian', $rule->keepbackups);
                if ($rule->maxagedays > 0) {
                    $conditions[] = get_string('rule_backup_age', 'tool_siteguardian', $rule->maxagedays);
                }
                if ($rule->inactivedays > 0) {
                    $conditions[] = get_string('rule_backup_inactive', 'tool_siteguardian', $rule->inactivedays);
                }
            } else {
                $conditions[] = get_string('rule_' . $rule->basis, 'tool_siteguardian', $rule->inactivedays);
                if ($rule->maxenrolments >= 0) {
                    $conditions[] = get_string('rule_enrolments', 'tool_siteguardian', $rule->maxenrolments);
                }
                if ($rule->actionstage !== 'archive') {
                    $conditions[] = get_string('rule_grace', 'tool_siteguardian', $rule->gracedays);
                }
            }
            $rows[] = [
                'id' => $rule->id,
                'name' => $rule->name,
                'action' => $policy->action(),
                'stage' => get_string('stage_' . $rule->actionstage, 'tool_siteguardian'),
                'conditions' => implode('. ', $conditions) . '.',
                'enabled' => $policy->is_effective(),
                // The person who switched it on may have lost the right since then.
                'stopped' => $rule->enabled && !$policy->is_effective(),
            ];
        }
        return $rows;
    }

    /**
     * Copies and test courses.
     *
     * @return array Rows, and whether there are more
     */
    private static function shells(): array {
        $finder = new course_finder();
        $rows = [];
        foreach ($finder->shells() as $course) {
            if (count($rows) === self::ROWS) {
                return [$rows, true];
            }
            if (in_array($course->stage, [course_state::EXPORTING, course_state::NOTIFIED, course_state::QUEUED], true)) {
                continue;
            }
            $protection = $finder->protection($course);
            $rows[] = [
                'id' => $course->id,
                'name' => self::plain($course->fullname),
                'url' => self::link('/course/view.php', ['id' => $course->id]),
                'enrolled' => $course->enrolled,
                'learners' => $course->learners,
                'created' => userdate($course->timecreated, get_string('strftimedate', 'langconfig')),
                'lastaccess' => self::date($course->lastaccess),
                'protection' => $protection ? get_string('protection_' . $protection, 'tool_siteguardian') : '',
            ];
        }
        return [$rows, false];
    }

    /**
     * Courses that are archived, announced, queued or left out.
     *
     * @return array[]
     */
    private static function courses(): array {
        global $DB;
        $records = $DB->get_records_sql(
            'SELECT s.*, c.fullname, c.visible
               FROM {' . course_state::TABLE . '} s
               JOIN {course} c ON c.id = s.courseid
              WHERE s.exempt = 1 OR s.stage <> :none
           ORDER BY s.timedue DESC, s.timemodified DESC, s.id DESC',
            ['none' => course_state::NONE],
            0,
            self::ROWS
        );
        $rows = [];
        $pending = [course_state::EXPORTING, course_state::NOTIFIED, course_state::QUEUED];
        foreach ($records as $record) {
            $stage = $record->exempt ? 'exempt' : $record->stage;
            $rows[] = [
                'id' => (int) $record->courseid,
                'name' => self::plain($record->fullname),
                'url' => self::link('/course/view.php', ['id' => $record->courseid]),
                'stage' => get_string('state_' . $stage, 'tool_siteguardian'),
                'due' => $record->timedue ? self::date((int) $record->timedue) : '',
                'canexempt' => !$record->exempt,
                'cancancel' => in_array($record->stage, $pending, true),
                'canrestore' => $record->timearchived && !$record->visible,
            ];
        }
        return $rows;
    }

    /**
     * Backups of deleted courses.
     *
     * @return array[]
     */
    private static function archives(): array {
        if (!has_capability('tool/siteguardian:executecleanup', \core\context\system::instance())) {
            return [];
        }
        return array_map(fn($file) => [
            'name' => $file->get_filename(),
            'size' => display_size($file->get_filesize()),
            'created' => self::date((int) $file->get_timecreated()),
            'url' => \moodle_url::make_pluginfile_url(
                $file->get_contextid(),
                $file->get_component(),
                $file->get_filearea(),
                $file->get_itemid(),
                $file->get_filepath(),
                $file->get_filename(),
                true
            )->out(false),
        ], archive_exporter::files());
    }
}
