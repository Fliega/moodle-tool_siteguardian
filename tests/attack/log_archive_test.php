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

use tool_siteguardian\lifecycle\log_archiver;

defined('MOODLE_INTERNAL') || die();

require_once(__DIR__ . '/../siteguardian_testcase.php');

/**
 * Attack: evidence disappears from the log without a trace, because a file is broken, was changed, or another table is named.
 *
 * @package    tool_siteguardian
 * @category   test
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers \tool_siteguardian\lifecycle\log_archiver
 * @covers \tool_siteguardian\task\archive_logs
 */
final class log_archive_test extends \tool_siteguardian\siteguardian_testcase {
    /** @var string */
    private const TABLE = 'logstore_standard_log';

    #[\Override]
    protected function setUp(): void {
        global $CFG;
        parent::setUp();
        $CFG->tool_siteguardian_archivedir = make_request_directory() . '/archive';
    }

    /**
     * Adds rows to the log.
     *
     * @param int $count
     * @param int $days Age
     */
    private function rows(int $count, int $days): void {
        global $DB;
        for ($i = 0; $i < $count; $i++) {
            $DB->insert_record(self::TABLE, (object) [
                'eventname' => '\core\event\x', 'component' => 'core', 'action' => 'x', 'target' => 'x', 'crud' => 'r',
                'edulevel' => 0, 'contextid' => 1, 'contextlevel' => 10, 'contextinstanceid' => 0, 'userid' => 2,
                'other' => "{\"a\":\"\u{1F600}\n\"}",
                'timecreated' => time() - $days * DAYSECS,
            ]);
        }
    }

    /**
     * An archiver for rows that are older than 100 days.
     *
     * @return log_archiver
     */
    private function archiver(): log_archiver {
        return new log_archiver(self::TABLE, time() - 100 * DAYSECS, 2, 3);
    }

    /**
     * Exactly the old rows are moved, and all their content is in the files.
     */
    public function test_moves_old_rows(): void {
        global $DB;
        $this->rows(7, 200);
        $this->rows(2, 50);
        $before = $DB->get_records_select(self::TABLE, 'timecreated < ?', [time() - 100 * DAYSECS], 'id');
        $this->assertSame(7, $this->archiver()->count());
        $result = $this->archiver()->run();
        $this->assertSame([3, 7], [$result['files'], $result['rows']]);
        $this->assertSame(2, $DB->count_records(self::TABLE));
        $saved = [];
        foreach (array_keys(log_archiver::files()) as $name) {
            $this->assertSame('0600', substr(sprintf('%o', fileperms(log_archiver::folder() . "/$name.jsonl.gz")), -4));
            log_archiver::verify($name);
            foreach (gzfile(log_archiver::folder() . "/$name.jsonl.gz") as $line) {
                $record = json_decode($line);
                $saved[$record->id] = $record;
            }
        }
        ksort($saved);
        $this->assertEquals($before, $saved);
        $this->assertSame(0, $this->archiver()->run()['files']);
        $this->assertTrue($DB->record_exists('tool_siteguardian_auditlog', ['actiontype' => 'log_archive', 'itemcount' => 7]));
    }

    /**
     * A file that was changed or cut off stops everything: its rows stay in the database.
     */
    public function test_changed_file(): void {
        global $DB;
        $this->rows(3, 200);
        $write = new \ReflectionMethod(log_archiver::class, 'write');
        $write->setAccessible(true);
        $name = $write->invoke($this->archiver());
        $path = log_archiver::folder() . "/$name.jsonl.gz";
        $good = file_get_contents($path);
        foreach ([substr($good, 0, -10), $good . 'x', gzencode("{\"id\":1}\n"), ''] as $content) {
            file_put_contents($path, $content);
            try {
                $this->archiver()->run();
                $this->fail('A changed file was accepted.');
            } catch (\moodle_exception $e) {
                $this->assertSame('error_archivecheck', $e->errorcode);
            }
            $this->assertSame(3, $DB->count_records(self::TABLE));
        }
        // With the right file the next run finishes what was interrupted.
        file_put_contents($path, $good);
        $this->assertSame(0, $this->archiver()->run()['files']);
        $this->assertSame(0, $DB->count_records(self::TABLE));
    }

    /**
     * A run that ended before the file got its final name does not block later runs.
     */
    public function test_ended_before_the_last_step(): void {
        global $DB;
        $this->rows(3, 200);
        $write = new \ReflectionMethod(log_archiver::class, 'write');
        $write->setAccessible(true);
        $path = log_archiver::folder() . '/' . $write->invoke($this->archiver());
        rename("$path.jsonl.gz", "$path.part");
        $this->assertSame(3, $this->archiver()->run()['rows']);
        $this->assertSame(0, $DB->count_records(self::TABLE));
        $this->assertFileDoesNotExist("$path.json");
        // Without its file, a list is not thrown away in silence.
        $this->rows(3, 200);
        $path = log_archiver::folder() . '/' . $write->invoke($this->archiver());
        unlink("$path.jsonl.gz");
        $this->expectException(\moodle_exception::class);
        $this->archiver()->run();
    }

    /**
     * Somebody who can write to the folder cannot use a forged file with a right checksum to delete young rows.
     */
    public function test_forged_file_cannot_delete_young_rows(): void {
        global $DB;
        $this->rows(2, 1);
        $ids = $DB->get_fieldset_select(self::TABLE, 'id', '1 = 1');
        $content = gzencode(implode('', array_map(fn($id) => "{\"id\":$id}\n", $ids)));
        file_put_contents(log_archiver::folder() . '/' . self::TABLE . '-x.jsonl.gz', $content);
        file_put_contents(log_archiver::folder() . '/' . self::TABLE . '-x.json', json_encode([
            'table' => self::TABLE, 'cutoff' => time() + YEARSECS, 'rows' => 2, 'bytes' => 1, 'sha256' => hash('sha256', $content),
            'created' => time(), 'deleted' => 0,
        ]));
        $this->archiver()->run();
        $this->assertSame(2, $DB->count_records(self::TABLE));
    }

    /**
     * No other table, and no row that is younger than three months.
     */
    public function test_limits(): void {
        $wrong = [
            ['user', 200], [self::TABLE, 10], [self::TABLE, -1], ['tool_siteguardian_auditlog', 500], [self::TABLE . ' --', 200],
        ];
        foreach ($wrong as [$table, $days]) {
            try {
                new log_archiver($table, time() - $days * DAYSECS, 2, 3);
                $this->fail("Accepted: $table $days");
            } catch (\invalid_parameter_exception $e) {
                $this->assertNotEmpty($e->getMessage());
            }
        }
    }

    /**
     * The files can never be in a folder that a browser reaches.
     */
    public function test_folder(): void {
        global $CFG;
        $CFG->tool_siteguardian_archivedir = $CFG->dirroot . '/pix';
        $this->expectException(\moodle_exception::class);
        log_archiver::folder();
    }

    /**
     * The task does nothing until it is switched on, never goes below three months, and deletes old files.
     */
    public function test_task(): void {
        global $DB;
        $this->rows(2, 95);
        $this->rows(1, 60);
        $task = new \tool_siteguardian\task\archive_logs();
        $task->execute();
        $this->assertSame(3, $DB->count_records(self::TABLE));
        set_config('logarchivemonths', 1, 'tool_siteguardian');
        ob_start();
        $task->execute();
        $this->assertSame(1, $DB->count_records(self::TABLE));
        $this->assertCount(1, log_archiver::files());
        $file = current(glob(log_archiver::folder() . '/*.json'));
        file_put_contents($file, json_encode(['created' => time() - 400 * DAYSECS] + json_decode(file_get_contents($file), true)));
        set_config('logkeepmonths', 12, 'tool_siteguardian');
        $task->execute();
        ob_end_clean();
        $this->assertSame([], log_archiver::files());
        $this->assertSame([], glob(log_archiver::folder() . '/*'));
    }
}
