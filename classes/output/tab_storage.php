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

namespace tool_siteguardian\output;

use renderer_base;
use tool_siteguardian\audit\snapshot_store;
use tool_siteguardian\audit\storage_scanner;
use tool_siteguardian\config;
use tool_siteguardian\lifecycle\action\missing_files;
use tool_siteguardian\lifecycle\audit_log;

/**
 * Tab about files.
 *
 * @package    tool_siteguardian
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class tab_storage extends tab {
    #[\Override]
    public function export_for_template(renderer_base $output): array {
        $data = snapshot_store::metrics('storage');
        if (!$data) {
            return ['hasscan' => false];
        }
        $missing = $data['missing'];
        return [
            'hasscan' => true,
            'physical' => display_size($data['physical']),
            'logical' => display_size($data['logical']),
            'saved' => display_size(max(0, $data['logical'] - $data['physical'])),
            'files' => $data['files'],
            'diskfree' => $data['disktotal'] ? display_size($data['diskfree']) : '',
            'areas' => self::bars($data['areas'], $data['physical']),
            'types' => self::bars($data['types'], $data['physical']),
            'cleanups' => [
                self::cleanup('orphaned_drafts', $data['drafts']['items'], $data['drafts']['bytes'], config::number('draftdays')),
                self::cleanup('expired_recyclebin', $data['recyclebin']['items'], $data['recyclebin']['bytes']),
                self::cleanup('missing_files', $missing['found'], 0),
            ],
            'doubt' => missing_files::in_doubt($missing),
            'partial' => !$missing['complete'],
            'backupfiles' => $data['backups']['files'],
            'backupsize' => display_size($data['backups']['bytes']),
            'backupreclaim' => display_size($data['backups']['reclaimable']),
            'policiesurl' => self::link('/admin/tool/siteguardian/index.php', ['tab' => 'lifecycle']),
            'large' => self::large(),
            'largecount' => $data['large']['files'],
            'largesize' => display_size($data['large']['bytes']),
            'largelimit' => config::number('largefilemb'),
        ];
    }

    /**
     * Rows with a bar for their share.
     *
     * @param array[] $rows
     * @param int $total
     * @return array[]
     */
    private static function bars(array $rows, int $total): array {
        return array_map(fn($row) => [
            'name' => $row['name'],
            'files' => $row['files'],
            'disk' => display_size($row['disk']),
            'logical' => display_size($row['logical']),
            'share' => $total ? min(100, round(100 * $row['disk'] / $total, 1)) : 0,
        ], $rows);
    }

    /**
     * Something that can be cleaned up.
     *
     * @param string $name
     * @param int $items
     * @param int $bytes
     * @param mixed $detail
     * @return array
     */
    private static function cleanup(string $name, int $items, int $bytes, $detail = null): array {
        return [
            'action' => $name,
            'title' => get_string('action_' . $name, 'tool_siteguardian'),
            'description' => get_string('action_' . $name . '_desc', 'tool_siteguardian', $detail),
            'items' => $items,
            'size' => $bytes ? display_size($bytes) : '',
        ];
    }

    /**
     * Very large files.
     *
     * @return array[]
     */
    private static function large(): array {
        global $DB;
        $files = storage_scanner::large_files();
        if (!$files) {
            return [];
        }
        [$in, $params] = $DB->get_in_or_equal(array_keys($files));
        $told = $DB->get_records_sql_menu(
            'SELECT targetid, MAX(timecreated)
               FROM {' . audit_log::TABLE . "}
              WHERE actiontype = 'notify_owner' AND targetid $in
           GROUP BY targetid",
            $params
        );
        $rows = [];
        foreach ($files as $file) {
            $last = (int) ($told[$file->id] ?? 0);
            $rows[] = [
                'id' => (int) $file->id,
                // The name of such a file can reveal who has handed it in.
                'name' => $file->component === 'assignsubmission_file'
                    ? get_string('message_submission', 'tool_siteguardian') : $file->filename,
                'size' => display_size((int) $file->filesize),
                'type' => $file->component,
                'course' => self::plain($file->fullname),
                'url' => self::link('/course/view.php', ['id' => $file->courseid]),
                'told' => $last ? self::date($last) : '',
                'cannotify' => $last < time() - 30 * DAYSECS,
            ];
        }
        return $rows;
    }
}
