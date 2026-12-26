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

/**
 * Risk of a plugin from 0 to 100: is it still looked after, does its code have risky patterns, and how much depends on it.
 *
 * @package    tool_siteguardian
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class plugin_risk {
    /** @var int[] Lowest score of each level */
    public const LEVELS = ['critical' => 75, 'high' => 50, 'medium' => 25, 'low' => 0];

    /** @var int[][] Points for one hit in the code, and the most for all hits of this kind */
    private const CODE = [
        'sqlinput' => [30, 40], 'login' => [15, 30], 'sesskey' => [12, 24], 'eval' => [8, 16], 'sqltext' => [2, 10],
        'outdated' => [3, 12], 'php' => [1, 5],
    ];

    /** @var int Uses from which many people depend on a plugin */
    private const MANY = 100;

    /**
     * Calculates the risk.
     *
     * @param array $row Row of plugin_scanner
     * @param array $entry Entry of plugin_catalogue
     * @param int[] $hits Hits of code_scanner
     * @param int $now
     * @return array "score", "level", "reasons" with points and values by kind, and "advice"
     */
    public static function assess(array $row, array $entry, array $hits, int $now): array {
        $reasons = [];
        $months = $entry['released'] ? intdiv($now - $entry['released'], 30 * DAYSECS) : 0;
        if ($months > 36) {
            $reasons['age'] = [30, $months];
        } else if ($months > 24) {
            $reasons['age'] = [20, $months];
        }
        if ($entry['deprecated']) {
            $reasons['deprecated'] = [40, 1];
        }
        $points = ['missing' => 25, 'incompatible' => 25, 'dependency' => 15, 'undeclared' => 5][$row['verdict']] ?? 0;
        if ($points) {
            $reasons['target'] = [$points, 1];
        }
        foreach (self::CODE as $kind => [$each, $most]) {
            if (!empty($hits[$kind])) {
                $reasons[$kind] = [min($most, $each * $hits[$kind]), $hits[$kind]];
            }
        }
        if ($row['drift']) {
            $reasons['tables'] = [10, count($row['drift'])];
        }
        if ($row['privacy'] === 'none') {
            $reasons['privacy'] = [5, 1];
        }
        $score = array_sum(array_column($reasons, 0));
        if ($score >= self::LEVELS['medium'] && $row['usage'] >= self::MANY) {
            $reasons['usage'] = [10, $row['usage']];
            $score += 10;
        }
        $score = min(100, $score);
        uasort($reasons, fn($a, $b) => $b[0] <=> $a[0]);
        $level = self::level($score);
        return [
            'score' => $score,
            'level' => $level,
            'reasons' => $reasons,
            'advice' => $level === 'low' ? '' : ($row['usage'] === 0 ? 'remove' : 'look'),
        ];
    }

    /**
     * Level of a score.
     *
     * @param int $score
     * @return string
     */
    public static function level(int $score): string {
        foreach (self::LEVELS as $level => $lowest) {
            if ($score >= $lowest) {
                return $level;
            }
        }
        return 'low';
    }

    /**
     * Reasons as texts.
     *
     * @param array $risk
     * @return string[]
     */
    public static function texts(array $risk): array {
        $texts = [];
        foreach ($risk['reasons'] as $kind => [, $value]) {
            $texts[] = get_string('risk_' . $kind, 'tool_siteguardian', $value);
        }
        return $texts;
    }
}
