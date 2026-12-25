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

use tool_siteguardian\config;
use tool_siteguardian\lifecycle\candidate;

/**
 * Removes old draft areas: files that somebody uploaded into a form that was never saved.
 *
 * @package    tool_siteguardian
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class orphaned_drafts extends base {
    #[\Override]
    public function find(?array $ids = null): iterable {
        global $DB;
        $params = ['cutoff' => config::cutoff('draftdays')];
        $having = '';
        if ($ids !== null) {
            [$in, $idparams] = $DB->get_in_or_equal(array_map('intval', $ids), SQL_PARAMS_NAMED, 'id', true, 0);
            $having = " AND MIN(id) $in";
            $params += $idparams;
        }
        // An area is judged as a whole: one new file means that somebody is still working on it.
        $recordset = $DB->get_recordset_sql(
            "SELECT contextid, itemid, MIN(id) AS firstid, SUM(filesize) AS bytes, MAX(timemodified) AS lastchange,
                    SUM(CASE WHEN filename = '.' THEN 0 ELSE 1 END) AS files
               FROM {files}
              WHERE component = 'user' AND filearea = 'draft'
           GROUP BY contextid, itemid
             HAVING MAX(timemodified) < :cutoff AND MAX(timecreated) < :cutoff2 $having
           ORDER BY MIN(id)",
            $params + ['cutoff2' => $params['cutoff']]
        );
        foreach ($recordset as $record) {
            yield new candidate(
                (string) $record->firstid,
                get_string('candidate_draft', 'tool_siteguardian', (object) ['id' => $record->itemid, 'files' => $record->files]),
                userdate($record->lastchange, get_string('strftimedatetimeshort', 'langconfig')),
                (int) $record->bytes,
                (int) $record->firstid
            );
        }
        $recordset->close();
    }

    #[\Override]
    public function execute(candidate $candidate, int $userid): int {
        global $DB;
        $conditions = ['id' => $candidate->targetid, 'component' => 'user', 'filearea' => 'draft'];
        $area = $DB->get_record('files', $conditions, 'contextid, itemid');
        if (!$area) {
            return 0;
        }
        $conditions = ['contextid' => $area->contextid, 'component' => 'user', 'filearea' => 'draft', 'itemid' => $area->itemid];
        $contents = $DB->get_records_menu('files', $conditions, '', 'DISTINCT contenthash, filesize');
        get_file_storage()->delete_area_files($area->contextid, 'user', 'draft', $area->itemid);
        return self::freed($contents);
    }
}
