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

use tool_siteguardian\audit\cache_scanner;
use tool_siteguardian\audit\exam_forecast;
use tool_siteguardian\audit\plugin_risk;
use tool_siteguardian\audit\queue_monitor;
use tool_siteguardian\audit\scan_runner;
use tool_siteguardian\audit\snapshot_store;
use tool_siteguardian\config;
use tool_siteguardian\staging\guard;

/**
 * Turns the results of the scans into findings.
 *
 * @package    tool_siteguardian
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class advisor {
    /** @var string[] Level of each result about a plugin; "ready" is not a finding */
    private const VERDICTS = [
        'missing' => finding::ERROR,
        'incompatible' => finding::ERROR,
        'dependency' => finding::ERROR,
        'pending' => finding::WARNING,
        'undeclared' => finding::WARNING,
    ];

    /**
     * Everything that needs attention now, from the stored results and a quick look at the queue. The most urgent comes first.
     *
     * @return finding[]
     */
    public static function current(): array {
        $sections = [];
        foreach (scan_runner::names() as $name) {
            $sections[$name] = snapshot_store::metrics($name);
        }
        $findings = [
            ...self::copy(),
            ...self::from_sections($sections),
            ...self::hints($sections),
            ...self::queue(queue_monitor::read()),
            ...exam_forecast::assess(exam_forecast::read(), time()),
        ];
        $order = array_flip([finding::ERROR, finding::WARNING, finding::NOTICE]);
        usort($findings, fn($a, $b) => $order[$a->level] <=> $order[$b->level]);
        return $findings;
    }

    /**
     * Whether this site is a copy that still holds the real people.
     *
     * @return finding[]
     */
    public static function copy(): array {
        return guard::is_raw_copy() ? [new finding('raw_copy', finding::ERROR, ['url' => guard::production()[0]])] : [];
    }

    /**
     * Findings in the results of scans.
     *
     * @param array $sections Results by name of the scan. A scan that did not run is null or empty
     * @param int $maxmissing So many missing files are accepted
     * @return finding[]
     */
    public static function from_sections(array $sections, int $maxmissing = 0): array {
        $sections = array_filter($sections);
        return [
            ...self::upgrade($sections['upgrade'] ?? []),
            ...self::database($sections['database'] ?? []),
            ...self::storage($sections['storage'] ?? [], $maxmissing),
            ...self::security($sections['security'] ?? []),
            ...self::tasks($sections['tasks'] ?? []),
            ...self::config($sections['config'] ?? []),
            ...cache_scanner::assess($sections['cache'] ?? []),
        ];
    }

    /**
     * Findings about plugins and the requirements of the server.
     *
     * @param array $report
     * @return finding[]
     */
    private static function upgrade(array $report): array {
        $findings = [];
        foreach ($report['plugins'] ?? [] as $row) {
            $values = ['component' => $row['component']];
            $path = $row['path'] ?? '';
            if (isset(self::VERDICTS[$row['verdict']])) {
                $findings[] = new finding('plugin_' . $row['verdict'], self::VERDICTS[$row['verdict']], $values, $path);
            }
            if ($row['drift']) {
                $values['details'] = implode('; ', array_slice($row['drift'], 0, 3));
                $values['count'] = count($row['drift']);
                $findings[] = new finding('schema_drift', finding::ERROR, $values, $path);
            }
            $risk = $row['risk'] ?? null;
            if ($risk && in_array($risk['level'], ['high', 'critical'], true)) {
                $reasons = implode('; ', plugin_risk::texts($risk));
                $advice = get_string('risk_advice_' . $risk['advice'], 'tool_siteguardian', $row['usage'] ?? '?');
                $findings[] = new finding(
                    'plugin_risk',
                    finding::ERROR,
                    ['component' => $row['component'], 'score' => $risk['score'], 'details' => $reasons, 'advice' => $advice],
                    $path
                );
            } else if (isset($risk['reasons']['age']) || isset($risk['reasons']['deprecated'])) {
                $kind = isset($risk['reasons']['deprecated']) ? 'deprecated' : 'age';
                $details = get_string('risk_' . $kind, 'tool_siteguardian', $risk['reasons'][$kind][1]);
                $findings[] = new finding('plugin_abandoned', finding::WARNING, $values + ['reason' => $details], $path);
            }
            if ($row['update']) {
                $findings[] = new finding('plugin_update', finding::WARNING, $values, $path);
            }
        }
        $environment = $report['environment'] ?? ['known' => true, 'problems' => []];
        if (!$environment['known']) {
            $target = \tool_siteguardian\audit\plugin_scanner::branch_name((int) $report['target']);
            $findings[] = new finding('env_unknown', finding::WARNING, ['target' => $target]);
        }
        foreach ($environment['problems'] as $problem) {
            $findings[] = new finding(
                $problem['required'] ? 'env_required' : 'env_recommended',
                $problem['required'] ? finding::ERROR : finding::WARNING,
                ['name' => $problem['name'] . ($problem['needed'] === '' ? '' : get_string('env_versions', 'tool_siteguardian', [
                    'needed' => $problem['needed'], 'current' => $problem['current'] ?: '-',
                ]))]
            );
        }
        return $findings;
    }

    /**
     * Findings about the database.
     *
     * @param array $report
     * @return finding[]
     */
    private static function database(array $report): array {
        $findings = [];
        $tables = [...$report['wrongengine'] ?? [], ...$report['wrongcollation'] ?? []];
        if ($tables) {
            $values = ['count' => count($tables), 'details' => implode(', ', array_slice($tables, 0, 5))];
            $findings[] = new finding('database_tables', finding::WARNING, $values);
        }
        foreach ($report['large'] ?? [] as $table) {
            $values = ['name' => $table['name'], 'rows' => $table['rows'], 'size' => display_size($table['bytes'])];
            $findings[] = $table['changes']
                ? new finding('table_upgrade', finding::WARNING, $values + ['minutes' => $table['minutes']])
                : new finding('table_large', finding::NOTICE, $values);
        }
        if (!empty($report['log']['advice'])) {
            $findings[] = new finding('log_size', finding::WARNING, ['count' => $report['log']['rows']]);
        }
        return $findings;
    }

    /**
     * Findings about files.
     *
     * @param array $report
     * @param int $maxmissing
     * @return finding[]
     */
    private static function storage(array $report, int $maxmissing): array {
        $count = $report['missing']['found'] ?? 0;
        return $count > $maxmissing ? [new finding('missing_files', finding::ERROR, ['count' => $count])] : [];
    }

    /**
     * Findings about rights.
     *
     * @param array $report
     * @return finding[]
     */
    private static function security(array $report): array {
        $findings = [];
        $levels = ['openroles' => finding::ERROR, 'drift' => finding::WARNING, 'dormant' => finding::WARNING];
        $rules = ['openroles' => 'open_roles', 'drift' => 'new_rights', 'dormant' => 'unused_rights'];
        foreach ($rules as $name => $rule) {
            if (!empty($report[$name])) {
                $findings[] = new finding($rule, $levels[$name], ['count' => $report[$name]]);
            }
        }
        return $findings;
    }

    /**
     * Changes of the configuration since it was approved.
     *
     * @param array $report
     * @return finding[]
     */
    private static function config(array $report): array {
        if (empty($report['items'])) {
            return [];
        }
        $findings = [];
        $settings = $report['items'] - $report['rights'];
        if ($report['rights']) {
            $level = $report['important'] ? finding::ERROR : finding::WARNING;
            // The mark tells one set of changes from another, also when their number is the same.
            $mark = sha1(implode('|', $report['names']));
            $findings[] = new finding('rights_drift', $level, ['count' => $report['rights'], 'mark' => $mark]);
        }
        if ($settings) {
            $findings[] = new finding('config_drift', finding::WARNING, ['count' => $settings]);
        }
        return $findings;
    }

    /**
     * Findings about tasks.
     *
     * @param array $report
     * @return finding[]
     */
    private static function tasks(array $report): array {
        return empty($report['critical'])
            ? []
            : [new finding('failing_tasks', finding::WARNING, ['count' => $report['critical'], 'days' => $report['days']])];
    }

    /**
     * Findings about tasks that wait and locks that nobody gives back.
     *
     * @param array $queue Result of queue_monitor::read()
     * @return finding[]
     */
    public static function queue(array $queue): array {
        $findings = [];
        $limit = config::number('alertqueueage');
        if ($limit >= 0 && $queue['oldest'] > $limit) {
            $values = ['count' => $queue['depth'], 'minutes' => intdiv($queue['oldest'], MINSECS)];
            $findings[] = new finding('queue_age', finding::WARNING, $values);
        }
        $limit = config::number('alertqueuedepth');
        if ($limit >= 0 && $queue['depth'] > $limit) {
            $findings[] = new finding('queue_depth', finding::WARNING, ['count' => $queue['depth']]);
        }
        if ($queue['stale']) {
            $findings[] = new finding('stale_locks', finding::WARNING, ['count' => $queue['stale']]);
        }
        return $findings;
    }

    /**
     * Hints for people. A pipeline has no use for them.
     *
     * @param array $sections
     * @return finding[]
     */
    private static function hints(array $sections): array {
        $findings = [];
        $storage = $sections['storage'];
        $share = !empty($storage['physical']) ? (int) round(100 * $storage['reclaimable'] / $storage['physical']) : 0;
        if ($share >= config::number('storagewarning')) {
            $values = ['size' => display_size($storage['reclaimable']), 'share' => $share];
            $findings[] = new finding('reclaimable', finding::NOTICE, $values);
        }
        if ($sections['security'] && !$sections['security']['baseline']) {
            $findings[] = new finding('not_reviewed', finding::NOTICE, ['count' => $sections['security']['assignments']]);
        }
        if ($sections['config'] && !$sections['config']['pinned']) {
            $findings[] = new finding('config_open', finding::NOTICE);
        }
        $delivery = json_decode((string) get_config('tool_siteguardian', 'lastdelivery'), true);
        if ($delivery && !$delivery['ok']) {
            $findings[] = new finding('webhook_failed', finding::WARNING, ['time' => userdate($delivery['time'])]);
        }
        $overdue = array_keys(snapshot_store::overdue());
        if ($overdue) {
            $findings[] = new finding('scan_missing', finding::WARNING, ['parts' => implode(', ', $overdue)]);
        }
        $oldest = snapshot_store::oldest();
        if ($oldest && $oldest < time() - 3 * DAYSECS) {
            $findings[] = new finding('scan_old', finding::WARNING, ['time' => userdate($oldest)]);
        }
        return $findings;
    }
}
