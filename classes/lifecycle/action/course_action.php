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

namespace tool_siteguardian\lifecycle\action;

use tool_siteguardian\lifecycle\candidate;
use tool_siteguardian\lifecycle\course_finder;
use tool_siteguardian\lifecycle\course_state;

/**
 * Common part of everything that is done to courses.
 *
 * @package    tool_siteguardian
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
abstract class course_action extends base {
    #[\Override]
    public function find(?array $ids = null): iterable {
        $finder = new course_finder();
        foreach ($this->courses($finder, $ids === null ? null : array_map('intval', $ids)) as $course) {
            $reason = $finder->protection($course);
            if ($reason !== null) {
                $this->skip($reason);
            } else if ($this->applies($course)) {
                yield new candidate(
                    (string) $course->id,
                    format_string($course->fullname, true, ['escape' => false]),
                    $this->describe($course),
                    0,
                    $course->id
                );
            }
        }
    }

    /**
     * Courses that match the conditions.
     *
     * @param course_finder $finder
     * @param int[]|null $ids
     * @return iterable|\stdClass[]
     */
    protected function courses(course_finder $finder, ?array $ids): iterable {
        return $finder->matching($this->policy, $ids);
    }

    /**
     * Whether something is left to do for a course.
     *
     * @param \stdClass $course
     * @return bool
     */
    abstract protected function applies(\stdClass $course): bool;

    /**
     * What a person should know about a course before the decision.
     *
     * @param \stdClass $course
     * @return string
     */
    protected function describe(\stdClass $course): string {
        return get_string('candidate_course', 'tool_siteguardian', (object) [
            'enrolled' => $course->enrolled,
            'lastaccess' => $course->lastaccess
                ? userdate($course->lastaccess, get_string('strftimedate', 'langconfig'))
                : get_string('never'),
        ]);
    }

    /**
     * Whether a deletion is already on its way.
     *
     * @param \stdClass $course
     * @return bool
     */
    protected static function on_its_way(\stdClass $course): bool {
        return in_array($course->stage, [course_state::EXPORTING, course_state::QUEUED], true);
    }
}
