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

namespace tool_siteguardian\integration;

use tool_siteguardian\audit\exam_forecast;
use tool_siteguardian\audit\queue_monitor;
use tool_siteguardian\audit\snapshot_store;
use tool_siteguardian\lifecycle\audit_log;

/**
 * Numbers for a monitoring system in the text format of Prometheus.
 *
 * They come from the stored results of the scans and from three small counts, so asking often does not load the database.
 *
 * @package    tool_siteguardian
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class metrics {
    /** @var string Beginning of each name */
    private const PREFIX = 'moodle_siteguardian_';

    /** @var string[] What each number means */
    private const HELP = [
        'last_scan_timestamp_seconds' => 'Time of the last complete scan',
        'failed_tasks_total' => 'Failures of tasks that are not solved yet, by class',
        'adhoc_queue_depth' => 'Ad hoc tasks that could run now',
        'adhoc_oldest_age_seconds' => 'Seconds that the oldest of them waits',
        'stale_locks_total' => 'Locks and tasks that were never finished',
        'storage_bytes' => 'Size of files by area; filedir is the space on the disk',
        'missing_files_total' => 'Files whose content is gone',
        'plugins_incompatible_total' => 'Plugins that do not support the next version of Moodle',
        'plugins_outdated_total' => 'Plugins with a newer release',
        'plugins_high_risk_total' => 'Plugins with a high or critical risk score',
        'far_reaching_rights_unreviewed_total' => 'Far-reaching rights that nobody has reviewed',
        'config_drift_items_total' => 'Differences from the approved configuration',
        'cache_stores_unreachable_total' => 'Cache stores in use that do not answer',
        'exam_peak_attempts' => 'Largest expected number of learners in quizzes at the same time in the next 72 hours',
        'exam_peak_timestamp_seconds' => 'Start of that time',
    ];

    /**
     * Creates a token. Only its hash is kept.
     *
     * @param int $userid
     * @return string The token, which cannot be shown again
     */
    public static function create_token(int $userid): string {
        $token = random_string(48);
        set_config('metrics_token', hash('sha256', $token), 'tool_siteguardian');
        audit_log::add('metrics_token', 'Token for monitoring created', 0, 0, false, $userid);
        return $token;
    }

    /**
     * Deletes the token, which closes the endpoint.
     *
     * @param int $userid
     */
    public static function revoke_token(int $userid): void {
        unset_config('metrics_token', 'tool_siteguardian');
        audit_log::add('metrics_token', 'Token for monitoring deleted', 0, 0, false, $userid);
    }

    /**
     * Whether there is a token.
     *
     * @return bool
     */
    public static function has_token(): bool {
        return (bool) get_config('tool_siteguardian', 'metrics_token');
    }

    /**
     * Decides about a request.
     *
     * @param string $header Content of the header "Authorization"
     * @param string $address Address of the caller
     * @return int Status: 200, 401, 403, or 404 as long as nobody has switched this on
     */
    public static function authorise(string $header, string $address): int {
        $hash = (string) get_config('tool_siteguardian', 'metrics_token');
        if (!get_config('tool_siteguardian', 'metricsenabled') || !preg_match('/^[0-9a-f]{64}$/', $hash)) {
            return 404;
        }
        $allowed = trim((string) get_config('tool_siteguardian', 'metricsips'));
        if ($allowed !== '' && !\core\ip_utils::is_ip_in_subnet_list($address, $allowed)) {
            return 403;
        }
        $token = preg_match('/^Bearer ([A-Za-z0-9]{20,200})$/i', trim($header), $match) ? $match[1] : '';
        return hash_equals($hash, hash('sha256', $token)) ? 200 : 401;
    }

    /**
     * The header "Authorization", which some servers pass on under other names.
     *
     * @return string
     */
    public static function header(): string {
        foreach (['HTTP_AUTHORIZATION', 'REDIRECT_HTTP_AUTHORIZATION'] as $name) {
            if (!empty($_SERVER[$name])) {
                return (string) $_SERVER[$name];
            }
        }
        $headers = function_exists('getallheaders') ? array_change_key_case(getallheaders()) : [];
        return (string) ($headers['authorization'] ?? '');
    }

    /**
     * Values by name. Numbers that nobody has measured yet are left out, because 0 would mean that all is well.
     *
     * @return array[] Lists of labels and value
     */
    public static function collect(): array {
        $names = ['storage', 'tasks', 'upgrade', 'security', 'config', 'cache'];
        $data = array_combine($names, array_map([snapshot_store::class, 'metrics'], $names));
        $queue = queue_monitor::read();
        $values = [
            'adhoc_queue_depth' => $queue['depth'],
            'adhoc_oldest_age_seconds' => $queue['oldest'],
            'stale_locks_total' => $queue['stale'],
        ];
        if ($oldest = snapshot_store::oldest(true)) {
            $values['last_scan_timestamp_seconds'] = $oldest;
        }
        if ($data['storage']) {
            $values['missing_files_total'] = $data['storage']['missing']['found'];
        }
        if ($data['upgrade']) {
            $plugins = $data['upgrade']['plugins'];
            $bad = ['missing', 'incompatible', 'dependency'];
            $isbad = fn($row) => in_array($row['verdict'], $bad, true);
            $values['plugins_incompatible_total'] = count(array_filter($plugins, $isbad));
            $values['plugins_outdated_total'] = count(array_filter($plugins, fn($row) => $row['update']));
            if (isset($data['upgrade']['risks'])) {
                $values['plugins_high_risk_total'] = $data['upgrade']['risks']['high'] + $data['upgrade']['risks']['critical'];
            }
        }
        if ($data['security']) {
            $name = $data['security']['baseline'] ? 'drift' : 'assignments';
            $values['far_reaching_rights_unreviewed_total'] = $data['security'][$name];
        }
        if (!empty($data['config']['pinned'])) {
            $values['config_drift_items_total'] = $data['config']['items'];
        }
        if ($data['cache']) {
            $silent = array_filter($data['cache']['stores'], fn($row) => $row['ready'] === false);
            $values['cache_stores_unreachable_total'] = count($silent);
        }
        $peak = exam_forecast::read()['peak'];
        $values['exam_peak_attempts'] = $peak['count'];
        if ($peak['count']) {
            $values['exam_peak_timestamp_seconds'] = $peak['start'];
        }
        $result = array_map(fn($value) => [[[], (int) $value]], $values);
        foreach ($data['tasks']['classes'] ?? [] as $class => $count) {
            $result['failed_tasks_total'][] = [['task_class' => $class], $count];
        }
        foreach ($data['storage']['areabytes'] ?? [] as $area => $bytes) {
            $result['storage_bytes'][] = [['area' => $area], $bytes];
        }
        return $result;
    }

    /**
     * The page for the monitoring system.
     *
     * @return string
     */
    public static function render(): string {
        $cache = \cache::make('tool_siteguardian', 'metrics');
        $text = $cache->get('text');
        if ($text !== false) {
            return $text;
        }
        $text = '';
        $values = self::collect();
        foreach (self::HELP as $name => $help) {
            if (!isset($values[$name])) {
                continue;
            }
            $text .= '# HELP ' . self::PREFIX . "$name $help\n# TYPE " . self::PREFIX . "$name gauge\n";
            foreach ($values[$name] as [$labels, $value]) {
                $text .= self::PREFIX . $name . self::labels($labels) . " $value\n";
            }
        }
        $cache->set('text', $text);
        return $text;
    }

    /**
     * Labels of a number. A quotation mark or a new line in a value could otherwise add numbers of its own.
     *
     * @param string[] $labels
     * @return string
     */
    public static function labels(array $labels): string {
        $parts = [];
        foreach ($labels as $name => $value) {
            $parts[] = $name . '="' . strtr($value, ['\\' => '\\\\', '"' => '\"', "\n" => '\n', "\r" => '']) . '"';
        }
        return $parts ? '{' . implode(',', $parts) . '}' : '';
    }
}
