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

/**
 * Hides a course and tags it, and undoes that.
 *
 * @package    tool_siteguardian
 * @copyright  2026 Fliega {@link http://fliega.com}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class course_archiver {
    /**
     * Name of the tag, in the language of the site so that it is the same for all courses.
     *
     * @return string
     */
    private static function tag(): string {
        global $CFG;
        return get_string_manager()->get_string('tag_archived', 'tool_siteguardian', null, $CFG->lang);
    }

    /**
     * Archives a course.
     *
     * @param int $courseid
     * @param int $policyid 0 when a person chose the course
     */
    public static function archive(int $courseid, int $policyid): void {
        global $CFG;
        require_once($CFG->dirroot . '/course/lib.php');
        course_change_visibility($courseid, false);
        if (\core_tag_tag::is_enabled('core', 'course')) {
            \core_tag_tag::add_item_tag('core', 'course', $courseid, \core\context\course::instance($courseid), self::tag());
        }
        $changes = ['timearchived' => time()];
        if (course_state::get($courseid)->stage === course_state::NONE) {
            $changes += ['stage' => course_state::ARCHIVED, 'policyid' => $policyid];
        }
        course_state::set($courseid, $changes);
        \tool_siteguardian\event\lifecycle_actioned::fire($courseid, 'archived', $policyid);
    }

    /**
     * Shows an archived course again. The policies leave it alone from then on, until somebody takes it back.
     *
     * @param int $courseid
     */
    public static function restore(int $courseid): void {
        global $CFG;
        require_once($CFG->dirroot . '/course/lib.php');
        $isarchived = (bool) course_state::get($courseid)->timearchived;
        $isvisible = (bool) get_course($courseid)->visible;
        if (!$isarchived && $isvisible) {
            // Somebody else was faster.
            return;
        }
        // Other hidden courses, such as an exam that is not published yet, are none of the business of this plugin.
        if (!$isarchived || $isvisible) {
            throw new \invalid_parameter_exception('This course was not archived here');
        }
        course_change_visibility($courseid, true);
        if (\core_tag_tag::is_enabled('core', 'course')) {
            \core_tag_tag::remove_item_tag('core', 'course', $courseid, self::tag());
        }
        course_state::set_exempt($courseid, true);
        course_state::set($courseid, ['stage' => course_state::NONE, 'timearchived' => 0]);
        \tool_siteguardian\event\lifecycle_actioned::fire($courseid, 'restored', 0);
    }
}
