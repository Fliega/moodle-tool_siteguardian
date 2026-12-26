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

namespace tool_siteguardian\integration;

/**
 * Reads secrets, which are encrypted in the database.
 *
 * @package    tool_siteguardian
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class secrets {
    /**
     * The plain secret.
     *
     * @param string $name Name of the setting
     * @return string Empty if it is not set, or if the key of this server cannot open it, for example on a copy of the site
     */
    public static function get(string $name): string {
        $value = (string) get_config('tool_siteguardian', $name);
        if ($value === '' || self::is_forced($name)) {
            // In config.php a secret is plain text, because only people who manage the server can read that file.
            return $value;
        }
        try {
            return \core\encryption::decrypt($value);
        } catch (\Exception $e) {
            return '';
        }
    }

    /**
     * Whether a setting comes from config.php.
     *
     * @param string $name
     * @return bool
     */
    public static function is_forced(string $name): bool {
        global $CFG;
        return isset($CFG->forced_plugin_settings['tool_siteguardian'][$name]);
    }
}
