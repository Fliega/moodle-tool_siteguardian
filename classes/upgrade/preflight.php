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

use tool_siteguardian\advice\advisor;
use tool_siteguardian\advice\finding;
use tool_siteguardian\audit\db_health;
use tool_siteguardian\audit\plugin_scanner;

/**
 * Checks before an upgrade. Nothing is changed.
 *
 * @package    tool_siteguardian
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class preflight {
    /** @var string[] Findings that somebody can accept on purpose. A missing plugin or a wrong version is never acceptable */
    public const ACCEPTABLE = ['plugin_risk', 'database_tables', 'env_unknown'];

    /**
     * Branch of the code on the disk.
     *
     * @return int
     */
    public static function code_branch(): int {
        global $CFG;
        // The file sets these variables.
        $branch = 0;
        $maturity = $version = $release = null;
        require($CFG->dirroot . '/version.php');
        return (int) $branch;
    }

    /**
     * Findings that stop the upgrade, and warnings.
     *
     * @param int $target Branch
     * @param string[] $accepted Names of rules
     * @return finding[][] "errors" and "warnings"
     */
    public static function findings(int $target, array $accepted): array {
        $findings = advisor::from_sections(['upgrade' => plugin_scanner::check($target), 'database' => db_health::scan($target)]);
        $result = ['errors' => [], 'warnings' => []];
        foreach ($findings as $finding) {
            // Plugins that wait for the upgrade are the reason for it.
            if ($finding->rule === 'plugin_pending') {
                continue;
            }
            $stops = $finding->level === finding::ERROR && !in_array($finding->rule, $accepted, true);
            $result[$stops ? 'errors' : 'warnings'][] = $finding;
        }
        return $result;
    }

    /**
     * Checks that there is a backup: by the own script of the site if config.php names one, else by the word of the person.
     *
     * @param bool $confirmed
     * @param callable $runner Runs a command, see orchestrator
     * @return string|null What is wrong
     */
    public static function backup(bool $confirmed, callable $runner): ?string {
        global $CFG;
        $script = $CFG->tool_siteguardian_backupcheck ?? '';
        if ($script !== '') {
            if (!is_string($script) || !str_starts_with($script, '/') || !is_file($script) || !is_executable($script)) {
                return 'The backup check in config.php is not an executable file with a full path.';
            }
            return $runner([$script]) === 0 ? null : 'The backup check of this site says that there is no recent backup.';
        }
        return $confirmed ? null : 'Make a backup of the database, the data folder and the code, then add --backup-verified.';
    }
}
