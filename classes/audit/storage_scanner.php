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

use tool_siteguardian\config;
use tool_siteguardian\lifecycle\action_factory;
use tool_siteguardian\lifecycle\policy;

/**
 * Measures the file storage. Moodle stores the same content only once, so the space on the disk is less than the sum of all files.
 *
 * @package    tool_siteguardian
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class storage_scanner {
    /** @var string[] Components in which people upload large files directly */
    private const UPLOADS = ['mod_resource', 'mod_folder', 'mod_assign', 'assignsubmission_file'];

    /** @var int Rows of each breakdown */
    private const ROWS = 12;

    /** @var int Missing contents that are remembered */
    private const MISSING = 1000;

    /**
     * Measures everything.
     *
     * @return array
     */
    public static function scan(): array {
        global $CFG;
        $totals = self::totals();
        $drafts = self::candidates('orphaned_drafts');
        $bin = self::candidates('expired_recyclebin');
        $backups = self::backups();
        $total = @disk_total_space($CFG->dataroot);
        $free = @disk_free_space($CFG->dataroot);
        return $totals + [
            'areas' => self::breakdown("component, filearea"),
            'areabytes' => ['filedir' => $totals['physical'], 'backups' => $backups['bytes']] + self::special(),
            'types' => self::breakdown("mimetype"),
            'drafts' => $drafts,
            'recyclebin' => $bin,
            'backups' => $backups,
            'large' => self::large_totals(),
            'missing' => self::missing(),
            'reclaimable' => $drafts['bytes'] + $bin['bytes'] + $backups['reclaimable'],
            'disktotal' => $total === false ? 0 : (int) $total,
            'diskfree' => $free === false ? 0 : (int) $free,
        ];
    }

    /**
     * Sum of all files as people see them, and what they need on the disk.
     *
     * @return int[]
     */
    private static function totals(): array {
        global $DB;
        $logical = $DB->get_record_sql(
            'SELECT COUNT(1) AS files, COALESCE(SUM(filesize), 0) AS bytes
               FROM {files}
              WHERE filesize > 0 AND referencefileid IS NULL'
        );
        $physical = $DB->get_record_sql(
            'SELECT COUNT(1) AS blobs, COALESCE(SUM(blobsize), 0) AS bytes
               FROM (SELECT contenthash, MAX(filesize) AS blobsize
                       FROM {files}
                      WHERE filesize > 0 AND referencefileid IS NULL
                   GROUP BY contenthash) unique_contents'
        );
        return [
            'files' => (int) $logical->files,
            'logical' => (int) $logical->bytes,
            'blobs' => (int) $physical->blobs,
            'physical' => (int) $physical->bytes,
        ];
    }

    /**
     * Largest groups of files. The sizes on the disk of two groups may contain the same content.
     *
     * @param string $fields Column names, from this class only
     * @return array[]
     */
    private static function breakdown(string $fields): array {
        global $DB;
        $recordset = $DB->get_recordset_sql(
            "SELECT $fields, SUM(files) AS files, SUM(logical) AS logicalbytes, SUM(blobsize) AS diskbytes
               FROM (SELECT $fields, contenthash, COUNT(1) AS files, SUM(filesize) AS logical, MAX(filesize) AS blobsize
                       FROM {files}
                      WHERE filesize > 0 AND referencefileid IS NULL
                   GROUP BY $fields, contenthash) contents
           GROUP BY $fields
           ORDER BY SUM(blobsize) DESC, $fields",
            [],
            0,
            self::ROWS
        );
        $rows = [];
        foreach ($recordset as $record) {
            $rows[] = [
                'name' => isset($record->component)
                    ? $record->component . ' / ' . $record->filearea
                    : (string) ($record->mimetype ?? '-'),
                'files' => (int) $record->files,
                'logical' => (int) $record->logicalbytes,
                'disk' => (int) $record->diskbytes,
            ];
        }
        $recordset->close();
        return $rows;
    }

    /**
     * Size of all drafts and of the recycle bins, also of what is too young for a cleanup.
     *
     * @return int[]
     */
    private static function special(): array {
        global $DB;
        $size = fn($where) => (int) $DB->get_field_sql("SELECT COALESCE(SUM(filesize), 0) FROM {files} WHERE $where");
        return [
            'draft' => $size("component = 'user' AND filearea = 'draft'"),
            'recyclebin' => $size("component = 'tool_recyclebin'"),
        ];
    }

    /**
     * Number and size of what a cleanup would remove.
     *
     * @param string $action
     * @param policy|null $policy
     * @return int[] With "items" and "bytes"
     */
    private static function candidates(string $action, ?policy $policy = null): array {
        $items = 0;
        $bytes = 0;
        foreach (action_factory::create($action, $policy)->find() as $candidate) {
            $items++;
            $bytes += $candidate->bytes;
        }
        return ['items' => $items, 'bytes' => $bytes];
    }

    /**
     * Course backups in the file storage, and what the policies that are switched on would remove.
     *
     * @return int[]
     */
    private static function backups(): array {
        global $DB;
        $record = $DB->get_record_sql(
            "SELECT COUNT(1) AS files, COALESCE(SUM(filesize), 0) AS bytes
               FROM {files}
              WHERE component = 'backup' AND filesize > 0 AND referencefileid IS NULL"
        );
        // Two policies can name the same backup, so it is counted by its id.
        $found = [];
        foreach (policy::enabled(policy::BACKUP) as $policy) {
            foreach (action_factory::create('backup_retention', $policy)->find() as $candidate) {
                $found[$candidate->id] = $candidate->bytes;
            }
        }
        return [
            'files' => (int) $record->files,
            'bytes' => (int) $record->bytes,
            'reclaimitems' => count($found),
            'reclaimable' => array_sum($found),
        ];
    }

    /**
     * Number and size of very large files in activities.
     *
     * @return int[]
     */
    private static function large_totals(): array {
        global $DB;
        [$where, $params] = self::large_where();
        $record = $DB->get_record_sql(
            "SELECT COUNT(1) AS files, COALESCE(SUM(f.filesize), 0) AS bytes FROM {files} f WHERE $where",
            $params
        );
        return ['files' => (int) $record->files, 'bytes' => (int) $record->bytes];
    }

    /**
     * Condition for very large files in activities.
     *
     * @return array SQL and parameters
     */
    private static function large_where(): array {
        global $DB;
        [$in, $params] = $DB->get_in_or_equal(self::UPLOADS, SQL_PARAMS_NAMED, 'component');
        $params['minsize'] = config::number('largefilemb') * 1024 * 1024;
        return ["f.component $in AND f.filesize >= :minsize AND f.referencefileid IS NULL", $params];
    }

    /**
     * The largest files in activities, with their course.
     *
     * @param int $limit
     * @param int $fileid Only this file, 0 for all
     * @return \stdClass[] By file id
     */
    public static function large_files(int $limit = 50, int $fileid = 0): array {
        global $DB;
        [$where, $params] = self::large_where();
        if ($fileid) {
            $where .= ' AND f.id = :fileid';
            $params['fileid'] = $fileid;
        }
        return $DB->get_records_sql(
            "SELECT f.id, f.filename, f.filesize, f.mimetype, f.component, f.timecreated, f.contextid,
                    cm.id AS cmid, c.id AS courseid, c.fullname
               FROM {files} f
               JOIN {context} ctx ON ctx.id = f.contextid AND ctx.contextlevel = :modulelevel
               JOIN {course_modules} cm ON cm.id = ctx.instanceid
               JOIN {course} c ON c.id = cm.course
              WHERE $where
           ORDER BY f.filesize DESC, f.id",
            $params + ['modulelevel' => CONTEXT_MODULE],
            0,
            $limit
        );
    }

    /**
     * Looks for files whose content is gone. Large sites are checked in parts, one with each scan.
     *
     * @return array "checked" contents in this part, "hashes" that are missing, "complete" when the last part was reached
     */
    private static function missing(): array {
        global $DB;
        $limit = config::number('scanlimit');
        $cursor = (string) get_config('tool_siteguardian', 'missingcursor');
        $known = self::still_used(snapshot_store::metrics('storage')['missing']['hashes'] ?? []);
        $hashes = $DB->get_records_sql(
            'SELECT contenthash
               FROM {files}
              WHERE contenthash > :cursor AND filesize > 0 AND referencefileid IS NULL
           GROUP BY contenthash
           ORDER BY contenthash',
            ['cursor' => $cursor],
            0,
            $limit
        );
        $hashes = array_map('strval', array_keys($hashes));
        $complete = count($hashes) < $limit;
        set_config('missingcursor', $complete ? '' : end($hashes), 'tool_siteguardian');
        $missing = self::filter_missing(array_unique([...$hashes, ...$known]));
        return [
            'checked' => count($hashes),
            'found' => count($missing),
            'hashes' => array_slice($missing, 0, self::MISSING),
            'complete' => $complete,
        ];
    }

    /**
     * Those contents that files still use. Entries may have been removed since the last scan.
     *
     * @param string[] $hashes
     * @return string[]
     */
    private static function still_used(array $hashes): array {
        global $DB;
        $used = [];
        foreach (array_chunk($hashes, 500) as $chunk) {
            [$in, $params] = $DB->get_in_or_equal($chunk);
            $where = "contenthash $in AND filesize > 0 AND referencefileid IS NULL";
            array_push($used, ...$DB->get_fieldset_select('files', 'DISTINCT contenthash', $where, $params));
        }
        return $used;
    }

    /**
     * Those contents that files use but that the storage cannot read.
     *
     * @param string[] $hashes
     * @return string[]
     */
    public static function filter_missing(array $hashes): array {
        $system = get_file_storage()->get_file_system();
        return array_values(array_filter($hashes, fn($hash) => !$system->is_file_readable_remotely_by_hash($hash)));
    }
}
