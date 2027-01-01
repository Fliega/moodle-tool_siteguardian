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
 * Attack on the nights: one part fails, and the others have to go on.
 *
 * @package    tool_siteguardian
 * @category   test
 * @copyright  2026 Fliega {@link http://fliega.com}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers \tool_siteguardian\lifecycle\steps
 * @covers \tool_siteguardian\lifecycle\policy_engine
 * @covers \tool_siteguardian\lifecycle\cleanup_executor
 * @covers \tool_siteguardian\lifecycle\deletion
 * @covers \tool_siteguardian\lifecycle\notifier
 * @covers \tool_siteguardian\lifecycle\archive_exporter
 * @covers \tool_siteguardian\task\daily_hygiene_scan
 * @covers \tool_siteguardian\task\archive_logs
 * @covers \tool_siteguardian\task\lifecycle_enforcer
 */
final class interrupted_test extends \tool_siteguardian\siteguardian_testcase {
    /**
     * Runs a task that has to fail.
     *
     * @param \core\task\task_base $task
     * @return array The log and the problem
     */
    private function run_failing(\core\task\task_base $task): array {
        $problem = null;
        ob_start();
        try {
            $task->execute();
        } catch (\Throwable $e) {
            $problem = $e;
        }
        $log = ob_get_clean();
        $this->assertNotNull($problem, 'The task looks as if all went well.');
        return [$log, $problem];
    }

    /**
     * One policy that cannot run neither stops the others nor the courses whose time is over.
     */
    public function test_one_broken_policy(): void {
        global $DB;
        $broken = $this->policy('prune');
        // Left behind by a version that knew more kinds of policies.
        $DB->set_field(policy::TABLE, 'actionstage', 'compress', ['id' => $broken->record->id]);
        $this->policy('archive');
        $course = $this->old_course();
        // Not old enough for the policy, but its teachers were told three weeks ago.
        $chosen = $this->old_course([], 100);
        course_state::set($chosen->id, [
            'stage' => course_state::NOTIFIED, 'timenotified' => time() - 20 * DAYSECS, 'timedue' => time() - DAYSECS,
            'actionuserid' => (int) get_admin()->id,
        ]);
        // PHP warns about the unknown kind before it becomes an error.
        set_error_handler(fn() => true);
        [$log] = $this->run_failing(new \tool_siteguardian\task\lifecycle_enforcer());
        restore_error_handler();
        $this->assertStringContainsString("Policy {$broken->record->id} failed", $log);
        $this->assertEquals(0, $DB->get_field('course', 'visible', ['id' => $course->id]));
        $this->assertSame(course_state::QUEUED, course_state::get($chosen->id)->stage);
    }

    /**
     * If no teacher could be told, the time to object does not start, and the course is still there weeks later.
     */
    public function test_nobody_could_be_told(): void {
        global $DB;
        $course = $this->old_course();
        $this->getDataGenerator()->create_and_enrol($course, 'editingteacher');
        $this->policy('delete');
        $provider = $DB->get_record('message_providers', ['component' => 'tool_siteguardian', 'name' => 'coursenotice']);
        $DB->delete_records('message_providers', ['id' => $provider->id]);
        $sink = $this->redirectMessages();
        ob_start();
        (new \tool_siteguardian\task\lifecycle_enforcer())->execute();
        ob_end_clean();
        for ($i = 0; $i < 2; $i++) {
            $task = new \tool_siteguardian\task\export_course();
            $task->set_custom_data(['courseid' => $course->id]);
            [, $problem] = $this->run_failing($task);
            $this->assertSame('error_notice', $problem->errorcode);
            $this->resetDebugging();
            $state = course_state::get($course->id);
            $this->assertSame([course_state::EXPORTING, 0, 0], [$state->stage, $state->timenotified, $state->timedue]);
            // Backups of failed attempts do not pile up.
            $this->assertCount(0, archive_exporter::files());
        }
        // As soon as messages work again, the task succeeds.
        $DB->insert_record('message_providers', $provider);
        $this->run_adhoc();
        $this->assertCount(1, $sink->get_messages());
        $this->assertSame(course_state::NOTIFIED, course_state::get($course->id)->stage);
        $this->assertGreaterThan(time() + 13 * DAYSECS, course_state::get($course->id)->timedue);
        $this->assertCount(1, archive_exporter::files());
    }

    /**
     * A course without teachers has nobody to tell. That is no failure.
     */
    public function test_course_without_teachers(): void {
        $course = $this->old_course();
        $this->getDataGenerator()->create_and_enrol($course);
        deletion::announce($course->id, (int) $this->policy('delete')->record->id, 0);
        $this->run_adhoc();
        $this->assertSame(course_state::NOTIFIED, course_state::get($course->id)->stage);
    }

    /**
     * What cannot be cleaned up is counted, and the log of the server says why.
     */
    public function test_reason_of_a_failure(): void {
        global $USER;
        $ids = [
            (string) $this->old_course(['fullname' => 'Copy of Physics'])->id,
            (string) $this->old_course(['fullname' => 'Copy of Chemistry'])->id,
        ];
        $preview = cleanup_executor::preview('shell_archive', null, (int) $USER->id, $ids);
        $this->assertSame(2, $preview->total);
        // While the first course is archived, somebody else deletes the second one.
        \core\event\manager::phpunit_replace_observers([[
            'eventname' => \core\event\course_updated::class,
            'callback' => function (\core\event\course_updated $event) use ($ids) {
                foreach (array_diff($ids, [(string) $event->objectid]) as $id) {
                    delete_course((int) $id, false);
                }
            },
        ]]);
        $log = make_request_directory() . '/php.log';
        $before = ini_set('error_log', $log);
        $result = cleanup_executor::execute('shell_archive', null, $preview->token, (int) $USER->id);
        ini_set('error_log', $before);
        $this->assertSame([1, 1], [$result->done, $result->failed]);
        $this->assertCount(1, $result->errors);
        $this->assertMatchesRegularExpression('/Site Guardian: shell_archive of \d+: \S/', file_get_contents($log));
    }

    /**
     * One table with a changed file does not keep the other table from being moved.
     */
    public function test_log_tables_are_independent(): void {
        global $DB;
        set_config('logarchivemonths', 3, 'tool_siteguardian');
        [$first, $second] = array_keys(log_archiver::TABLES);
        // A file of the first table whose checksum is wrong.
        file_put_contents(log_archiver::folder() . "/$first-x.jsonl.gz", gzencode('{}'));
        file_put_contents(log_archiver::folder() . "/$first-x.json", json_encode([
            'table' => $first, 'cutoff' => time() - YEARSECS, 'rows' => 1, 'bytes' => 1, 'sha256' => 'x', 'created' => time(),
            'deleted' => 0,
        ]));
        $this->assertSame('grade_grades_history', $second);
        $DB->insert_record($second, (object) [
            'action' => 1, 'oldid' => 1, 'source' => 'test', 'timemodified' => time() - YEARSECS, 'loggeduser' => 2, 'itemid' => 1,
            'userid' => 2,
        ]);
        [$log] = $this->run_failing(new \tool_siteguardian\task\archive_logs());
        $this->assertStringContainsString("$first failed", $log);
        $this->assertSame(0, $DB->count_records($second));
    }

    /**
     * New rights that nobody could be told about are reported in the next night, and the monitoring server hears of them at once.
     */
    public function test_failed_message_about_rights(): void {
        global $DB;
        \tool_siteguardian\audit\security_scanner::accept();
        $user = $this->getDataGenerator()->create_user();
        role_assign($DB->get_field('role', 'id', ['shortname' => 'manager']), $user->id, SYSCONTEXTID);
        set_config('rolealerts', 1, 'tool_siteguardian');
        set_config('webhookformat', 'slack', 'tool_siteguardian');
        set_config('curlsecurityblockedhosts', '');
        set_config('webhookurl', \core\encryption::encrypt('https://example.com/hook'), 'tool_siteguardian');
        $sink = $this->redirectMessages();
        $provider = $DB->get_record('message_providers', ['component' => 'tool_siteguardian', 'name' => 'rolealert']);
        $DB->delete_records('message_providers', ['id' => $provider->id]);
        $night = function (): string {
            \curl::mock_response('ok');
            ob_start();
            (new \tool_siteguardian\task\daily_hygiene_scan())->execute();
            return ob_get_clean();
        };
        $log = $night();
        $this->resetDebugging();
        $this->assertMatchesRegularExpression('/[1-9]\d* new findings about roles, 0 messages/', $log);
        $this->assertStringContainsString('alerts sent.', $log);
        $DB->insert_record('message_providers', $provider);
        $this->assertStringContainsString('new findings about roles, 1 messages', $night());
        $this->assertStringNotContainsString('new findings about roles', $night());
        $this->assertCount(1, $sink->get_messages());
    }
}
