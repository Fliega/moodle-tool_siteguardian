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

namespace tool_siteguardian\output;

use renderer_base;
use tool_siteguardian\audit\db_health;
use tool_siteguardian\audit\plugin_scanner;
use tool_siteguardian\audit\snapshot_store;

/**
 * Tab about plugins and the database.
 *
 * @package    tool_siteguardian
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class tab_upgrade extends tab {
    /** @var string[] Colour of each result */
    private const LEVELS = [
        'ready' => 'success', 'undeclared' => 'warning', 'pending' => 'warning',
        'incompatible' => 'danger', 'dependency' => 'danger', 'missing' => 'danger',
    ];

    #[\Override]
    public function export_for_template(renderer_base $output): array {
        $data = snapshot_store::metrics('upgrade');
        if (!$data) {
            return ['hasscan' => false];
        }
        $environment = $data['environment'];
        return [
            'hasscan' => true,
            'target' => plugin_scanner::branch_name($data['target']),
            'targets' => array_map(fn($branch) => [
                'value' => $branch,
                'name' => plugin_scanner::branch_name($branch),
                'selected' => $branch === $data['target'],
            ], plugin_scanner::targets()),
            'formurl' => self::link('/admin/tool/siteguardian/index.php'),
            'sesskey' => sesskey(),
            'plugins' => array_map([self::class, 'plugin'], $data['plugins']),
            'hasplugins' => (bool) $data['plugins'],
            'summary' => get_string('upgrade_summary', 'tool_siteguardian', (object) $data),
            'envunknown' => !$environment['known'],
            'envpassed' => $environment['known'] && $environment['passed'],
            'envfailed' => $environment['known'] && !$environment['passed'],
            'envadvice' => $environment['passed'] && $environment['problems'],
            'envproblems' => $environment['problems'],
            'pluginsurl' => self::link('/admin/plugins.php'),
            'exportplugins' => self::link('/admin/tool/siteguardian/export.php', ['report' => 'plugins', 'sesskey' => sesskey()]),
            'exportprivacy' => self::link('/admin/tool/siteguardian/export.php', ['report' => 'privacy', 'sesskey' => sesskey()]),
            'database' => self::database(),
            'config' => self::config_changes(false),
        ];
    }

    /**
     * A plugin.
     *
     * @param array $row
     * @return array
     */
    private static function plugin(array $row): array {
        return [
            'component' => $row['component'],
            'name' => $row['name'],
            'release' => $row['release'],
            'usage' => $row['usage'] ?? get_string('usage_unknown', 'tool_siteguardian'),
            'unused' => $row['usage'] === 0,
            'supported' => $row['supported'] ?: '-',
            'verdict' => get_string('verdict_' . $row['verdict'], 'tool_siteguardian'),
            'level' => self::LEVELS[$row['verdict']],
            'privacy' => get_string('privacy_' . $row['privacy'], 'tool_siteguardian'),
            'noprivacy' => $row['privacy'] === 'none',
            'update' => $row['update'],
            'drift' => $row['drift'],
            'hasdrift' => (bool) $row['drift'],
        ];
    }

    /**
     * The database.
     *
     * @return array
     */
    private static function database(): array {
        $data = snapshot_store::metrics('database');
        if (!$data) {
            return [];
        }
        $log = $data['log'];
        return [
            'supported' => $data['supported'],
            'encoding' => $data['encoding'],
            'tablecount' => $data['tablecount'],
            'size' => display_size($data['bytes']),
            'tables' => array_map(fn($table) => ['size' => display_size($table['bytes'])] + $table, $data['tables']),
            'wrongengine' => implode(', ', array_slice($data['wrongengine'], 0, 20)),
            'wrongcollation' => implode(', ', array_slice($data['wrongcollation'], 0, 20)),
            'logrows' => $log['rows'],
            'logsize' => display_size($log['bytes']),
            'logoldest' => self::date($log['oldest']),
            'loglifetime' => $log['lifetime']
                ? get_string('numdays', '', $log['lifetime'])
                : get_string('log_forever', 'tool_siteguardian'),
            'logadvice' => $log['advice'] ? get_string('log_advice', 'tool_siteguardian', db_health::LOGDAYS) : '',
            'logurl' => self::link('/admin/settings.php', ['section' => 'logsettingstandard']),
        ];
    }
}
