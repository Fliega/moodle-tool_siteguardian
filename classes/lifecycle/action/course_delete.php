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
use tool_siteguardian\lifecycle\course_state;
use tool_siteguardian\lifecycle\deletion;

/**
 * Third stage: deletes old courses in the background.
 *
 * No course is deleted without a notice. A course whose teachers were not told yet gets the backup and the notice first,
 * and is deleted by a later run when their time is over.
 *
 * @package    tool_siteguardian
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class course_delete extends course_action {
    #[\Override]
    protected function applies(\stdClass $course): bool {
        return !self::on_its_way($course) && ($course->stage !== course_state::NOTIFIED || $course->timedue <= time());
    }

    #[\Override]
    protected function describe(\stdClass $course): string {
        $step = $course->stage === course_state::NOTIFIED ? 'candidate_delete' : 'candidate_noticefirst';
        return parent::describe($course) . ' ' . get_string($step, 'tool_siteguardian', $this->policy->record->gracedays);
    }

    #[\Override]
    public function execute(candidate $candidate, int $userid): int {
        if (course_state::get($candidate->targetid)->stage === course_state::NOTIFIED) {
            deletion::queue($candidate->targetid, $this->policy->record->id, 0);
        } else {
            deletion::announce($candidate->targetid, $this->policy->record->id, 0);
        }
        return 0;
    }
}
