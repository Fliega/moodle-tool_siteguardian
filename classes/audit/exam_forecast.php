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

use tool_siteguardian\advice\finding;
use tool_siteguardian\config;

/**
 * Expects how many learners will take a quiz at the same time in the next three days.
 *
 * It counts the learners who are enrolled, not those who will come, so the real number is usually lower. A quiz that is open for a
 * few hours is an exam: everybody is expected from the start. In a quiz that is open for days, the attempts spread.
 *
 * @package    tool_siteguardian
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class exam_forecast {
    /** @var int Length of one step in seconds */
    public const STEP = 900;

    /** @var int Hours that are looked at */
    public const HOURS = 72;

    /** @var int Courses that are named for a busy time */
    private const COURSES = 5;

    /**
     * The forecast, a few minutes old at most.
     *
     * @return array
     */
    public static function read(): array {
        $cache = \cache::make('tool_siteguardian', 'forecast');
        $result = $cache->get('all');
        if ($result === false) {
            $result = self::calculate(time());
            $cache->set('all', $result);
        }
        return $result;
    }

    /**
     * Calculates the forecast.
     *
     * @param int $now
     * @param int $hours
     * @param int|null $limit Learners from which a time is busy, null for the setting
     * @return array "start", "buckets" with the number of each step, "peak" and "windows", the times above the limit
     */
    public static function calculate(int $now, int $hours = self::HOURS, ?int $limit = null): array {
        $start = intdiv($now, self::STEP) * self::STEP;
        $steps = $hours * HOURSECS / self::STEP;
        $loads = self::loads($start, $start + $hours * HOURSECS);
        $difference = array_fill(0, $steps + 1, 0.0);
        foreach ($loads as $load) {
            $difference[$load->first] += $load->count;
            $difference[$load->last + 1] -= $load->count;
        }
        $buckets = [];
        $sum = 0.0;
        for ($i = 0; $i < $steps; $i++) {
            $sum += $difference[$i];
            $buckets[$i] = (int) round($sum);
        }
        $top = (int) array_search(max($buckets), $buckets, true);
        return [
            'start' => $start,
            'buckets' => $buckets,
            'peak' => self::moment($start, $top, $buckets[$top], $loads),
            'windows' => self::windows($start, $buckets, $loads, $limit ?? config::number('alertexam')),
        ];
    }

    /**
     * Times above the limit.
     *
     * @param int $start
     * @param int[] $buckets
     * @param \stdClass[] $loads
     * @param int $limit
     * @return array[]
     */
    private static function windows(int $start, array $buckets, array $loads, int $limit): array {
        $windows = [];
        $first = null;
        foreach ([...$buckets, 0] as $i => $count) {
            if ($count > $limit) {
                $first ??= $i;
            } else if ($first !== null) {
                $part = array_slice($buckets, $first, $i - $first, true);
                $top = (int) array_search(max($part), $part, true);
                $windows[] = ['from' => $start + $first * self::STEP, 'to' => $start + $i * self::STEP]
                    + self::moment($start, $top, $buckets[$top], $loads);
                $first = null;
            }
        }
        return $windows;
    }

    /**
     * One step with the courses that matter most.
     *
     * @param int $start
     * @param int $step
     * @param int $count
     * @param \stdClass[] $loads
     * @return array
     */
    private static function moment(int $start, int $step, int $count, array $loads): array {
        $courses = [];
        foreach ($loads as $load) {
            if ($load->first <= $step && $load->last >= $step) {
                $courses[$load->courseid] = ($courses[$load->courseid] ?? 0) + $load->count;
            }
        }
        arsort($courses);
        $courses = array_map(fn($value) => (int) round($value), array_slice($courses, 0, self::COURSES, true));
        return ['start' => $start + $step * self::STEP, 'count' => $count, 'courses' => array_filter($courses)];
    }

    /**
     * Expected learners of each quiz, with the steps in which they are there.
     *
     * @param int $start
     * @param int $end
     * @return \stdClass[] With "courseid", "first", "last" and "count"
     */
    private static function loads(int $start, int $end): array {
        global $DB;
        if (!\core_component::get_component_directory('mod_quiz')) {
            return [];
        }
        // A group can have its own times, or only one of the two, so its overrides are compared with what applies to it.
        $quizzes = $DB->get_records_sql(
            "SELECT q.id, q.course, q.timeopen, q.timeclose, q.timelimit
               FROM {quiz} q
               JOIN {course} c ON c.id = q.course AND c.visible = 1
               JOIN {course_modules} cm ON cm.instance = q.id AND cm.course = q.course AND cm.visible = 1
                    AND cm.deletioninprogress = 0
               JOIN {modules} m ON m.id = cm.module AND m.name = 'quiz' AND m.visible = 1
              WHERE q.timeopen > 0 AND q.timeopen < :end1 AND (q.timeclose > :start1 OR q.timeclose = 0 AND q.timeopen > :start2)
                    OR EXISTS (SELECT 1
                                 FROM {quiz_overrides} o
                                WHERE o.quiz = q.id AND o.groupid IS NOT NULL
                                      AND COALESCE(o.timeopen, q.timeopen) > 0 AND COALESCE(o.timeopen, q.timeopen) < :end2
                                      AND (COALESCE(o.timeclose, q.timeclose) > :start3
                                           OR COALESCE(o.timeclose, q.timeclose) = 0
                                              AND COALESCE(o.timeopen, q.timeopen) > :start4))",
            [
                'end1' => $end, 'end2' => $end, 'start1' => $start, 'start2' => $start - DAYSECS, 'start3' => $start,
                'start4' => $start - DAYSECS,
            ]
        );
        if (!$quizzes) {
            return [];
        }
        $learners = self::learners(array_unique(array_column($quizzes, 'course')));
        $loads = [];
        foreach ($quizzes as $quiz) {
            $left = $learners[$quiz->course] ?? 0;
            foreach (self::groups($quiz) as $group) {
                $count = min($left, (int) $group->members);
                $left -= $count;
                $loads[] = self::load($quiz, $group, $count, $start, $end);
            }
            $loads[] = self::load($quiz, $quiz, $left, $start, $end);
        }
        return array_filter($loads);
    }

    /**
     * Expected learners for one pair of times.
     *
     * @param \stdClass $quiz
     * @param \stdClass $times With "timeopen", "timeclose" and "timelimit"
     * @param int $count
     * @param int $start
     * @param int $end
     * @return \stdClass|null
     */
    private static function load(\stdClass $quiz, \stdClass $times, int $count, int $start, int $end): ?\stdClass {
        [$open, $close, $limit] = [(int) $times->timeopen, (int) $times->timeclose, (int) $times->timelimit];
        if (!$count || !$open || !$close && !$limit) {
            // Without a beginning, or with neither an end nor a limit, nobody can say when people come.
            return null;
        }
        $close = $close ?: $open + $limit;
        if ($close - $open <= config::number('examhours') * HOURSECS) {
            $close = $limit ? min($close, $open + $limit) : $close;
            $share = 1.0;
        } else {
            $share = min(1.0, ($limit ?: HOURSECS) / ($close - $open));
        }
        if ($close <= $start || $open >= $end || $close <= $open) {
            return null;
        }
        return (object) [
            'courseid' => (int) $quiz->course,
            'first' => intdiv(max($open, $start) - $start, self::STEP),
            'last' => intdiv(min($close, $end) - 1 - $start, self::STEP),
            'count' => $count * $share,
        ];
    }

    /**
     * Groups with their own times.
     *
     * @param \stdClass $quiz
     * @return \stdClass[]
     */
    private static function groups(\stdClass $quiz): array {
        global $DB;
        return $DB->get_records_sql(
            'SELECT o.id, COALESCE(o.timeopen, q.timeopen) AS timeopen, COALESCE(o.timeclose, q.timeclose) AS timeclose,
                    COALESCE(o.timelimit, q.timelimit) AS timelimit,
                    (SELECT COUNT(1) FROM {groups_members} gm WHERE gm.groupid = o.groupid) AS members
               FROM {quiz_overrides} o
               JOIN {quiz} q ON q.id = o.quiz
              WHERE o.quiz = ? AND o.groupid IS NOT NULL
           ORDER BY o.id',
            [$quiz->id]
        );
    }

    /**
     * Active learners of courses.
     *
     * @param int[] $courseids
     * @return int[] Number by course
     */
    private static function learners(array $courseids): array {
        global $CFG, $DB;
        $roles = array_filter(array_map('intval', explode(',', (string) $CFG->gradebookroles)));
        if (!$roles) {
            return [];
        }
        [$inrole, $roleparams] = $DB->get_in_or_equal($roles, SQL_PARAMS_NAMED, 'role');
        $result = [];
        foreach (array_chunk($courseids, 1000) as $chunk) {
            [$incourse, $params] = $DB->get_in_or_equal($chunk, SQL_PARAMS_NAMED, 'course');
            $result += $DB->get_records_sql_menu(
                "SELECT e.courseid, COUNT(DISTINCT ue.userid)
                   FROM {enrol} e
                   JOIN {user_enrolments} ue ON ue.enrolid = e.id
                   JOIN {user} u ON u.id = ue.userid AND u.deleted = 0 AND u.suspended = 0
                   JOIN {context} ctx ON ctx.instanceid = e.courseid AND ctx.contextlevel = :level
                   JOIN {role_assignments} ra ON ra.contextid = ctx.id AND ra.userid = ue.userid AND ra.roleid $inrole
                  WHERE e.courseid $incourse AND e.status = :enabled AND ue.status = :active
                        AND (ue.timeend = 0 OR ue.timeend > :now)
               GROUP BY e.courseid",
                $params + $roleparams + [
                    'level' => CONTEXT_COURSE, 'enabled' => ENROL_INSTANCE_ENABLED, 'active' => ENROL_USER_ACTIVE, 'now' => time(),
                ]
            );
        }
        return array_map('intval', $result);
    }

    /**
     * A finding for each busy time that starts within a day.
     *
     * @param array $forecast
     * @param int $now
     * @return finding[]
     */
    public static function assess(array $forecast, int $now): array {
        $findings = [];
        foreach ($forecast['windows'] as $window) {
            if ($window['from'] <= $now + DAYSECS) {
                $findings[] = new finding('exam_load', finding::WARNING, [
                    'count' => $window['count'],
                    'time' => userdate($window['start'], get_string('strftimedatetimeshort', 'langconfig')),
                    // Times move a little when people are enrolled. The day and the half of it name the same window.
                    'key' => intdiv($window['start'], 12 * HOURSECS),
                ]);
            }
        }
        return $findings;
    }
}
