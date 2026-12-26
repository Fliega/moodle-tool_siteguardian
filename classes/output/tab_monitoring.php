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
use tool_siteguardian\integration\metrics;
use tool_siteguardian\integration\telemetry;
use tool_siteguardian\integration\webhook;

/**
 * Tab about everything that connects the plugin with other systems: monitoring, messages, pipelines and the summary for a fleet.
 *
 * @package    tool_siteguardian
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class tab_monitoring extends tab {
    /** @var string[] Commands for pipelines, by the name of their description */
    private const COMMANDS = [
        'upgrade' => 'upgrade_check.php --target=5.3 --strict --format=github',
        'audit' => 'audit.php --strict --format=sarif',
        'policies' => 'policies.php --import=policies.json --dry-run --fail-on-warn',
        'config' => 'config_snapshot.php --diff=config-baseline.json --strict --format=github',
        'staging' => 'sanitize_for_staging.php --target-wwwroot=https://staging.example.edu --dry-run',
        'exams' => 'concurrency_forecast.php --hours=48 --format=json',
    ];

    #[\Override]
    public function export_for_template(renderer_base $output): array {
        $context = \core\context\system::instance();
        $canconnect = has_capability('tool/siteguardian:manageintegrations', $context);
        $enabled = (bool) get_config('tool_siteguardian', 'metricsenabled');
        $url = self::link('/admin/tool/siteguardian/metrics.php');
        $last = $canconnect ? telemetry::last() : null;
        $commands = [];
        foreach (self::COMMANDS as $name => $command) {
            $commands[] = [
                'name' => get_string('command_' . $name, 'tool_siteguardian'),
                'command' => 'php admin/tool/siteguardian/cli/' . $command,
            ];
        }
        return [
            'canconnect' => $canconnect,
            'settingsurl' => has_capability('moodle/site:config', $context)
                ? self::link('/admin/settings.php', ['section' => 'tool_siteguardian_settings']) : '',
            'metricson' => $enabled && metrics::has_token(),
            'metricsenabled' => $enabled,
            'hastoken' => metrics::has_token(),
            'metricsurl' => $url,
            'scrape' => self::scrape($url),
            'webhook' => webhook::is_ready(),
            'delivery' => self::result(json_decode((string) get_config('tool_siteguardian', 'lastdelivery'), true)),
            'commands' => $commands,
            'telemetry' => telemetry::is_enabled(),
            'payload' => $canconnect ? self::pretty(json_encode(telemetry::payload())) : '',
            'sent' => $last ? self::pretty($last['metrics']['body']) : '',
            'sentresult' => $last ? self::result($last['metrics']['result'] + ['time' => $last['timecreated']]) : null,
        ];
    }

    /**
     * What happened to a message.
     *
     * @param array|null $result
     * @return array|null
     */
    private static function result(?array $result): ?array {
        return $result ? [
            'ok' => $result['ok'],
            'time' => self::date((int) $result['time']),
            'text' => get_string($result['error'] ?: 'send_ok', 'tool_siteguardian', $result['status']),
        ] : null;
    }

    /**
     * JSON that people can read.
     *
     * @param string $json
     * @return string
     */
    private static function pretty(string $json): string {
        return json_encode(json_decode($json), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    /**
     * Entry for the configuration of Prometheus.
     *
     * @param string $url
     * @return string
     */
    private static function scrape(string $url): string {
        $parts = parse_url($url);
        $target = $parts['host'] . (isset($parts['port']) ? ':' . $parts['port'] : '');
        return "- job_name: moodle_siteguardian\n  scheme: {$parts['scheme']}\n  metrics_path: {$parts['path']}\n"
            . "  scrape_interval: 60s\n  authorization:\n    credentials_file: /etc/prometheus/siteguardian.token\n"
            . "  static_configs:\n    - targets: ['$target']";
    }
}
