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
 * Tells a pipeline whether a script came to its end.
 *
 * Moodle ends with code 1 when the database is not there, which would look like a finding. In strict mode everything that ends
 * a script early gives code 3. This file is loaded before config.php, so it must not use anything from Moodle.
 *
 * @package    tool_siteguardian
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class early_exit {
    /** @var int The script could not do its work */
    public const BROKEN = 3;

    /** @var bool Whether the script reached its end */
    private static bool $finished = false;

    /**
     * Watches the script if it was started in strict mode.
     *
     * @param string[] $arguments
     * @param bool $always True for a script that has no other mode
     */
    public static function watch(array $arguments, bool $always = false): void {
        if (!$always && !preg_grep('/^--(strict|fail-on-warn)(=|$)/', $arguments)) {
            return;
        }
        register_shutdown_function(function () {
            // Registered again at the end of the list, so that Moodle can clean up first.
            register_shutdown_function(function () {
                if (!self::$finished) {
                    exit(self::BROKEN);
                }
            });
        });
    }

    /**
     * Ends the script with a result.
     *
     * @param int $code
     */
    public static function finish(int $code): void {
        self::$finished = true;
        exit($code);
    }
}
