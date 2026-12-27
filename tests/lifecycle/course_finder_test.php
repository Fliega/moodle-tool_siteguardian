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
 * Tests for the search for old courses.
 *
 * @package    tool_siteguardian
 * @category   test
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers \tool_siteguardian\lifecycle\course_finder
 * @covers \tool_siteguardian\lifecycle\course_state
 * @covers \tool_siteguardian\audit\lifecycle_scanner
 */
final class course_finder_test extends \tool_siteguardian\siteguardian_testcase {
    /**
     * Ids of the courses that fit to a policy.
     *
     * @param array $record
     * @return int[]
     */
    private function matching(array $record): array {
        return array_keys(iterator_to_array((new course_finder())->matching($this->policy('archive', $record))));
    }

    /**
     * The three ways to count the age.
     */
    public function test_bases(): void {
        global $DB;
        $old = $this->old_course();
        $open = $this->old_course(['enddate' => 0]);
        $running = $this->old_course(['enddate' => time() + YEARSECS]);
        $this->getDataGenerator()->create_course();
        $this->assertSame([$old->id], $this->matching(['basis' => 'enddate']));
        $this->assertSame([$old->id, $open->id], $this->matching(['basis' => 'timecreated']));
        $this->assertSame([$old->id, $open->id], $this->matching(['basis' => 'lastaccess']));
        // The visits of people who were unenrolled are gone, but the end date is not.
        $DB->set_field('course', 'enddate', time() - 10 * DAYSECS, ['id' => $old->id]);
        $this->assertSame([$open->id], $this->matching(['basis' => 'lastaccess']));
        $this->assertNotContains($running->id, $this->matching(['basis' => 'timecreated']));
    }

    /**
     * Categories include what is below them. A deleted category fits to nothing.
     */
    public function test_categories(): void {
        global $DB;
        $parent = $this->getDataGenerator()->create_category();
        $child = $this->getDataGenerator()->create_category(['parent' => $parent->id]);
        $inside = $this->old_course(['category' => $child->id]);
        $this->old_course();
        $this->assertSame([$inside->id], $this->matching(['categoryid' => $parent->id]));
        $policy = $this->policy('archive', ['categoryid' => $parent->id]);
        $DB->set_field(policy::TABLE, 'categoryid', 987654, ['id' => $policy->record->id]);
        $this->assertCount(0, iterator_to_array((new course_finder())->matching(policy::get($policy->record->id))));
    }

    /**
     * Number of participants.
     */
    public function test_enrolments(): void {
        $empty = $this->old_course();
        $full = $this->old_course();
        $this->getDataGenerator()->create_and_enrol($full);
        $this->assertSame([$empty->id], $this->matching(['maxenrolments' => 0]));
        $this->assertSame([$empty->id, $full->id], $this->matching(['maxenrolments' => 1]));
    }

    /**
     * What protects a course.
     */
    public function test_protection(): void {
        global $DB, $USER;
        $finder = new course_finder();
        $reason = fn($course) => (new course_finder())->protection($finder->by_id([$course->id])[$course->id]);
        $course = $this->old_course();
        $this->assertNull($reason($course));

        // Administrators look into every course, others use it.
        $access = ['courseid' => $course->id, 'timeaccess' => time()];
        $DB->insert_record('user_lastaccess', (object) ($access + ['userid' => $USER->id]));
        $this->assertNull($reason($course));
        $DB->insert_record('user_lastaccess', (object) ($access + ['userid' => $this->getDataGenerator()->create_user()->id]));
        $this->assertSame('recent', $reason($course));

        $exempt = $this->old_course();
        course_state::set_exempt($exempt->id, true);
        $this->assertSame('exempt', $reason($exempt));
        course_state::set_exempt($exempt->id, false);
        $this->assertNull($reason($exempt));

        $new = $this->getDataGenerator()->create_course();
        $new->id = (int) $new->id;
        $this->assertSame('new', $reason($new));

        $restored = $this->old_course();
        course_state::set($restored->id, ['timearchived' => time() - DAYSECS]);
        $this->assertSame('restored', $reason($restored));

        $parent = $this->old_course();
        $enabled = enrol_get_plugins(true);
        $enabled['meta'] = true;
        set_config('enrol_plugins_enabled', implode(',', array_keys($enabled)));
        enrol_get_plugin('meta')->add_instance($new, ['customint1' => $parent->id]);
        $this->assertSame('metaparent', $reason($parent));
    }

    /**
     * Empty courses and courses with the name of a test.
     */
    public function test_shells(): void {
        $empty = $this->old_course(['fullname' => 'Biology']);
        $copy = $this->old_course(['fullname' => 'Biology COPY 1']);
        $used = $this->old_course(['fullname' => 'Chemistry']);
        $this->getDataGenerator()->create_and_enrol($copy);
        $this->getDataGenerator()->create_and_enrol($used);
        $this->getDataGenerator()->create_course(['fullname' => 'New copy']);
        $finder = new course_finder();
        $this->assertSame([$empty->id, $copy->id], array_keys(iterator_to_array($finder->shells())));
        $this->assertSame([$copy->id], array_keys(iterator_to_array($finder->shells([$copy->id, $used->id]))));
        $this->assertSame([], iterator_to_array($finder->shells([])));
        $scan = \tool_siteguardian\audit\lifecycle_scanner::scan();
        $this->assertSame(2, $scan['shells']);
        $this->assertSame(3, $scan['inactive']);
    }

    /**
     * Courses that Moodle is already deleting are left alone.
     */
    public function test_courses_in_deletion(): void {
        global $DB;
        $course = $this->old_course();
        if (!isset($DB->get_columns('course')['deletioninprogress'])) {
            // Moodle 4.5 deletes courses at once, so nothing is left out.
            $this->assertCount(1, $this->matching([]));
            return;
        }
        $DB->set_field('course', 'deletioninprogress', 1, ['id' => $course->id]);
        $this->assertSame([], $this->matching([]));
    }
}
