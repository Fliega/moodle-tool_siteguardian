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

namespace tool_siteguardian\cli;

use tool_siteguardian\advice\finding;

defined('MOODLE_INTERNAL') || die();

require_once(__DIR__ . '/../siteguardian_testcase.php');

/**
 * Tests of the exit codes and formats for pipelines.
 *
 * @package    tool_siteguardian
 * @category   test
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers \tool_siteguardian\cli\gate
 */
final class gate_test extends \tool_siteguardian\siteguardian_testcase {
    /**
     * Exit codes.
     */
    public function test_exit_code(): void {
        $error = new finding('missing_files', finding::ERROR, ['count' => 1]);
        $warning = new finding('stale_locks', finding::WARNING, ['count' => 1]);
        $notice = new finding('stale_locks', finding::NOTICE, ['count' => 1]);
        $this->assertSame(0, gate::exit_code([], true));
        $this->assertSame(0, gate::exit_code([$notice], true));
        $this->assertSame(0, gate::exit_code([$warning], false));
        $this->assertSame(2, gate::exit_code([$warning], true));
        $this->assertSame(1, gate::exit_code([$warning, $error], true));
    }

    /**
     * SARIF has what code scanning needs, and nothing about the site.
     */
    public function test_sarif(): void {
        global $CFG;
        $findings = [
            new finding('plugin_update', finding::WARNING, ['component' => 'mod_x'], 'public/mod/x'),
            new finding('plugin_update', finding::WARNING, ['component' => 'mod_y'], 'public/mod/y'),
            new finding('missing_files', finding::ERROR, ['count' => 1]),
        ];
        $sarif = gate::sarif($findings, 'audit', '1.1');
        $run = $sarif['runs'][0];
        $this->assertSame('2.1.0', $sarif['version']);
        $this->assertCount(2, $run['tool']['driver']['rules']);
        $this->assertSame([0, 0, 1], array_column($run['results'], 'ruleIndex'));
        $files = array_map(fn($row) => $row['locations'][0]['physicalLocation']['artifactLocation']['uri'], $run['results']);
        $this->assertSame(['public/mod/x/version.php', 'public/mod/y/version.php', 'version.php'], $files);
        $marks = array_map(fn($row) => $row['partialFingerprints']['siteguardian/v1'], $run['results']);
        $this->assertCount(3, array_unique($marks));
        $this->assertStringNotContainsString($CFG->wwwroot, gate::json($sarif));
    }

    /**
     * Data for scripts names the place where somebody can act.
     */
    public function test_rows(): void {
        [$row] = gate::rows([new finding('missing_files', finding::ERROR, ['count' => 1])]);
        $this->assertSame(['rule', 'level', 'message', 'path', 'todo', 'page'], array_keys($row));
        $this->assertStringStartsWith('/admin/tool/siteguardian/index.php?tab=storage', $row['page']);
    }
}
