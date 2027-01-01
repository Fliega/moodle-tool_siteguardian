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

/**
 * The way of a course to its deletion: backup, notice, time to object, last check, deletion.
 *
 * @package    tool_siteguardian
 * @copyright  2026 Fliega {@link http://fliega.com}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class deletion {
    /** @var int Days between notice and deletion when a person chose the course */
    public const GRACE = 14;

    /** @var int Days after which a notice whose time is over no longer counts */
    public const NOTICEAGE = 30;

    /**
     * Starts with the backup. The notice follows when the backup is there.
     *
     * @param int $courseid
     * @param int $policyid 0 when a person chose the course
     * @param int $userid Person who chose the course, 0 for a policy
     */
    public static function announce(int $courseid, int $policyid, int $userid): void {
        course_state::set($courseid, [
            'stage' => course_state::EXPORTING, 'policyid' => $policyid, 'actionuserid' => $userid, 'timenotified' => 0,
            'timedue' => 0,
        ]);
        $task = new \tool_siteguardian\task\export_course();
        $task->set_custom_data(['courseid' => $courseid]);
        \core\task\manager::queue_adhoc_task($task, true);
        \tool_siteguardian\event\lifecycle_actioned::fire($courseid, 'announced', $policyid);
    }

    /**
     * Makes the backup and tells the teachers. Runs in the background.
     *
     * @param int $courseid
     */
    public static function export_and_notify(int $courseid): void {
        global $DB;
        $state = course_state::get($courseid);
        if ($state->stage !== course_state::EXPORTING || !$DB->record_exists('course', ['id' => $courseid])) {
            mtrace("Course $courseid: nothing to announce.");
            return;
        }
        $reason = self::objection($courseid, $state);
        if ($reason !== null) {
            mtrace("Course $courseid is not announced: $reason");
            course_state::cancel($courseid);
            return;
        }
        $filename = archive_exporter::export($courseid);
        $policy = $state->policyid ? policy::find($state->policyid) : null;
        $due = time() + ($policy ? $policy->record->gracedays : self::GRACE) * DAYSECS;
        if (course_state::get($courseid)->stage !== course_state::EXPORTING) {
            // The backup can take long, and somebody may have stopped the deletion meanwhile.
            mtrace("Course $courseid is not announced: it was cancelled");
            archive_exporter::discard($courseid, $filename);
            return;
        }
        try {
            $count = notifier::course_notice($courseid, $due);
        } catch (\Throwable $e) {
            // The time to object must not start before somebody was told. The task is tried again and makes a new backup.
            archive_exporter::discard($courseid, $filename);
            throw $e;
        }
        course_state::set($courseid, ['stage' => course_state::NOTIFIED, 'timenotified' => time(), 'timedue' => $due]);
        mtrace("Course $courseid: backup $filename, $count messages, not deleted before " . userdate($due));
        \tool_siteguardian\event\lifecycle_actioned::fire($courseid, 'notified', $state->policyid);
    }

    /**
     * Puts a course into the queue for the deletion.
     *
     * @param int $courseid
     * @param int $policyid 0 when a person chose the course
     * @param int $userid Person who chose the course, 0 for a policy
     */
    public static function queue(int $courseid, int $policyid, int $userid): void {
        course_state::set($courseid, ['stage' => course_state::QUEUED, 'policyid' => $policyid, 'actionuserid' => $userid]);
        $task = new \tool_siteguardian\task\delete_course();
        $task->set_custom_data(['courseid' => $courseid]);
        \core\task\manager::queue_adhoc_task($task, true);
        \tool_siteguardian\event\lifecycle_actioned::fire($courseid, 'queued', $policyid);
    }

    /**
     * Checks everything again and deletes the course. Runs in the background, possibly long after the decision.
     *
     * @param int $courseid
     */
    public static function delete(int $courseid): void {
        global $CFG, $DB;
        require_once($CFG->dirroot . '/course/lib.php');
        $state = course_state::get($courseid);
        if ($state->stage !== course_state::QUEUED || !$DB->record_exists('course', ['id' => $courseid])) {
            mtrace("Course $courseid: nothing to delete.");
            return;
        }
        $reason = self::objection($courseid, $state) ?? self::missing_notice($courseid, $state);
        if ($reason !== null) {
            mtrace("Course $courseid is not deleted: $reason");
            course_state::cancel($courseid);
            return;
        }
        // Empty courses are deleted without a notice, so there is no backup yet. Others may have changed since their notice.
        if ((int) $DB->get_field('course', 'cacherev', ['id' => $courseid]) >= $state->timenotified) {
            // A failure stops the deletion.
            mtrace("Course $courseid: backup " . archive_exporter::export($courseid));
            // The backup can take long, and somebody may have objected meanwhile.
            $state = course_state::get($courseid);
            $reason = $state->stage !== course_state::QUEUED ? 'it was cancelled'
                : self::objection($courseid, $state) ?? self::missing_notice($courseid, $state);
            if ($reason !== null) {
                mtrace("Course $courseid is not deleted: $reason");
                course_state::cancel($courseid);
                return;
            }
        }
        // The last argument is for Moodle 5.3 and later: this already runs in the background.
        if (!delete_course($courseid, false, false)) {
            throw new \moodle_exception('error_delete', 'tool_siteguardian', '', $courseid);
        }
        fix_course_sortorder();
        audit_log::add('course_deleted', 'Course ' . $courseid, 1, 0, false, $state->actionuserid, $courseid);
        mtrace("Course $courseid deleted.");
    }

    /**
     * Takes back the notices of courses that are used again or that no policy covers any more. If such a course becomes old again,
     * everything starts from the beginning: backup, message and waiting time.
     */
    public static function withdraw(): void {
        global $DB;
        foreach ($DB->get_records(course_state::TABLE, ['stage' => course_state::NOTIFIED], 'id', 'id, courseid') as $record) {
            $courseid = (int) $record->courseid;
            $reason = self::objection($courseid, course_state::get($courseid));
            if ($reason !== null) {
                mtrace("Course $courseid: the notice is taken back: $reason");
                course_state::cancel($courseid);
            }
        }
    }

    /**
     * What speaks against the deletion at this moment.
     *
     * @param int $courseid
     * @param \stdClass $state
     * @return string|null
     */
    private static function objection(int $courseid, \stdClass $state): ?string {
        $finder = new course_finder();
        $course = $finder->by_id([$courseid])[$courseid] ?? null;
        if (!$course) {
            return 'gone';
        }
        $reason = $finder->protection($course);
        if ($reason !== null) {
            return $reason;
        }
        if ($state->timenotified && $course->lastaccess >= $state->timenotified) {
            return 'somebody has opened it since the notice';
        }
        if ($state->timedue && $state->timedue < time() - self::NOTICEAGE * DAYSECS) {
            return 'the notice is too old';
        }
        if (!$state->policyid) {
            return match (true) {
                !policy::may_execute($state->actionuserid) => 'the person who chose it has no right to do so any more',
                (bool) $course->learners => 'learners',
                default => null,
            };
        }
        $policy = policy::find($state->policyid);
        if (!$policy || !$policy->is_effective()) {
            return 'the policy is switched off';
        }
        return iterator_count($finder->matching($policy, [$courseid])) ? null : 'the policy does not fit any more';
    }

    /**
     * Whether people should have been told first and were not, or still have time.
     *
     * @param int $courseid
     * @param \stdClass $state
     * @return string|null
     */
    private static function missing_notice(int $courseid, \stdClass $state): ?string {
        $course = (new course_finder())->by_id([$courseid])[$courseid];
        if (!$state->policyid && !$course->enrolled) {
            return null;
        }
        return $state->timenotified && $state->timedue <= time() ? null : 'the notice is missing';
    }
}
