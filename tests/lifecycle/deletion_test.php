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

defined('MOODLE_INTERNAL') || die();

require_once(__DIR__ . '/../siteguardian_testcase.php');

/**
 * Tests for the way of a course from the archive to its deletion.
 *
 * @package    tool_siteguardian
 * @category   test
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers \tool_siteguardian\lifecycle\deletion
 * @covers \tool_siteguardian\lifecycle\course_archiver
 * @covers \tool_siteguardian\lifecycle\archive_exporter
 * @covers \tool_siteguardian\lifecycle\policy_engine
 * @covers \tool_siteguardian\lifecycle\policy
 * @covers \tool_siteguardian\lifecycle\notifier
 * @covers \tool_siteguardian\lifecycle\course_state
 * @covers \tool_siteguardian\lifecycle\action\course_action
 * @covers \tool_siteguardian\lifecycle\action\course_archive
 * @covers \tool_siteguardian\lifecycle\action\course_notice
 * @covers \tool_siteguardian\lifecycle\action\course_delete
 * @covers \tool_siteguardian\lifecycle\action\shell_archive
 * @covers \tool_siteguardian\lifecycle\action\shell_delete
 * @covers \tool_siteguardian\event\lifecycle_actioned
 * @covers \tool_siteguardian\event\policy_changed
 * @covers \tool_siteguardian\task\export_course
 * @covers \tool_siteguardian\task\delete_course
 * @covers \tool_siteguardian\task\lifecycle_enforcer
 */
final class deletion_test extends \tool_siteguardian\siteguardian_testcase {
    /**
     * Runs the nightly task and the tasks that it has queued.
     */
    private function night(): void {
        ob_start();
        (new \tool_siteguardian\task\lifecycle_enforcer())->execute();
        ob_end_clean();
        $this->run_adhoc();
    }

    /**
     * An old course with a teacher and a learner with work.
     *
     * @return \stdClass With "teacher" and "learner"
     */
    private function used_course(): \stdClass {
        $course = $this->old_course(['fullname' => 'Old course']);
        $course->teacher = $this->getDataGenerator()->create_and_enrol($course, 'editingteacher');
        $course->learner = $this->getDataGenerator()->create_and_enrol($course, 'student', ['lastname' => 'Learnersname']);
        $forum = $this->getDataGenerator()->create_module('forum', ['course' => $course->id]);
        $this->getDataGenerator()->get_plugin_generator('mod_forum')->create_discussion([
            'course' => $course->id, 'forum' => $forum->id, 'userid' => $course->learner->id, 'name' => 'Privatepost',
        ]);
        return $course;
    }

    /**
     * Archive, message, time to object, deletion.
     */
    public function test_whole_way(): void {
        global $DB;
        $this->preventResetByRollback();
        $course = $this->used_course();
        $this->policy('archive');
        $sink = $this->redirectMessages();
        $this->night();
        $this->assertEquals(0, $DB->get_field('course', 'visible', ['id' => $course->id]));
        $this->assertSame(course_state::ARCHIVED, course_state::get($course->id)->stage);
        $tags = \core_tag_tag::get_item_tags_array('core', 'course', $course->id);
        $this->assertContains(get_string('tag_archived', 'tool_siteguardian'), $tags);
        $this->assertCount(0, $sink->get_messages());

        $this->policy('delete');
        $this->night();
        $state = course_state::get($course->id);
        $this->assertSame(course_state::NOTIFIED, $state->stage);
        $this->assertGreaterThan(time() + 13 * DAYSECS, $state->timedue);
        $messages = $sink->get_messages();
        $this->assertSame([(int) $course->teacher->id], array_map(fn($message) => (int) $message->useridto, $messages));
        $this->assertStringContainsString('Old course', $messages[0]->subject);

        // The backup has no trace of the learner.
        $files = archive_exporter::files();
        $this->assertCount(1, $files);
        $folder = make_request_directory();
        $files[0]->extract_to_pathname(get_file_packer('application/vnd.moodle.backup'), $folder);
        $all = '';
        $directory = new \RecursiveDirectoryIterator($folder, \FilesystemIterator::SKIP_DOTS);
        foreach (new \RecursiveIteratorIterator($directory) as $file) {
            $all .= file_get_contents($file->getPathname());
        }
        $this->assertStringContainsString('Old course', $all);
        $this->assertStringNotContainsString('Learnersname', $all);
        $this->assertStringNotContainsString('Privatepost', $all);

        // Nothing happens before the time is over.
        $this->night();
        $this->assertTrue($DB->record_exists('course', ['id' => $course->id]));
        $DB->set_field(course_state::TABLE, 'timedue', time() - 1);
        $DB->set_field('course', 'cacherev', time() - DAYSECS, ['id' => $course->id]);
        $this->night();
        $this->assertFalse($DB->record_exists('course', ['id' => $course->id]));
        $this->assertFalse($DB->record_exists(course_state::TABLE, ['courseid' => $course->id]));
        $this->assertTrue($DB->record_exists(audit_log::TABLE, ['actiontype' => 'course_deleted', 'targetid' => $course->id]));
        $this->assertCount(1, archive_exporter::files());
        $this->assertCount(1, $sink->get_messages());
    }

    /**
     * A visit after the message keeps the course.
     */
    public function test_visit_keeps_the_course(): void {
        global $DB;
        $course = $this->used_course();
        $this->policy('delete');
        $this->redirectMessages();
        $this->night();
        $DB->set_field(course_state::TABLE, 'timedue', time() - 1);
        $DB->insert_record('user_lastaccess', (object) [
            'userid' => $course->teacher->id, 'courseid' => $course->id, 'timeaccess' => time(),
        ]);
        $this->night();
        $this->assertTrue($DB->record_exists('course', ['id' => $course->id]));
        // The visit may also come after the course was put into the queue.
        deletion::queue($course->id, 0, 2);
        $this->run_adhoc();
        $this->assertTrue($DB->record_exists('course', ['id' => $course->id]));
        $this->assertSame(course_state::NONE, course_state::get($course->id)->stage);
    }

    /**
     * After a visit, or when nobody has acted on it for long, an old notice does not count: everybody is told again.
     */
    public function test_old_notice_does_not_count(): void {
        global $DB;
        $course = $this->used_course();
        $policy = $this->policy('delete');
        $this->redirectMessages();
        $announced = function (int $notified, int $due) use ($course, $policy) {
            course_state::set($course->id, [
                'stage' => course_state::NOTIFIED, 'policyid' => $policy->record->id,
                'timenotified' => time() - $notified * DAYSECS, 'timedue' => time() - $due * DAYSECS,
            ]);
        };
        // The teacher has opened the course 40 days ago, which is longer than the protection after a visit lasts.
        $DB->insert_record('user_lastaccess', (object) [
            'userid' => $course->teacher->id, 'courseid' => $course->id, 'timeaccess' => time() - 40 * DAYSECS,
        ]);
        $announced(45, 25);
        $this->night();
        $state = course_state::get($course->id);
        $this->assertTrue($DB->record_exists('course', ['id' => $course->id]));
        $this->assertGreaterThan(time() + 13 * DAYSECS, $state->timedue);
        // The same goes for a deletion that is already in the queue.
        $announced(45, 1);
        deletion::queue($course->id, $policy->record->id, 0);
        $this->run_adhoc();
        $this->assertTrue($DB->record_exists('course', ['id' => $course->id]));
        // Without a visit, but the policy was off for months.
        $DB->delete_records('user_lastaccess');
        $announced(200, 186);
        $this->night();
        $this->assertTrue($DB->record_exists('course', ['id' => $course->id]));
        $this->assertGreaterThan(time() + 13 * DAYSECS, course_state::get($course->id)->timedue);
    }

    /**
     * A queued deletion stops when the policy is switched off or nobody was told.
     */
    public function test_queued_deletion_is_checked_again(): void {
        global $DB;
        $course = $this->used_course();
        $policy = $this->policy('delete');
        deletion::queue($course->id, $policy->record->id, 0);
        $this->run_adhoc();
        $this->assertTrue($DB->record_exists('course', ['id' => $course->id]));

        course_state::set($course->id, ['timenotified' => time() - 30 * DAYSECS, 'timedue' => time() - DAYSECS]);
        deletion::queue($course->id, $policy->record->id, 0);
        $policy->disable();
        $this->run_adhoc();
        $this->assertTrue($DB->record_exists('course', ['id' => $course->id]));
        $this->assertSame(course_state::NONE, course_state::get($course->id)->stage);
    }

    /**
     * A policy stops when the person who switched it on loses the right.
     */
    public function test_policy_of_somebody_without_right(): void {
        global $DB;
        $course = $this->used_course();
        $user = $this->login_with('view', 'managepolicies', 'executecleanup');
        $policy = $this->policy('archive');
        $this->assertTrue($policy->is_effective());
        role_unassign_all(['userid' => $user->id]);
        $this->assertFalse(policy::get($policy->record->id)->is_effective());
        $this->night();
        $this->assertEquals(1, $DB->get_field('course', 'visible', ['id' => $course->id]));
    }

    /**
     * No more courses in one night than the setting says.
     */
    public function test_limit_of_one_night(): void {
        global $DB;
        set_config('coursesperrun', 2, 'tool_siteguardian');
        for ($i = 0; $i < 3; $i++) {
            $this->old_course();
        }
        $policy = $this->policy('archive');
        $preview = cleanup_executor::preview('course_archive', $policy, 2);
        $this->assertSame([3, 2], [$preview->total, count($preview->candidates)]);
        $this->policy('archive', ['basis' => 'timecreated']);
        $this->night();
        $this->assertSame(1, $DB->count_records_select('course', 'visible = 1 AND id <> ?', [SITEID]));
    }

    /**
     * Empty test courses go at once, but with a backup. Courses with learners never go this way.
     */
    public function test_shells(): void {
        global $DB, $USER;
        $empty = $this->old_course(['fullname' => 'Copy A']);
        $teacher = $this->old_course(['fullname' => 'Copy B']);
        $learner = $this->old_course(['fullname' => 'Copy C']);
        $this->getDataGenerator()->create_and_enrol($teacher, 'editingteacher');
        $this->getDataGenerator()->create_and_enrol($learner);
        $ids = array_map('strval', [$empty->id, $teacher->id, $learner->id]);
        $sink = $this->redirectMessages();
        $preview = cleanup_executor::preview('shell_delete', null, (int) $USER->id, $ids);
        $this->assertSame(2, $preview->total);
        $this->assertSame(['learners' => 1], $preview->skipped);
        cleanup_executor::execute('shell_delete', null, $preview->token, (int) $USER->id);
        $this->run_adhoc();
        $this->assertFalse($DB->record_exists('course', ['id' => $empty->id]));
        $this->assertTrue($DB->record_exists('course', ['id' => $teacher->id]));
        $this->assertSame(course_state::NOTIFIED, course_state::get($teacher->id)->stage);
        $this->assertCount(2, archive_exporter::files());
        $this->assertCount(1, $sink->get_messages());
        $DB->set_field(course_state::TABLE, 'timedue', time() - 1);
        $this->night();
        $this->assertFalse($DB->record_exists('course', ['id' => $teacher->id]));
        $this->assertTrue($DB->record_exists('course', ['id' => $learner->id]));
    }

    /**
     * Without a place for the backup nothing is deleted.
     */
    public function test_no_backup_no_deletion(): void {
        global $DB, $USER;
        $course = $this->old_course();
        set_config('archivetarget', 'gone', 'tool_siteguardian');
        deletion::queue($course->id, 0, (int) $USER->id);
        try {
            ob_start();
            deletion::delete($course->id);
            $this->fail('The missing folder was not noticed.');
        } catch (\moodle_exception $e) {
            $this->assertSame('error_target', $e->errorcode);
        } finally {
            ob_end_clean();
        }
        $this->assertTrue($DB->record_exists('course', ['id' => $course->id]));
    }

    /**
     * Backups can go to a folder of a repository, and old ones are removed from the file storage.
     */
    public function test_place_and_age_of_backups(): void {
        global $CFG, $DB;
        $course = $this->old_course();
        make_writable_directory($CFG->dataroot . '/repository/archive');
        $this->assertArrayHasKey('archive', archive_exporter::targets());
        set_config('archivetarget', 'archive', 'tool_siteguardian');
        $name = archive_exporter::export($course->id);
        $this->assertFileExists($CFG->dataroot . '/repository/archive/' . $name);
        $this->assertCount(0, archive_exporter::files());
        set_config('archivetarget', '', 'tool_siteguardian');
        archive_exporter::export($course->id);
        $this->assertSame(0, archive_exporter::prune());
        set_config('archivedays', 30, 'tool_siteguardian');
        $DB->set_field('files', 'timecreated', time() - 40 * DAYSECS, ['component' => 'tool_siteguardian']);
        $this->assertSame(1, archive_exporter::prune());
    }

    /**
     * An archived course can be shown again and is left alone from then on.
     */
    public function test_restore(): void {
        global $DB;
        $course = $this->old_course();
        $this->policy('archive');
        $this->night();
        course_archiver::restore($course->id);
        $this->assertEquals(1, $DB->get_field('course', 'visible', ['id' => $course->id]));
        $this->assertSame([], \core_tag_tag::get_item_tags_array('core', 'course', $course->id));
        $this->night();
        $this->assertEquals(1, $DB->get_field('course', 'visible', ['id' => $course->id]));
    }

    /**
     * Something that hangs for a week is started again.
     */
    public function test_give_up(): void {
        global $DB;
        $course = $this->old_course();
        course_state::set($course->id, ['stage' => course_state::EXPORTING]);
        $DB->set_field(course_state::TABLE, 'timemodified', time() - 2 * WEEKSECS);
        $this->night();
        $this->assertSame(course_state::NONE, course_state::get($course->id)->stage);
    }

    /**
     * Wrong values of a policy.
     */
    public function test_validation(): void {
        $good = (array) $this->policy('delete')->record;
        $fields = fn($changes) => array_keys(policy::validate((object) ($changes + $good)));
        $this->assertSame([], $fields([]));
        $this->assertSame(['name'], $fields(['name' => ' ']));
        $this->assertSame(['categoryid'], $fields(['categoryid' => 98765]));
        $this->assertSame(['inactivedays'], $fields(['inactivedays' => 100]));
        $this->assertSame(['gracedays'], $fields(['gracedays' => 1]));
        $this->assertSame(['basis'], $fields(['basis' => 'x']));
        $this->assertSame(['actionstage'], $fields(['actionstage' => 'prune']));
        $this->assertSame(['maxenrolments'], $fields(['maxenrolments' => -5]));
        $this->assertSame(['maxagedays'], $fields(['policytype' => 'backup', 'keepbackups' => 0]));
        $this->expectException(\invalid_parameter_exception::class);
        $this->policy('delete', ['gracedays' => 0]);
    }

    /**
     * A change switches a policy off and makes its previews useless.
     */
    public function test_change_switches_off(): void {
        global $DB, $USER;
        $policy = $this->policy('delete');
        cleanup_executor::preview('course_delete', $policy, (int) $USER->id);
        $this->assertSame(1, $DB->count_records(preview_store::TABLE));
        policy::save((object) (['name' => 'Other'] + (array) $policy->record), (int) $USER->id);
        $policy = policy::get($policy->record->id);
        $this->assertSame('Other', $policy->record->name);
        $this->assertFalse($policy->is_effective());
        $this->assertSame(0, $DB->count_records(preview_store::TABLE));
        $policy->delete();
        $this->assertNull(policy::find($policy->record->id));
    }

    /**
     * The recommended policies are valid and off.
     */
    public function test_presets(): void {
        global $USER;
        $this->assertCount(4, policy::add_presets((int) $USER->id));
        foreach (policy::all() as $policy) {
            $this->assertSame(0, $policy->record->enabled);
        }
        $this->assertSame([], policy::enabled(policy::COURSE));
    }
}
