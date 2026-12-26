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

namespace tool_siteguardian\drift;

use tool_siteguardian\audit\snapshot_store;
use tool_siteguardian\lifecycle\audit_log;

/**
 * The state that somebody has approved, and what has changed since.
 *
 * @package    tool_siteguardian
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class config_baseline {
    /** @var string Kind of snapshot with the approved state */
    private const TYPE = 'configbase';

    /** @var int Names that are kept with the result of a scan */
    private const NAMES = 200;

    /**
     * Counts the differences. Values are not stored with the result, only names.
     *
     * @return array
     */
    public static function scan(): array {
        $items = self::items();
        $pinned = self::pinned();
        return [
            'pinned' => $pinned ? $pinned['timecreated'] : 0,
            'items' => count($items ?? []),
            'rights' => count(array_filter($items ?? [], [config_diff::class, 'is_right'])),
            'important' => count(array_filter($items ?? [], fn($item) => $item->important)),
            'names' => array_map(fn($item) => $item->section . ': ' . $item->key, array_slice($items ?? [], 0, self::NAMES)),
        ];
    }

    /**
     * The approved state.
     *
     * @return array|null With "timecreated" and "metrics", which holds "state" or only a "hash"
     */
    public static function pinned(): ?array {
        return snapshot_store::latest(self::TYPE);
    }

    /**
     * Differences between the approved and the present state.
     *
     * @param array|null $state The present state, to save reading it twice
     * @return \stdClass[]|null Null if nothing is approved yet
     */
    public static function items(?array $state = null): ?array {
        $pinned = self::pinned();
        if (!$pinned) {
            return null;
        }
        $state ??= config_state::capture();
        if (isset($pinned['metrics']['state'])) {
            return config_diff::compare($pinned['metrics']['state'], $state);
        }
        // Somebody pinned a hash only. It tells that something has changed, but not what.
        return hash_equals($pinned['metrics']['hash'], config_state::hash($state)) ? [] : [(object) [
            'section' => 'config', 'key' => '*', 'change' => 'changed', 'old' => null, 'new' => null, 'important' => false,
        ]];
    }

    /**
     * Approves a state.
     *
     * @param array|string $state The state, or its hash
     * @param int $userid 0 for the command line
     */
    public static function pin($state, int $userid): void {
        $hash = is_array($state) ? config_state::hash($state) : $state;
        if (!preg_match('/^[0-9a-f]{64}$/', $hash)) {
            throw new \invalid_parameter_exception('This is not a SHA-256 hash');
        }
        snapshot_store::save(self::TYPE, ['hash' => $hash] + (is_array($state) ? ['state' => $state] : []));
        audit_log::add('config_pin', 'Configuration approved: ' . $hash, 0, 0, false, $userid);
    }
}
