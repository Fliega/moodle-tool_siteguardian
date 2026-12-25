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

use tool_siteguardian\lifecycle\policy;

/**
 * Helpers that several tests use.
 *
 * @package    tool_siteguardian
 * @category   test
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
abstract class siteguardian_testcase extends \advanced_testcase {
    #[\Override]
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        $this->setAdminUser();
    }

    /**
     * Creates a course that is long over and that nobody uses.
     *
     * @param array $record
     * @param int $days Age of the end date
     * @return \stdClass
     */
    protected function old_course(array $record = [], int $days = 1000): \stdClass {
        global $DB;
        $course = $this->getDataGenerator()->create_course($record + [
            'startdate' => time() - ($days + 100) * DAYSECS, 'enddate' => time() - $days * DAYSECS,
        ]);
        $DB->set_field('course', 'timecreated', time() - ($days + 200) * DAYSECS, ['id' => $course->id]);
        $course->id = (int) $course->id;
        return $course;
    }

    /**
     * Creates a policy.
     *
     * @param string $stage archive, notice, delete or prune
     * @param array $record
     * @param bool $enabled
     * @return policy
     */
    protected function policy(string $stage, array $record = [], bool $enabled = true): policy {
        global $USER;
        $id = policy::save((object) ($record + [
            'name' => 'Policy ' . $stage, 'policytype' => $stage === 'prune' ? policy::BACKUP : policy::COURSE, 'categoryid' => 0,
            'basis' => 'enddate', 'inactivedays' => 365, 'maxenrolments' => -1, 'actionstage' => $stage, 'keepbackups' => 1,
            'maxagedays' => 0, 'gracedays' => 14,
        ]), (int) $USER->id);
        if ($enabled) {
            policy::get($id)->enable((int) $USER->id);
        }
        return policy::get($id);
    }

    /**
     * Stores a file.
     *
     * @param array $record
     * @param string $content
     * @param int $days Age
     * @return \stored_file
     */
    protected function file(array $record, string $content = 'content', int $days = 0): \stored_file {
        global $DB;
        $file = get_file_storage()->create_file_from_string($record + [
            'contextid' => SYSCONTEXTID, 'component' => 'tool_siteguardian', 'filearea' => 'test', 'itemid' => 0, 'filepath' => '/',
            'filename' => 'file.txt', 'timecreated' => time() - $days * DAYSECS, 'timemodified' => time() - $days * DAYSECS,
        ], $content);
        // Moodle dates the entry of the folder with the present time.
        $folder = [
            'contextid' => $file->get_contextid(),
            'component' => $file->get_component(),
            'filearea' => $file->get_filearea(),
        ];
        $folder += ['itemid' => $file->get_itemid(), 'filename' => '.'];
        $DB->set_field('files', 'timecreated', time() - $days * DAYSECS, $folder);
        $DB->set_field('files', 'timemodified', time() - $days * DAYSECS, $folder);
        return $file;
    }

    /**
     * Stores the log of a task.
     *
     * @param string $output
     * @param array $record
     * @return int
     */
    protected function task_log(string $output, array $record = []): int {
        global $DB;
        return (int) $DB->insert_record('task_log', (object) ($record + [
            'type' => \core\task\database_logger::TYPE_SCHEDULED, 'component' => 'moodle',
            'classname' => \core\task\automated_backup_task::class, 'userid' => 0,
            'timestart' => time() - 60, 'timeend' => time() - 50,
            'dbreads' => 1, 'dbwrites' => 1, 'result' => 1, 'output' => $output, 'hostname' => 'web', 'pid' => 1,
        ]));
    }

    /**
     * Logs in a person with some of the capabilities of this plugin.
     *
     * @param string ...$capabilities Short names
     * @return \stdClass
     */
    protected function login_with(string ...$capabilities): \stdClass {
        $user = $this->getDataGenerator()->create_user();
        $roleid = $this->getDataGenerator()->create_role();
        foreach ($capabilities as $capability) {
            assign_capability('tool/siteguardian:' . $capability, CAP_ALLOW, $roleid, SYSCONTEXTID);
        }
        role_assign($roleid, $user->id, SYSCONTEXTID);
        $this->setUser($user);
        return $user;
    }

    /**
     * Runs all ad-hoc tasks and swallows their output.
     */
    protected function run_adhoc(): void {
        ob_start();
        $this->runAdhocTasks();
        ob_end_clean();
    }
}
