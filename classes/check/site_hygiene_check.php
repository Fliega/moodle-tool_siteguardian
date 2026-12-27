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

namespace tool_siteguardian\check;

use core\check\check;
use core\check\result;
use tool_siteguardian\advice\finding;
use tool_siteguardian\audit\cache_scanner;
use tool_siteguardian\audit\snapshot_store;
use tool_siteguardian\config;

/**
 * Shows the most important findings on the page "System status". Reads stored results only.
 *
 * @package    tool_siteguardian
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class site_hygiene_check extends check {
    #[\Override]
    public function get_id(): string {
        return 'hygiene';
    }

    #[\Override]
    public function get_name(): string {
        return get_string('check_name', 'tool_siteguardian');
    }

    #[\Override]
    public function get_action_link(): ?\action_link {
        return new \action_link(
            new \moodle_url('/admin/tool/siteguardian/index.php'),
            get_string('pluginname', 'tool_siteguardian')
        );
    }

    #[\Override]
    public function get_result(): result {
        $latest = snapshot_store::latest('storage');
        $overdue = array_keys(snapshot_store::overdue());
        if (!$latest && !$overdue) {
            return new result(result::UNKNOWN, get_string('check_noscan', 'tool_siteguardian'));
        }
        $findings = [
            ...($latest ? self::storage($latest['metrics']) : []),
            ...self::tasks(snapshot_store::metrics('tasks')),
            ...self::security(snapshot_store::metrics('security')),
        ];
        foreach (cache_scanner::assess(snapshot_store::metrics('cache')) as $finding) {
            if ($finding->level !== finding::NOTICE) {
                $findings[] = [$finding->level === finding::ERROR ? result::ERROR : result::WARNING, $finding->message()];
            }
        }
        if ($overdue) {
            $findings[] = [result::WARNING, get_string('finding_scan_missing', 'tool_siteguardian', (object) [
                'parts' => implode(', ', $overdue),
            ])];
        }
        $oldest = snapshot_store::oldest();
        if ($oldest && $oldest < time() - 3 * DAYSECS) {
            $findings[] = [result::WARNING, get_string('check_old', 'tool_siteguardian', userdate($oldest))];
        }
        if (!$findings) {
            return new result(result::OK, get_string('check_ok', 'tool_siteguardian'));
        }
        $levels = array_column($findings, 0);
        return new result(
            in_array(result::ERROR, $levels, true) ? result::ERROR : result::WARNING,
            get_string('check_findings', 'tool_siteguardian', count($findings)),
            \html_writer::alist(array_map('s', array_column($findings, 1)))
        );
    }

    /**
     * Findings about files.
     *
     * @param array $storage
     * @return array[] Status and text
     */
    private static function storage(array $storage): array {
        $findings = [];
        $share = $storage['physical'] ? (int) round(100 * $storage['reclaimable'] / $storage['physical']) : 0;
        if ($share >= config::number('storagewarning')) {
            $findings[] = [result::WARNING, get_string('check_storage', 'tool_siteguardian', (object) [
                'size' => display_size($storage['reclaimable']), 'share' => $share,
            ])];
        }
        if ($storage['missing']['found']) {
            $findings[] = [result::ERROR, get_string('check_missing', 'tool_siteguardian', $storage['missing']['found'])];
        }
        return $findings;
    }

    /**
     * Findings about tasks.
     *
     * @param array $tasks
     * @return array[] Status and text
     */
    private static function tasks(array $tasks): array {
        $findings = [];
        foreach (['stuck', 'critical'] as $name) {
            if (!empty($tasks[$name])) {
                $findings[] = [result::WARNING, get_string('check_' . $name, 'tool_siteguardian', $tasks[$name])];
            }
        }
        return $findings;
    }

    /**
     * Findings about rights.
     *
     * @param array $security
     * @return array[] Status and text
     */
    private static function security(array $security): array {
        $findings = [];
        foreach (['openroles' => result::ERROR, 'drift' => result::ERROR, 'dormant' => result::WARNING] as $name => $level) {
            if (!empty($security[$name])) {
                $findings[] = [$level, get_string('check_' . $name, 'tool_siteguardian', $security[$name])];
            }
        }
        return $findings;
    }
}
