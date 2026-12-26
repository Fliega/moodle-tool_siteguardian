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
use tool_siteguardian\audit\snapshot_store;

/**
 * Sends a summary of the scans to a server that watches several sites. Off unless an administrator switches it on.
 *
 * The summary holds versions, counts and sizes. It has no names, no addresses, no texts and not the address of this site.
 *
 * @package    tool_siteguardian
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class telemetry {
    /** @var string Kind of snapshot with the last payload */
    private const TYPE = 'telemetry';

    /** @var int Smaller numbers of learners are left out, because they could be about single people */
    private const FEW = 5;

    /** @var string[] Metrics that are part of the summary */
    private const NAMES = [
        'last_scan_timestamp_seconds', 'adhoc_queue_depth', 'adhoc_oldest_age_seconds', 'stale_locks_total', 'missing_files_total',
        'plugins_incompatible_total', 'plugins_outdated_total', 'plugins_high_risk_total', 'far_reaching_rights_unreviewed_total',
        'config_drift_items_total', 'cache_stores_unreachable_total',
    ];

    /**
     * Whether it is switched on.
     *
     * @return bool
     */
    public static function is_enabled(): bool {
        return (bool) get_config('tool_siteguardian', 'saas_enabled');
    }

    /**
     * The summary.
     *
     * @return array
     */
    public static function payload(): array {
        global $CFG;
        $values = metrics::collect();
        $upgrade = snapshot_store::metrics('upgrade');
        $config = snapshot_store::metrics('config');
        $payload = [
            'schema' => 1,
            'instance' => self::instance(),
            'label' => (string) get_config('tool_siteguardian', 'saas_instance_label'),
            'time' => time(),
            'moodle' => ['release' => (string) $CFG->release, 'version' => (string) $CFG->version],
            'php' => PHP_VERSION,
            'plugin' => (string) get_config('tool_siteguardian', 'version'),
            'metrics' => [],
            'storage' => [],
            'failed_tasks' => [],
            'config_drift' => [
                'approved' => !empty($config['pinned']), 'items' => $config['items'] ?? 0, 'rights' => $config['rights'] ?? 0,
            ],
            'plugin_risk' => $upgrade['risks'] ?? (object) [],
            'exams' => self::exams(),
        ];
        foreach (self::NAMES as $name) {
            if (isset($values[$name])) {
                $payload['metrics'][$name] = $values[$name][0][1];
            }
        }
        foreach ($values['storage_bytes'] ?? [] as [$labels, $bytes]) {
            $payload['storage'][$labels['area']] = $bytes;
        }
        foreach ($values['failed_tasks_total'] ?? [] as [$labels, $count]) {
            $payload['failed_tasks'][self::task($labels['task_class'])] = $count;
        }
        foreach (['metrics', 'storage', 'failed_tasks'] as $name) {
            $payload[$name] = (object) $payload[$name];
        }
        return $payload;
    }

    /**
     * Random name of this site. It says nothing about the site, but stays the same.
     *
     * @return string
     */
    private static function instance(): string {
        $id = get_config('tool_siteguardian', 'instanceuuid');
        if (!$id) {
            $id = \core\uuid::generate();
            set_config('instanceuuid', $id, 'tool_siteguardian');
        }
        return $id;
    }

    /**
     * Name of a task. Classes of plugins that do not come with Moodle can name a school or a company, so they get a code.
     *
     * @param string $class
     * @return string
     */
    private static function task(string $class): string {
        [$component] = explode('\\', ltrim($class, '\\'));
        [$type, $name] = \core_component::normalize_component($component);
        $standard = $type === 'core' || in_array($name, \core_plugin_manager::standard_plugins_list($type) ?: [], true);
        return $standard ? ltrim($class, '\\') : 'additional:' . (new \tool_siteguardian\drift\redactor())->fingerprint($class);
    }

    /**
     * Busy steps of the forecast.
     *
     * @return array
     */
    private static function exams(): array {
        $forecast = exam_forecast::read();
        $steps = [];
        foreach ($forecast['buckets'] as $i => $count) {
            if ($count >= self::FEW) {
                $steps[] = [$forecast['start'] + $i * exam_forecast::STEP, $count];
            }
        }
        return $steps;
    }

    /**
     * What was sent last.
     *
     * @return array|null With "timecreated", and "body" and "result" in "metrics"
     */
    public static function last(): ?array {
        return snapshot_store::latest(self::TYPE);
    }

    /**
     * Sends the summary.
     *
     * @return array|null Result of sender::post(), null if this is switched off
     */
    public static function push(): ?array {
        if (!self::is_enabled()) {
            return null;
        }
        $url = trim((string) get_config('tool_siteguardian', 'saas_endpoint_url'));
        $token = secrets::get('saas_api_token');
        if ($token === '' || preg_match('/[^\x21-\x7e]/', $token)) {
            return ['ok' => false, 'status' => 0, 'error' => 'send_notoken'];
        }
        // Whoever changes the address must not get the token that was meant for another server.
        $host = (string) get_config('tool_siteguardian', 'saas_token_host');
        if (!secrets::is_forced('saas_api_token') && $host !== sender::host($url)) {
            return ['ok' => false, 'status' => 0, 'error' => 'send_otherhost'];
        }
        $body = json_encode(self::payload(), JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
        $result = sender::post($url, $body, ['Authorization: Bearer ' . $token]);
        snapshot_store::save(self::TYPE, ['body' => $body, 'result' => $result]);
        return $result;
    }
}
