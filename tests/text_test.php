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

namespace tool_siteguardian;

defined('MOODLE_INTERNAL') || die();

require_once(__DIR__ . '/siteguardian_testcase.php');

/**
 * Tests for names that people have typed.
 *
 * @package    tool_siteguardian
 * @category   test
 * @copyright  2026 Fliega {@link http://fliega.com}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers \tool_siteguardian\text
 * @covers \tool_siteguardian\lifecycle\action\course_action
 * @covers \tool_siteguardian\lifecycle\action\role_revocation
 * @covers \tool_siteguardian\lifecycle\action\expired_recyclebin
 * @covers \tool_siteguardian\lifecycle\action\backup_retention
 * @covers \tool_siteguardian\lifecycle\notifier
 */
final class text_test extends \tool_siteguardian\siteguardian_testcase {
    /**
     * Names stay as they were typed, and only names in several languages go through the filters.
     */
    public function test_name(): void {
        $this->assertSame('Doses <2 mg & more', text::name('Doses <2 mg & more'));
        $this->assertSame('Results p<0.05', text::name('Results p<0.05'));
        filter_set_global_state('multilang', TEXTFILTER_ON);
        filter_set_applies_to_strings('multilang', true);
        \core_filters\filter_manager::reset_caches();
        $name = '<span lang="en" class="multilang">Law & order</span><span lang="de" class="multilang">Recht</span>';
        $this->assertSame('Law & order', html_entity_decode(text::name($name)));
    }

    /**
     * Teachers read the full name of their course in the message.
     */
    public function test_message_to_teachers(): void {
        $course = $this->old_course(['fullname' => 'Doses <2 mg & more']);
        $this->getDataGenerator()->create_and_enrol($course, 'editingteacher');
        $sink = $this->redirectMessages();
        lifecycle\notifier::course_notice($course->id, time() + WEEKSECS);
        [$message] = $sink->get_messages();
        $this->assertStringContainsString('Doses <2 mg & more', $message->subject);
        $this->assertStringContainsString('Doses <2 mg & more', $message->fullmessage);
        $this->assertStringContainsString('Doses &lt;2 mg &amp; more', $message->fullmessagehtml);
    }

    /**
     * The preview shows course and role names as they are. The template escapes them once.
     */
    public function test_previews(): void {
        global $USER;
        $course = $this->old_course(['fullname' => 'Copy <2 mg & more']);
        $preview = lifecycle\cleanup_executor::preview('shell_archive', null, (int) $USER->id, [(string) $course->id]);
        $this->assertSame('Copy <2 mg & more', $preview->candidates[$course->id]->label);

        $long = time() - 400 * DAYSECS;
        $user = $this->getDataGenerator()->create_user(['timecreated' => $long, 'lastaccess' => $long, 'currentlogin' => $long]);
        $roleid = $this->getDataGenerator()->create_role(['name' => 'Help & support']);
        assign_capability('moodle/site:config', CAP_ALLOW, $roleid, SYSCONTEXTID);
        $id = role_assign($roleid, $user->id, SYSCONTEXTID);
        $preview = lifecycle\cleanup_executor::preview('role_revocation', null, (int) $USER->id, [(string) $id]);
        $this->assertStringStartsWith('Help & support, ', $preview->candidates[$id]->detail);
    }
}
