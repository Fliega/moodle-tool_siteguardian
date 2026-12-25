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
 * Tests for the look at files.
 *
 * @package    tool_siteguardian
 * @category   test
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers \tool_siteguardian\audit\storage_scanner
 * @covers \tool_siteguardian\audit\snapshot_store
 * @covers \tool_siteguardian\audit\scan_runner
 */
final class storage_scanner_test extends \tool_siteguardian\siteguardian_testcase {
    /**
     * The same content counts once on the disk.
     */
    public function test_same_content_counts_once(): void {
        $before = storage_scanner::scan();
        $this->file(['filename' => 'a.txt'], str_repeat('x', 1000));
        $this->file(['filename' => 'b.txt'], str_repeat('x', 1000));
        $after = storage_scanner::scan();
        $this->assertSame(2, $after['files'] - $before['files']);
        $this->assertSame(2000, $after['logical'] - $before['logical']);
        $this->assertSame(1000, $after['physical'] - $before['physical']);
        $area = current(array_filter($after['areas'], fn($area) => $area['name'] === 'tool_siteguardian / test'));
        $this->assertSame(1000, $area['disk']);
        $this->assertSame(2000, $area['logical']);
    }

    /**
     * Files are checked on the disk in parts, and what was missing before is looked at again.
     */
    public function test_missing_files_are_found_in_parts(): void {
        $file = $this->file([], 'will be lost');
        $this->file(['filename' => 'b.txt'], 'stays');
        $path = get_file_storage()->get_file_system()->get_remote_path_from_storedfile($file);
        rename($path, $path . '.gone');
        set_config('scanlimit', 100, 'tool_siteguardian');
        $scan = storage_scanner::scan()['missing'];
        $this->assertTrue($scan['complete']);
        $this->assertSame([$file->get_contenthash()], $scan['hashes']);
        snapshot_store::save('storage', ['missing' => $scan]);
        rename($path . '.gone', $path);
        $this->assertSame(0, storage_scanner::scan()['missing']['found']);
        // Once its entry was removed, nobody misses the file any more.
        unlink($path);
        $file->delete();
        $this->assertSame(0, storage_scanner::scan()['missing']['found']);
    }

    /**
     * A part ends at the limit and the next one goes on there.
     */
    public function test_limit_of_one_part(): void {
        for ($i = 0; $i < 130; $i++) {
            $this->file(['filename' => "$i.txt"], "content $i");
        }
        set_config('scanlimit', 100, 'tool_siteguardian');
        $first = storage_scanner::scan()['missing'];
        $this->assertSame(100, $first['checked']);
        $this->assertFalse($first['complete']);
        $second = storage_scanner::scan()['missing'];
        $this->assertTrue($second['complete']);
        $this->assertGreaterThanOrEqual(30, $second['checked']);
    }

    /**
     * Very large files are listed with their course.
     */
    public function test_large_files(): void {
        set_config('largefilemb', 1, 'tool_siteguardian');
        $course = $this->getDataGenerator()->create_course();
        $module = $this->getDataGenerator()->create_module('folder', ['course' => $course->id]);
        $context = \core\context\module::instance($module->cmid);
        $record = ['contextid' => $context->id, 'component' => 'mod_folder', 'filearea' => 'content'];
        $file = $this->file($record + ['filename' => 'big.bin'], str_repeat('b', 1024 * 1024 + 1));
        $this->file($record + ['filename' => 'small.bin'], 'small');
        $large = storage_scanner::large_files();
        $this->assertCount(1, $large);
        $this->assertEquals($course->id, $large[$file->get_id()]->courseid);
        $this->assertSame(1, storage_scanner::scan()['large']['files']);
        $this->assertSame([], storage_scanner::large_files(1, (int) $file->get_id() + 1000));
    }

    /**
     * Results are cached, and only the newest of each kind survives for ever.
     */
    public function test_snapshots(): void {
        global $DB;
        $this->assertNull(snapshot_store::latest('storage'));
        snapshot_store::save('storage', ['a' => 1]);
        snapshot_store::save('storage', ['a' => 2]);
        $this->assertSame(['a' => 2], snapshot_store::metrics('storage'));
        \cache::make('tool_siteguardian', 'snapshots')->purge();
        $this->assertSame(['a' => 2], snapshot_store::metrics('storage'));
        $DB->set_field(snapshot_store::TABLE, 'timecreated', time() - YEARSECS);
        snapshot_store::prune();
        $this->assertSame(1, $DB->count_records(snapshot_store::TABLE));
    }

    /**
     * Every scan can run, and a second click within a moment does not start another one.
     */
    public function test_scan_runner(): void {
        global $DB;
        foreach (scan_runner::names() as $name) {
            $this->assertNotEmpty(scan_runner::run($name)['metrics']);
        }
        $count = $DB->count_records(snapshot_store::TABLE);
        scan_runner::run('storage', false);
        $this->assertSame($count, $DB->count_records(snapshot_store::TABLE));
        scan_runner::run('storage');
        $this->assertSame($count + 1, $DB->count_records(snapshot_store::TABLE));
        $this->expectException(\invalid_parameter_exception::class);
        scan_runner::run('unknown');
    }
}
