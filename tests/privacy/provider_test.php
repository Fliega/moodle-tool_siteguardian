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

namespace tool_siteguardian\privacy;

use core_privacy\local\metadata\collection;
use core_privacy\local\request\approved_contextlist;
use core_privacy\local\request\approved_userlist;
use core_privacy\local\request\userlist;
use core_privacy\local\request\writer;
use tool_siteguardian\lifecycle\audit_log;

defined('MOODLE_INTERNAL') || die();

require_once(__DIR__ . '/../siteguardian_testcase.php');

/**
 * Tests for the privacy provider.
 *
 * @package    tool_siteguardian
 * @category   test
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers \tool_siteguardian\privacy\provider
 */
final class provider_test extends \tool_siteguardian\siteguardian_testcase {
    /**
     * Creates entries for two people.
     *
     * @return \stdClass[]
     */
    private function people(): array {
        global $USER;
        $first = $this->login_with('view', 'managepolicies', 'executecleanup');
        $this->policy('archive');
        $second = $this->getDataGenerator()->create_user();
        audit_log::add('role_revocation', 'Ids: 1', 1, 0, false, (int) $USER->id, 1, (int) $second->id);
        $this->setAdminUser();
        return [$first, $second];
    }

    /**
     * Everybody is found, as the person who acted and as the person concerned.
     */
    public function test_find(): void {
        [$first, $second] = $this->people();
        $context = \core\context\system::instance();
        foreach ([$first, $second] as $user) {
            $this->assertEquals([$context->id], provider::get_contexts_for_userid((int) $user->id)->get_contextids());
        }
        $other = $this->getDataGenerator()->create_user();
        $this->assertCount(0, provider::get_contexts_for_userid((int) $other->id));
        $list = new userlist($context, 'tool_siteguardian');
        provider::get_users_in_context($list);
        $this->assertEqualsCanonicalizing([$first->id, $second->id], $list->get_userids());
    }

    /**
     * The export has the own entries.
     */
    public function test_export(): void {
        [$first, $second] = $this->people();
        $context = \core\context\system::instance();
        foreach ([$first, $second] as $user) {
            writer::reset();
            provider::export_user_data(new approved_contextlist($user, 'tool_siteguardian', [$context->id]));
            $this->assertTrue(writer::with_context($context)->has_any_data());
        }
    }

    /**
     * After the deletion nobody can be found, but the log still says what was done.
     */
    public function test_delete(): void {
        global $DB;
        [$first, $second] = $this->people();
        $context = \core\context\system::instance();
        provider::delete_data_for_user(new approved_contextlist($first, 'tool_siteguardian', [$context->id]));
        $this->assertCount(0, provider::get_contexts_for_userid((int) $first->id));
        $this->assertCount(1, provider::get_contexts_for_userid((int) $second->id));
        provider::delete_data_for_users(new approved_userlist($context, 'tool_siteguardian', [$second->id]));
        $this->assertCount(0, provider::get_contexts_for_userid((int) $second->id));
        $this->assertSame(1, $DB->count_records(audit_log::TABLE));
        $this->people();
        provider::delete_data_for_all_users_in_context($context);
        $list = new userlist($context, 'tool_siteguardian');
        provider::get_users_in_context($list);
        $this->assertCount(0, $list);
    }

    /**
     * All tables with people are declared, with texts.
     */
    public function test_metadata(): void {
        $items = provider::get_metadata(new collection('tool_siteguardian'))->get_collection();
        $this->assertCount(6, $items);
        foreach ($items as $item) {
            foreach ([$item->get_summary(), ...array_values($item->get_privacy_fields())] as $name) {
                $this->assertTrue(get_string_manager()->string_exists($name, 'tool_siteguardian'), $name);
            }
        }
    }
}
