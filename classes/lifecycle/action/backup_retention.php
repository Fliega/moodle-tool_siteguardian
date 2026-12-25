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

/**
 * Removes old backups from the backup areas of courses. The newest ones stay, as many as the policy says.
 *
 * Backups in the private areas of people are not touched.
 *
 * @package    tool_siteguardian
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class backup_retention extends base {
    #[\Override]
    public function find(?array $ids = null): iterable {
        global $DB;
        $rule = $this->policy->record;
        [$categorysql, $params] = course_finder::category_sql($rule->categoryid);
        $inactive = '';
        if ($rule->inactivedays > 0) {
            $cutoff = time() - $rule->inactivedays * DAYSECS;
            $inactive = 'AND COALESCE(la.lastaccess, 0) < :cutoff AND c.timecreated < :cutoff2';
            $params += ['cutoff' => $cutoff, 'cutoff2' => $cutoff];
        }
        $recordset = $DB->get_recordset_sql(
            "SELECT f.id, f.contextid, f.filename, f.filesize, f.timecreated, c.fullname
               FROM {files} f
               JOIN {context} ctx ON ctx.id = f.contextid AND ctx.contextlevel = :courselevel
               JOIN {course} c ON c.id = ctx.instanceid
               JOIN {course_categories} cc ON cc.id = c.category
          LEFT JOIN (SELECT courseid, MAX(timeaccess) AS lastaccess
                       FROM {user_lastaccess}
                   GROUP BY courseid) la ON la.courseid = c.id
              WHERE f.component = 'backup' AND f.filearea IN ('course', 'automated') AND f.filename <> '.' $inactive $categorysql
           ORDER BY f.contextid, f.timecreated DESC, f.id DESC",
            $params + ['courselevel' => CONTEXT_COURSE]
        );
        $wanted = $ids === null ? null : array_flip($ids);
        $oldest = $rule->maxagedays > 0 ? time() - $rule->maxagedays * DAYSECS : PHP_INT_MAX;
        $context = 0;
        $position = 0;
        foreach ($recordset as $record) {
            $position = (int) $record->contextid === $context ? $position + 1 : 1;
            $context = (int) $record->contextid;
            // The position is counted over all backups, so the newest ones stay also when only some are looked for.
            $old = $position > $rule->keepbackups && $record->timecreated < $oldest;
            if ($old && ($wanted === null || isset($wanted[$record->id]))) {
                yield new candidate(
                    (string) $record->id,
                    $record->filename,
                    format_string($record->fullname, true, ['escape' => false]) . ', '
                        . userdate($record->timecreated, get_string('strftimedatetimeshort', 'langconfig')),
                    (int) $record->filesize,
                    (int) $record->id
                );
            }
        }
        $recordset->close();
    }

    #[\Override]
    public function execute(candidate $candidate, int $userid): int {
        $file = get_file_storage()->get_file_by_id($candidate->targetid);
        if (!$file || $file->get_component() !== 'backup') {
            return 0;
        }
        $contents = [$file->get_contenthash() => $file->get_filesize()];
        $file->delete();
        return self::freed($contents);
    }
}
