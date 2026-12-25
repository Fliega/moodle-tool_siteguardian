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

/**
 * Callbacks.
 *
 * @package    tool_siteguardian
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

/**
 * Adds the check of this plugin to the page "System status".
 *
 * @return \core\check\check[]
 */
function tool_siteguardian_status_checks(): array {
    return [new \tool_siteguardian\check\site_hygiene_check()];
}

/**
 * Serves the archives of courses that were exported before their deletion.
 *
 * @param \stdClass $course
 * @param \stdClass|null $cm
 * @param \context $context
 * @param string $filearea
 * @param array $args Course id and file name
 * @param bool $forcedownload
 * @param array $options
 * @return bool False if there is no such file
 */
function tool_siteguardian_pluginfile($course, $cm, $context, $filearea, $args, $forcedownload, array $options = []): bool {
    if (!$context instanceof \core\context\system || $filearea !== \tool_siteguardian\lifecycle\archive_exporter::FILEAREA) {
        return false;
    }
    require_login(null, false);
    require_capability('tool/siteguardian:executecleanup', $context);
    if (count($args) !== 2) {
        return false;
    }
    $file = get_file_storage()->get_file($context->id, 'tool_siteguardian', $filearea, (int) $args[0], '/', (string) $args[1]);
    if (!$file || $file->is_directory()) {
        return false;
    }
    send_stored_file($file, 0, 0, true, $options);
}
