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

use tool_siteguardian\audit\snapshot_store;

defined('MOODLE_INTERNAL') || die();

require_once(__DIR__ . '/../siteguardian_testcase.php');

/**
 * Tests for the pages and reports.
 *
 * @package    tool_siteguardian
 * @category   test
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers \tool_siteguardian\output\dashboard
 * @covers \tool_siteguardian\output\renderer
 * @covers \tool_siteguardian\output\tab
 * @covers \tool_siteguardian\output\tab_storage
 * @covers \tool_siteguardian\output\tab_lifecycle
 * @covers \tool_siteguardian\output\tab_upgrade
 * @covers \tool_siteguardian\output\tab_triage
 * @covers \tool_siteguardian\output\tab_security
 * @covers \tool_siteguardian\output\tab_log
 * @covers \tool_siteguardian\output\csv_report
 * @covers \tool_siteguardian\check\site_hygiene_check
 * @covers \tool_siteguardian\task\daily_hygiene_scan
 * @covers \tool_siteguardian\config
 * @covers \tool_siteguardian\admin_setting_number
 * @covers \tool_siteguardian\form\policy_form
 */
final class dashboard_test extends \tool_siteguardian\siteguardian_testcase {
    /**
     * Renders a tab.
     *
     * @param string $tab
     * @return string
     */
    private function render(string $tab): string {
        global $PAGE;
        $PAGE = new \moodle_page();
        $PAGE->set_url('/admin/tool/siteguardian/index.php');
        $PAGE->set_context(\core\context\system::instance());
        return $PAGE->get_renderer('tool_siteguardian')->render(new dashboard($tab, $PAGE->url));
    }

    /**
     * Runs the nightly scan.
     *
     * @return string
     */
    private function scan(): string {
        ob_start();
        (new \tool_siteguardian\task\daily_hygiene_scan())->execute();
        return ob_get_clean();
    }

    /**
     * One part of the nightly scan that fails every time is noticed, although all others are new.
     */
    public function test_one_old_part_is_noticed(): void {
        global $DB;
        $this->scan();
        $rules = fn() => array_map(fn($finding) => $finding->rule, \tool_siteguardian\advice\advisor::current());
        $this->assertNotContains('scan_old', $rules());
        $old = time() - 4 * DAYSECS;
        $DB->set_field('tool_siteguardian_snapshots', 'timecreated', $old, ['scantype' => 'upgrade']);
        \cache_helper::purge_by_definition('tool_siteguardian', 'snapshots');
        $this->assertContains('scan_old', $rules());
        $details = (new \tool_siteguardian\check\site_hygiene_check())->get_result()->get_details();
        $this->assertStringContainsString(userdate($old), $details);
        $this->assertSame($old, snapshot_store::oldest());
    }

    /**
     * A part that has never succeeded is named, but not in the first night.
     *
     * @dataProvider parts
     * @param string $part
     */
    public function test_part_that_never_succeeded(string $part): void {
        global $DB;
        $rules = fn() => array_column(\tool_siteguardian\advice\advisor::current(), null, 'rule');
        $check = fn() => (new \tool_siteguardian\check\site_hygiene_check())->get_result();
        $failed = function (int $ago) use ($part, $DB): void {
            $this->scan();
            $DB->delete_records('tool_siteguardian_snapshots', ['scantype' => $part]);
            \cache_helper::purge_by_definition('tool_siteguardian', 'snapshots');
            set_config('scanwaiting', json_encode([$part => time() - $ago]), 'tool_siteguardian');
        };
        $failed(HOURSECS);
        $this->assertArrayNotHasKey('scan_missing', $rules());
        $this->assertStringNotContainsString('never succeeded', $check()->get_details());

        $failed(2 * DAYSECS);
        $this->assertStringContainsString($part, $rules()['scan_missing']->message());
        $this->assertSame(\core\check\result::WARNING, $check()->get_status());
        $this->assertStringContainsString(get_string('rule_scan_missing', 'tool_siteguardian'), $this->render('overview'));
        $this->assertStringContainsString($part, $check()->get_details());
        $metrics = \tool_siteguardian\integration\metrics::collect();
        $this->assertEqualsWithDelta(time() - 2 * DAYSECS, $metrics['last_scan_timestamp_seconds'][0][1], 60);

        \tool_siteguardian\audit\scan_runner::run($part);
        $this->assertArrayNotHasKey('scan_missing', $rules());
    }

    /**
     * Parts of the scan: the one that the whole page depends on, and another.
     *
     * @return array[]
     */
    public static function parts(): array {
        return [['storage'], ['upgrade']];
    }

    /**
     * The nightly scan remembers since when a part waits for its first success.
     */
    public function test_waiting_parts_are_remembered(): void {
        $waiting = fn() => json_decode((string) get_config('tool_siteguardian', 'scanwaiting'), true);
        snapshot_store::remember_waiting();
        $this->assertSame(\tool_siteguardian\audit\scan_runner::names(), array_keys($waiting()));
        $first = ['storage' => time() - DAYSECS, 'gone' => 5];
        set_config('scanwaiting', json_encode($first), 'tool_siteguardian');
        snapshot_store::save('upgrade', []);
        snapshot_store::remember_waiting();
        $this->assertSame($first['storage'], $waiting()['storage']);
        $this->assertArrayNotHasKey('upgrade', $waiting());
        $this->assertArrayNotHasKey('gone', $waiting());
    }

    /**
     * All tabs work before the first scan and with data, and show no missing texts.
     */
    public function test_all_tabs(): void {
        global $USER;
        foreach (array_keys(dashboard::TABS) as $tab) {
            $this->assertStringContainsString('data-region="siteguardian"', $this->render($tab));
        }
        $course = $this->old_course(['fullname' => 'Copy <script>alert(1)</script> & n<30']);
        $archived = $this->old_course(['fullname' => 'Archived course']);
        \tool_siteguardian\lifecycle\course_archiver::archive($archived->id, 0);
        \tool_siteguardian\lifecycle\policy::add_presets((int) $USER->id);
        $this->policy('archive', ['name' => 'Rule <b>one</b>']);
        \tool_siteguardian\lifecycle\cleanup_executor::preview('orphaned_drafts', null, (int) $USER->id);
        $this->task_log('Scheduled task failed: x,Broken <script>alert(2)</script>');
        \tool_siteguardian\audit\security_scanner::accept();
        $this->login_with('view');
        $this->setAdminUser();
        $this->scan();
        foreach (array_keys(dashboard::TABS) as $tab) {
            $html = $this->render($tab);
            $this->assertStringNotContainsString('[[', $html);
            $this->assertStringNotContainsString('<script>alert', $html);
        }
        $html = $this->render('lifecycle');
        $this->assertStringContainsString('/course/view.php?id=' . $course->id, $html);
        $this->assertStringContainsString('Archived course', $html);
        $this->assertStringContainsString('Rule &lt;b&gt;one', $html);
        $this->assertStringContainsString('Broken', $this->render('triage'));
        $this->assertDebuggingNotCalled();
    }

    /**
     * Logs of tasks are for administrators, so the list shows their messages without secrets.
     */
    public function test_no_secrets_in_messages(): void {
        $this->task_log('Scheduled task failed: x,No answer for postman password=geheim77 at 10.11.12.13');
        $this->task_log('Scheduled task failed: x,Broken for jane@example.edu');
        $this->login_with('view');
        $html = $this->render('triage');
        $this->assertStringContainsString('No answer for postman password=[SECRET]', $html);
        $this->assertStringContainsString('Broken for [EMAIL]', $html);
        $this->assertStringNotContainsString('10.11.12.13', $html);
        $this->assertStringNotContainsString('tasklogs.php', $html);
        $this->setAdminUser();
        $this->assertStringContainsString('tasklogs.php', $this->render('triage'));
    }

    /**
     * People who may only look get no buttons that change something.
     */
    public function test_buttons_need_rights(): void {
        global $USER;
        $this->old_course();
        \tool_siteguardian\lifecycle\policy::add_presets((int) $USER->id);
        $this->file([
            'contextid' => \core\context\user::instance($USER->id)->id, 'component' => 'user', 'filearea' => 'draft', 'itemid' => 7,
        ], 'old', 30);
        $this->scan();
        $count = function (): int {
            $html = implode('', array_map(fn($tab) => $this->render($tab), array_keys(dashboard::TABS)));
            preg_match_all('/data-action="siteguardian-(?!scan|search|level|copy)/', $html, $matches);
            return count($matches[0]);
        };
        $this->assertGreaterThan(5, $count());
        $this->login_with('view');
        $this->assertSame(0, $count());
    }

    /**
     * Reports have the same number of cells in each row, and no cell is a formula.
     */
    public function test_reports(): void {
        global $USER;
        $this->scan();
        \tool_siteguardian\lifecycle\cleanup_executor::preview('orphaned_drafts', null, (int) $USER->id);
        foreach (['plugins', 'privacy', 'log'] as $report) {
            $rows = iterator_to_array(csv_report::rows($report), false);
            $this->assertGreaterThan(1, count($rows));
            foreach ($rows as $row) {
                $this->assertCount(count($rows[0]), $row);
            }
        }
        $this->assertSame("'=1+1", csv_report::cell('=1+1'));
        $this->assertSame("'@x", csv_report::cell('@x'));
        $this->assertSame('-5', csv_report::cell(-5));
        $this->expectException(\invalid_parameter_exception::class);
        csv_report::rows('users');
    }

    /**
     * The status report of Moodle.
     */
    public function test_status(): void {
        $check = new \tool_siteguardian\check\site_hygiene_check();
        $this->assertSame(\core\check\result::UNKNOWN, $check->get_result()->get_status());
        $this->assertStringContainsString('storage:', $this->scan());
        $this->assertNotSame(\core\check\result::UNKNOWN, $check->get_result()->get_status());
        \tool_siteguardian\audit\snapshot_store::save('security', ['openroles' => 1, 'drift' => 0, 'dormant' => 0]);
        $this->assertSame(\core\check\result::ERROR, $check->get_result()->get_status());
        $this->assertStringContainsString('<li>', $check->get_result()->get_details());
        $this->assertNotNull($check->get_action_link());
    }

    /**
     * Administrators hear about a new far-reaching role once.
     */
    public function test_alert(): void {
        global $DB;
        $this->preventResetByRollback();
        \tool_siteguardian\audit\security_scanner::accept();
        $user = $this->getDataGenerator()->create_user();
        role_assign($DB->get_field('role', 'id', ['shortname' => 'manager']), $user->id, SYSCONTEXTID);
        $sink = $this->redirectMessages();
        $this->scan();
        $this->scan();
        $messages = $sink->get_messages();
        $this->assertCount(1, $messages);
        $this->assertSame('tool_siteguardian', $messages[0]->component);
        $this->assertStringNotContainsString($user->lastname, $messages[0]->fullmessage);
    }

    /**
     * Numbers in the settings have limits, also when they were written around the form.
     */
    public function test_numbers(): void {
        $setting = new \tool_siteguardian\admin_setting_number('tool_siteguardian/recentdays', 'a', 'b', 30, 30, 3650);
        $this->assertTrue($setting->validate('30'));
        $this->assertNotTrue($setting->validate('5'));
        $this->assertNotTrue($setting->validate('x'));
        set_config('recentdays', 1, 'tool_siteguardian');
        $this->assertSame(30, \tool_siteguardian\config::number('recentdays'));
        set_config('shellnames', " Copy \n\nab\ntest", 'tool_siteguardian');
        $this->assertContains('test', \tool_siteguardian\config::shell_names());
        $this->assertNotContains('', \tool_siteguardian\config::shell_names());
    }

    /**
     * The form stores a policy, and only for people who may do that.
     */
    public function test_form(): void {
        $class = \tool_siteguardian\form\policy_form::class;
        $data = [
            'id' => 0, 'name' => 'New', 'policytype' => 'course', 'actionstage' => 'archive', 'categoryid' => 0,
            'basis' => 'enddate',
            'inactivedays' => 200, 'maxenrolments' => -1, 'gracedays' => 14, 'keepbackups' => 1, 'maxagedays' => 0,
        ];
        $form = new $class(null, null, 'post', '', [], true, $class::mock_ajax_submit($data), true);
        $this->assertTrue($form->is_validated());
        $id = $form->process_dynamic_submission()['id'];
        $this->assertSame('New', \tool_siteguardian\lifecycle\policy::get($id)->record->name);
        $form = new $class(null, null, 'post', '', [], true, $class::mock_ajax_submit(['inactivedays' => 5] + $data), true);
        $this->assertFalse($form->is_validated());
        $this->login_with('view', 'executecleanup');
        $this->expectException(\required_capability_exception::class);
        new $class(null, null, 'post', '', [], true, $class::mock_ajax_submit($data), true);
    }
}
