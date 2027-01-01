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

namespace tool_siteguardian\attack;

defined('MOODLE_INTERNAL') || die();

require_once(__DIR__ . '/../siteguardian_testcase.php');

/**
 * Attack: people with some rights look at, or change, more than these rights allow.
 *
 * @package    tool_siteguardian
 * @category   test
 * @copyright  2026 Fliega {@link http://fliega.com}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers \tool_siteguardian\output\dashboard
 * @covers \tool_siteguardian\output\tab
 * @covers \tool_siteguardian\output\tab_overview
 * @covers \tool_siteguardian\output\tab_storage
 * @covers \tool_siteguardian\output\tab_lifecycle
 * @covers \tool_siteguardian\output\tab_upgrade
 * @covers \tool_siteguardian\output\tab_triage
 * @covers \tool_siteguardian\output\tab_security
 * @covers \tool_siteguardian\output\tab_monitoring
 * @covers \tool_siteguardian\output\tab_exams
 * @covers \tool_siteguardian\output\tab_log
 * @covers \tool_siteguardian\external\delete_policy
 * @covers \tool_siteguardian\external\manage_course
 * @covers \tool_siteguardian\external\set_policy_state
 * @covers \tool_siteguardian\external\execute_cleanup
 * @covers \tool_siteguardian\external\manage_token
 * @covers \tool_siteguardian\external\test_webhook
 * @covers \tool_siteguardian\external\pin_config
 * @covers \tool_siteguardian\lifecycle\policy
 * @covers \tool_siteguardian\lifecycle\course_archiver
 */
final class rights_test extends \tool_siteguardian\siteguardian_testcase {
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
        return $result['error'] ? ['error' => $result['exception']->errorcode] : (array) $result['data'];
    }

    /**
     * Renders all tabs for the person who is logged in.
     *
     * @return string[] HTML by tab
     */
    private function tabs(): array {
        global $PAGE;
        $html = [];
        foreach (array_keys(\tool_siteguardian\output\dashboard::TABS) as $tab) {
            $PAGE = new \moodle_page();
            $PAGE->set_url('/admin/tool/siteguardian/index.php');
            $PAGE->set_context(\core\context\system::instance());
            $html[$tab] = $PAGE->get_renderer('tool_siteguardian')
                ->render(new \tool_siteguardian\output\dashboard($tab, $PAGE->url));
        }
        return $html;
    }

    /**
     * Neither folders of the server nor keys nor a button that changes something reach a person who may only look.
     */
    public function test_only_looking(): void {
        global $CFG;
        $secrets = [
            'webhooksecret' => 'secretofthewebhook', 'telemetrytoken' => 'secretofthetelemetry',
            'webhookurl' => 'https://chat.example.com/services/secretpath',
        ];
        foreach ($secrets as $name => $value) {
            set_config($name, $value, 'tool_siteguardian');
        }
        $this->task_log(
            "Scheduled task failed: Backup,Cannot open {$CFG->dataroot}/temp/backup for jane.doe@example.com "
                . 'token=abcdef0123456789',
        );
        $this->policy('archive');
        $this->old_course();
        ob_start();
        foreach (\tool_siteguardian\audit\scan_runner::names() as $name) {
            \tool_siteguardian\audit\scan_runner::run($name);
        }
        ob_end_clean();
        $this->login_with('view');
        $hidden = [$CFG->dataroot, $CFG->dirroot, 'jane.doe', 'abcdef0123456789', 'secretpath', ...array_values($secrets)];
        foreach ($this->tabs() as $tab => $html) {
            foreach ($hidden as $text) {
                $this->assertStringNotContainsString($text, $html, "Tab $tab shows $text");
            }
            preg_match_all('/data-action="(siteguardian-[a-z-]+)"/', $html, $found);
            $harmless = ['siteguardian-scan', 'siteguardian-search', 'siteguardian-level', 'siteguardian-copy', 'siteguardian-all'];
            $this->assertSame([], array_values(array_diff($found[1], $harmless)), "Tab $tab");
        }
    }

    /**
     * Two people work on the same list: whoever comes second gets an answer they can read, never an error of the database.
     */
    public function test_two_people_and_one_policy(): void {
        $policy = $this->policy('archive');
        $id = $policy->record->id;
        $token = $this->call('execute_cleanup', ['name' => 'course_archive', 'policyid' => $id])['token'];
        $this->assertTrue($this->call('delete_policy', ['policyid' => $id])['deleted']);
        // A double click, or the same button in the other window.
        $this->assertTrue($this->call('delete_policy', ['policyid' => $id])['deleted']);
        $this->assertSame('error_gone', $this->call('set_policy_state', ['policyid' => $id, 'enabled' => false])['error']);
        $on = ['policyid' => $id, 'enabled' => true, 'token' => $token];
        $this->assertSame('error_gone', $this->call('set_policy_state', $on)['error']);
        $this->assertSame('error_gone', $this->call('execute_cleanup', ['name' => 'course_archive', 'policyid' => $id])['error']);
    }

    /**
     * The same for courses: deleted, or shown again by somebody else.
     */
    public function test_two_people_and_one_course(): void {
        global $DB;
        $course = $this->old_course();
        \tool_siteguardian\lifecycle\course_archiver::archive($course->id, 0);
        $restore = ['courseid' => $course->id, 'operation' => 'restore'];
        $this->assertSame('none', $this->call('manage_course', $restore)['stage']);
        $this->assertSame('none', $this->call('manage_course', $restore)['stage']);
        $this->assertEquals(1, $DB->get_field('course', 'visible', ['id' => $course->id]));
        delete_course($course->id, false);
        foreach (['restore', 'exempt', 'cancel', 'include'] as $operation) {
            $this->assertSame('error_gone', $this->call('manage_course', ['operation' => $operation] + $restore)['error']);
        }
        $this->assertFalse($DB->record_exists('tool_siteguardian_courses', ['courseid' => $course->id]));
    }

    /**
     * Connections and the approved configuration need rights of their own.
     *
     * @dataProvider connections
     * @param string $name
     * @param array $args
     */
    public function test_connections(string $name, array $args): void {
        $before = get_config('tool_siteguardian');
        $this->login_with('view', 'managepolicies', 'executecleanup', 'useai');
        $this->assertSame('nopermissions', $this->call($name, $args)['error']);
        $this->login_with('manageintegrations');
        $this->assertSame('nopermissions', $this->call($name, $args)['error']);
        $this->assertEquals($before, get_config('tool_siteguardian'));
    }

    /**
     * Services that connect other systems.
     *
     * @return array[]
     */
    public static function connections(): array {
        return [
            'create a token' => ['manage_token', ['delete' => false]],
            'delete the token' => ['manage_token', ['delete' => true]],
            'send a test message' => ['test_webhook', []],
        ];
    }

    /**
     * A request without the key of the session changes nothing.
     */
    public function test_without_session_key(): void {
        global $DB;
        $id = $this->policy('archive')->record->id;
        unset($_POST['sesskey'], $_GET['sesskey']);
        $GLOBALS['PAGE'] = new \moodle_page();
        $services = [
            'delete_policy' => ['policyid' => $id],
            'set_policy_state' => ['policyid' => $id, 'enabled' => false],
        ];
        foreach ($services as $name => $args) {
            $result = \core_external\external_api::call_external_function("tool_siteguardian_$name", $args, true);
            $this->assertTrue($result['error']);
        }
        $this->assertEquals(1, $DB->get_field('tool_siteguardian_policies', 'enabled', ['id' => $id]));
    }

    /**
     * After a new login the choice of the version leads back to the same tab.
     */
    public function test_form_keeps_its_tab(): void {
        \tool_siteguardian\audit\scan_runner::run('upgrade');
        preg_match('/<form[^>]*action="([^"]+)"/', $this->tabs()['upgrade'], $found);
        $this->assertStringContainsString('tab=upgrade', $found[1]);
    }
}
