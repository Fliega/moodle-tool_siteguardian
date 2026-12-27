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

namespace tool_siteguardian\advice;

/**
 * What is known about each kind of finding: its title, why it matters, what to do, and where on the dashboard that is possible.
 *
 * @package    tool_siteguardian
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class rules {
    /** @var string[][] Areas of the plugin, each with its tab and the part of the page where people act */
    public const AREAS = [
        'upgrade' => ['upgrade', 'plugins'],
        'database' => ['upgrade', 'database'],
        'config' => ['upgrade', 'config'],
        'caches' => ['upgrade', 'caches'],
        'tasks' => ['triage', 'clusters'],
        'exams' => ['exams', 'forecast'],
        'storage' => ['storage', 'cleanups'],
        'lifecycle' => ['lifecycle', 'policies'],
        'security' => ['security', ''],
        'monitoring' => ['monitoring', 'webhook'],
    ];

    /** @var string[][] Area of each rule, and the part of the page if it is another one than that of the area */
    public const RULES = [
        'plugin_missing' => ['upgrade'],
        'plugin_incompatible' => ['upgrade'],
        'plugin_dependency' => ['upgrade'],
        'plugin_pending' => ['upgrade'],
        'plugin_undeclared' => ['upgrade'],
        'plugin_update' => ['upgrade'],
        'upgrade_failed' => ['upgrade'],
        'upgrade_done' => ['upgrade'],
        'plugin_risk' => ['upgrade'],
        'plugin_abandoned' => ['upgrade'],
        'schema_drift' => ['upgrade'],
        'env_required' => ['upgrade'],
        'env_recommended' => ['upgrade'],
        'env_unknown' => ['upgrade'],
        'database_tables' => ['database'],
        'log_size' => ['database'],
        'table_upgrade' => ['database'],
        'table_large' => ['database'],
        'config_drift' => ['config'],
        'config_open' => ['config'],
        'setting_changed' => ['config'],
        'rights_drift' => ['security', 'matrix'],
        'rights_changed' => ['security', 'matrix'],
        'cache_unreachable' => ['caches'],
        'cache_local' => ['caches'],
        'cache_slow' => ['caches'],
        'cache_latency' => ['caches'],
        'lock_files' => ['caches'],
        'exam_load' => ['exams'],
        'webhook_failed' => ['monitoring'],
        'webhook_test' => ['monitoring'],
        'missing_files' => ['storage'],
        'reclaimable' => ['storage'],
        'raw_copy' => ['security'],
        'open_roles' => ['security'],
        'new_rights' => ['security'],
        'unused_rights' => ['security'],
        'not_reviewed' => ['security'],
        'failing_tasks' => ['tasks'],
        'stale_locks' => ['tasks', 'queue'],
        'queue_age' => ['tasks', 'queue'],
        'queue_depth' => ['tasks', 'queue'],
        'scan_old' => ['tasks', 'queue'],
        'scan_missing' => ['tasks', 'queue'],
    ];

    /**
     * Title of a rule.
     *
     * @param string $rule
     * @return string
     */
    public static function title(string $rule): string {
        return get_string('rule_' . $rule, 'tool_siteguardian');
    }

    /**
     * Why it matters.
     *
     * @param string $rule
     * @return string
     */
    public static function why(string $rule): string {
        return get_string('rule_' . $rule . '_why', 'tool_siteguardian');
    }

    /**
     * What to do.
     *
     * @param string $rule
     * @return string
     */
    public static function todo(string $rule): string {
        return get_string('rule_' . $rule . '_do', 'tool_siteguardian');
    }

    /**
     * Tab on which somebody can act.
     *
     * @param string $rule
     * @return string
     */
    public static function tab(string $rule): string {
        return self::AREAS[self::RULES[$rule][0]][0];
    }

    /**
     * Place on the dashboard where somebody can act.
     *
     * @param string $rule
     * @return \moodle_url
     */
    public static function url(string $rule): \moodle_url {
        [$area] = self::RULES[$rule];
        return self::area_url($area, self::RULES[$rule][1] ?? self::AREAS[$area][1]);
    }

    /**
     * Place of an area on the dashboard.
     *
     * @param string $area
     * @param string|null $part Part of the page, null for the usual one
     * @return \moodle_url
     */
    public static function area_url(string $area, ?string $part = null): \moodle_url {
        [$tab, $usual] = self::AREAS[$area];
        $part ??= $usual;
        return new \moodle_url('/admin/tool/siteguardian/index.php', ['tab' => $tab], $part ? 'siteguardian-' . $part : null);
    }
}
