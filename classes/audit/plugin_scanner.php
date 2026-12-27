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

use core\plugininfo\base;
use core_plugin_manager;

/**
 * Checks additional plugins before an upgrade: use, declared Moodle versions, database tables and privacy.
 *
 * @package    tool_siteguardian
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class plugin_scanner {
    /** @var int[] Branches of Moodle that can be chosen as target */
    private const BRANCHES = [405, 500, 501, 502, 503, 600];

    /** @var string[] Results that stop an upgrade */
    private const BLOCKERS = ['missing', 'incompatible', 'dependency'];

    /**
     * Checks against the target of the settings page of the dashboard, the next version by default.
     *
     * @return array
     */
    public static function scan(): array {
        return self::check(self::default_target());
    }

    /**
     * Branches that are not older than this site.
     *
     * @return int[]
     */
    public static function targets(): array {
        global $CFG;
        return array_values(array_filter(self::BRANCHES, fn($branch) => $branch >= (int) $CFG->branch)) ?: [(int) $CFG->branch];
    }

    /**
     * The target that was chosen, or the version after the present one as soon as its requirements are known.
     *
     * @return int
     */
    public static function default_target(): int {
        $targets = self::targets();
        $chosen = (int) get_config('tool_siteguardian', 'targetbranch');
        if (in_array($chosen, $targets, true)) {
            return $chosen;
        }
        return isset($targets[1]) && self::is_known($targets[1]) ? $targets[1] : $targets[0];
    }

    /**
     * Name of a branch: 405 is 4.5 and 500 is 5.0.
     *
     * @param int $branch
     * @return string
     */
    public static function branch_name(int $branch): string {
        return intdiv($branch, 100) . '.' . ($branch % 100);
    }

    /**
     * Reads a target as people write it: 5.3 or 503.
     *
     * @param string $target
     * @return int|null Null if it is not one of the targets
     */
    public static function parse_target(string $target): ?int {
        foreach (self::targets() as $branch) {
            if ($target === (string) $branch || $target === self::branch_name($branch)) {
                return $branch;
            }
        }
        return null;
    }

    /**
     * Checks all additional plugins.
     *
     * @param int $target Branch
     * @return array
     */
    public static function check(int $target): array {
        $manager = core_plugin_manager::instance();
        $counter = new usage_counter();
        $rows = [];
        foreach ($manager->get_plugins() as $plugins) {
            foreach ($plugins as $plugin) {
                // Moodle itself removes its own old plugins in the next upgrade.
                $isgone = $plugin->get_status() === core_plugin_manager::PLUGIN_STATUS_DELETE;
                if (!$plugin->is_standard() && !$isgone) {
                    $rows[] = self::row($plugin, $counter, $target);
                }
            }
        }
        usort($rows, fn($a, $b) => strcmp($a['component'], $b['component']));
        $ready = count(array_filter($rows, fn($row) => $row['verdict'] === 'ready'));
        $environment = self::environment($target);
        return [
            'target' => $target,
            'plugins' => $rows,
            'total' => count($rows),
            'ready' => $ready,
            'blockers' => count(array_filter($rows, fn($row) => in_array($row['verdict'], self::BLOCKERS, true))),
            'unused' => count(array_filter($rows, fn($row) => $row['usage'] === 0)),
            'noprivacy' => count(array_filter($rows, fn($row) => $row['privacy'] === 'none')),
            'drift' => count(array_filter($rows, fn($row) => (bool) $row['drift'])),
            'score' => $rows ? (int) floor(100 * $ready / count($rows)) : 100,
            'environment' => $environment,
            'risks' => array_merge(
                array_fill_keys(array_keys(plugin_risk::LEVELS), 0),
                array_count_values(array_column(array_column($rows, 'risk'), 'level'))
            ),
        ];
    }

    /**
     * Checks one plugin.
     *
     * @param base $plugin
     * @param usage_counter $counter
     * @param int $target
     * @return array
     */
    private static function row(base $plugin, usage_counter $counter, int $target): array {
        $supported = $plugin->pluginsupported ?? null;
        $row = [
            'component' => $plugin->component,
            'path' => self::path($plugin),
            'name' => (string) $plugin->displayname,
            'release' => (string) ($plugin->release ?: $plugin->versiondb),
            'usage' => $counter->count($plugin->type, $plugin->name),
            'supported' => $supported
                ? self::branch_name((int) $supported[0]) . ' - ' . self::branch_name((int) $supported[1])
                : '',
            'verdict' => self::verdict($plugin, $target),
            'update' => (bool) $plugin->available_updates(),
            'privacy' => self::privacy($plugin->component),
            'drift' => self::drift($plugin),
        ];
        $code = code_scanner::scan((string) $plugin->rootdir);
        $row['risk'] = plugin_risk::assess($row, plugin_catalogue::entry($plugin), $code['hits'], time());
        $row['places'] = $code['places'];
        return $row;
    }

    /**
     * Folder of a plugin, seen from the folder of the Moodle code.
     *
     * @param base $plugin
     * @return string Empty if the files are missing
     */
    private static function path(base $plugin): string {
        global $CFG;
        // From Moodle 5.1 on, the web folder is a part of the code.
        $root = $CFG->root ?? $CFG->dirroot;
        return $plugin->rootdir && str_starts_with($plugin->rootdir, $root . '/')
            ? substr($plugin->rootdir, strlen($root) + 1)
            : '';
    }

    /**
     * Whether a plugin is ready for the target.
     *
     * @param base $plugin
     * @param int $target
     * @return string ready, undeclared, incompatible, dependency, missing or pending
     */
    private static function verdict(base $plugin, int $target): string {
        $status = $plugin->get_status();
        if ($status === core_plugin_manager::PLUGIN_STATUS_MISSING) {
            return 'missing';
        }
        if (!$plugin->is_core_compatible_satisfied($target)) {
            return 'incompatible';
        }
        if (!core_plugin_manager::instance()->are_dependencies_satisfied($plugin->get_other_required_plugins())) {
            return 'dependency';
        }
        if (in_array($status, [core_plugin_manager::PLUGIN_STATUS_UPGRADE, core_plugin_manager::PLUGIN_STATUS_NEW], true)) {
            return 'pending';
        }
        $supported = $plugin->pluginsupported ?? null;
        return $supported && $target >= (int) $supported[0] && $target <= (int) $supported[1] ? 'ready' : 'undeclared';
    }

    /**
     * How a plugin declares personal data.
     *
     * @param string $component
     * @return string provider, null or none
     */
    public static function privacy(string $component): string {
        $class = \core_privacy\manager::get_provider_classname_for_component($component);
        try {
            if (!class_exists($class)) {
                return 'none';
            }
        } catch (\Throwable $e) {
            // A file with a syntax error. One broken plugin must not end the check of all others.
            return 'none';
        }
        if (is_subclass_of($class, \core_privacy\local\metadata\null_provider::class)) {
            return 'null';
        }
        return is_subclass_of($class, \core_privacy\local\metadata\provider::class) ? 'provider' : 'none';
    }

    /**
     * Differences between the tables of a plugin and its install.xml.
     *
     * @param base $plugin
     * @return string[] At most 20
     */
    private static function drift(base $plugin): array {
        global $CFG, $DB;
        require_once($CFG->libdir . '/ddllib.php');
        $path = $plugin->rootdir ? $plugin->rootdir . '/db/install.xml' : '';
        // Before its upgrade a plugin has the tables of the old version, which is not a fault.
        $iswaiting = (string) $plugin->versiondisk !== (string) $plugin->versiondb;
        if (!$path || !is_readable($path) || $iswaiting) {
            return [];
        }
        $file = new \xmldb_file($path);
        if (!$file->loadXMLStructure()) {
            return [get_string('error_installxml', 'tool_siteguardian')];
        }
        $messages = [];
        foreach ($DB->get_manager()->check_database_schema($file->getStructure(), ['extratables' => false]) as $table => $errors) {
            foreach ($errors as $error) {
                $messages[] = $table . ': ' . $error;
            }
        }
        return array_slice($messages, 0, 20);
    }

    /**
     * Whether this Moodle has the requirements of a version.
     *
     * @param int $branch
     * @return bool
     */
    private static function is_known(int $branch): bool {
        global $CFG;
        require_once($CFG->libdir . '/environmentlib.php');
        return get_latest_version_available(self::branch_name($branch), ENV_SELECT_NEWER) === self::branch_name($branch);
    }

    /**
     * Requirements of the target for PHP, the database and extensions.
     *
     * @param int $target
     * @return array "known" is false if this Moodle does not have the requirements of the target yet
     */
    private static function environment(int $target): array {
        if (!self::is_known($target)) {
            return ['known' => false, 'passed' => false, 'problems' => []];
        }
        $version = self::branch_name($target);
        [$passed, $results] = check_moodle_environment($version, ENV_SELECT_NEWER);
        $problems = [];
        foreach ($results as $result) {
            if (!$result->getStatus()) {
                $problems[] = [
                    'name' => trim(($result->getPart() === 'custom_check' ? '' : $result->getPart()) . ' ' . $result->getInfo()),
                    'needed' => (string) $result->getNeededVersion(),
                    'current' => (string) $result->getCurrentVersion(),
                    'required' => $result->getLevel() === 'required',
                ];
            }
        }
        return ['known' => true, 'passed' => (bool) $passed, 'problems' => $problems];
    }
}
