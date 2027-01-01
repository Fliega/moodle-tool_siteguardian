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
use tool_siteguardian\audit\cache_scanner;
use tool_siteguardian\audit\db_health;
use tool_siteguardian\audit\plugin_risk;
use tool_siteguardian\audit\plugin_scanner;
use tool_siteguardian\audit\snapshot_store;
use tool_siteguardian\lifecycle\log_archiver;
use tool_siteguardian\upgrade\orchestrator;

/**
 * Tab about plugins and the database.
 *
 * @package    tool_siteguardian
 * @copyright  2026 Fliega {@link http://fliega.com}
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
            'formurl' => self::link('/admin/tool/siteguardian/index.php', ['tab' => 'upgrade']),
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
            'caches' => self::caches(),
            'command' => 'php admin/tool/siteguardian/cli/orchestrate_upgrade.php --target='
                . plugin_scanner::branch_name($data['target']) . ' --backup-verified',
            'lastrun' => self::last_run(),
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
            'risk' => isset($row['risk']) ? self::risk($row) : null,
        ];
    }

    /**
     * The last run of the script for upgrades.
     *
     * @return array|null
     */
    private static function last_run(): ?array {
        $last = orchestrator::last();
        if (!$last || !$last['result']) {
            return null;
        }
        return [
            'text' => get_string('upgraderun_' . $last['result'], 'tool_siteguardian', (object) [
                'target' => plugin_scanner::branch_name((int) $last['target']), 'time' => self::date((int) $last['ended']),
                'duration' => format_time(max(1, $last['ended'] - $last['started'])),
            ]),
            'level' => ['done' => 'success', 'stopped' => 'warning', 'failed' => 'danger'][$last['result']],
        ];
    }

    /**
     * Risk of a plugin with its reasons.
     *
     * @param array $row
     * @return array
     */
    private static function risk(array $row): array {
        $risk = $row['risk'];
        $mayread = has_capability('moodle/site:config', \core\context\system::instance());
        $places = $mayread ? array_merge(...array_values($row['places'])) : [];
        return [
            'score' => $risk['score'],
            'name' => get_string('risklevel_' . $risk['level'], 'tool_siteguardian'),
            'level' => ['low' => 'success', 'medium' => 'warning', 'high' => 'danger', 'critical' => 'danger'][$risk['level']],
            'reasons' => plugin_risk::texts($risk),
            'hasreasons' => (bool) $risk['reasons'],
            'advice' => $risk['advice']
                ? get_string('risk_advice_' . $risk['advice'], 'tool_siteguardian', $row['usage'] ?? '?') : '',
            // Where to look is of use to administrators, and to an attacker as well.
            'places' => implode(', ', $places),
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
            'large' => array_map(
                fn($table) => get_string(
                    $table['changes'] ? 'finding_table_upgrade' : 'finding_table_large',
                    'tool_siteguardian',
                    (object) (['size' => display_size($table['bytes'])] + $table)
                ),
                $data['large'] ?? []
            ),
            'archive' => self::archive(),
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

    /**
     * Where the caches are.
     *
     * @return array Empty if there was no scan yet
     */
    private static function caches(): array {
        $data = snapshot_store::metrics('cache');
        if (!$data) {
            return [];
        }
        return [
            'problems' => array_values(array_unique(array_map(fn($finding) => $finding->message(), cache_scanner::assess($data)))),
            'stores' => array_map(fn($row) => [
                'name' => $row['name'],
                'kind' => get_string('cachekind_' . $row['kind'], 'tool_siteguardian'),
                'definitions' => $row['definitions'],
                'answer' => match (true) {
                    $row['ready'] === false => get_string('noanswer', 'tool_siteguardian'),
                    $row['latency'] !== null => get_string('milliseconds', 'tool_siteguardian', format_float($row['latency'], 2)),
                    default => '-',
                },
                'hits' => $row['hits'] === null ? '-' : $row['hits'] . ' %',
            ], $data['stores']),
            'nodes' => get_string(
                ($data['nodes']['many'] ? 'nodes_many' : 'nodes_one') . ($data['nodes']['sure'] ? '' : '_guess'),
                'tool_siteguardian'
            ),
            'locks' => $data['locks'],
            'cacheurl' => has_capability('moodle/site:config', \core\context\system::instance())
                ? self::link('/cache/admin.php') : '',
        ];
    }

    /**
     * Rows of the logs that were moved into files.
     *
     * @return array|null Null if there are none
     */
    private static function archive(): ?array {
        try {
            $files = log_archiver::files();
        } catch (\moodle_exception $e) {
            return null;
        }
        return $files ? [
            'files' => count($files),
            'rows' => array_sum(array_column($files, 'rows')),
            'size' => display_size(array_sum(array_column($files, 'bytes'))),
            'last' => self::date((int) reset($files)['created']),
        ] : null;
    }
}
