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

namespace tool_siteguardian\external;

defined('MOODLE_INTERNAL') || die();

require_once(__DIR__ . '/../siteguardian_testcase.php');

/**
 * Tests for the web services.
 *
 * @package    tool_siteguardian
 * @category   test
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers \tool_siteguardian\external\helper
 * @covers \tool_siteguardian\external\accept_baseline
 * @covers \tool_siteguardian\external\add_presets
 * @covers \tool_siteguardian\external\delete_policy
 * @covers \tool_siteguardian\external\execute_cleanup
 * @covers \tool_siteguardian\external\manage_course
 * @covers \tool_siteguardian\external\notify_owner
 * @covers \tool_siteguardian\external\retry_task
 * @covers \tool_siteguardian\external\run_scan
 * @covers \tool_siteguardian\external\set_policy_state
 * @covers \tool_siteguardian\external\triage_task_log
 * @covers \tool_siteguardian\event\task_retried
 */
final class external_test extends \tool_siteguardian\siteguardian_testcase {
    /**
     * Calls a web service like the browser does.
     *
     * @param string $name
     * @param array $args
     * @return array
     */
    private function call(string $name, array $args = []): array {
        $_POST['sesskey'] = sesskey();
        $GLOBALS['PAGE'] = new \moodle_page();
        $result = \core_external\external_api::call_external_function('tool_siteguardian_' . $name, $args, true);
        return $result['error']
            ? ['error' => $result['exception']->errorcode]
            : (array) $result['data'];
    }

    /**
     * Every service refuses people without its capability, also those who may see the page.
     *
     * @dataProvider service_provider
     * @param string $name
     * @param array $args
     * @param string $needed
     */
    public function test_capabilities(string $name, array $args, string $needed): void {
        $this->setUser($this->getDataGenerator()->create_user());
        $this->assertSame('nopermissions', $this->call($name, $args)['error']);
        if ($needed !== 'view') {
            $others = array_diff(['view', 'managepolicies', 'executecleanup', 'useai'], [$needed]);
            $this->login_with(...$others);
            $this->assertSame('nopermissions', $this->call($name, $args)['error']);
            $this->login_with($needed);
            $this->assertSame('nopermissions', $this->call($name, $args)['error']);
        }
    }

    /**
     * Services with the capability they need.
     *
     * @return array[]
     */
    public static function service_provider(): array {
        return [
            'run_scan' => ['run_scan', ['section' => 'storage'], 'view'],
            'execute_cleanup preview' => ['execute_cleanup', ['name' => 'orphaned_drafts'], 'executecleanup'],
            'execute_cleanup' => ['execute_cleanup', ['name' => 'orphaned_drafts', 'dryrun' => false], 'executecleanup'],
            'triage_task_log' => ['triage_task_log', ['key' => 'a'], 'useai'],
            'retry_task' => ['retry_task', ['key' => 'a'], 'executecleanup'],
            'set_policy_state on' => ['set_policy_state', ['policyid' => 1, 'enabled' => true, 'token' => 'a'], 'executecleanup'],
            'set_policy_state off' => ['set_policy_state', ['policyid' => 1, 'enabled' => false], 'managepolicies'],
            'delete_policy' => ['delete_policy', ['policyid' => 1], 'managepolicies'],
            'add_presets' => ['add_presets', [], 'managepolicies'],
            'manage_course' => ['manage_course', ['courseid' => 1, 'operation' => 'exempt'], 'managepolicies'],
            'accept_baseline' => ['accept_baseline', ['hash' => 'x'], 'managepolicies'],
            'notify_owner' => ['notify_owner', ['fileid' => 1], 'executecleanup'],
        ];
    }

    /**
     * Preview and run.
     */
    public function test_cleanup(): void {
        global $DB, $USER;
        $this->file([
            'contextid' => \core\context\user::instance($USER->id)->id, 'component' => 'user', 'filearea' => 'draft', 'itemid' => 7,
        ], 'old', 30);
        $preview = $this->call('execute_cleanup', ['name' => 'orphaned_drafts']);
        $this->assertSame(1, $preview['total']);
        $this->assertCount(1, $preview['items']);
        $this->assertSame('error_token', $this->call('execute_cleanup', ['name' => 'orphaned_drafts', 'dryrun' => false])['error']);
        $result = $this->call('execute_cleanup', ['name' => 'orphaned_drafts', 'dryrun' => false, 'token' => $preview['token']]);
        $this->assertSame(1, $result['total']);
        $this->assertFalse($DB->record_exists('files', ['filearea' => 'draft', 'itemid' => 7]));
    }

    /**
     * Signs in names come back once, not escaped twice.
     */
    public function test_names_with_signs(): void {
        $course = $this->old_course(['fullname' => 'Copy of R&D > 3']);
        $preview = $this->call('execute_cleanup', ['name' => 'shell_archive', 'ids' => [(string) $course->id]]);
        $this->assertSame('Copy of R&D > 3', $preview['items'][0]['label']);
    }

    /**
     * People who manage policies see their preview, but cannot switch them on.
     */
    public function test_policy_state(): void {
        $policy = $this->policy('archive', [], false);
        $args = ['policyid' => $policy->record->id, 'name' => 'course_archive'];
        $this->login_with('view', 'managepolicies');
        $token = $this->call('execute_cleanup', $args)['token'];
        $on = ['policyid' => $policy->record->id, 'enabled' => true];
        $this->assertSame('nopermissions', $this->call('set_policy_state', $on + ['token' => $token])['error']);
        $this->login_with('view', 'managepolicies', 'executecleanup');
        $this->assertSame('error_token', $this->call('set_policy_state', $on + ['token' => $token])['error']);
        $token = $this->call('execute_cleanup', $args)['token'];
        $this->assertTrue($this->call('set_policy_state', $on + ['token' => $token])['enabled']);
        $this->assertTrue(\tool_siteguardian\lifecycle\policy::get($policy->record->id)->is_effective());
        $this->assertFalse($this->call('set_policy_state', ['enabled' => false] + $on)['enabled']);
        $this->assertTrue($this->call('delete_policy', ['policyid' => $policy->record->id])['deleted']);
        $this->assertSame(4, $this->call('add_presets')['count']);
        $this->assertSame('error_presets', $this->call('add_presets')['error']);
    }

    /**
     * Decisions about one course.
     */
    public function test_manage_course(): void {
        global $DB;
        $course = $this->old_course();
        $manage = fn($operation, $id = null) => $this->call(
            'manage_course',
            ['courseid' => $id ?? $course->id, 'operation' => $operation]
        );
        $manage('exempt');
        $this->assertEquals(1, $DB->get_field('tool_siteguardian_courses', 'exempt', ['courseid' => $course->id]));
        $manage('include');
        $this->assertEquals(0, $DB->get_field('tool_siteguardian_courses', 'exempt', ['courseid' => $course->id]));
        \tool_siteguardian\lifecycle\deletion::announce($course->id, 0, 2);
        $this->assertSame('none', $manage('cancel')['stage']);
        // A course that somebody else has hidden stays hidden.
        $DB->set_field('course', 'visible', 0, ['id' => $course->id]);
        $this->assertSame('invalidparameter', $manage('restore')['error']);
        $DB->set_field('course', 'visible', 1, ['id' => $course->id]);
        \tool_siteguardian\lifecycle\course_archiver::archive($course->id, 0);
        $this->assertSame('none', $manage('restore')['stage']);
        $this->assertSame('invalidparameter', $manage('delete')['error']);
        $this->assertSame('invalidparameter', $manage('exempt', SITEID)['error']);
    }

    /**
     * Teachers are told about a file once in a month, without the file name of a learner.
     */
    public function test_notify_owner(): void {
        set_config('largefilemb', 1, 'tool_siteguardian');
        $course = $this->getDataGenerator()->create_course();
        $teacher = $this->getDataGenerator()->create_and_enrol($course, 'editingteacher');
        $this->getDataGenerator()->create_and_enrol($course);
        $assign = $this->getDataGenerator()->create_module('assign', ['course' => $course->id]);
        $file = $this->file([
            'contextid' => \core\context\module::instance($assign->cmid)->id, 'component' => 'assignsubmission_file',
            'filearea' => 'submission_files', 'filename' => 'JaneDoe.zip',
        ], str_repeat('z', 1024 * 1024));
        $sink = $this->redirectMessages();
        $this->assertSame(1, $this->call('notify_owner', ['fileid' => (int) $file->get_id()])['count']);
        $messages = $sink->get_messages();
        $this->assertEquals($teacher->id, $messages[0]->useridto);
        $this->assertStringNotContainsString('JaneDoe', $messages[0]->fullmessage);
        $this->assertSame('error_notified', $this->call('notify_owner', ['fileid' => (int) $file->get_id()])['error']);
        $this->assertSame('error_gone', $this->call('notify_owner', ['fileid' => 987654])['error']);
    }

    /**
     * Failed tasks, scans and the review.
     */
    public function test_other_services(): void {
        global $DB;
        $this->task_log('Scheduled task failed: x,Broken');
        $class = '\\' . \core\task\automated_backup_task::class;
        $DB->set_field('task_scheduled', 'faildelay', 3600, ['classname' => $class]);
        $DB->set_field('task_scheduled', 'disabled', 0, ['classname' => $class]);
        $key = array_key_first(\tool_siteguardian\audit\task_scanner::clusters());
        $this->assertSame(1, $this->call('retry_task', ['key' => $key])['count']);
        $this->assertEquals(0, $DB->get_field('task_scheduled', 'faildelay', ['classname' => $class]));
        $this->assertSame('error_gone', $this->call('retry_task', ['key' => 'abc'])['error']);
        $this->assertSame('error_noai', $this->call('triage_task_log', ['key' => $key])['error']);
        $this->assertGreaterThan(0, $this->call('run_scan', ['section' => 'all'])['timecreated']);
        $this->assertGreaterThan(0, $this->call('accept_baseline', [
            'hash' => \tool_siteguardian\audit\security_scanner::mark(),
        ])['timecreated']);
        $this->assertGreaterThan(0, \tool_siteguardian\audit\security_scanner::reviewed());
    }

    /**
     * Rights that came after the list was opened are not accepted, and administrators hear of new rights before they are.
     */
    public function test_accept_only_what_was_seen(): void {
        global $DB;
        \tool_siteguardian\audit\security_scanner::accept();
        $mark = \tool_siteguardian\audit\security_scanner::mark();
        $user = $this->getDataGenerator()->create_user();
        $roleid = $DB->get_field('role', 'id', ['shortname' => 'manager']);
        role_assign($roleid, $user->id, \core\context\system::instance());
        $this->assertSame('error_token', $this->call('accept_baseline', ['hash' => $mark])['error']);
        $this->assertCount(1, \tool_siteguardian\audit\security_scanner::drift());

        $this->preventResetByRollback();
        $sink = $this->redirectMessages();
        $this->call('accept_baseline', ['hash' => \tool_siteguardian\audit\security_scanner::mark()]);
        $this->assertCount(1, $sink->get_messages());
        $this->assertSame([], \tool_siteguardian\audit\security_scanner::drift());
        $this->assertTrue($DB->record_exists('tool_siteguardian_auditlog', ['actiontype' => 'accept_baseline', 'itemcount' => 1]));
    }

    /**
     * People who may only look cannot start scans again and again, and old results do not pile up.
     */
    public function test_scans_are_limited(): void {
        global $DB;
        $user = $this->getDataGenerator()->create_user();
        $roleid = $this->getDataGenerator()->create_role();
        assign_capability('tool/siteguardian:view', CAP_ALLOW, $roleid, SYSCONTEXTID);
        role_assign($roleid, $user->id, SYSCONTEXTID);
        \tool_siteguardian\audit\scan_runner::run('tasks');
        $table = \tool_siteguardian\audit\snapshot_store::TABLE;
        $DB->set_field($table, 'timecreated', time() - 600);
        \cache::make('tool_siteguardian', 'snapshots')->purge();
        $this->setUser($user);
        $this->call('run_scan', ['section' => 'tasks', 'force' => true]);
        $this->assertSame(1, $DB->count_records($table));
        $this->setAdminUser();
        $this->call('run_scan', ['section' => 'tasks']);
        $this->assertSame(2, $DB->count_records($table));
        $DB->set_field($table, 'timecreated', time() - 3 * DAYSECS);
        \tool_siteguardian\audit\snapshot_store::prune();
        $this->assertSame(1, $DB->count_records($table));
    }
}
