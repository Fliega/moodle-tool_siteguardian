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
 * Output of the command line scripts.
 *
 * @package    tool_siteguardian
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class cli_output {
    /** @var string[][] Section and path for each number of the summary */
    private const SUMMARY = [
        'diskbytes' => ['storage', 'physical'],
        'reclaimablebytes' => ['storage', 'reclaimable'],
        'missingfiles' => ['storage', 'missing', 'found'],
        'inactivecourses' => ['lifecycle', 'inactive'],
        'emptycourses' => ['lifecycle', 'shells'],
        'unusedplugins' => ['upgrade', 'unused'],
        'upgradeblockers' => ['upgrade', 'blockers'],
        'upgradescore' => ['upgrade', 'score'],
        'databaseproblems' => ['database', 'problems'],
        'roledrift' => ['security', 'drift'],
        'dormantaccounts' => ['security', 'dormant'],
        'openroles' => ['security', 'openroles'],
        'failingtasks' => ['tasks', 'problems'],
        'criticaltasks' => ['tasks', 'critical'],
        'stucktasks' => ['tasks', 'stuck'],
    ];

    /** @var string[] Numbers that need attention when they are not 0 */
    private const ATTENTION = [
        'missingfiles', 'upgradeblockers', 'databaseproblems', 'roledrift', 'dormantaccounts', 'openroles', 'criticaltasks',
        'stucktasks',
    ];

    /**
     * The most important numbers with names that stay the same, for monitoring.
     *
     * @param array $sections Results by name of the scan
     * @return array
     */
    public static function summary(array $sections): array {
        $summary = [];
        foreach (self::SUMMARY as $name => $path) {
            $value = $sections;
            foreach ($path as $step) {
                $value = $value[$step] ?? null;
            }
            if ($value !== null) {
                $summary[$name] = (int) $value;
            }
        }
        $summary['needsattention'] = (bool) array_filter(array_intersect_key($summary, array_flip(self::ATTENTION)));
        return $summary;
    }

    /**
     * Prints names and values.
     *
     * @param array $values
     */
    public static function table(array $values): void {
        foreach ($values as $name => $value) {
            $text = match (true) {
                is_bool($value) => $value ? 'yes' : 'no',
                str_ends_with($name, 'bytes') => display_size($value),
                default => (string) $value,
            };
            cli_writeln(str_pad($name, 20) . $text);
        }
    }
}
