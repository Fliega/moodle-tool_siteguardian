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
 * Tests for the look at far-reaching rights.
 *
 * @package    tool_siteguardian
 * @category   test
 * @copyright  2026 Fliega {@link http://fliega.com}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers \tool_siteguardian\audit\security_scanner
 * @covers \tool_siteguardian\lifecycle\action\role_revocation
 */
final class security_scanner_test extends \tool_siteguardian\siteguardian_testcase {
    /**
     * Creates a manager who has not logged in for a long time.
     *
     * @param int|null $contextid System if there is none
     * @return \stdClass With "assignmentid"
     */
    private function manager(?int $contextid = null): \stdClass {
        global $DB;
        $old = time() - 200 * DAYSECS;
        $user = $this->getDataGenerator()->create_user(['timecreated' => $old]);
        $DB->update_record('user', (object) [
            'id' => $user->id, 'lastaccess' => $old, 'currentlogin' => $old, 'timecreated' => $old,
        ]);
        $roleid = $DB->get_field('role', 'id', ['shortname' => 'manager']);
        $user->assignmentid = (int) role_assign($roleid, $user->id, $contextid ?? SYSCONTEXTID);
        return $user;
    }

    /**
     * New rights are found after the review only.
     */
    public function test_drift(): void {
        $category = $this->getDataGenerator()->create_category();
        $known = $this->manager();
        $this->assertSame([], security_scanner::drift());
        security_scanner::accept();
        $this->assertSame([], security_scanner::drift());
        $new = $this->manager($category->get_context()->id);
        $drift = security_scanner::drift();
        $this->assertSame(['role:' . $new->assignmentid], array_keys($drift));
        $this->assertCount(1, security_scanner::unreported());
        security_scanner::mark_reported();
        $this->assertSame([], security_scanner::unreported());
        // A new assignment of the same role to the same person is no news.
        security_scanner::accept();
        role_unassign_all(['userid' => $known->id]);
        $this->setAdminUser();
        role_assign((int) $GLOBALS['DB']->get_field('role', 'id', ['shortname' => 'manager']), $known->id, SYSCONTEXTID);
        $this->assertSame([], security_scanner::drift());
    }

    /**
     * The stored state does not contain user ids or names.
     */
    public function test_baseline_has_no_ids(): void {
        $this->manager();
        security_scanner::accept();
        foreach (snapshot_store::metrics('baseline')['keys'] as $key) {
            $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $key);
        }
        $this->assertGreaterThan(0, security_scanner::reviewed());
    }

    /**
     * A permission in a category and rights of all users.
     */
    public function test_overrides_and_open_roles(): void {
        global $CFG;
        security_scanner::accept();
        $category = $this->getDataGenerator()->create_category();
        $role = $this->getDataGenerator()->create_role();
        assign_capability('moodle/role:assign', CAP_ALLOW, $role, $category->get_context()->id);
        $this->assertStringStartsWith('override:', (string) array_key_first(security_scanner::drift()));
        $this->assertSame([], security_scanner::open_roles());
        assign_capability('moodle/role:assign', CAP_ALLOW, $CFG->defaultuserroleid, SYSCONTEXTID);
        accesslib_clear_all_caches_for_unit_testing();
        $open = security_scanner::open_roles();
        $this->assertSame([(int) $CFG->defaultuserroleid], array_keys($open));
        $this->assertSame(1, security_scanner::scan()['openroles']);
    }

    /**
     * Unused rights: old accounts only, and new accounts that nobody has used yet are left alone.
     */
    public function test_dormant(): void {
        global $DB;
        $old = $this->manager();
        $fresh = $this->getDataGenerator()->create_user();
        role_assign($DB->get_field('role', 'id', ['shortname' => 'manager']), $fresh->id, SYSCONTEXTID);
        $dormant = array_filter(security_scanner::assignments(), fn($row) => $row->dormant && !$row->isadmin);
        $this->assertSame([(int) $old->id], array_values(array_map(fn($row) => (int) $row->userid, $dormant)));
    }

    /**
     * A role is taken away after a preview, but not the own one and none of an administrator.
     */
    public function test_revocation(): void {
        global $DB, $USER;
        $old = $this->manager();
        $own = (int) role_assign($DB->get_field('role', 'id', ['shortname' => 'manager']), $USER->id, SYSCONTEXTID);
        $ids = [(string) $old->assignmentid, (string) $own];
        $preview = \tool_siteguardian\lifecycle\cleanup_executor::preview('role_revocation', null, (int) $USER->id, $ids);
        $this->assertSame(1, $preview->total);
        $this->assertSame(['siteadmin' => 1], $preview->skipped);
        $result = \tool_siteguardian\lifecycle\cleanup_executor::execute('role_revocation', null, $preview->token, (int) $USER->id);
        $this->assertSame(1, $result->done);
        $this->assertFalse($DB->record_exists('role_assignments', ['id' => $old->assignmentid]));
        $this->assertTrue($DB->record_exists('role_assignments', ['id' => $own]));
        $log = $DB->get_record('tool_siteguardian_auditlog', ['isdryrun' => 0], '*', MUST_EXIST);
        $this->assertEquals($old->id, $log->relateduserid);
    }

    /**
     * Without a choice nothing can be previewed.
     */
    public function test_revocation_needs_a_choice(): void {
        global $USER;
        $this->manager();
        $this->expectExceptionMessage(get_string('error_nochoice', 'tool_siteguardian'));
        \tool_siteguardian\lifecycle\cleanup_executor::preview('role_revocation', null, (int) $USER->id);
    }
}
