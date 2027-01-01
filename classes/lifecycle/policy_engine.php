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

use tool_siteguardian\config;

/**
 * Runs all policies that are switched on.
 *
 * @package    tool_siteguardian
 * @copyright  2026 Fliega {@link http://fliega.com}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class policy_engine {
    /** @var string[] Order of the stages, so that a course takes one step in each run */
    private const ORDER = ['delete', 'notice', 'archive'];

    /**
     * Runs the policies.
     */
    public static function run(): void {
        $steps = new steps();
        foreach (policy::enabled(policy::BACKUP) as $policy) {
            $steps->try("Policy {$policy->record->id}", fn() => self::apply($policy, config::number('batchsize')));
        }
        $steps->try('Notices', fn() => deletion::withdraw());
        // One limit for all policies together, so that a mistake cannot move hundreds of courses in one night.
        $left = config::number('coursesperrun');
        $policies = policy::enabled(policy::COURSE);
        foreach (self::ORDER as $stage) {
            foreach ($policies as $policy) {
                if ($left > 0 && $policy->record->actionstage === $stage) {
                    $left -= (int) $steps->try("Policy {$policy->record->id}", fn() => self::apply($policy, $left));
                }
            }
        }
        $steps->try('Chosen courses', fn() => self::finish_manual());
        $steps->try('Courses without a result', fn() => self::give_up());
        $steps->try('Old backups', function () {
            $removed = archive_exporter::prune();
            if ($removed) {
                mtrace("$removed old course archives removed.");
            }
        });
        $steps->try('Old previews', fn() => preview_store::prune());
        $steps->finish();
    }

    /**
     * Runs one policy.
     *
     * @param policy $policy
     * @param int $limit
     * @return int Number of changes
     */
    private static function apply(policy $policy, int $limit): int {
        $result = cleanup_executor::run($policy->action(), $policy, $limit);
        mtrace("Policy {$policy->record->id} ({$policy->record->actionstage}): {$result->done} done, {$result->failed} failed, "
            . display_size($result->bytes) . ' freed.');
        foreach ($result->errors as $error) {
            mtrace("  $error");
        }
        return $result->done + $result->failed;
    }

    /**
     * Continues with courses that a person chose, when the time of their teachers is over.
     */
    private static function finish_manual(): void {
        global $DB;
        $states = $DB->get_records_select(
            course_state::TABLE,
            'stage = :stage AND policyid = 0 AND timedue > 0 AND timedue <= :now',
            ['stage' => course_state::NOTIFIED, 'now' => time()],
            'timedue, id',
            '*',
            0,
            config::number('coursesperrun')
        );
        foreach ($states as $state) {
            deletion::queue((int) $state->courseid, 0, (int) $state->actionuserid);
        }
    }

    /**
     * Forgets backups and deletions that did not end within a week, so that the course can be handled again.
     */
    private static function give_up(): void {
        global $DB;
        [$in, $params] = $DB->get_in_or_equal([course_state::EXPORTING, course_state::QUEUED]);
        $courseids = $DB->get_fieldset_select(
            course_state::TABLE,
            'courseid',
            "stage $in AND timemodified < ?",
            [...$params, time() - WEEKSECS]
        );
        foreach ($courseids as $courseid) {
            mtrace("Course $courseid: no result for a week, starting again.");
            course_state::cancel((int) $courseid);
        }
    }
}
