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
 * Tests for the look at failed tasks.
 *
 * @package    tool_siteguardian
 * @category   test
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers \tool_siteguardian\audit\task_scanner
 * @covers \tool_siteguardian\audit\error_signature
 */
final class task_scanner_test extends \tool_siteguardian\siteguardian_testcase {
    /**
     * The same error with other numbers is one problem.
     */
    public function test_clusters(): void {
        $failed = 'Scheduled task failed: Automated backups (x),';
        $this->task_log("Backup of course 5\n{$failed}Error writing to '/data/a5' at 17\nBacktrace:");
        $this->task_log("Backup of course 9\n{$failed}Error writing to '/data/b9' at 99\nBacktrace:");
        $this->task_log($failed . 'Something else');
        $this->task_log('Fine', ['result' => 0, 'classname' => \core\task\delete_unconfirmed_users_task::class]);
        $clusters = array_values(task_scanner::clusters());
        $this->assertCount(2, $clusters);
        $this->assertSame(2, $clusters[0]->count);
        $this->assertStringStartsWith('Error writing to', $clusters[0]->message);
        $this->assertSame($clusters[0]->logid, task_scanner::cluster($clusters[0]->key)->logid);
        $this->assertStringContainsString('course 9', task_scanner::log($clusters[0]));
        $this->assertNull(task_scanner::cluster('unknown'));
        $this->assertSame(3, task_scanner::scan()['failures']);
    }

    /**
     * A later success solves a problem.
     */
    public function test_resolved(): void {
        $this->task_log('Scheduled task failed: Automated backups (x),Broken');
        $this->assertFalse(current(task_scanner::clusters())->resolved);
        $this->task_log('Fine', ['result' => 0, 'timestart' => time()]);
        $this->assertTrue(current(task_scanner::clusters())->resolved);
        $this->assertSame(0, task_scanner::scan()['problems']);
    }

    /**
     * An ad-hoc task that has failed for good gets one more try.
     */
    public function test_retry(): void {
        global $DB;
        $task = new \core\task\asynchronous_backup_task();
        \core\task\manager::queue_adhoc_task($task);
        $class = '\\' . \core\task\asynchronous_backup_task::class;
        $DB->set_field('task_adhoc', 'faildelay', 86400, ['classname' => $class]);
        $DB->set_field('task_adhoc', 'attemptsavailable', 0, ['classname' => $class]);
        $this->task_log('Adhoc task failed: x,Broken', [
            'type' => \core\task\database_logger::TYPE_ADHOC, 'classname' => \core\task\asynchronous_backup_task::class,
        ]);
        $cluster = current(task_scanner::clusters());
        $this->assertTrue($cluster->adhoc);
        $this->assertSame(1, $cluster->pending);
        $this->assertSame(1, task_scanner::retry($cluster));
        $record = $DB->get_record('task_adhoc', ['classname' => $class]);
        $this->assertEquals(0, $record->faildelay);
        $this->assertEquals(1, $record->attemptsavailable);
    }

    /**
     * What the log says about the error.
     *
     * @dataProvider signature_provider
     * @param string $log
     * @param string $exception
     * @param string $message
     */
    public function test_signature(string $log, string $exception, string $message): void {
        $signature = error_signature::from_log($log);
        $this->assertSame($exception, $signature->exception);
        $this->assertSame($message, $signature->message);
    }

    /**
     * Logs.
     *
     * @return array[]
     */
    public static function signature_provider(): array {
        return [
            'exception' => [
                "a\nScheduled task failed: X (y),dml_read_exception: no table",
                'dml_read_exception',
                'dml_read_exception: no table',
            ],
            'fatal' => ["PHP Fatal error: Allowed memory size exhausted\n", '', 'Allowed memory size exhausted'],
            'last line' => ["Starting\nDisk is full\n... used 5 dbqueries\n", '', 'Disk is full'],
            'empty' => ['', '', ''],
        ];
    }
}
