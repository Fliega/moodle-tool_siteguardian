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
 * Tests for the forecast of busy exam times.
 *
 * @package    tool_siteguardian
 * @category   test
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers \tool_siteguardian\audit\exam_forecast
 */
final class exam_forecast_test extends \tool_siteguardian\siteguardian_testcase {
    /** @var int Start of the forecast */
    private int $now;

    #[\Override]
    protected function setUp(): void {
        parent::setUp();
        $this->now = intdiv(time(), 900) * 900;
    }

    /**
     * Creates a course with learners.
     *
     * @param int $learners
     * @param array $record
     * @return \stdClass
     */
    private function course(int $learners, array $record = []): \stdClass {
        $course = $this->getDataGenerator()->create_course($record);
        for ($i = 0; $i < $learners; $i++) {
            $this->getDataGenerator()->create_and_enrol($course, 'student');
        }
        $this->getDataGenerator()->create_and_enrol($course, 'editingteacher');
        return $course;
    }

    /**
     * Creates a quiz.
     *
     * @param \stdClass $course
     * @param int $open Minutes from now
     * @param int $close Minutes from now, 0 for no end
     * @param int $limit Minutes
     * @param array $record
     * @return \stdClass
     */
    private function quiz(\stdClass $course, int $open, int $close, int $limit = 0, array $record = []): \stdClass {
        return $this->getDataGenerator()->create_module('quiz', $record + [
            'course' => $course->id, 'timeopen' => $this->now + $open * 60, 'timeclose' => $close ? $this->now + $close * 60 : 0,
            'timelimit' => $limit * 60,
        ]);
    }

    /**
     * A group can have only a later end, only another beginning, or no end at all.
     */
    public function test_group_with_one_other_time(): void {
        $course = $this->course(5);
        $group = $this->getDataGenerator()->create_group(['courseid' => $course->id]);
        $learners = get_enrolled_users(\core\context\course::instance($course->id), 'mod/quiz:attempt');
        $members = array_slice(array_keys($learners), 0, 3);
        array_map(fn($userid) => groups_add_member($group->id, $userid), $members);
        $override = fn($quiz, $times) => $this->getDataGenerator()->get_plugin_generator('mod_quiz')
            ->create_override($times + ['quiz' => $quiz->id, 'groupid' => $group->id]);
        $peak = fn() => exam_forecast::calculate($this->now)['peak']['count'];
        // Over for all others, and the group has two hours more.
        $quiz = $this->quiz($course, -180, -60);
        $this->assertSame(0, $peak());
        $override($quiz, ['timeclose' => $this->now + HOURSECS]);
        $this->assertSame(3, $peak());
        set_coursemodule_visible($quiz->cmid, 0);
        // The course begins after the days that are looked at, the group before.
        $quiz = $this->quiz($course, 73 * 60, 75 * 60, 60);
        $this->assertSame(0, $peak());
        $override($quiz, ['timeopen' => $this->now + 71 * HOURSECS]);
        $this->assertSame(3, $peak());
        set_coursemodule_visible($quiz->cmid, 0);
        // No end for the group, but a time limit.
        $quiz = $this->quiz($course, -300, -200, 60);
        $override($quiz, ['timeopen' => $this->now, 'timeclose' => 0]);
        $this->assertSame(3, $peak());
    }

    /**
     * Two exams that overlap are added up, and only learners who can take part count.
     */
    public function test_exams_overlap(): void {
        global $DB;
        $first = $this->course(4);
        $second = $this->course(3);
        $this->quiz($first, 60, 180);
        $this->quiz($second, 120, 240);
        $this->quiz($first, 60, 180, 0, ['visible' => 0]);
        $this->quiz($this->course(5, ['visible' => 0]), 60, 180);
        $this->getDataGenerator()->create_and_enrol($first, 'student', null, 'manual', 0, 0, ENROL_USER_SUSPENDED);
        $forecast = exam_forecast::calculate($this->now, 72, 5);
        $this->assertCount(288, $forecast['buckets']);
        $this->assertSame([0, 4, 4, 7, 7, 3, 3, 0], array_map(
            fn($step) => $forecast['buckets'][$step],
            [3, 4, 7, 8, 11, 12, 15, 16]
        ));
        $this->assertSame(7, $forecast['peak']['count']);
        $this->assertSame([(int) $first->id => 4, (int) $second->id => 3], $forecast['peak']['courses']);
        $this->assertCount(1, $forecast['windows']);
        $this->assertSame($this->now + 120 * 60, $forecast['windows'][0]['from']);
        $this->assertSame($this->now + 180 * 60, $forecast['windows'][0]['to']);
        $findings = exam_forecast::assess($forecast, $this->now);
        $this->assertStringContainsString('7', $findings[0]->message());
        $this->assertSame([], exam_forecast::assess($forecast, $this->now - 2 * DAYSECS));
    }

    /**
     * A time limit shortens an exam, a long quiz is spread, and a quiz without times is left out.
     */
    public function test_kinds_of_quizzes(): void {
        $course = $this->course(10);
        $this->quiz($course, 60, 180, 30);
        $forecast = exam_forecast::calculate($this->now);
        $this->assertSame([10, 10, 0], array_slice($forecast['buckets'], 4, 3));

        // Open for 100 hours with 10 hours for each: at any time one learner of ten.
        $other = $this->course(10);
        $this->quiz($other, 0, 6000, 600);
        $this->assertSame(1, exam_forecast::calculate($this->now)['buckets'][100]);

        $third = $this->course(10);
        $this->quiz($third, 600, 0);
        $this->assertSame(1, exam_forecast::calculate($this->now)['buckets'][40]);
        $this->quiz($third, 600, 0, 60);
        $this->assertSame(11, exam_forecast::calculate($this->now)['buckets'][40]);
    }

    /**
     * A group with its own times is counted at those times only.
     */
    public function test_groups(): void {
        global $DB;
        $course = $this->course(6);
        $quiz = $this->quiz($course, 60, 120);
        $group = $this->getDataGenerator()->create_group(['courseid' => $course->id]);
        $learners = get_enrolled_users(\core\context\course::instance($course->id), 'mod/quiz:attempt');
        foreach (array_slice(array_keys($learners), 0, 2) as $userid) {
            $this->getDataGenerator()->create_group_member(['groupid' => $group->id, 'userid' => $userid]);
        }
        $DB->insert_record('quiz_overrides', (object) [
            'quiz' => $quiz->id, 'groupid' => $group->id, 'timeopen' => $this->now + 300 * 60, 'timeclose' => $this->now + 360 * 60,
        ]);
        $buckets = exam_forecast::calculate($this->now)['buckets'];
        $this->assertSame([4, 2], [$buckets[4], $buckets[20]]);
    }

    /**
     * An empty site has an empty forecast.
     */
    public function test_nothing(): void {
        $forecast = exam_forecast::calculate($this->now, 24);
        $this->assertCount(96, $forecast['buckets']);
        $this->assertSame(0, $forecast['peak']['count']);
        $this->assertSame([], $forecast['windows']);
    }
}
