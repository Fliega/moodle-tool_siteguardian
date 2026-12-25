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

namespace tool_siteguardian\lifecycle;

defined('MOODLE_INTERNAL') || die();

require_once(__DIR__ . '/../siteguardian_testcase.php');

/**
 * Tests for previews and cleanups.
 *
 * @package    tool_siteguardian
 * @category   test
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers \tool_siteguardian\lifecycle\cleanup_executor
 * @covers \tool_siteguardian\lifecycle\preview_store
 * @covers \tool_siteguardian\lifecycle\action_factory
 * @covers \tool_siteguardian\lifecycle\audit_log
 * @covers \tool_siteguardian\lifecycle\action\base
 * @covers \tool_siteguardian\lifecycle\action\orphaned_drafts
 * @covers \tool_siteguardian\lifecycle\action\expired_recyclebin
 * @covers \tool_siteguardian\lifecycle\action\missing_files
 * @covers \tool_siteguardian\lifecycle\action\backup_retention
 * @covers \tool_siteguardian\event\cleanup_executed
 */
final class cleanup_executor_test extends \tool_siteguardian\siteguardian_testcase {
    /**
     * Creates a file in a draft area.
     *
     * @param int $itemid
     * @param int $days
     * @param string $content
     * @return \stored_file
     */
    private function draft(int $itemid, int $days, string $content = 'draft'): \stored_file {
        global $USER;
        return $this->file([
            'contextid' => \core\context\user::instance($USER->id)->id, 'component' => 'user', 'filearea' => 'draft',
            'itemid' => $itemid, 'filename' => "$days.txt",
        ], $content, $days);
    }

    /**
     * Previews and runs an action.
     *
     * @param string $name
     * @param policy|null $policy
     * @return \stdClass
     */
    private function clean(string $name, ?policy $policy = null): \stdClass {
        global $USER;
        $preview = cleanup_executor::preview($name, $policy, (int) $USER->id);
        return cleanup_executor::execute($name, $policy, $preview->token, (int) $USER->id);
    }

    /**
     * A preview changes nothing, and one new file keeps the whole draft area.
     */
    public function test_drafts(): void {
        global $DB, $USER;
        $this->draft(1, 30, 'old content');
        $this->draft(2, 30);
        $this->draft(2, 1);
        $sink = $this->redirectEvents();
        $preview = cleanup_executor::preview('orphaned_drafts', null, (int) $USER->id);
        $this->assertSame(1, $preview->total);
        $this->assertSame(11, $preview->bytes);
        $this->assertSame([], $sink->get_events());
        $this->assertSame(3, $DB->count_records_select('files', "filearea = 'draft' AND filename <> '.'"));
        $this->assertEquals(1, $DB->get_field(audit_log::TABLE, 'isdryrun', []));

        $result = cleanup_executor::execute('orphaned_drafts', null, $preview->token, (int) $USER->id);
        $this->assertSame([1, 0, 11], [$result->done, $result->failed, $result->bytes]);
        $this->assertSame(2, $DB->count_records_select('files', "filearea = 'draft' AND filename <> '.'"));
        $events = $sink->get_events();
        $this->assertInstanceOf(\tool_siteguardian\event\cleanup_executed::class, end($events));
        $this->assertGreaterThan(0, audit_log::read(0, 10)->valid());
    }

    /**
     * Content that is used elsewhere as well frees nothing.
     */
    public function test_shared_content_frees_nothing(): void {
        $this->draft(1, 30, 'same');
        $this->file([], 'same');
        $this->assertSame(0, $this->clean('orphaned_drafts')->bytes);
    }

    /**
     * Something that was changed after the preview stays.
     */
    public function test_conditions_are_checked_again(): void {
        global $USER;
        $this->draft(1, 30);
        $preview = cleanup_executor::preview('orphaned_drafts', null, (int) $USER->id);
        $this->draft(1, 0);
        $this->draft(3, 40);
        $this->assertSame(0, cleanup_executor::execute('orphaned_drafts', null, $preview->token, (int) $USER->id)->done);
    }

    /**
     * A token works once, for one person, one action and a short time.
     */
    public function test_tokens(): void {
        global $DB, $USER;
        $user = (int) $USER->id;
        $attempt = function (string $token, string $name, int $userid): bool {
            try {
                cleanup_executor::execute($name, null, $token, $userid);
                return true;
            } catch (\moodle_exception $e) {
                $this->assertSame('error_token', $e->errorcode);
                return false;
            }
        };
        $preview = fn() => cleanup_executor::preview('orphaned_drafts', null, $user)->token;
        $token = $preview();
        $this->assertFalse($DB->record_exists(preview_store::TABLE, ['tokenhash' => $token]));
        $this->assertFalse($attempt($token, 'expired_recyclebin', $user));
        $this->assertFalse($attempt($token, 'orphaned_drafts', $user + 1));
        $this->assertFalse($attempt('', 'orphaned_drafts', $user));
        $this->assertTrue($attempt($token, 'orphaned_drafts', $user));
        $this->assertFalse($attempt($token, 'orphaned_drafts', $user));
        $token = $preview();
        $DB->set_field(preview_store::TABLE, 'timecreated', time() - HOURSECS);
        $this->assertFalse($attempt($token, 'orphaned_drafts', $user));
        preview_store::prune();
        $this->assertSame(0, $DB->count_records(preview_store::TABLE));
    }

    /**
     * One run handles at most as many as the setting says.
     */
    public function test_batch(): void {
        global $USER;
        set_config('batchsize', 2, 'tool_siteguardian');
        foreach ([1, 2, 3] as $itemid) {
            $this->draft($itemid, 30);
        }
        $preview = cleanup_executor::preview('orphaned_drafts', null, (int) $USER->id);
        $this->assertSame(3, $preview->total);
        $this->assertCount(2, $preview->candidates);
        $this->assertSame(2, cleanup_executor::execute('orphaned_drafts', null, $preview->token, (int) $USER->id)->done);
    }

    /**
     * Expired entries of the recycle bin and files without an entry.
     */
    public function test_recyclebin(): void {
        global $DB;
        set_config('coursebinexpiry', WEEKSECS, 'tool_recyclebin');
        $course = $this->getDataGenerator()->create_course();
        $context = \core\context\course::instance($course->id);
        foreach ([1, 30] as $days) {
            $id = $DB->insert_record('tool_recyclebin_course', (object) [
                'courseid' => $course->id, 'section' => 0, 'module' => 1, 'name' => "Item $days",
                'timecreated' => time() - $days * DAYSECS,
            ]);
            $this->file([
                'contextid' => $context->id, 'component' => 'tool_recyclebin', 'filearea' => 'recyclebin_course', 'itemid' => $id,
            ], "backup $days", $days);
        }
        $this->file([
            'contextid' => $context->id, 'component' => 'tool_recyclebin', 'filearea' => 'recyclebin_course', 'itemid' => 987654,
        ], 'dangling', 30);
        $this->assertSame(2, $this->clean('expired_recyclebin')->done);
        $this->assertSame(['Item 1'], array_values($DB->get_fieldset_select('tool_recyclebin_course', 'name', '1 = 1')));
        $this->assertSame(1, $DB->count_records_select('files', "component = 'tool_recyclebin' AND filename <> '.'"));
    }

    /**
     * Only entries whose file is really gone are removed.
     */
    public function test_missing_files(): void {
        global $DB;
        $lost = $this->file(['filename' => 'lost.txt'], 'lost');
        $here = $this->file(['filename' => 'here.txt'], 'here');
        $path = get_file_storage()->get_file_system()->get_remote_path_from_storedfile($lost);
        unlink($path);
        \tool_siteguardian\audit\snapshot_store::save('storage', ['missing' => [
            'found' => 2, 'checked' => 100, 'hashes' => [$lost->get_contenthash(), $here->get_contenthash()],
        ]]);
        $this->assertSame(1, $this->clean('missing_files')->done);
        $this->assertFalse($DB->record_exists('files', ['id' => $lost->get_id()]));
        $this->assertTrue($DB->record_exists('files', ['id' => $here->get_id()]));
    }

    /**
     * If very many files are missing, the disk is the problem and nothing is removed.
     */
    public function test_missing_disk(): void {
        global $USER;
        $this->assertTrue(action\missing_files::in_doubt(['found' => 50, 'checked' => 100]));
        $this->assertFalse(action\missing_files::in_doubt(['found' => 50, 'checked' => 10000]));
        $this->assertFalse(action\missing_files::in_doubt([]));
        \tool_siteguardian\audit\snapshot_store::save('storage', ['missing' => [
            'found' => 50, 'checked' => 100, 'hashes' => [sha1('a')],
        ]]);
        $preview = cleanup_executor::preview('missing_files', null, (int) $USER->id);
        $this->assertSame(0, $preview->total);
        $this->assertSame(['storage' => 1], $preview->skipped);
    }

    /**
     * The newest backups stay.
     */
    public function test_backup_retention(): void {
        global $DB;
        $course = $this->old_course();
        $recent = $this->getDataGenerator()->create_course();
        foreach ([$course, $recent] as $where) {
            foreach ([10, 20, 30] as $days) {
                $this->file([
                    'contextid' => \core\context\course::instance($where->id)->id, 'component' => 'backup',
                    'filearea' => $days === 20 ? 'course' : 'automated', 'filename' => "$days.mbz",
                ], "$where->id $days", $days);
            }
        }
        $names = fn($where) => $DB->get_fieldset_select(
            'files',
            'filename',
            "component = 'backup' AND filename <> '.' AND contextid = ? ORDER BY filename",
            [\core\context\course::instance($where->id)->id]
        );
        $this->assertSame(1, $this->clean('backup_retention', $this->policy('prune', ['maxagedays' => 25]))->done);
        $this->assertSame(['10.mbz', '20.mbz'], $names($course));
        $this->assertSame(1, $this->clean('backup_retention', $this->policy('prune'))->done);
        $this->assertSame(['10.mbz'], $names($course));
        $this->assertCount(3, $names($recent));
    }

    /**
     * A policy that is switched off can be previewed, but not run.
     */
    public function test_policy_that_is_off(): void {
        $this->expectExceptionMessage(get_string('error_policyoff', 'tool_siteguardian'));
        $this->clean('backup_retention', $this->policy('prune', [], false));
    }

    /**
     * An action and a policy have to belong together.
     */
    public function test_wrong_policy(): void {
        $this->expectException(\invalid_parameter_exception::class);
        action_factory::create('course_delete', $this->policy('archive'));
    }

    /**
     * There is no other action than the known ones.
     */
    public function test_unknown_action(): void {
        $this->assertContains('orphaned_drafts', action_factory::names());
        $this->expectException(\invalid_parameter_exception::class);
        action_factory::create('everything');
    }
}
