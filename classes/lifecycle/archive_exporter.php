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

/**
 * Makes a backup of a course without any personal data before the course is deleted.
 *
 * @package    tool_siteguardian
 * @copyright  2026 Fliega {@link http://fliega.com}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class archive_exporter {
    /** @var string File area for the backups */
    public const FILEAREA = 'archive';

    /** @var string[] Settings of a backup that would add data of people */
    private const PERSONAL = [
        'users', 'role_assignments', 'comments', 'badges', 'calendarevents', 'userscompletion', 'logs', 'grade_histories',
        'groups', 'anonymize',
    ];

    /**
     * Places where backups can be stored: the file storage of Moodle, or a folder of the repository "File system".
     *
     * @return string[] Names by folder; the empty key is the file storage
     */
    public static function targets(): array {
        global $CFG;
        $targets = ['' => get_string('target_storage', 'tool_siteguardian')];
        foreach (glob($CFG->dataroot . '/repository/*', GLOB_ONLYDIR) ?: [] as $folder) {
            $name = basename($folder);
            if (clean_param($name, PARAM_FILE) === $name) {
                $targets[$name] = get_string('target_repository', 'tool_siteguardian', $name);
            }
        }
        return $targets;
    }

    /**
     * Makes the backup and stores it.
     *
     * @param int $courseid
     * @return string Name of the file
     */
    public static function export(int $courseid): string {
        global $CFG;
        require_once($CFG->dirroot . '/backup/util/includes/backup_includes.php');
        \core_php_time_limit::raise();
        raise_memory_limit(MEMORY_EXTRA);
        $controller = new \backup_controller(
            \backup::TYPE_1COURSE,
            $courseid,
            \backup::FORMAT_MOODLE,
            \backup::INTERACTIVE_NO,
            \backup::MODE_GENERAL,
            (int) get_admin()->id
        );
        try {
            foreach (self::PERSONAL as $name) {
                if ($controller->get_plan()->setting_exists($name)) {
                    self::switch_off($controller->get_plan()->get_setting($name));
                }
            }
            $controller->execute_plan();
            $file = $controller->get_results()['backup_destination'] ?? null;
        } finally {
            $controller->destroy();
        }
        if (!$file) {
            throw new \moodle_exception('error_export', 'tool_siteguardian');
        }
        try {
            return self::store($file, $courseid);
        } finally {
            $file->delete();
        }
    }

    /**
     * Switches a setting off, also when the defaults of the site lock it.
     *
     * @param \base_setting $setting
     */
    private static function switch_off(\base_setting $setting): void {
        if ($setting->get_status() !== \base_setting::NOT_LOCKED) {
            $setting->set_status(\base_setting::NOT_LOCKED);
        }
        $setting->set_value(false);
    }

    /**
     * Removes a backup that is not needed after all.
     *
     * @param int $courseid
     * @param string $name Name from export()
     */
    public static function discard(int $courseid, string $name): void {
        global $CFG;
        $folder = (string) get_config('tool_siteguardian', 'archivetarget');
        if ($folder !== '') {
            @unlink($CFG->dataroot . '/repository/' . $folder . '/' . clean_filename($name));
            return;
        }
        $file = get_file_storage()->get_file(SYSCONTEXTID, 'tool_siteguardian', self::FILEAREA, $courseid, '/', $name);
        if ($file) {
            $file->delete();
        }
    }

    /**
     * Moves the backup to the place from the settings.
     *
     * @param \stored_file $file
     * @param int $courseid
     * @return string Name of the file
     */
    private static function store(\stored_file $file, int $courseid): string {
        global $CFG;
        $name = 'course-' . $courseid . '-' . userdate(time(), '%Y%m%d-%H%M%S', 99, false, false)
            . '-' . strtolower(random_string(4)) . '.mbz';
        $folder = (string) get_config('tool_siteguardian', 'archivetarget');
        if ($folder !== '') {
            // A folder that is gone must not lead to a deletion without a backup, so this stops with an error.
            $path = $CFG->dataroot . '/repository/' . $folder;
            if (!isset(self::targets()[$folder]) || !is_writable($path) || !$file->copy_content_to($path . '/' . $name)) {
                throw new \moodle_exception('error_target', 'tool_siteguardian', '', $folder);
            }
            return $name;
        }
        get_file_storage()->create_file_from_storedfile([
            'contextid' => SYSCONTEXTID, 'component' => 'tool_siteguardian', 'filearea' => self::FILEAREA, 'itemid' => $courseid,
            'filepath' => '/', 'filename' => $name, 'userid' => null, 'author' => null,
        ], $file);
        return $name;
    }

    /**
     * Backups in the file storage, the newest first.
     *
     * @param int $limit
     * @return \stored_file[]
     */
    public static function files(int $limit = 50): array {
        $files = get_file_storage()->get_area_files(
            SYSCONTEXTID,
            'tool_siteguardian',
            self::FILEAREA,
            false,
            'timecreated DESC, id DESC',
            false,
            0,
            0,
            $limit
        );
        return array_values($files);
    }

    /**
     * Removes backups from the file storage that are older than the settings allow. Folders of repositories are left alone.
     *
     * @return int Number of files
     */
    public static function prune(): int {
        global $DB;
        $days = \tool_siteguardian\config::number('archivedays');
        if (!$days) {
            return 0;
        }
        $ids = $DB->get_fieldset_select(
            'files',
            'id',
            "contextid = ? AND component = 'tool_siteguardian' AND filearea = ? AND filename <> '.' AND timecreated < ?",
            [SYSCONTEXTID, self::FILEAREA, time() - $days * DAYSECS]
        );
        foreach ($ids as $id) {
            $file = get_file_storage()->get_file_by_id($id);
            if ($file) {
                $file->delete();
            }
        }
        return count($ids);
    }
}
