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

namespace tool_siteguardian\advice;

use tool_siteguardian\audit\queue_monitor;
use tool_siteguardian\audit\snapshot_store;
use tool_siteguardian\output\board;
use tool_siteguardian\output\dashboard;

defined('MOODLE_INTERNAL') || die();

require_once(__DIR__ . '/../siteguardian_testcase.php');

/**
 * Tests of the findings and of the way they lead through the dashboard.
 *
 * @package    tool_siteguardian
 * @category   test
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers \tool_siteguardian\advice\advisor
 * @covers \tool_siteguardian\advice\finding
 * @covers \tool_siteguardian\advice\rules
 * @covers \tool_siteguardian\audit\queue_monitor
 * @covers \tool_siteguardian\output\board
 * @covers \tool_siteguardian\output\tab_overview
 */
final class advisor_test extends \tool_siteguardian\siteguardian_testcase {
    /**
     * Every rule has all its texts, and every address leads to a part of a page that exists.
     */
    public function test_every_rule_leads_somewhere(): void {
        global $CFG;
        $manager = get_string_manager();
        foreach (array_keys(rules::RULES) as $rule) {
            foreach (["finding_$rule", "rule_$rule", "rule_{$rule}_why", "rule_{$rule}_do"] as $name) {
                $this->assertTrue($manager->string_exists($name, 'tool_siteguardian'), $name);
            }
            $this->assertArrayHasKey(rules::tab($rule), dashboard::TABS);
            $part = rules::url($rule)->out(false);
            if (str_contains($part, '#')) {
                $folder = $CFG->dirroot . '/admin/tool/siteguardian/templates/';
                $template = file_get_contents($folder . 'tab_' . rules::tab($rule) . '.mustache');
                $this->assertStringContainsString('id="' . explode('#', $part)[1] . '"', $template, $rule);
            }
        }
        foreach (array_keys(rules::AREAS) as $area) {
            $this->assertTrue($manager->string_exists("card_$area", 'tool_siteguardian'), $area);
            $this->assertTrue($manager->string_exists("card_{$area}_detail", 'tool_siteguardian'), $area);
        }
    }

    /**
     * Results of scans become findings with the right level.
     */
    public function test_from_sections(): void {
        $row = ['component' => 'mod_x', 'path' => 'mod/x', 'verdict' => 'ready', 'drift' => [], 'update' => false];
        $sections = [
            'upgrade' => [
                'target' => 503,
                'plugins' => [
                    $row, ['verdict' => 'incompatible'] + $row, ['verdict' => 'undeclared', 'update' => true] + $row,
                    ['drift' => ['t: one', 't: two']] + $row,
                ],
                'environment' => ['known' => true, 'problems' => [
                    ['name' => 'php', 'needed' => '8.3', 'current' => '8.1', 'required' => true],
                    ['name' => 'sodium', 'needed' => '', 'current' => '', 'required' => false],
                ]],
            ],
            'database' => ['wrongengine' => ['a (MyISAM)'], 'wrongcollation' => [], 'log' => ['advice' => true, 'rows' => 9]],
            'storage' => ['missing' => ['found' => 3]],
            'security' => ['openroles' => 1, 'drift' => 2, 'dormant' => 0],
            'tasks' => ['critical' => 1, 'days' => 7],
            'lifecycle' => null,
        ];
        $this->assertSame([
            'plugin_incompatible' => 'error', 'plugin_undeclared' => 'warning', 'plugin_update' => 'warning',
            'schema_drift' => 'error', 'env_required' => 'error', 'env_recommended' => 'warning', 'database_tables' => 'warning',
            'log_size' => 'warning', 'missing_files' => 'error', 'open_roles' => 'error', 'new_rights' => 'warning',
            'failing_tasks' => 'warning',
        ], array_column(advisor::from_sections($sections), 'level', 'rule'));
        foreach (advisor::from_sections($sections) as $finding) {
            $this->assertStringNotContainsString('{$a', $finding->message());
            $this->assertStringNotContainsString('[[', $finding->message());
        }
        $this->assertNotContains('missing_files', array_column(advisor::from_sections($sections, 3), 'rule'));
        $this->assertSame([], advisor::from_sections([]));
    }

    /**
     * Only tasks that cron should have started count as waiting.
     */
    public function test_queue(): void {
        global $DB;
        $DB->delete_records('task_adhoc');
        $DB->delete_records('lock_db');
        $this->assertSame(['depth' => 0, 'oldest' => 0, 'stale' => 0], queue_monitor::read());
        $this->assertSame([], advisor::queue(queue_monitor::read()));
        $now = time();
        $task = ['component' => 'moodle', 'classname' => '\\x', 'customdata' => '', 'faildelay' => 0];
        foreach (
            [
                ['nextruntime' => $now - 2000], ['nextruntime' => $now - 10, 'attemptsavailable' => 3],
                ['nextruntime' => $now + 500], ['nextruntime' => $now - 9000, 'attemptsavailable' => 0],
                ['nextruntime' => $now - 9000, 'timestarted' => $now - 100],
                ['nextruntime' => $now - 200000, 'timestarted' => $now - 2 * DAYSECS],
            ] as $record
        ) {
            $DB->insert_record('task_adhoc', (object) ($record + $task));
        }
        $DB->insert_record('lock_db', (object) ['resourcekey' => 'a', 'owner' => 'x', 'expires' => $now - 60]);
        $DB->insert_record('lock_db', (object) ['resourcekey' => 'b', 'owner' => 'x', 'expires' => $now + 60]);
        $DB->insert_record('lock_db', (object) ['resourcekey' => 'c', 'owner' => null, 'expires' => $now - 60]);
        $queue = queue_monitor::read();
        $this->assertSame(2, $queue['depth']);
        $this->assertEqualsWithDelta(2000, $queue['oldest'], 5);
        $this->assertSame(2, $queue['stale']);
        set_config('alertqueuedepth', 1, 'tool_siteguardian');
        $this->assertSame(['queue_age', 'queue_depth', 'stale_locks'], array_column(advisor::queue($queue), 'rule'));
        set_config('alertqueueage', -1, 'tool_siteguardian');
        set_config('alertqueuedepth', -1, 'tool_siteguardian');
        $this->assertSame(['stale_locks'], array_column(advisor::queue($queue), 'rule'));
    }

    /**
     * The overview shows the most urgent first, and the board has the same colours.
     */
    public function test_overview(): void {
        global $PAGE;
        $PAGE->set_url('/admin/tool/siteguardian/index.php');
        $output = $PAGE->get_renderer('tool_siteguardian');
        $tab = new \tool_siteguardian\output\tab_overview($PAGE->url);
        $this->assertSame(['hasscan' => false], $tab->export_for_template($output));
        \tool_siteguardian\audit\scan_runner::run('storage');
        \tool_siteguardian\audit\scan_runner::run('security');
        $metrics = snapshot_store::metrics('security');
        snapshot_store::save('security', ['openroles' => 1] + $metrics);
        $data = $tab->export_for_template($output);
        $this->assertSame('danger', $data['steps'][0]['level']);
        $this->assertStringEndsWith('tab=security', $data['steps'][0]['url']);
        $cards = array_column($data['cards'], 'level', 'title');
        $this->assertCount(count(rules::AREAS), $cards);
        $this->assertSame('danger', $cards[get_string('card_security', 'tool_siteguardian')]);
        $this->assertSame('success', $cards[get_string('card_storage', 'tool_siteguardian')]);
        $this->assertSame('none', $cards[get_string('card_upgrade', 'tool_siteguardian')]);
        // Each other tab repeats what is open there and leads back.
        $html = $output->render(new dashboard('security', $PAGE->url));
        $this->assertStringContainsString(rules::title('open_roles'), $html);
        $this->assertStringContainsString('tab=overview', $html);
        $this->assertStringNotContainsString(rules::title('open_roles'), $output->render(new dashboard('storage', $PAGE->url)));
    }
}
