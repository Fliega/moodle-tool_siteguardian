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

use tool_siteguardian\lifecycle\policy;
use tool_siteguardian\lifecycle\policy_file;
use tool_siteguardian\lifecycle\policy_importer;

defined('MOODLE_INTERNAL') || die();

require_once(__DIR__ . '/../siteguardian_testcase.php');

/**
 * Attack: a prepared or changed policy file tries to delete courses that nobody has approved.
 *
 * @package    tool_siteguardian
 * @category   test
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers \tool_siteguardian\lifecycle\policy_file
 * @covers \tool_siteguardian\lifecycle\policy_importer
 */
final class policy_import_test extends \tool_siteguardian\siteguardian_testcase {
    /**
     * A valid file with one policy.
     *
     * @param array $policy Fields that are different
     * @param array $file Fields of the file that are different
     * @return string
     */
    private static function text(array $policy = [], array $file = []): string {
        $file += ['format' => 'siteguardian-policies', 'version' => 1, 'settings' => []];
        return json_encode($file + ['policies' => [$policy + [
            'name' => 'P', 'type' => 'course', 'category' => null, 'stage' => 'delete', 'basis' => 'enddate', 'inactivedays' => 400,
            'maxenrolments' => -1, 'gracedays' => 14, 'enabled' => true,
        ]]]);
    }

    /**
     * Files that must be refused as a whole.
     *
     * @return array[]
     */
    public static function bad_files(): array {
        return [
            'not JSON' => ['{'],
            'too large' => [str_repeat(' ', 1024 * 1024 + 1)],
            'too deep' => [str_repeat('[', 50) . str_repeat(']', 50)],
            'other format' => [self::text([], ['format' => 'x'])],
            'later version' => [self::text([], ['version' => 2])],
            'unknown part' => [self::text([], ['approvedby' => 2])],
            'unknown field' => [self::text(['approvedby' => 2])],
            'category that is gone' => [self::text(['category' => ['idnumber' => 'gone']])],
            'category with two keys' => [self::text(['category' => ['idnumber' => 'a', 'path' => ['b']]])],
            'category as zero' => [self::text(['category' => 0])],
            'category as empty path' => [self::text(['category' => ['path' => []]])],
            'age too short' => [self::text(['inactivedays' => 1])],
            'no time to object' => [self::text(['gracedays' => 0])],
            'number as text' => [self::text(['inactivedays' => '400'])],
            'enabled as text' => [self::text(['enabled' => 'true'])],
            'name with spaces around it' => [self::text(['name' => ' P'])],
            'name of spaces' => [self::text(['name' => ''])],
            'name as list' => [self::text(['name' => ['P']])],
            'name too long' => [self::text(['name' => str_repeat('P', 256)])],
            'setting of another kind' => [self::text([], ['settings' => ['hashsecret' => 1]])],
            'setting below its limit' => [self::text([], ['settings' => ['recentdays' => 0]])],
            'setting as list' => [self::text([], ['settings' => ['shellnames' => [['x']]]])],
        ];
    }

    /**
     * Refuses.
     *
     * @dataProvider bad_files
     * @param string $text
     */
    public function test_refused(string $text): void {
        $this->expectException(\moodle_exception::class);
        policy_file::read($text);
    }

    /**
     * Two categories with the same name are not clear. The policy must not work in the wrong one.
     */
    public function test_ambiguous_category(): void {
        global $DB;
        $this->getDataGenerator()->create_category(['name' => 'Same']);
        $second = $this->getDataGenerator()->create_category(['name' => 'Other']);
        $DB->set_field('course_categories', 'name', 'Same', ['id' => $second->id]);
        $this->expectException(\moodle_exception::class);
        policy_file::read(self::text(['category' => ['path' => ['Same']]]));
    }

    /**
     * An import never switches anything on, whatever the file says.
     */
    public function test_import_is_off(): void {
        global $DB;
        (new policy_importer(policy_file::read(self::text())))->apply(0);
        $this->assertSame(0, $DB->count_records(policy::TABLE, ['enabled' => 1]));
        $this->assertSame([], policy::enabled(policy::COURSE));
    }

    /**
     * The code works once, for one person, and not for rules that were changed after the preview.
     */
    public function test_approval_cannot_be_reused(): void {
        global $USER;
        $admin = (int) $USER->id;
        $importer = new policy_importer(policy_file::read(self::text()));
        $importer->apply(0);
        $code = $importer->preview($admin)->code;
        $changed = new policy_importer(policy_file::read(self::text(['inactivedays' => 200])));
        $changed->apply(0);
        $refused = 0;
        foreach ([$code, $code, 'x'] as $attempt) {
            try {
                $changed->approve($attempt, $admin);
            } catch (\moodle_exception $e) {
                $refused++;
            }
        }
        $this->assertSame(3, $refused);
        $this->assertSame([], policy::enabled(policy::COURSE));
        $code = $changed->preview($admin)->code;
        $other = $this->login_with('view', 'managepolicies', 'executecleanup');
        $this->expectException(\moodle_exception::class);
        $changed->approve($code, (int) $other->id);
    }

    /**
     * People without both rights cannot even get a code.
     */
    public function test_approver_needs_rights(): void {
        $importer = new policy_importer(policy_file::read(self::text()));
        $importer->apply(0);
        $user = $this->login_with('view', 'managepolicies');
        $this->expectExceptionMessage(get_string('error_approver', 'tool_siteguardian'));
        $importer->preview((int) $user->id);
    }

    /**
     * If one part fails, nothing of the file stays.
     */
    public function test_all_or_nothing(): void {
        global $DB;
        $this->preventResetByRollback();
        $file = policy_file::read(self::text([], ['settings' => ['draftdays' => 33]]));
        // As if the last policy became invalid after the file was checked.
        reset($file->policies)->inactivedays = 1;
        try {
            (new policy_importer($file))->apply(0);
            $this->fail('The import must fail');
        } catch (\moodle_exception $e) {
            $this->assertNotEquals(33, get_config('tool_siteguardian', 'draftdays'));
            $this->assertNotEquals(33, $DB->get_field('config_plugins', 'value', [
                'plugin' => 'tool_siteguardian', 'name' => 'draftdays',
            ]));
        }
    }

    /**
     * Settings with which more would be deleted wait for the same approval as policies.
     */
    public function test_settings_that_delete_more_wait(): void {
        global $USER;
        $this->setAdminUser();
        set_config('recentdays', 60, 'tool_siteguardian');
        $settings = ['archivedays' => 30, 'coursesperrun' => 1000, 'recentdays' => 30, 'logarchivemonths' => 6, 'draftdays' => 9];
        $file = json_encode(['format' => 'siteguardian-policies', 'version' => 1, 'settings' => $settings, 'policies' => []]);
        $importer = new policy_importer(policy_file::read($file));
        $this->assertSame(1, $importer->apply(0));
        $number = fn($name) => \tool_siteguardian\config::number($name);
        $this->assertSame([0, 20, 60, 0, 9], array_map($number, array_keys($settings)));
        $code = $importer->preview((int) $USER->id)->code;
        // A setting that has changed since the preview needs a new one.
        set_config('archivedays', 400, 'tool_siteguardian');
        try {
            $importer->approve($code, (int) $USER->id);
            $this->fail('The old code was accepted.');
        } catch (\moodle_exception $e) {
            $this->assertSame('error_token', $e->errorcode);
        }
        $importer->approve($importer->preview((int) $USER->id)->code, (int) $USER->id);
        $this->assertSame(array_values($settings), array_map($number, array_keys($settings)));
        // The other direction deletes less and works at once.
        $settings = ['archivedays' => 0];
        $file = json_encode(['format' => 'siteguardian-policies', 'version' => 1, 'settings' => $settings, 'policies' => []]);
        (new policy_importer(policy_file::read($file)))->apply(0);
        $this->assertSame(0, $number('archivedays'));
    }
}
