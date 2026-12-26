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

namespace tool_siteguardian\staging;

/**
 * Decides whether this site may be changed into a copy for tests. Every doubt is a reason to refuse.
 *
 * @package    tool_siteguardian
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class guard {
    /** @var int Seconds without any activity. In a copy nobody works, in the real site somebody always does */
    private const QUIET = 600;

    /**
     * Addresses of the real site from the settings.
     *
     * @return string[]
     */
    public static function production(): array {
        $lines = preg_split('/\R/', (string) get_config('tool_siteguardian', 'productionurl'));
        return array_values(array_filter(array_map(fn($line) => trim(explode('#', $line)[0]), $lines), 'strlen'));
    }

    /**
     * Remembers the address if none is set yet.
     */
    public static function remember(): void {
        global $CFG;
        if (!self::production()) {
            set_config('productionurl', $CFG->wwwroot, 'tool_siteguardian');
        }
    }

    /**
     * Whether an address is one of the real site.
     *
     * @param string $url
     * @return bool
     */
    public static function is_production(string $url): bool {
        $address = self::shorten($url);
        $host = preg_split('~[:/]~', $address)[0];
        foreach (self::production() as $pattern) {
            $pattern = self::shorten($pattern);
            if (fnmatch($pattern, $address) || fnmatch($pattern, $host)) {
                return true;
            }
        }
        return false;
    }

    /**
     * An address without protocol and slash at the end.
     *
     * @param string $url
     * @return string
     */
    private static function shorten(string $url): string {
        return rtrim(preg_replace('~^https?://~', '', \core_text::strtolower(trim($url))), '/.');
    }

    /**
     * Whether this site runs under another address than the real one and still holds everything of it.
     *
     * @return bool
     */
    public static function is_raw_copy(): bool {
        global $CFG;
        return self::production() && !self::is_production($CFG->wwwroot) && !get_config('tool_siteguardian', 'sanitizedtime');
    }

    /**
     * Reasons against changing this site.
     *
     * @param string $target Address that the copy has, as the person has typed it
     * @param int $now
     * @return string[]
     */
    public static function problems(string $target, int $now): array {
        global $CFG;
        $problems = [];
        $variable = strtolower(trim((string) getenv('SITEGUARDIAN_PROD')));
        if (!in_array($variable, ['', '0', 'false', 'no'], true) || !empty($CFG->tool_siteguardian_production)) {
            $problems[] = 'This server is marked as production (SITEGUARDIAN_PROD or $CFG->tool_siteguardian_production).';
        }
        if (!preg_match('~^https?://[a-z0-9.-]+(:\d+)?(/[\w./-]*)?$~i', $target)) {
            $problems[] = '--target-wwwroot is not an address such as https://staging.example.edu.';
        } else if (rtrim($target, '/') !== $CFG->wwwroot) {
            $problems[] = "--target-wwwroot differs from \$CFG->wwwroot ({$CFG->wwwroot}). "
                . 'Set the address in config.php of the copy first.';
        }
        if (!self::production()) {
            $problems[] = 'The address of the real site is not known. Set it with: php admin/cli/cfg.php '
                . '--component=tool_siteguardian --name=productionurl --set=https://moodle.example.edu';
        } else if (self::is_production($CFG->wwwroot)) {
            $problems[] = "{$CFG->wwwroot} is the address of the real site, see \"Address of the real site\" in the settings.";
        }
        $last = self::last_activity();
        if ($last > $now - self::QUIET) {
            $problems[] = 'Somebody or cron used this database ' . max(0, $now - $last) . ' seconds ago, '
                . 'so it may be the real one. Check the database in config.php, stop cron and the web server of the copy, and wait '
                . self::QUIET / MINSECS . ' minutes.';
        }
        return $problems;
    }

    /**
     * Time of the last sign of life in the database.
     *
     * @return int
     */
    private static function last_activity(): int {
        global $DB;
        return max(
            (int) get_config('tool_task', 'lastcronstart'),
            (int) $DB->get_field_sql('SELECT MAX(timemodified) FROM {sessions}'),
            (int) $DB->get_field_sql('SELECT MAX(lastaccess) FROM {user}'),
            (int) $DB->get_field_sql('SELECT MAX(timestart) FROM {task_log}')
        );
    }
}
