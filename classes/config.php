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

namespace tool_siteguardian;

/**
 * Reads the settings of the plugin, with a safe value for each when it is missing or was set too low in config.php.
 *
 * @package    tool_siteguardian
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class config {
    /** @var int[][] Default and lowest value of the numbers */
    private const NUMBERS = [
        'draftdays' => [7, 4],
        'largefilemb' => [250, 1],
        'scanlimit' => [50000, 100],
        'batchsize' => [500, 1],
        'storagewarning' => [20, 1],
        'inactivedays' => [548, 30],
        'recentdays' => [30, 30],
        'shelldays' => [90, 30],
        'coursesperrun' => [20, 1],
        'archivedays' => [0, 0],
        'dormantdays' => [90, 30],
        'taskdays' => [7, 1],
    ];

    /**
     * Reads a number.
     *
     * @param string $name
     * @return int
     */
    public static function number(string $name): int {
        [$default, $min] = self::NUMBERS[$name];
        $value = get_config('tool_siteguardian', $name);
        return max($min, is_numeric($value) ? (int) $value : $default);
    }

    /**
     * Reads a switch that is on by default.
     *
     * @param string $name
     * @return bool
     */
    public static function switched_on(string $name): bool {
        $value = get_config('tool_siteguardian', $name);
        return $value === false || (bool) $value;
    }

    /**
     * Words in course names that point to copies and test courses.
     *
     * @return string[] In lower case
     */
    public static function shell_names(): array {
        $value = get_config('tool_siteguardian', 'shellnames');
        $lines = preg_split('/\R/u', $value === false ? "copy\nsandbox\ntest course" : (string) $value);
        return array_values(array_unique(array_filter(array_map(fn($line) => \core_text::strtolower(trim($line)), $lines))));
    }

    /**
     * Time that lies this many days back, by the name of a setting.
     *
     * @param string $name
     * @return int
     */
    public static function cutoff(string $name): int {
        return time() - self::number($name) * DAYSECS;
    }
}
