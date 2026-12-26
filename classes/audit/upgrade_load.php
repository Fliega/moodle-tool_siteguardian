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
 * Finds large tables that an upgrade will change, because they decide how long the site is closed.
 *
 * @package    tool_siteguardian
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class upgrade_load {
    /** @var int[][] Versions of Moodle whose upgrade changes a table that can be large. Read from the upgrade steps of 5.3 */
    private const CHANGES = [
        'user' => [502], 'user_preferences' => [500], 'course' => [500, 501, 502, 503], 'course_sections' => [500, 501],
        'course_modules' => [501], 'course_format_options' => [503], 'customfield_data' => [501, 502], 'grade_grades' => [500],
        'grade_items' => [501], 'grade_items_history' => [501], 'question' => [502], 'question_versions' => [502],
        'question_bank_entries' => [502], 'question_categories' => [501], 'question_statistics' => [502],
        'question_response_analysis' => [502], 'task_adhoc' => [502, 503], 'h5p' => [503], 'competency_evidence' => [502],
        'ai_action_register' => [500, 503],
    ];

    /** @var int Rows from which a table is large */
    public const ROWS = 10000000;

    /** @var int Bytes from which a table is large */
    public const BYTES = 10737418240;

    /** @var int Bytes in a second that a database rewrites on usual hardware. A careful guess */
    private const SPEED = 31457280;

    /**
     * Large tables, those that change first.
     *
     * @param array[] $tables All tables with "name", "rows" and "bytes"
     * @param int $target Branch
     * @return array[] With "changes", and "minutes" for one that changes
     */
    public static function check(array $tables, int $target): array {
        $large = [];
        foreach ($tables as $table) {
            if ($table['rows'] > self::ROWS || $table['bytes'] > self::BYTES) {
                $changes = self::changes($table['name'], $target);
                $large[] = $table + [
                    'changes' => $changes,
                    'minutes' => $changes ? max(1, (int) ceil($table['bytes'] / self::SPEED / MINSECS)) : 0,
                ];
            }
        }
        usort($large, fn($a, $b) => [$b['changes'], $b['bytes']] <=> [$a['changes'], $a['bytes']]);
        return array_slice($large, 0, 50);
    }

    /**
     * Whether an upgrade to a version changes a table.
     *
     * @param string $table
     * @param int $target
     * @return bool
     */
    private static function changes(string $table, int $target): bool {
        global $CFG;
        // The files can already be those of the new version, while the database is still old.
        $current = self::installed();
        $steps = array_filter(self::CHANGES[$table] ?? [], fn($branch) => $branch > $current && $branch <= $target);
        if ($steps) {
            return true;
        }
        $pattern = '/xmldb_table\(\s*[\'"]' . preg_quote($table, '/') . '[\'"]\s*\)/';
        $installed = (float) get_config('', 'version');
        $parts = preg_split(
            '/if\s*\(\s*\$oldversion\s*<\s*([\d.]+)\s*\)/',
            (string) @file_get_contents($CFG->libdir . '/db/upgrade.php'),
            -1,
            PREG_SPLIT_DELIM_CAPTURE
        );
        for ($i = 1; isset($parts[$i + 1]); $i += 2) {
            if ((float) $parts[$i] > $installed && preg_match($pattern, $parts[$i + 1])) {
                return true;
            }
        }
        return false;
    }

    /**
     * Branch of the database.
     *
     * @return int
     */
    private static function installed(): int {
        return (int) (get_config('', 'branch') ?: 405);
    }
}
