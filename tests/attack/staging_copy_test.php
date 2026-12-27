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

use tool_siteguardian\staging\guard;
use tool_siteguardian\staging\sanitizer;

defined('MOODLE_INTERNAL') || die();

require_once(__DIR__ . '/../siteguardian_testcase.php');

/**
 * Attack: the script for copies runs on the real site, or a copy still holds a person, a password, or a way to reach people.
 *
 * @package    tool_siteguardian
 * @category   test
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers \tool_siteguardian\staging\guard
 * @covers \tool_siteguardian\staging\sanitizer
 * @covers \tool_siteguardian\advice\advisor
 */
final class staging_copy_test extends \tool_siteguardian\siteguardian_testcase {
    #[\Override]
    protected function setUp(): void {
        global $DB;
        parent::setUp();
        set_config('productionurl', "https://moodle.example.edu\n*.school.example # all", 'tool_siteguardian');
        $DB->set_field_select('user', 'lastaccess', 0, '1 = 1');
        $DB->delete_records('sessions');
        unset_config('lastcronstart', 'tool_task');
    }

    #[\Override]
    protected function tearDown(): void {
        putenv('SITEGUARDIAN_PROD');
        parent::tearDown();
    }

    /**
     * Number of reasons to refuse.
     *
     * @return int
     */
    private function problems(): int {
        global $CFG;
        return count(guard::problems($CFG->wwwroot, time()));
    }

    /**
     * Every single sign of the real site is enough to refuse.
     */
    public function test_refuses_on_the_real_site(): void {
        global $CFG, $DB, $USER;
        $this->assertSame(0, $this->problems());
        $this->assertCount(1, guard::problems('https://other.example.org', time()));
        $this->assertCount(1, guard::problems('', time()));
        $this->assertCount(1, guard::problems('javascript:alert(1)', time()));

        foreach (['https://www.example.com/moodle', 'http://WWW.example.com', '*.example.com', "x\nwww.example.com/"] as $pattern) {
            set_config('productionurl', $pattern, 'tool_siteguardian');
            $this->assertSame(1, $this->problems(), $pattern);
        }
        // Without a known address nobody can tell.
        set_config('productionurl', " \n# nothing", 'tool_siteguardian');
        $this->assertSame(1, $this->problems());
        set_config('productionurl', 'https://moodle.example.edu', 'tool_siteguardian');
        $this->assertSame(0, $this->problems());

        foreach (['1', 'true', 'YES'] as $value) {
            putenv("SITEGUARDIAN_PROD=$value");
            $this->assertSame(1, $this->problems(), $value);
        }
        putenv('SITEGUARDIAN_PROD=0');
        $CFG->tool_siteguardian_production = true;
        $this->assertSame(1, $this->problems());
        unset($CFG->tool_siteguardian_production);

        // The copy has the right address, but its config.php still names the real database.
        set_config('lastcronstart', time() - 50, 'tool_task');
        $this->assertSame(1, $this->problems());
        unset_config('lastcronstart', 'tool_task');
        $DB->set_field('user', 'lastaccess', time() - 50, ['id' => $USER->id]);
        $this->assertSame(1, $this->problems());
    }

    /**
     * Nothing of a person is left in the tables that are named, and testers stay.
     */
    public function test_people_are_gone(): void {
        global $CFG, $DB;
        $generator = $this->getDataGenerator();
        $text = $generator->create_custom_profile_field(['shortname' => 'pet', 'name' => 'Pet', 'datatype' => 'text']);
        $secret = [
            'username' => 'zebraqname', 'firstname' => 'Zebraqfirst', 'lastname' => 'Zebraqlast',
            'email' => 'zebraqmail@example.com',
            'idnumber' => 'Zebraqid', 'phone1' => 'Zebraqphone', 'phone2' => 'Zebraqmobile',
            'address' => 'Zebraqstreet', 'city' => 'Zebraqcity',
            'institution' => 'Zebraqinst', 'department' => 'Zebraqdep',
            'description' => 'Zebraqabout', 'middlename' => 'Zebraqmiddle',
            'alternatename' => 'Zebraqalt', 'lastip' => '203.0.113.77', 'password' => 'Zebraqpass-1',
            'profile_field_pet' => 'Zebraqdog',
        ];
        $user = $generator->create_user($secret);
        $tester = $generator->create_user(['username' => 'tester', 'firstname' => 'Tess', 'email' => 'tess@example.com']);
        // Somebody has taken the name that another person will get.
        $taker = $generator->create_user(['username' => 'person-' . $user->id]);
        $gone = $generator->create_user(['username' => 'zebraqdeleted', 'email' => 'zebraqdeleted@example.com']);
        delete_user($gone);
        set_user_preference('message_processor_email_email', 'zebraqother@example.com', $user);
        $course = $generator->create_course();
        $generator->enrol_user($user->id, $course->id);
        $generator->enrol_user($tester->id, $course->id);
        \core_message\api::send_message_to_conversation(
            (int) $user->id,
            \core_message\api::create_conversation(
                \core_message\api::MESSAGE_CONVERSATION_TYPE_INDIVIDUAL,
                [(int) $user->id, (int) $tester->id]
            )->id,
            'Zebraqmessage',
            (int) FORMAT_PLAIN
        );
        $DB->insert_record('logstore_standard_log', (object) [
            'eventname' => '\core\event\user_loggedout', 'component' => 'core', 'action' => 'loggedout', 'target' => 'user',
            'crud' => 'r', 'edulevel' => 0, 'contextid' => 1,
            'contextlevel' => 10, 'contextinstanceid' => 0, 'userid' => $user->id, 'timecreated' => 1, 'ip' => '203.0.113.77',
            'other' => '{"username":"zebraqname"}',
        ]);
        $this->task_log('Mail to zebraqmail@example.com');
        $this->insert_personal_rows((int) $user->id);
        $before = $DB->get_record('user', ['id' => $tester->id]);

        $names = ['tester', get_admin()->username];
        $planned = array_filter(iterator_to_array((new sanitizer($names))->run(true, [])));
        $this->assertSame('Zebraqfirst', $DB->get_field('user', 'firstname', ['id' => $user->id]));
        $done = array_filter(iterator_to_array((new sanitizer($names))->run(false, [])));
        unset($planned['texts'], $done['texts']);
        $this->assertSame($planned, $done);

        foreach ($DB->get_tables() as $table) {
            $rows = strtolower(json_encode($DB->get_records($table)));
            foreach (['zebraq', '203.0.113.77'] as $word) {
                $this->assertFalse(strpos($rows, $word), "$table still has $word");
            }
        }
        $record = $DB->get_record('user', ['id' => $user->id]);
        $this->assertSame(["person-$user->id", 'Person', (string) $user->id, "person-$user->id@example.invalid", 'not cached'], [
            $record->username, $record->firstname, $record->lastname, $record->email, $record->password,
        ]);
        $this->assertSame("person-$taker->id", $DB->get_field('user', 'username', ['id' => $taker->id]));
        $where = ['userid' => $user->id, 'fieldid' => $text->id];
        $this->assertSame("Value $user->id", $DB->get_field('user_info_data', 'data', $where));
        $this->assertEquals($before, $DB->get_record('user', ['id' => $tester->id]));
        $this->assertSame('guest', $DB->get_field('user', 'username', ['id' => $CFG->siteguest]));
        $this->assertTrue(is_enrolled(\core\context\course::instance($course->id), $user->id));

        // A second run gives the same names.
        iterator_to_array((new sanitizer($names))->run(false, []));
        $this->assertEquals($record, $DB->get_record('user', ['id' => $user->id]));
        // The log can still be read.
        $store = new \logstore_standard\log\store(get_log_manager(true));
        $events = $store->get_events_select('userid = ? AND timecreated = 1', [$user->id], '', 0, 0);
        $this->assertCount(1, $events);
        $this->assertNull(reset($events)->other);
    }

    /**
     * Fills tables of Moodle that hold numbers, addresses, names or keys, as far as this version has them.
     *
     * @param int $userid
     */
    private function insert_personal_rows(int $userid): void {
        global $DB;
        $mail = 'zebraqmail@example.com';
        $rows = [
            'sms_messages' => ['recipientnumber' => '+41790001122zebraq', 'content' => 'Hello Zebraqfirst',
                'component' => 'tool_mfa', 'messagetype' => 'mfa', 'recipientuserid' => $userid],
            'message' => ['useridfrom' => $userid, 'useridto' => 2, 'fullmessage' => 'Zebraqold'],
            'message_read' => ['useridfrom' => $userid, 'useridto' => 2, 'fullmessage' => 'Zebraqold'],
            'log' => ['userid' => $userid, 'ip' => '203.0.113.77', 'module' => 'user', 'action' => 'view', 'url' => 'x',
                'info' => 'Zebraqname'],
            'mnet_log' => ['userid' => $userid, 'ip' => '203.0.113.77', 'coursename' => 'x', 'module' => 'user', 'action' => 'view',
                'url' => 'x', 'info' => 'Zebraqname'],
            'log_queries' => ['qtype' => 1, 'sqltext' => 'SELECT', 'sqlparams' => $mail, 'exectime' => 1, 'timelogged' => 1],
            'events_queue' => ['eventdata' => 'Zebraqname', 'userid' => $userid, 'timecreated' => 1],
            'mnet_sso_access_control' => ['username' => 'zebraqname', 'mnet_host_id' => 1],
            'search_simpledb_index' => ['docid' => 'x', 'itemid' => $userid, 'title' => 'Zebraqfirst', 'content' => 'x',
                'contextid' => 1, 'areaid' => 'core_user-user', 'type' => 1, 'courseid' => 1, 'modified' => 1],
            'badge_external' => ['backpackid' => 1, 'collectionid' => 1, 'assertion' => $mail],
            'badge_endorsement' => ['badgeid' => 1, 'issuername' => 'Zebraqlast', 'issuerurl' => 'x', 'issueremail' => $mail,
                'claimcomment' => 'Zebraqname was there'],
            'enrol_paypal' => ['business' => $mail, 'receiver_email' => $mail, 'receiver_id' => 'x', 'item_name' => 'x',
                'userid' => $userid, 'memo' => 'From Zebraqfirst', 'tax' => '', 'option_name1' => '', 'option_selection1_x' => '',
                'option_name2' => '', 'option_selection2_x' => '', 'payment_status' => '', 'pending_reason' => '',
                'reason_code' => '', 'txn_id' => '', 'parent_txn_id' => '', 'payment_type' => ''],
            'event_subscriptions' => ['url' => 'https://calendar.example.com/private-zebraq/basic.ics', 'userid' => $userid,
                'eventtype' => 'user', 'pollinterval' => 3600, 'name' => 'x'],
            'files' => ['contenthash' => sha1('x'), 'pathnamehash' => sha1('zebra'), 'contextid' => 1, 'component' => 'user',
                'filearea' => 'private', 'itemid' => 0, 'filepath' => '/', 'filename' => 'x', 'filesize' => 1,
                'author' => 'Zebraqfirst Zebraqlast', 'timecreated' => 1, 'timemodified' => 1],
            'adminpresets' => ['userid' => 2, 'name' => 'x', 'site' => 'x', 'author' => 'Zebraqfirst', 'moodleversion' => 'x',
                'moodlerelease' => 'x'],
            'adminpresets_it' => ['adminpresetid' => 1, 'plugin' => 'auth_ldap', 'name' => 'bind_pw', 'value' => 'zebraqsecret'],
            'tool_dataprivacy_request' => ['userid' => $userid, 'comments' => 'Zebraqname', 'dpocomment' => 'Zebraqname'],
            'tool_policy_acceptances' => ['policyversionid' => 1, 'userid' => $userid, 'lang' => 'en', 'usermodified' => 2,
                'timecreated' => 1, 'timemodified' => 1, 'note' => 'Signed by Zebraqname'],
            'portfolio_tempdata' => ['data' => 'Zebraqname', 'expirytime' => 1, 'userid' => $userid],
            'portfolio_instance_user' => ['instance' => 1, 'userid' => $userid, 'name' => 'token', 'value' => 'zebraqsecret'],
            'repository_onedrive_access' => ['timemodified' => 1, 'timecreated' => 1, 'usermodified' => $userid,
                'permissionid' => 'zebraq', 'itemid' => 'x'],
            'quiz_overrides' => ['quiz' => 1, 'userid' => $userid, 'reason' => 'Zebraqname is in hospital'],
            'assign_overrides' => ['assignid' => 1, 'userid' => $userid, 'reason' => 'Zebraqname is in hospital'],
            'lesson_overrides' => ['lessonid' => 1, 'userid' => $userid, 'reason' => 'Zebraqname is in hospital'],
            'course_request' => ['fullname' => 'x', 'shortname' => 'x', 'summary' => '', 'reason' => 'Call Zebraqname',
                'category' => 0, 'requester' => $userid, 'password' => ''],
            'post' => ['module' => 'notes', 'userid' => $userid, 'courseid' => 1, 'subject' => 'Zebraqname',
                'summary' => 'Zebraqname', 'content' => 'Zebraqname is often ill', 'uniquehash' => 'x', 'publishstate' => 'site'],
            'reportbuilder_user_filter' => ['filterdata' => '{"user:lastname_value":"Zebraqlast"}'],
        ];
        foreach (array_intersect_key($rows, array_flip($DB->get_tables())) as $table => $row) {
            $DB->insert_record($table, (object) ($row + ['timecreated' => 1]));
        }
        $DB->set_field('oauth2_issuer', 'systememail', $mail);
        foreach (['supportemail', 'noreplyaddress', 'badges_defaultissuercontact', 'divertallemailsto'] as $name) {
            set_config($name, $mail);
        }
        foreach (['supportname', 'messageinbound_hostuser'] as $name) {
            set_config($name, 'Zebraqfirst Zebraqlast');
        }
        set_config('paypalbusiness', $mail, 'enrol_paypal');
        set_config('recipients', "$mail, zebraqother@example.com", 'local_example');
    }

    /**
     * A report whose conditions were emptied opens, and Moodle works without the contacts in the settings.
     */
    public function test_reports_and_contacts(): void {
        global $CFG, $DB, $OUTPUT, $PAGE;
        $this->getDataGenerator()->create_user(['firstname' => 'Zebraqfirst']);
        $generator = $this->getDataGenerator()->get_plugin_generator('core_reportbuilder');
        $report = $generator->create_report(['name' => 'People', 'source' => \core_user\reportbuilder\datasource\users::class]);
        $generator->create_condition(['reportid' => $report->get('id'), 'uniqueidentifier' => 'user:firstname']);
        $instance = \core_reportbuilder\manager::get_report_from_persistent($report);
        $instance->set_condition_values(['user:firstname_operator' => 2, 'user:firstname_value' => 'Zebraqfirst']);
        foreach (['supportemail', 'noreplyaddress', 'badges_defaultissuercontact'] as $name) {
            set_config($name, 'zebraqmail@example.com');
        }

        iterator_to_array((new sanitizer([get_admin()->username]))->run(false, []));
        $this->assertStringNotContainsString('Zebraq', json_encode($DB->get_records('reportbuilder_report')));
        \core_reportbuilder\manager::reset_caches();
        $PAGE->set_url('/');
        $report = \core_reportbuilder\local\models\report::get_record(['id' => $report->get('id')]);
        $page = new \core_reportbuilder\output\custom_report($report, false);
        $html = $page->export_for_template($PAGE->get_renderer('core_reportbuilder'))->table;
        $this->assertStringContainsString('person-', $html);

        $this->assertTrue(validate_email(\core_user::get_noreply_user()->email));
        $this->assertSame(\core_user::get_noreply_user()->email, \core_user::get_support_user()->email);
        $this->assertStringNotContainsString('zebraq', $OUTPUT->supportemail());
    }

    /**
     * No secret stays, no way out stays open, and what Moodle needs to run stays.
     */
    public function test_secrets_and_ways_out(): void {
        global $CFG, $DB;
        $admins = $CFG->siteadmins;
        $identifier = get_site_identifier();
        $settings = [
            'smtphosts' => 'mail.example.edu', 'smtpuser' => 'u', 'smtppass' => 'zebraqsecret',
            'cronremotepassword' => 'zebraqsecret',
        ];
        foreach ($settings as $name => $value) {
            set_config($name, $value);
        }
        set_config('s3_secret', 'zebraqsecret', 'tool_objectfs');
        set_config('bind_pw', 'zebraqsecret', 'auth_ldap');
        set_config('webhookurl', \core\encryption::encrypt('https://hooks.example.com/zebraqsecret'), 'tool_siteguardian');
        set_config('saas_enabled', 1, 'tool_siteguardian');
        \tool_siteguardian\integration\metrics::create_token(0);
        $DB->insert_record('payment_gateways', (object) [
            'accountid' => 1, 'gateway' => 'paypal', 'enabled' => 1, 'config' => '{"secret":"zebraqsecret"}', 'timecreated' => 1,
            'timemodified' => 1,
        ]);
        // Grades would go to another system with these.
        $DB->insert_record('enrol_lti_users', (object) [
            'userid' => 2, 'toolid' => 1, 'serviceurl' => 'https://zebraqsecret.example.com', 'sourceid' => 'x',
            'consumerkey' => 'zebraqsecret', 'consumersecret' => 'zebraqsecret', 'timecreated' => 1,
        ]);
        $DB->set_field('enrol', 'password', 'zebraqsecret');
        $this->getDataGenerator()->create_group([
            'courseid' => $this->getDataGenerator()->create_course()->id, 'enrolmentkey' => 'zebraqsecret',
        ]);
        iterator_to_array((new sanitizer([]))->run(false, []));
        $tables = ['config', 'config_plugins', 'config_log', 'payment_gateways', 'enrol_lti_users', 'enrol', 'groups'];
        foreach ($tables as $table) {
            $this->assertStringNotContainsString('zebraqsecret', json_encode($DB->get_records($table)), $table);
        }
        $this->assertSame('1', $DB->get_field('config', 'value', ['name' => 'noemailever']));
        $this->assertSame('', $DB->get_field('config', 'value', ['name' => 'smtphosts']));
        $this->assertFalse(\tool_siteguardian\integration\webhook::is_ready());
        $this->assertFalse(\tool_siteguardian\integration\metrics::has_token());
        $this->assertNull(\tool_siteguardian\integration\telemetry::push());
        $this->assertFalse($DB->record_exists_select('message_processors', "enabled = 1 AND name <> 'popup'"));
        $this->assertSame($admins, $DB->get_field('config', 'value', ['name' => 'siteadmins']));
        $this->assertSame($identifier, $DB->get_field('config', 'value', ['name' => 'siteidentifier']));
    }

    /**
     * Old addresses in texts lead to the copy, but the settings keep the address of the real site.
     */
    public function test_addresses(): void {
        global $CFG, $DB;
        $course = $this->getDataGenerator()->create_course(['summary' => '<a href="https://moodle.example.edu/x">x</a>']);
        iterator_to_array((new sanitizer([]))->run(false, ['https://moodle.example.edu']), false);
        $this->assertStringContainsString($CFG->wwwroot . '/x', $DB->get_field('course', 'summary', ['id' => $course->id]));
        $this->assertSame('https://moodle.example.edu', guard::production()[0]);
    }

    /**
     * Folders with old sessions or deleted files are named, empty ones are not.
     */
    public function test_personal_folders(): void {
        global $CFG;
        foreach (['sessions', 'trashdir'] as $folder) {
            make_writable_directory("$CFG->dataroot/$folder/a/b");
        }
        file_put_contents("$CFG->dataroot/sessions/sess_x", '');
        $this->assertSame([], array_intersect(['sessions', 'trashdir'], sanitizer::personal_folders()));
        file_put_contents("$CFG->dataroot/sessions/sess_x", 'x');
        file_put_contents("$CFG->dataroot/trashdir/a/b/x", 'x');
        $found = array_values(array_intersect(['sessions', 'trashdir'], sanitizer::personal_folders()));
        unlink("$CFG->dataroot/sessions/sess_x");
        unlink("$CFG->dataroot/trashdir/a/b/x");
        $this->assertSame(['sessions', 'trashdir'], $found);
    }

    /**
     * A wrong name in the list of testers stops the script before anything is changed.
     */
    public function test_wrong_tester(): void {
        $this->expectException(\moodle_exception::class);
        new sanitizer(['nobody']);
    }

    /**
     * An untreated copy is reported, a treated one and the real site are not.
     */
    public function test_raw_copy_is_reported(): void {
        global $CFG;
        $rules = fn() => array_column(\tool_siteguardian\advice\advisor::current(), 'rule');
        $this->assertContains('raw_copy', $rules());
        // It concerns the whole site, so the tile about rights must not be red because of it.
        \tool_siteguardian\audit\scan_runner::run('security');
        $findings = array_filter(\tool_siteguardian\advice\advisor::current(), fn($finding) => $finding->rule === 'raw_copy');
        $cards = array_column(\tool_siteguardian\output\board::cards($findings), 'level', 'title');
        $this->assertSame('success', $cards[get_string('card_security', 'tool_siteguardian')]);
        set_config('sanitizedtime', time(), 'tool_siteguardian');
        $this->assertNotContains('raw_copy', $rules());
        unset_config('sanitizedtime', 'tool_siteguardian');
        set_config('productionurl', $CFG->wwwroot, 'tool_siteguardian');
        $this->assertNotContains('raw_copy', $rules());
    }
}
