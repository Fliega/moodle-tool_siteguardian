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

use tool_siteguardian\advice\finding;
use tool_siteguardian\cli\gate;

defined('MOODLE_INTERNAL') || die();

require_once(__DIR__ . '/../siteguardian_testcase.php');

/**
 * Attack: a plugin with a prepared name or table tries to give commands to the build pipeline that reads the output.
 *
 * @package    tool_siteguardian
 * @category   test
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers \tool_siteguardian\cli\gate
 */
final class pipeline_output_test extends \tool_siteguardian\siteguardian_testcase {
    /**
     * A finding stays on one line, so that it cannot start a workflow command of its own.
     */
    public function test_no_workflow_commands(): void {
        $evil = "x\n::add-mask::secret\r\n::error::fake%0A::stop-commands::t";
        $findings = [new finding('plugin_update', finding::WARNING, ['component' => $evil], "a,line=9::b\nc")];
        $lines = explode("\n", gate::github($findings));
        $this->assertCount(2, $lines);
        $this->assertStringStartsWith('::warning file=a%2Cline=9%3A%3Ab%0Ac/version.php,title=', $lines[0]);
        $this->assertStringNotContainsString("\r", $lines[0]);
        $this->assertStringContainsString('fake%250A', $lines[0]);
        foreach (explode("\n", gate::text($findings)) as $line) {
            $this->assertStringStartsNotWith('::', $line);
            $this->assertStringNotContainsString("\r", $line);
        }
    }

    /**
     * Bytes that are not UTF-8 do not stop the script in the middle.
     */
    public function test_broken_text(): void {
        $findings = [new finding('plugin_update', finding::WARNING, ['component' => "\xff\xfe\x1b[2J"])];
        $this->assertNotEmpty(json_decode(gate::json(gate::sarif($findings, 'audit', '1')), true));
        $this->assertStringNotContainsString("\x1b", gate::text($findings));
    }
}
