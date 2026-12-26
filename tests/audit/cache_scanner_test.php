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
 * Tests for the audit of caches and locks.
 *
 * @package    tool_siteguardian
 * @category   test
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers \tool_siteguardian\audit\cache_scanner
 */
final class cache_scanner_test extends \tool_siteguardian\siteguardian_testcase {
    /**
     * Situations and what is found in them.
     *
     * @return array[]
     */
    public static function situations(): array {
        $good = ['kind' => 'shared', 'latency' => 0.4];
        return [
            'one server with Redis' => [$good, false, 'postgres', []],
            'several servers with Redis' => [$good, true, 'postgres', []],
            'Redis is gone' => [['ready' => false] + $good, true, 'postgres', ['cache_unreachable']],
            'Redis is slow' => [['latency' => 12.0] + $good, false, 'postgres', ['cache_latency']],
            'disk' => [['kind' => 'disk'], false, 'file', ['cache_slow']],
            'disk and several servers' => [['kind' => 'disk'], true, 'file', ['cache_slow', 'lock_files']],
            'memory of one server' => [['kind' => 'local'], false, 'postgres', []],
            'memory of one server and several servers' => [['kind' => 'local'], true, 'postgres', ['cache_local']],
            'the same, but only for caches that may differ' => [['kind' => 'local', 'shared' => 0], true, 'postgres', []],
            'unknown from the command line' => [['kind' => 'local', 'ready' => null, 'shared' => 0], true, 'postgres', []],
        ];
    }

    /**
     * Each situation leads to the right findings.
     *
     * @param array $row
     * @param bool $many
     * @param string $locks
     * @param string[] $expected
     * @dataProvider situations
     */
    public function test_assess(array $row, bool $many, string $locks, array $expected): void {
        $row += ['name' => 'main', 'plugin' => 'x', 'ready' => true, 'latency' => null, 'definitions' => 50, 'shared' => 40];
        $report = ['stores' => [$row], 'application' => 'main', 'locks' => $locks, 'nodes' => ['many' => $many, 'sure' => true]];
        $findings = cache_scanner::assess($report);
        $this->assertSame($expected, array_column($findings, 'rule'));
        foreach ($findings as $finding) {
            $this->assertNotEmpty($finding->message());
        }
    }

    /**
     * The caches of the test site are read, and nothing about servers and passwords is kept.
     */
    public function test_scan(): void {
        $report = cache_scanner::scan();
        $this->assertNotEmpty($report['stores']);
        $keys = ['name', 'plugin', 'kind', 'ready', 'latency', 'hits', 'definitions', 'shared'];
        foreach ($report['stores'] as $row) {
            $this->assertSame($keys, array_keys($row));
        }
        $this->assertMatchesRegularExpression('/^\w+$/', $report['locks']);
        $this->assertFalse($report['nodes']['sure']);
        set_config('cachenodes', 'many', 'tool_siteguardian');
        $this->assertSame(['many' => true, 'sure' => true], cache_scanner::scan()['nodes']);
    }

    /**
     * Two hosts at the same time are two servers. A container that was started again is not.
     */
    public function test_nodes(): void {
        global $DB;
        $log = fn($host, $ago) => $DB->insert_record('task_log', (object) [
            'type' => 0, 'component' => 'x', 'classname' => 'x', 'userid' => 0, 'timestart' => time() - $ago, 'timeend' => time(),
            'dbreads' => 0, 'dbwrites' => 0, 'result' => 0, 'output' => '', 'hostname' => $host,
        ]);
        $log('one', 5000);
        $log('one', 4000);
        $log('two', 3000);
        $before = cache_scanner::scan()['nodes']['many'];
        $log('one', 2000);
        $this->assertTrue(cache_scanner::scan()['nodes']['many']);
        $DB->delete_records('task_log');
        $this->assertSame($before, cache_scanner::scan()['nodes']['many']);
    }
}
