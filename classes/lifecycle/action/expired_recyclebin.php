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

/**
 * Empties what stayed in the recycle bins after its time, for example because cron did not run, and files without an entry.
 *
 * @package    tool_siteguardian
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class expired_recyclebin extends base {
    /** @var array[] Table, setting for the time, file area and column with the name for both bins */
    private const BINS = [
        'course' => ['tool_recyclebin_course', 'coursebinexpiry', 'recyclebin_course', 'name', CONTEXT_COURSE, 'courseid'],
        'category' => [
            'tool_recyclebin_category', 'categorybinexpiry', 'recyclebin_coursecat', 'fullname', CONTEXT_COURSECAT, 'categoryid',
        ],
    ];

    #[\Override]
    public function find(?array $ids = null): iterable {
        if (!\core_component::get_component_directory('tool_recyclebin')) {
            return;
        }
        $wanted = $ids === null ? null : array_flip($ids);
        foreach (self::BINS as $bin => $definition) {
            foreach ($this->expired($bin, $definition) as $candidate) {
                if ($wanted === null || isset($wanted[$candidate->id])) {
                    yield $candidate;
                }
            }
            foreach ($this->dangling($definition) as $candidate) {
                if ($wanted === null || isset($wanted[$candidate->id])) {
                    yield $candidate;
                }
            }
        }
    }

    /**
     * Entries that are older than the time that the settings of the recycle bin give them.
     *
     * @param string $bin
     * @param array $definition
     * @return \Generator|candidate[]
     */
    private function expired(string $bin, array $definition): \Generator {
        global $DB;
        [$table, $setting, $filearea, $name, $level, $instance] = $definition;
        $lifetime = (int) get_config('tool_recyclebin', $setting);
        if ($lifetime <= 0) {
            return;
        }
        $recordset = $DB->get_recordset_sql(
            "SELECT b.id, b.$name AS itemname, b.timecreated, COALESCE(MAX(f.filesize), 0) AS bytes
               FROM {{$table}} b
          LEFT JOIN {context} ctx ON ctx.instanceid = b.$instance AND ctx.contextlevel = :level
          LEFT JOIN {files} f ON f.contextid = ctx.id AND f.component = 'tool_recyclebin'
                    AND f.filearea = :filearea AND f.itemid = b.id
              WHERE b.timecreated < :cutoff
           GROUP BY b.id, b.$name, b.timecreated
           ORDER BY b.id",
            // One day more than the task of the recycle bin has, so that both never work on the same entry.
            ['cutoff' => time() - $lifetime - DAYSECS, 'filearea' => $filearea, 'level' => $level]
        );
        foreach ($recordset as $record) {
            yield new candidate(
                $bin . ':' . $record->id,
                format_string((string) $record->itemname, true, ['escape' => false]),
                userdate($record->timecreated, get_string('strftimedatetimeshort', 'langconfig')),
                (int) $record->bytes,
                (int) $record->id
            );
        }
        $recordset->close();
    }

    /**
     * Files of the recycle bin without an entry. Nobody can restore them.
     *
     * @param array $definition
     * @return \Generator|candidate[]
     */
    private function dangling(array $definition): \Generator {
        global $DB;
        [$table, , $filearea] = $definition;
        $recordset = $DB->get_recordset_sql(
            "SELECT f.id, f.filename, f.filesize, f.timecreated
               FROM {files} f
          LEFT JOIN {{$table}} b ON b.id = f.itemid
              WHERE f.component = 'tool_recyclebin' AND f.filearea = :filearea AND f.filename <> '.' AND b.id IS NULL
                    AND f.timecreated < :cutoff
           ORDER BY f.id",
            ['filearea' => $filearea, 'cutoff' => time() - DAYSECS]
        );
        foreach ($recordset as $record) {
            yield new candidate(
                'file:' . $record->id,
                $record->filename,
                get_string('candidate_dangling', 'tool_siteguardian'),
                (int) $record->filesize,
                (int) $record->id
            );
        }
        $recordset->close();
    }

    #[\Override]
    public function execute(candidate $candidate, int $userid): int {
        global $DB;
        [$kind] = explode(':', $candidate->id);
        if ($kind === 'file') {
            $file = get_file_storage()->get_file_by_id($candidate->targetid);
            if (!$file || $file->get_component() !== 'tool_recyclebin') {
                return 0;
            }
            $contents = [$file->get_contenthash() => $file->get_filesize()];
            $file->delete();
            return self::freed($contents);
        }
        [$table, , $filearea] = self::BINS[$kind];
        $item = $DB->get_record($table, ['id' => $candidate->targetid]);
        if (!$item) {
            return 0;
        }
        $contents = $DB->get_records_menu(
            'files',
            ['component' => 'tool_recyclebin', 'filearea' => $filearea, 'itemid' => $item->id],
            '',
            'DISTINCT contenthash, filesize'
        );
        $bin = $kind === 'course'
            ? new \tool_recyclebin\course_bin((int) $item->courseid)
            : new \tool_recyclebin\category_bin((int) $item->categoryid);
        $bin->delete_item($item);
        return self::freed($contents);
    }
}
