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
    /** @var int[][] Default, lowest and highest value of the numbers. For alerts, -1 means off */
    private const NUMBERS = [
        'draftdays' => [7, 4, 3650],
        'largefilemb' => [250, 1, 102400],
        'scanlimit' => [50000, 100, 10000000],
        'batchsize' => [500, 1, 5000],
        'storagewarning' => [20, 1, 100],
        'inactivedays' => [548, 30, 7300],
        'recentdays' => [30, 30, 3650],
        'shelldays' => [90, 30, 7300],
        'coursesperrun' => [20, 1, 1000],
        'archivedays' => [0, 0, 7300],
        'dormantdays' => [90, 30, 3650],
        'taskdays' => [7, 1, 90],
        'alertqueueage' => [900, -1, 604800],
        'alertqueuedepth' => [-1, -1, 10000000],
        'alertrepeat' => [24, 1, 720],
        'alertexam' => [250, 1, 1000000],
        'examhours' => [6, 1, 48],
        'logarchivemonths' => [0, 0, 600],
        'logkeepmonths' => [0, 0, 600],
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
     * Names of all numbers.
     *
     * @return string[]
     */
    public static function names(): array {
        return array_keys(self::NUMBERS);
    }

    /**
     * Default, lowest and highest value of a number.
     *
     * @param string $name
     * @return int[]
     */
    public static function limits(string $name): array {
        return self::NUMBERS[$name];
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
        return self::clean_words(preg_split('/\R/u', $value === false ? "copy\nsandbox\ntest course" : (string) $value));
    }

    /**
     * Words in lower case, without empty and repeated ones.
     *
     * @param string[] $words
     * @return string[]
     */
    public static function clean_words(array $words): array {
        return array_values(array_unique(array_filter(array_map(fn($word) => \core_text::strtolower(trim($word)), $words))));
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
