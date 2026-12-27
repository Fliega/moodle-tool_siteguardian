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

defined('MOODLE_INTERNAL') || die();

require_once(__DIR__ . '/../siteguardian_testcase.php');

/**
 * Tests for the check of plugins and of the database.
 *
 * @package    tool_siteguardian
 * @category   test
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers \tool_siteguardian\audit\plugin_scanner
 * @covers \tool_siteguardian\audit\usage_counter
 * @covers \tool_siteguardian\audit\db_health
 */
final class plugin_scanner_test extends \tool_siteguardian\siteguardian_testcase {
    /**
     * This plugin is found and fits to this site.
     */
    public function test_own_plugin(): void {
        global $CFG;
        $result = plugin_scanner::check((int) $CFG->branch);
        $row = current(array_filter($result['plugins'], fn($row) => $row['component'] === 'tool_siteguardian'));
        $this->assertContains($row['verdict'], (int) $CFG->branch <= 503 ? ['ready'] : ['undeclared', 'ready']);
        $this->assertSame([], $row['drift']);
        $this->assertSame('provider', $row['privacy']);
        $this->assertSame(count($result['plugins']), $result['total']);
    }

    /**
     * Another table than in install.xml is reported.
     */
    public function test_drift(): void {
        global $DB;
        $table = new \xmldb_table('tool_siteguardian_previews');
        $field = new \xmldb_field('extra', XMLDB_TYPE_INTEGER, '10');
        $DB->get_manager()->add_field($table, $field);
        try {
            $rows = plugin_scanner::check(503)['plugins'];
        } finally {
            $DB->get_manager()->drop_field($table, $field);
        }
        $row = current(array_filter($rows, fn($row) => $row['component'] === 'tool_siteguardian'));
        $this->assertStringContainsString('extra', implode(' ', $row['drift']));
    }

    /**
     * Versions and targets.
     */
    public function test_targets(): void {
        global $CFG;
        $this->assertSame('4.5', plugin_scanner::branch_name(405));
        $this->assertSame('6.0', plugin_scanner::branch_name(600));
        $targets = plugin_scanner::targets();
        $this->assertSame((int) $CFG->branch, $targets[0]);
        $this->assertContains(plugin_scanner::default_target(), $targets);
        $this->assertSame($targets[0], plugin_scanner::parse_target(plugin_scanner::branch_name($targets[0])));
        $this->assertSame($targets[0], plugin_scanner::parse_target((string) $targets[0]));
        $this->assertNull(plugin_scanner::parse_target('3.9'));
        set_config('targetbranch', end($targets), 'tool_siteguardian');
        $this->assertSame(end($targets), plugin_scanner::default_target());
        set_config('targetbranch', 1, 'tool_siteguardian');
        $this->assertNotSame(1, plugin_scanner::default_target());
    }

    /**
     * How plugins declare personal data.
     */
    public function test_privacy(): void {
        $this->assertSame('provider', plugin_scanner::privacy('mod_forum'));
        $this->assertSame('null', plugin_scanner::privacy('report_status'));
        $this->assertSame('none', plugin_scanner::privacy('tool_doesnotexist'));
        // A plugin with a syntax error in this file must not end the scan.
        $broken = function (string $class): void {
            if ($class === 'local_sgbroken\\privacy\\provider') {
                throw new \ParseError('Unclosed bracket');
            }
        };
        spl_autoload_register($broken);
        try {
            $this->assertSame('none', plugin_scanner::privacy('local_sgbroken'));
        } finally {
            spl_autoload_unregister($broken);
        }
    }

    /**
     * Use of plugins.
     */
    public function test_usage(): void {
        $counter = new usage_counter();
        $this->assertSame(0, $counter->count('mod', 'folder'));
        $course = $this->getDataGenerator()->create_course();
        $this->getDataGenerator()->create_module('folder', ['course' => $course->id]);
        $this->assertSame(1, (new usage_counter())->count('mod', 'folder'));
        $this->assertNull($counter->count('tool', 'siteguardian'));
    }

    /**
     * Every kind of plugin that can be counted has a working query.
     */
    public function test_all_queries_work(): void {
        $counter = new usage_counter();
        foreach (\core_plugin_manager::instance()->get_plugins() as $type => $plugins) {
            $count = $counter->count($type, (string) array_key_first($plugins));
            $this->assertTrue($count === null || $count >= 0);
        }
        $this->assertDebuggingNotCalled();
    }

    /**
     * Size and form of the database.
     */
    public function test_database(): void {
        global $DB;
        $report = db_health::scan();
        $this->assertSame($DB->get_dbfamily(), $report['family']);
        $this->assertTrue($report['supported']);
        $this->assertGreaterThan(100, $report['tablecount']);
        $this->assertSame([], $report['wrongengine']);
        $this->assertLessThanOrEqual(10, count($report['tables']));
        $this->assertFalse($report['log']['advice']);
    }
}
