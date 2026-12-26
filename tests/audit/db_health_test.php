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
 * Tests for the look at the database.
 *
 * @package    tool_siteguardian
 * @category   test
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers \tool_siteguardian\audit\db_health
 */
final class db_health_test extends \tool_siteguardian\siteguardian_testcase {
    /**
     * A small log is counted, a large one is estimated from its ids without reading it in full.
     */
    public function test_log_rows(): void {
        global $DB;
        $method = new \ReflectionMethod(db_health::class, 'log');
        $this->assertSame(0, $method->invoke(null, [])['rows']);
        $entry = [
            'eventname' => '\core\event\course_viewed', 'component' => 'core', 'action' => 'viewed', 'target' => 'course',
            'crud' => 'r', 'edulevel' => 2, 'contextid' => SYSCONTEXTID, 'contextlevel' => CONTEXT_SYSTEM,
            'contextinstanceid' => 0, 'userid' => 2, 'timecreated' => 1000,
        ];
        $first = $DB->insert_record('logstore_standard_log', (object) $entry);
        $DB->insert_record('logstore_standard_log', (object) (['timecreated' => 2000] + $entry));
        $this->assertSame(2, $method->invoke(null, [])['rows']);
        $this->assertSame(1000, $method->invoke(null, [])['oldest']);

        $DB->import_record('logstore_standard_log', (object) (['id' => $first + 6000000] + $entry));
        $log = $method->invoke(null, [['name' => 'logstore_standard_log', 'rows' => 0, 'bytes' => 5]]);
        $this->assertSame(6000001, $log['rows']);
        $this->assertTrue($log['advice']);
        // An estimate of the database that is high enough is used as it is.
        $this->assertSame(300000, $method->invoke(null, [
            ['name' => 'logstore_standard_log', 'rows' => 300000, 'bytes' => 5],
        ])['rows']);
    }
}
