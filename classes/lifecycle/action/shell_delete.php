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
use tool_siteguardian\lifecycle\deletion;

/**
 * Deletes chosen copies, test courses and courses without participants.
 *
 * A course with learners is never deleted this way, whatever its name says. If somebody is enrolled, for example a teacher,
 * the notice comes first.
 *
 * @package    tool_siteguardian
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class shell_delete extends course_action {
    #[\Override]
    public function needs_choice(): bool {
        return true;
    }

    #[\Override]
    protected function courses(course_finder $finder, ?array $ids): iterable {
        return $finder->shells($ids);
    }

    #[\Override]
    protected function applies(\stdClass $course): bool {
        if ($course->learners) {
            $this->skip('learners');
            return false;
        }
        return !self::on_its_way($course) && $course->stage !== course_state::NOTIFIED;
    }

    #[\Override]
    protected function describe(\stdClass $course): string {
        $step = $course->enrolled ? 'candidate_noticefirst' : 'candidate_delete';
        return parent::describe($course) . ' ' . get_string($step, 'tool_siteguardian', deletion::GRACE);
    }

    #[\Override]
    public function execute(candidate $candidate, int $userid): int {
        $course = (new course_finder())->by_id([$candidate->targetid])[$candidate->targetid] ?? null;
        if (!$course || $course->learners) {
            return 0;
        }
        if ($course->enrolled) {
            deletion::announce($course->id, 0, $userid);
        } else {
            deletion::queue($course->id, 0, $userid);
        }
        return 0;
    }
}
