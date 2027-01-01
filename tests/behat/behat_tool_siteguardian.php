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

// NOTE: no MOODLE_INTERNAL test here, this file may be required by behat before including /config.php.

require_once(__DIR__ . '/../../../../../lib/behat/behat_base.php');

/**
 * Pages of the dashboard and old data for Behat.
 *
 * @package    tool_siteguardian
 * @category   test
 * @copyright  2026 Fliega {@link http://fliega.com}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class behat_tool_siteguardian extends behat_base {
    /**
     * Turns the name of a tab into an address.
     *
     * @param string $page
     * @return \moodle_url
     */
    protected function resolve_page_url(string $page): \moodle_url {
        $tabs = [
            'overview' => 'overview', 'files' => 'storage', 'courses' => 'lifecycle', 'upgrade' => 'upgrade',
            'tasks' => 'triage', 'rights' => 'security',
            'log' => 'log', 'exams' => 'exams', 'monitoring' => 'monitoring',
        ];
        $tab = $tabs[strtolower($page)] ?? throw new \Exception("Unknown page: {$page}");
        return new \moodle_url('/admin/tool/siteguardian/index.php', ['tab' => $tab]);
    }

    /**
     * Creates draft files that nobody has touched for a month.
     *
     * @Given :count old draft files exist
     * @param int $count
     */
    public function old_draft_files_exist(int $count): void {
        global $DB;
        for ($i = 1; $i <= $count; $i++) {
            get_file_storage()->create_file_from_string([
                'contextid' => \core\context\user::instance(get_admin()->id)->id, 'component' => 'user', 'filearea' => 'draft',
                'itemid' => $i, 'filepath' => '/', 'filename' => "draft$i.txt",
            ], "Draft $i");
        }
        $old = time() - 30 * DAYSECS;
        $DB->execute("UPDATE {files} SET timecreated = ?, timemodified = ? WHERE filearea = 'draft'", [$old, $old]);
    }

    /**
     * Makes a course look as if it was created long ago.
     *
     * @Given the course :shortname was created :days days ago
     * @param string $shortname
     * @param int $days
     */
    public function the_course_was_created_days_ago(string $shortname, int $days): void {
        global $DB;
        $DB->set_field('course', 'timecreated', time() - $days * DAYSECS, ['shortname' => $shortname]);
    }

    /**
     * Makes an account look as if it was not used for a long time.
     *
     * @Given the user :username has not logged in for :days days
     * @param string $username
     * @param int $days
     */
    public function the_user_has_not_logged_in_for_days(string $username, int $days): void {
        global $DB;
        $time = time() - $days * DAYSECS;
        $id = $DB->get_field('user', 'id', ['username' => $username], MUST_EXIST);
        $DB->update_record('user', (object) ['id' => $id, 'timecreated' => $time, 'lastaccess' => $time, 'currentlogin' => $time]);
    }

    /**
     * Stores the log of a task that has failed.
     *
     * @Given the task :classname has failed with :message
     * @param string $classname
     * @param string $message
     */
    public function the_task_has_failed_with(string $classname, string $message): void {
        global $DB;
        $DB->insert_record('task_log', (object) [
            'type' => \core\task\database_logger::TYPE_SCHEDULED, 'component' => 'moodle', 'classname' => $classname, 'userid' => 0,
            'timestart' => time() - 60, 'timeend' => time() - 50, 'dbreads' => 1, 'dbwrites' => 1, 'result' => 1,
            'output' => "Scheduled task failed: Task ($classname),$message", 'hostname' => 'web', 'pid' => 1,
        ]);
        $DB->set_field('task_scheduled', 'faildelay', 3600, ['classname' => '\\' . $classname]);
    }

    /**
     * Ends the login of a person, as after a long break.
     *
     * @When the login of :username ends for Site Guardian
     * @param string $username
     */
    public function the_login_ends(string $username): void {
        \core\session\manager::destroy_user_sessions($this->get_user_id_by_identifier($username));
    }
    /**
     * Takes the clipboard away, as browsers do on pages without https.
     *
     * Browsers allow it on "localhost", so that a test site can behave differently from a real one.
     *
     * @Given the browser forbids copying for Site Guardian
     */
    public function the_browser_forbids_copying(): void {
        $this->execute_script("Object.defineProperty(navigator, 'clipboard', {value: undefined, configurable: true});");
    }
}
