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

/**
 * Fills a test site with the causes that Site Guardian has to find, for the real test in docs/TEST_PLAN.md.
 *
 * Only for test sites: it runs with developer debugging alone. Example:
 * php admin/tool/siteguardian/tests/fixtures/real_site.php --learners=300 --logs=1000000 --password=...
 * The same script with --remove takes everything away again.
 *
 * @package    tool_siteguardian
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

define('CLI_SCRIPT', true);

require(__DIR__ . '/../../../../../config.php');
require_once($CFG->libdir . '/clilib.php');
require_once($CFG->libdir . '/testing/generator/lib.php');
require_once($CFG->dirroot . '/course/lib.php');
require_once($CFG->dirroot . '/group/lib.php');

[$options, $unknown] = cli_get_params(
    ['learners' => 300, 'logs' => 100000, 'failures' => 3000, 'password' => '', 'remove' => false, 'help' => false],
    ['h' => 'help']
);
if ($unknown || $options['help'] || !$options['remove'] && $options['password'] === '') {
    cli_writeln('Options: --password=TEXT [--learners=300] [--logs=100000] [--failures=3000], or --remove');
    exit($options['help'] ? 0 : 1);
}
if (empty($CFG->debugdeveloper)) {
    cli_error('This script is only for test sites with developer debugging.');
}
\core\session\manager::set_user(get_admin());

if ($options['remove']) {
    foreach ($DB->get_records_select('course', $DB->sql_like('shortname', '?'), ['sgreal%']) as $course) {
        delete_course($course, false);
    }
    foreach ($DB->get_records_select('user', $DB->sql_like('username', '?'), ['sgreal%']) as $user) {
        delete_user($user);
    }
    $DB->delete_records('logstore_standard_log', ['component' => 'tool_siteguardian', 'target' => 'sgreal']);
    $DB->delete_records('task_log', ['hostname' => 'sgreal']);
    get_file_storage()->delete_area_files(\core\context\user::instance(get_admin()->id)->id, 'user', 'draft', 990001);
    cli_writeln('Removed.');
    exit(0);
}

$generator = new testing_data_generator();
$teacher = $generator->create_user(['username' => 'sgrealteacher', 'firstname' => 'Erika', 'lastname' => 'Old',
    'email' => 'sgrealteacher@example.com', 'password' => $options['password']]);

// An exam in two hours, and one that is over for all but a group.
$exam = $generator->create_course(['shortname' => 'sgrealexam', 'fullname' => 'Exam A & B: p<0.05']);
$group = $generator->create_group(['courseid' => $exam->id, 'name' => 'More time']);
$generator->enrol_user($teacher->id, $exam->id, 'editingteacher');
$password = hash_internal_user_password($options['password']);
for ($i = 1; $i <= $options['learners']; $i++) {
    $user = $generator->create_user(['username' => "sgreal$i", 'firstname' => "Learner $i",
        'email' => "sgreal$i@example.com"]);
    $DB->update_record('user', ['id' => $user->id, 'password' => $password] + ($i === 1 ? ['firstname' => '<b>Ann</b>'] : []));
    $generator->enrol_user($user->id, $exam->id, 'student');
    if ($i <= 10) {
        groups_add_member($group->id, $user->id);
    }
}
$now = time();
$generator->create_module('quiz', ['course' => $exam->id, 'name' => 'Main exam', 'timeopen' => $now + 2 * HOURSECS,
    'timeclose' => $now + 4 * HOURSECS]);
$quiz = $generator->create_module('quiz', ['course' => $exam->id, 'name' => 'Morning exam', 'timeopen' => $now - 5 * HOURSECS,
    'timeclose' => $now - 3 * HOURSECS]);
$DB->insert_record('quiz_overrides', (object) ['quiz' => $quiz->id, 'groupid' => $group->id, 'timeclose' => $now + HOURSECS]);

// Six courses that ended 900 days ago.
$old = $now - 900 * DAYSECS;
for ($i = 1; $i <= 6; $i++) {
    $course = $generator->create_course(['shortname' => "sgrealold$i", 'fullname' => "Chemistry $i: \"old\" & unused",
        'startdate' => $old - 90 * DAYSECS, 'enddate' => $old]);
    $DB->set_field('course', 'timecreated', $old - 100 * DAYSECS, ['id' => $course->id]);
    $generator->enrol_user($teacher->id, $course->id, 'editingteacher');
    $generator->create_module('page', ['course' => $course->id, 'name' => 'Reading']);
}

// Two megabytes of old drafts.
get_file_storage()->create_file_from_string([
    'contextid' => \core\context\user::instance(get_admin()->id)->id, 'component' => 'user', 'filearea' => 'draft',
    'itemid' => 990001, 'filepath' => '/', 'filename' => 'draft.bin',
], str_repeat(random_string(1000), 2000));
$area = ['component' => 'user', 'filearea' => 'draft', 'itemid' => 990001];
$DB->set_field('files', 'timecreated', $now - 30 * DAYSECS, $area);
$DB->set_field('files', 'timemodified', $now - 30 * DAYSECS, $area);

// Entries of the log, and tasks that failed with fifty different messages.
$rows = [];
for ($i = 0; $i < $options['logs']; $i++) {
    $rows[] = ['eventname' => '\core\event\course_viewed', 'component' => 'tool_siteguardian', 'action' => 'viewed',
        'target' => 'sgreal', 'crud' => 'r', 'edulevel' => 2, 'contextid' => 1, 'contextlevel' => CONTEXT_SYSTEM,
        'contextinstanceid' => 0, 'userid' => $teacher->id, 'courseid' => $exam->id, 'timecreated' => $old + $i * 60,
        'anonymous' => 0, 'other' => 'N', 'origin' => 'web'];
    if (count($rows) === 5000) {
        $DB->insert_records('logstore_standard_log', $rows);
        $rows = [];
    }
}
$DB->insert_records('logstore_standard_log', $rows);
$rows = [];
for ($i = 0; $i < $options['failures']; $i++) {
    $rows[] = ['type' => 1, 'component' => 'mod_forum', 'classname' => 'mod_forum\task\send_user_notifications', 'userid' => 0,
        'timestart' => $now - $i * 5, 'timeend' => $now - $i * 5 + 1, 'dbreads' => 1, 'dbwrites' => 1, 'result' => 1,
        'output' => str_repeat("line\n", 500) . 'Exception - error ' . ($i % 50) . " for sgreal$i@example.com",
        'hostname' => 'sgreal', 'pid' => 1];
}
$DB->insert_records('task_log', $rows);
cli_writeln("{$options['learners']} learners, 7 courses, {$options['logs']} log entries, {$options['failures']} failed tasks.");
