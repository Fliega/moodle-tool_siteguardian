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

namespace tool_siteguardian\lifecycle;

use tool_siteguardian\config;

/**
 * Finds courses by age, category and enrolments, and knows which courses must never be touched.
 *
 * @package    tool_siteguardian
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class course_finder {
    /** @var int[]|null Courses whose participants are taken over by other courses, as keys */
    private ?array $metaparents = null;

    /**
     * Reads courses with their last access, active enrolments, learners and state.
     *
     * Visits of site administrators do not count as use of a course.
     *
     * @param string $where Condition on c (course), cc (category), la (access), ue (enrolments), st (learners) and s (state)
     * @param array $params
     * @return \Generator|\stdClass[] By course id
     */
    private function read(string $where, array $params): \Generator {
        global $CFG, $DB;
        [$notadmin, $adminparams] = $DB->get_in_or_equal(
            array_map('intval', explode(',', $CFG->siteadmins)),
            SQL_PARAMS_NAMED,
            'admin',
            false
        );
        [$learner, $learnerparams] = $DB->get_in_or_equal(
            array_map('intval', explode(',', $CFG->gradebookroles)),
            SQL_PARAMS_NAMED,
            'learner'
        );
        // Moodle 5.3 and later mark courses that are being deleted in the background.
        $deleting = isset($DB->get_columns('course')['deletioninprogress']) ? 'AND COALESCE(c.deletioninprogress, 0) = 0' : '';
        $recordset = $DB->get_recordset_sql(
            "SELECT c.id, c.fullname, c.shortname, c.category, c.visible, c.startdate, c.enddate, c.timecreated,
                    cc.path, COALESCE(la.lastaccess, 0) AS lastaccess, COALESCE(ue.enrolled, 0) AS enrolled,
                    COALESCE(st.learners, 0) AS learners, s.stage, COALESCE(s.exempt, 0) AS exempt,
                    COALESCE(s.timearchived, 0) AS timearchived, COALESCE(s.timenotified, 0) AS timenotified,
                    COALESCE(s.timedue, 0) AS timedue
               FROM {course} c
               JOIN {course_categories} cc ON cc.id = c.category
          LEFT JOIN (SELECT courseid, MAX(timeaccess) AS lastaccess
                       FROM {user_lastaccess}
                      WHERE userid $notadmin
                   GROUP BY courseid) la ON la.courseid = c.id
          LEFT JOIN (SELECT e.courseid, COUNT(DISTINCT uen.userid) AS enrolled
                       FROM {enrol} e
                       JOIN {user_enrolments} uen ON uen.enrolid = e.id
                      WHERE e.status = 0 AND uen.status = 0
                   GROUP BY e.courseid) ue ON ue.courseid = c.id
          LEFT JOIN (SELECT ctx.instanceid AS courseid, COUNT(DISTINCT ra.userid) AS learners
                       FROM {context} ctx
                       JOIN {role_assignments} ra ON ra.contextid = ctx.id
                      WHERE ctx.contextlevel = :courselevel AND ra.roleid $learner
                   GROUP BY ctx.instanceid) st ON st.courseid = c.id
          LEFT JOIN {" . course_state::TABLE . "} s ON s.courseid = c.id
              WHERE c.id <> :site $deleting AND $where
           ORDER BY c.id",
            $params + $adminparams + $learnerparams + ['courselevel' => CONTEXT_COURSE, 'site' => SITEID]
        );
        try {
            foreach ($recordset as $record) {
                foreach (['fullname', 'shortname', 'path', 'stage'] as $text) {
                    $record->$text = (string) $record->$text;
                }
                $numbers = array_diff_key((array) $record, array_flip(['fullname', 'shortname', 'path', 'stage']));
                foreach ($numbers as $field => $value) {
                    $record->$field = (int) $value;
                }
                yield $record->id => $record;
            }
        } finally {
            $recordset->close();
        }
    }

    /**
     * Courses that match the age, category and enrolments of a policy.
     *
     * @param policy $policy
     * @param int[]|null $ids Only these courses
     * @return \Generator|\stdClass[]
     */
    public function matching(policy $policy, ?array $ids = null): \Generator {
        $rule = $policy->record;
        $where = match ($rule->basis) {
            'enddate' => 'c.enddate > 0 AND c.enddate < :cutoff',
            // Moodle forgets visits when people are unenrolled, so the end of the course has to be long ago as well.
            'lastaccess' => 'COALESCE(la.lastaccess, 0) < :cutoff AND c.timecreated < :cutoff2 AND c.enddate < :ended',
            'timecreated' => 'c.timecreated < :cutoff AND c.enddate < :ended',
        };
        $cutoff = time() - $rule->inactivedays * DAYSECS;
        $params = ['cutoff' => $cutoff];
        if ($rule->basis === 'lastaccess') {
            $params += ['cutoff2' => $cutoff, 'ended' => $cutoff];
        } else if ($rule->basis === 'timecreated') {
            $params['ended'] = time();
        }
        if ($rule->maxenrolments >= 0) {
            $where .= ' AND COALESCE(ue.enrolled, 0) <= :maxenrolments';
            $params['maxenrolments'] = $rule->maxenrolments;
        }
        [$categorysql, $categoryparams] = self::category_sql($rule->categoryid);
        [$idsql, $idparams] = self::id_sql($ids);
        return $this->read($where . $categorysql . $idsql, $params + $categoryparams + $idparams);
    }

    /**
     * Condition for a category with everything below it.
     *
     * @param int $categoryid 0 for all
     * @return array SQL that starts with AND, and parameters. The query needs course_categories as cc.
     */
    public static function category_sql(int $categoryid): array {
        global $DB;
        if (!$categoryid) {
            return ['', []];
        }
        $path = $DB->get_field('course_categories', 'path', ['id' => $categoryid]);
        if (!$path) {
            // The category is gone. That must never widen the rule to the whole site.
            return [' AND 1 = 0', []];
        }
        return [
            ' AND (cc.id = :categoryid AND cc.path = :categorypath OR ' . $DB->sql_like('cc.path', ':categorylike') . ')',
            ['categoryid' => $categoryid, 'categorypath' => $path, 'categorylike' => $DB->sql_like_escape($path) . '/%'],
        ];
    }

    /**
     * Condition for some courses.
     *
     * @param int[]|null $ids Null for all
     * @return array SQL that starts with AND, and parameters
     */
    private static function id_sql(?array $ids): array {
        global $DB;
        if ($ids === null) {
            return ['', []];
        }
        [$in, $params] = $DB->get_in_or_equal(array_map('intval', $ids), SQL_PARAMS_NAMED, 'course', true, 0);
        return [" AND c.id $in", $params];
    }

    /**
     * Copies, test courses and courses without participants that are old enough.
     *
     * @param int[]|null $ids Only these courses
     * @return \Generator|\stdClass[]
     */
    public function shells(?array $ids = null): \Generator {
        global $DB;
        $conditions = ['COALESCE(ue.enrolled, 0) = 0'];
        $params = ['created' => config::cutoff('shelldays')];
        foreach (config::shell_names() as $i => $name) {
            foreach (['fullname', 'shortname'] as $field) {
                $conditions[] = $DB->sql_like("c.$field", ":$field$i", false);
                $params[$field . $i] = '%' . $DB->sql_like_escape($name) . '%';
            }
        }
        [$idsql, $idparams] = self::id_sql($ids);
        return $this->read('c.timecreated < :created AND (' . implode(' OR ', $conditions) . ')' . $idsql, $params + $idparams);
    }

    /**
     * Number of copies and test courses.
     *
     * @return int
     */
    public function count_shells(): int {
        return iterator_count($this->shells());
    }

    /**
     * Some courses by id.
     *
     * @param int[] $ids
     * @return \stdClass[]
     */
    public function by_id(array $ids): array {
        [$idsql, $params] = self::id_sql($ids);
        return iterator_to_array($this->read('1 = 1' . $idsql, $params));
    }

    /**
     * Number of courses that nobody has visited since a time.
     *
     * @param int $cutoff
     * @return int
     */
    public function count_inactive(int $cutoff): int {
        return iterator_count($this->read(
            'COALESCE(la.lastaccess, 0) < :cutoff AND c.timecreated < :cutoff2',
            ['cutoff' => $cutoff, 'cutoff2' => $cutoff]
        ));
    }

    /**
     * Why a course must not be touched.
     *
     * @param \stdClass $course Course of this class
     * @return string|null Name of the reason, or null if nothing speaks against it
     */
    public function protection(\stdClass $course): ?string {
        $recent = config::cutoff('recentdays');
        return match (true) {
            $course->id === (int) SITEID => 'site',
            (bool) $course->exempt => 'exempt',
            $course->lastaccess > $recent => 'recent',
            $course->timecreated > $recent => 'new',
            // Somebody made an archived course visible again, so it is wanted.
            $course->timearchived && $course->visible => 'restored',
            isset($this->metaparents()[$course->id]) => 'metaparent',
            default => null,
        };
    }

    /**
     * Courses whose participants are taken over by other courses. Without them those courses would lose their participants.
     *
     * @return int[] Course ids as keys
     */
    private function metaparents(): array {
        global $DB;
        return $this->metaparents ??= array_flip(array_map('intval', $DB->get_fieldset_select(
            'enrol',
            'DISTINCT customint1',
            'enrol = :meta AND status = 0 AND customint1 IS NOT NULL',
            ['meta' => 'meta']
        )));
    }
}
