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

use tool_siteguardian\advice\finding;
use tool_siteguardian\advice\rules;
use tool_siteguardian\audit\exam_forecast;
use tool_siteguardian\audit\plugin_scanner;
use tool_siteguardian\audit\queue_monitor;
use tool_siteguardian\audit\snapshot_store;
use tool_siteguardian\integration\metrics;
use tool_siteguardian\integration\telemetry;
use tool_siteguardian\integration\webhook;

/**
 * State of all areas at a glance. The colour of an area is that of its most urgent finding, so that the board, the list of steps
 * and the alerts never contradict each other.
 *
 * @package    tool_siteguardian
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class board {
    /** @var string[] Colour of each level */
    public const COLOURS = [finding::ERROR => 'danger', finding::WARNING => 'warning', finding::NOTICE => 'info'];

    /** @var string[] Name of each level */
    public const NAMES = [finding::ERROR => 'level_error', finding::WARNING => 'level_warn', finding::NOTICE => 'level_notice'];

    /**
     * One card for each area.
     *
     * @param finding[] $findings The most urgent first
     * @return array[]
     */
    public static function cards(array $findings): array {
        $levels = [];
        foreach ($findings as $finding) {
            if ($finding->rule === 'raw_copy') {
                // This is about the whole site and stands first in the list of steps. It says nothing about the rights.
                continue;
            }
            $levels[rules::RULES[$finding->rule][0]] ??= $finding->level;
        }
        $cards = [];
        foreach (array_keys(rules::AREAS) as $area) {
            [$value, $detail] = self::$area();
            $level = $levels[$area] ?? null;
            $cards[] = [
                'title' => get_string('card_' . $area, 'tool_siteguardian'),
                'value' => $value ?? get_string('notscanned', 'tool_siteguardian'),
                'detail' => $value === null ? '' : get_string('card_' . $area . '_detail', 'tool_siteguardian', $detail),
                'level' => $value === null ? 'none' : ($level ? self::COLOURS[$level] : 'success'),
                'state' => $value === null ? '' : get_string($level ? self::NAMES[$level] : 'level_fine', 'tool_siteguardian'),
                'url' => rules::area_url($area)->out(false),
            ];
        }
        return $cards;
    }

    /**
     * Plugins and requirements for the next version.
     *
     * @return array Value or null, and the values of the text below
     */
    private static function upgrade(): array {
        $data = snapshot_store::metrics('upgrade');
        return $data ? [$data['score'] . ' %', (object) [
            'target' => plugin_scanner::branch_name((int) $data['target']), 'blockers' => $data['blockers'],
        ]] : [null, null];
    }

    /**
     * Size of the database.
     *
     * @return array
     */
    private static function database(): array {
        $data = snapshot_store::metrics('database');
        return $data ? [display_size($data['bytes']), $data['log']['rows']] : [null, null];
    }

    /**
     * Changes since the configuration was approved.
     *
     * @return array
     */
    private static function config(): array {
        $data = snapshot_store::metrics('config');
        return !empty($data['pinned']) ? [(string) $data['items'], $data['rights']] : [null, null];
    }

    /**
     * Where the caches are.
     *
     * @return array
     */
    private static function caches(): array {
        $data = snapshot_store::metrics('cache');
        $kind = array_column($data['stores'] ?? [], 'kind', 'name')[$data['application'] ?? ''] ?? 'other';
        return $data ? [get_string('cachekind_' . $kind, 'tool_siteguardian'), $data['locks']] : [null, null];
    }

    /**
     * Learners in quizzes at the same time.
     *
     * @return array
     */
    private static function exams(): array {
        $peak = exam_forecast::read()['peak'];
        return [(string) $peak['count'], $peak['count'] ? userdate($peak['start']) : '-'];
    }

    /**
     * Connections with other systems.
     *
     * @return array
     */
    private static function monitoring(): array {
        $on = [
            (bool) get_config('tool_siteguardian', 'metricsenabled') && metrics::has_token(), webhook::is_ready(),
            telemetry::is_enabled(),
        ];
        return [(string) count(array_filter($on)), count($on)];
    }

    /**
     * Failed and waiting tasks.
     *
     * @return array
     */
    private static function tasks(): array {
        $data = snapshot_store::metrics('tasks');
        return $data ? [(string) $data['problems'], queue_monitor::read()['depth']] : [null, null];
    }

    /**
     * Space that can be freed.
     *
     * @return array
     */
    private static function storage(): array {
        $data = snapshot_store::metrics('storage');
        $share = !empty($data['physical']) ? round(100 * $data['reclaimable'] / $data['physical'], 1) : 0;
        return $data ? [display_size($data['reclaimable']), $share] : [null, null];
    }

    /**
     * Courses that nobody visits.
     *
     * @return array
     */
    private static function lifecycle(): array {
        $data = snapshot_store::metrics('lifecycle');
        return $data ? [(string) $data['inactive'], $data['inactivedays']] : [null, null];
    }

    /**
     * Far-reaching rights.
     *
     * @return array
     */
    private static function security(): array {
        $data = snapshot_store::metrics('security');
        return $data ? [(string) $data['alerts'], (object) $data] : [null, null];
    }
}
