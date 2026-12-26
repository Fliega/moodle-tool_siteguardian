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

namespace tool_siteguardian\audit;

use core_cache\config as cache_config;
use core_cache\definition;
use core_cache\store;
use tool_siteguardian\advice\finding;

/**
 * Checks where Moodle keeps its caches and locks. The wrong place makes a site slow, or lets several web servers contradict each
 * other, without any error message.
 *
 * @package    tool_siteguardian
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class cache_scanner {
    /** @var string[] What is known about the types of stores */
    private const KINDS = [
        'redis' => 'shared', 'memcached' => 'shared', 'mongodb' => 'shared', 'file' => 'disk', 'apcu' => 'local',
        'session' => 'session', 'static' => 'request',
    ];

    /** @var float Milliseconds from which an answer over the network is slow */
    private const SLOW = 5.0;

    /** @var string[] File systems that several servers share */
    private const NETWORK = '/^(fuse\.)?(nfs|cifs|smb|gluster|ceph|lustre|beegfs|ocfs|gfs|efs|s3|sshfs)/';

    /**
     * Checks everything.
     *
     * @return array
     */
    public static function scan(): array {
        $config = cache_config::instance();
        $default = [];
        foreach ($config->get_mode_mappings() as $mapping) {
            $default[$mapping['mode']] ??= $mapping['store'];
        }
        $used = self::used($config, $default);
        $stores = [];
        foreach ($config->get_all_stores() as $name => $details) {
            if (isset($used[$name])) {
                $stores[] = self::store($name, $details, $used[$name]);
            }
        }
        return [
            'stores' => $stores,
            'application' => $default[store::MODE_APPLICATION] ?? '',
            'session' => $default[store::MODE_SESSION] ?? '',
            'locks' => self::locks(),
            'nodes' => self::nodes(),
        ];
    }

    /**
     * How many definitions each store holds, and how many of them must be the same on all servers.
     *
     * @param cache_config $config
     * @param string[] $default Store of each mode
     * @return array[]
     */
    private static function used(cache_config $config, array $default): array {
        $stores = [];
        foreach ($config->get_definition_mappings() as $mapping) {
            $stores[$mapping['definition']][] = $mapping['store'];
        }
        $used = [];
        foreach ($config->get_definitions() as $id => $definition) {
            $names = $stores[$id] ?? array_filter([$default[$definition['mode']] ?? null]);
            // A definition with two stores has a fast local one in front, which Moodle keeps up to date by itself.
            $final = end($names);
            foreach ($names as $name) {
                $used[$name] ??= ['definitions' => 0, 'shared' => 0];
                $used[$name]['definitions']++;
                $needsshared = $definition['mode'] === store::MODE_APPLICATION && empty($definition['canuselocalstore']);
                $used[$name]['shared'] += (int) ($name === $final && $needsshared);
            }
        }
        return $used;
    }

    /**
     * State of one store. Its address and password are not part of the result.
     *
     * @param string $name
     * @param array $details
     * @param int[] $used
     * @return array
     */
    private static function store(string $name, array $details, array $used): array {
        $kind = self::KINDS[$details['plugin']] ?? 'other';
        $row = ['name' => $name, 'plugin' => $details['plugin'], 'kind' => $kind];
        $row += ['ready' => true, 'latency' => null, 'hits' => null];
        $row += $used;
        if ($kind === 'local' && CLI_SCRIPT) {
            // The memory of the web server cannot be seen from the command line.
            $row['ready'] = null;
            return $row;
        }
        if (in_array($kind, ['session', 'request'], true)) {
            return $row;
        }
        try {
            $class = $details['class'];
            $instance = $class::are_requirements_met() ? new $class($details['name'], $details['configuration']) : null;
            $row['ready'] = $instance && $instance->is_ready();
            if ($row['ready'] && $instance::is_supported_mode(store::MODE_APPLICATION)) {
                $row['latency'] = self::latency($instance);
            }
            if ($row['ready'] && $details['plugin'] === 'redis') {
                $row['hits'] = self::hits($details['configuration']);
            }
        } catch (\Throwable $e) {
            $row['ready'] = false;
        }
        return $row;
    }

    /**
     * Milliseconds for writing and reading a small value.
     *
     * @param store $instance
     * @return float|null
     */
    private static function latency(store $instance): ?float {
        $instance->initialise(definition::load_adhoc(store::MODE_APPLICATION, 'tool_siteguardian', 'probe'));
        $key = 'probe' . random_string(12);
        $times = [];
        for ($i = 0; $i < 5; $i++) {
            $start = hrtime(true);
            $instance->set($key, $i);
            if ((int) $instance->get($key) !== $i) {
                return null;
            }
            $times[] = (hrtime(true) - $start) / 1e6;
        }
        $instance->delete($key);
        sort($times);
        return round($times[2], 2);
    }

    /**
     * Share of questions that a simple Redis server could answer from its memory since it was started.
     *
     * @param array $configuration
     * @return int|null Per cent, or null if this is not known
     */
    private static function hits(array $configuration): ?int {
        $server = trim((string) ($configuration['server'] ?? ''));
        if (!class_exists('Redis') || !empty($configuration['clustermode']) || !empty($configuration['encryption'])) {
            return null;
        }
        try {
            $redis = new \Redis();
            $socket = str_starts_with($server, '/') || str_starts_with($server, 'unix://');
            [$host, $port] = $socket ? [$server, 0] : explode(':', $server . ':6379');
            $redis->connect($host, (int) $port, 1.0);
            if (!empty($configuration['password'])) {
                $redis->auth($configuration['password']);
            }
            $info = $redis->info('stats');
            $redis->close();
            $total = ($info['keyspace_hits'] ?? 0) + ($info['keyspace_misses'] ?? 0);
            return $total > 1000 ? (int) round(100 * $info['keyspace_hits'] / $total) : null;
        } catch (\Throwable $e) {
            return null;
        }
    }

    /**
     * Kind of locks.
     *
     * @return string
     */
    private static function locks(): string {
        $class = \core\lock\lock_config::get_lock_factory_class();
        return preg_replace('/_lock_factory$/', '', substr($class, (int) strrpos('\\' . $class, '\\')));
    }

    /**
     * Whether several servers run this site.
     *
     * @return array "many" and "sure", which is true if a person has set it
     */
    private static function nodes(): array {
        $setting = get_config('tool_siteguardian', 'cachenodes');
        if (in_array($setting, ['one', 'many'], true)) {
            return ['many' => $setting === 'many', 'sure' => true];
        }
        return ['many' => self::has_several_hosts() || self::is_on_network(), 'sure' => false];
    }

    /**
     * Whether tasks ran on two hosts during the same time. A container gets a new name with each start, so names alone say nothing.
     *
     * @return bool
     */
    private static function has_several_hosts(): bool {
        global $DB;
        $hosts = $DB->get_records_sql(
            "SELECT hostname, MIN(timestart) AS first, MAX(timestart) AS last
               FROM {task_log}
              WHERE timestart > ? AND hostname IS NOT NULL AND hostname <> ''
           GROUP BY hostname
           ORDER BY MIN(timestart)",
            [time() - DAYSECS],
            0,
            50
        );
        $end = 0.0;
        foreach ($hosts as $host) {
            if ((float) $host->first < $end) {
                return true;
            }
            $end = max($end, (float) $host->last);
        }
        return false;
    }

    /**
     * Whether the data folder is on a network drive.
     *
     * @return bool
     */
    private static function is_on_network(): bool {
        global $CFG;
        $mounts = @file('/proc/mounts', FILE_IGNORE_NEW_LINES) ?: [];
        $path = (realpath($CFG->dataroot) ?: $CFG->dataroot) . '/';
        $best = '';
        $type = '';
        foreach ($mounts as $line) {
            [, $folder, $system] = explode(' ', $line) + ['', '', ''];
            if (str_starts_with($path, rtrim($folder, '/') . '/') && strlen($folder) >= strlen($best)) {
                [$best, $type] = [$folder, $system];
            }
        }
        return (bool) preg_match(self::NETWORK, $type);
    }

    /**
     * Findings in a result.
     *
     * @param array $report
     * @return finding[]
     */
    public static function assess(array $report): array {
        if (!$report) {
            return [];
        }
        $findings = [];
        $many = $report['nodes']['many'];
        foreach ($report['stores'] as $row) {
            $values = ['name' => $row['name'], 'plugin' => $row['plugin']];
            if ($row['ready'] === false) {
                $findings[] = new finding('cache_unreachable', finding::ERROR, $values);
            } else if ($many && $row['kind'] === 'local' && $row['shared']) {
                $findings[] = new finding('cache_local', finding::ERROR, $values + ['definitions' => $row['shared']]);
            } else if ($row['kind'] === 'shared' && $row['latency'] !== null && $row['latency'] > self::SLOW) {
                $findings[] = new finding('cache_latency', finding::WARNING, $values + ['time' => $row['latency']]);
            }
            if ($row['kind'] === 'disk' && $row['name'] === $report['application']) {
                $findings[] = new finding('cache_slow', $many ? finding::WARNING : finding::NOTICE, $values);
            }
        }
        if ($many && $report['locks'] === 'file') {
            $findings[] = new finding('lock_files', finding::WARNING);
        }
        return $findings;
    }
}
