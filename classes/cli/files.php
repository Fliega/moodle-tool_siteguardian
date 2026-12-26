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

namespace tool_siteguardian\cli;

/**
 * Reads the files that somebody names on the command line.
 *
 * @package    tool_siteguardian
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class files {
    /**
     * Reads a file, or the standard input for "-".
     *
     * @param string $path Relative paths count from the folder in which the script was started
     * @param string $startdir That folder; Moodle changes the working folder
     * @param int $maxbytes
     * @return string One byte more than allowed if the file is too large, so that the check of its content refuses it
     */
    public static function read(string $path, string $startdir, int $maxbytes): string {
        if ($path === '-') {
            return (string) stream_get_contents(STDIN, $maxbytes + 1);
        }
        if (!str_starts_with($path, '/') && !preg_match('~^[a-z]:[\\\\/]~i', $path)) {
            $path = $startdir . '/' . $path;
        }
        // Only real files: an address such as http:// or php:// is refused here.
        if (!is_file($path) || !is_readable($path)) {
            throw new \moodle_exception('error_file_missing', 'tool_siteguardian', '', $path);
        }
        return (string) file_get_contents($path, false, null, 0, $maxbytes + 1);
    }
}
