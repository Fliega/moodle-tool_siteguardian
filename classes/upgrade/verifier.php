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

namespace tool_siteguardian\upgrade;

use tool_siteguardian\audit\plugin_scanner;

/**
 * Checks a site after an upgrade. It has to run in a new process, so that it sees the new code and the new settings.
 *
 * @package    tool_siteguardian
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class verifier {
    /**
     * Checks everything.
     *
     * @param int $target Branch
     * @return string[][] "errors" keep the site closed, "warnings" do not
     */
    public static function check(int $target): array {
        global $CFG;
        $errors = [];
        if ((int) $CFG->branch !== $target) {
            $errors[] = 'The database has version ' . plugin_scanner::branch_name((int) $CFG->branch) . '.';
        }
        if (moodle_needs_upgrading(false) || !empty($CFG->upgraderunning)) {
            $errors[] = 'The upgrade is not complete.';
        }
        [$missing, $different] = self::tables();
        foreach (self::smoke() as $name => $test) {
            try {
                $works = $test();
            } catch (\Throwable $e) {
                $works = false;
            }
            if (!$works) {
                $errors[] = "Does not work: $name.";
            }
        }
        return ['errors' => [...$errors, ...$missing], 'warnings' => $different];
    }

    /**
     * Compares all tables with the code. What is missing breaks pages. Other differences are often years old.
     *
     * @return string[][] Missing tables and columns, and other differences
     */
    private static function tables(): array {
        global $CFG, $DB;
        require_once($CFG->libdir . '/ddllib.php');
        $manager = $DB->get_manager();
        $all = [
            'missingtables', 'missingcolumns', 'changedcolumns', 'missingindexes', 'extratables', 'extracolumns', 'extraindexes',
        ];
        $parts = [];
        foreach ([['missingtables', 'missingcolumns'], ['changedcolumns', 'missingindexes']] as $wanted) {
            $options = array_replace(array_fill_keys($all, false), array_fill_keys($wanted, true));
            $lines = [];
            foreach ($manager->check_database_schema($manager->get_install_xml_schema(), $options) as $table => $messages) {
                foreach ($messages as $message) {
                    $lines[] = "$table: $message";
                }
            }
            $parts[] = $lines;
        }
        return $parts;
    }

    /**
     * Quick tests of what every page needs.
     *
     * @return callable[]
     */
    private static function smoke(): array {
        global $CFG;
        return [
            'writing to the database' => function (): bool {
                $value = random_string(20);
                set_config('upgradetest', $value, 'tool_siteguardian');
                $works = get_config('tool_siteguardian', 'upgradetest') === $value;
                unset_config('upgradetest', 'tool_siteguardian');
                return $works;
            },
            'the caches' => function (): bool {
                $cache = \cache::make('core', 'string');
                $value = random_string(20);
                $works = $cache->set('siteguardiantest', $value) && $cache->get('siteguardiantest') === $value;
                $cache->delete('siteguardiantest');
                return $works;
            },
            'writing to the data folder' => fn(): bool => is_writable($CFG->dataroot) && (bool) make_temp_directory('siteguardian'),
            'locks' => function (): bool {
                $lock = \core\lock\lock_config::get_lock_factory('tool_siteguardian')->get_lock('upgradetest', 5);
                return $lock && $lock->release();
            },
            'the front page course' => fn(): bool => (int) get_site()->id === (int) SITEID,
            'an administrator' => fn(): bool => (bool) get_admin(),
        ];
    }
}
