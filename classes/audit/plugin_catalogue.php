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

/**
 * What is known about the releases of plugins. It comes from the update check of Moodle, or from a file for sites without access to
 * the internet. The site never asks another server for this.
 *
 * @package    tool_siteguardian
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class plugin_catalogue {
    /** @var string Kind of file */
    private const FORMAT = 'siteguardian-plugins';

    /** @var string Kind of snapshot */
    private const TYPE = 'catalogue';

    /** @var int Largest file in bytes */
    public const MAXBYTES = 5 * 1024 * 1024;

    /**
     * Reads and checks a file.
     *
     * @param string $text
     * @return array[] Entries by component
     */
    public static function read(string $text): array {
        if (strlen($text) > self::MAXBYTES) {
            throw new \moodle_exception('error_file_size', 'tool_siteguardian', '', display_size(self::MAXBYTES));
        }
        try {
            $data = json_decode($text, true, 8, JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            throw new \moodle_exception('error_file_json', 'tool_siteguardian', '', $e->getMessage());
        }
        $isvalid = is_array($data) && ($data['format'] ?? '') === self::FORMAT && ($data['version'] ?? 0) === 1
            && is_array($data['plugins'] ?? null);
        if (!$isvalid) {
            throw new \moodle_exception('error_file_format', 'tool_siteguardian', '', self::FORMAT . ' 1');
        }
        $entries = [];
        foreach ($data['plugins'] as $component => $entry) {
            $component = (string) $component;
            $date = is_array($entry) ? ($entry['released'] ?? '') : '';
            $time = is_string($date) && preg_match('/^\d{4}-\d\d-\d\d$/', $date) ? strtotime($date . ' UTC') : false;
            $isfine = clean_param($component, PARAM_COMPONENT) === $component && $component !== ''
                && $time && $time < time() + DAYSECS
                && is_bool($entry['deprecated'] ?? false) && !array_diff(array_keys($entry), ['released', 'deprecated']);
            if (!$isfine) {
                $name = clean_param($component, PARAM_ALPHANUMEXT);
                throw new \moodle_exception('error_file_fields', 'tool_siteguardian', '', $name);
            }
            $entries[$component] = ['released' => $time, 'deprecated' => $entry['deprecated'] ?? false];
        }
        return $entries;
    }

    /**
     * Keeps the entries of a file.
     *
     * @param array[] $entries
     */
    public static function import(array $entries): void {
        snapshot_store::save(self::TYPE, $entries);
    }

    /**
     * What this site knows about its additional plugins, as a file for a site without access to the internet.
     *
     * @return array
     */
    public static function export(): array {
        $plugins = [];
        foreach (\core_plugin_manager::instance()->get_plugins() as $list) {
            foreach ($list as $plugin) {
                $entry = $plugin->is_standard() ? null : self::entry($plugin);
                if ($entry && $entry['released']) {
                    $plugins[$plugin->component] = ['released' => gmdate('Y-m-d', $entry['released'])] + $entry;
                }
            }
        }
        ksort($plugins);
        return ['format' => self::FORMAT, 'version' => 1, 'plugins' => (object) $plugins];
    }

    /**
     * Time of the last release of a plugin. Version numbers of plugins start with a date.
     *
     * @param \core\plugininfo\base $plugin
     * @return array "released" is 0 if it is not known
     */
    public static function entry(\core\plugininfo\base $plugin): array {
        $entry = snapshot_store::metrics(self::TYPE)[$plugin->component] ?? ['released' => 0, 'deprecated' => false];
        $versions = [$plugin->versiondisk, $plugin->versiondb];
        foreach ($plugin->available_updates() ?: [] as $update) {
            $versions[] = $update->version;
        }
        foreach ($versions as $version) {
            if (preg_match('/^(20[0-4]\d)(0[1-9]|1[0-2])([0-2]\d|3[01])\d\d/', (string) $version, $match)) {
                $time = gmmktime(0, 0, 0, (int) $match[2], (int) $match[3], (int) $match[1]);
                $entry['released'] = $time < time() + DAYSECS ? max($entry['released'], $time) : $entry['released'];
            }
        }
        return $entry;
    }
}
