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

use tool_siteguardian\advice\advisor;
use tool_siteguardian\advice\finding;
use tool_siteguardian\advice\rules;
use tool_siteguardian\config;

/**
 * Tells a webhook what is new, what has grown, what is still open and what is solved, and stays silent otherwise.
 *
 * @package    tool_siteguardian
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class alerts {
    /** @var string[] Findings that somebody should hear about at once. The others wait on the overview */
    private const RULES = [
        'queue_age', 'queue_depth', 'stale_locks', 'failing_tasks', 'missing_files', 'open_roles', 'new_rights', 'rights_drift',
        'config_drift', 'cache_unreachable', 'cache_local', 'plugin_risk', 'exam_load', 'scan_old', 'scan_missing',
    ];

    /** @var string[] Every single one more is reported. Others have to double, because queues go up and down */
    private const STRICT = ['open_roles', 'new_rights', 'rights_drift', 'missing_files'];

    /** @var string[] Findings that go up and down within minutes */
    private const MOVING = ['queue_age', 'queue_depth'];

    /** @var int Seconds without a moving finding after which it counts as solved */
    private const QUIET = HOURSECS;

    /**
     * Sends what is due.
     *
     * @return string|null What happened, or null if there was nothing to do
     */
    public static function run(): ?string {
        if (!webhook::is_ready()) {
            return null;
        }
        $lock = \core\lock\lock_config::get_lock_factory('tool_siteguardian')->get_lock('alerts', 0);
        if (!$lock) {
            return null;
        }
        try {
            $state = json_decode((string) get_config('tool_siteguardian', 'alertstate'), true) ?: [];
            $before = $state;
            [$events, $state] = self::changes(self::open(advisor::current()), $state, time());
            if (!$events) {
                // A number that went down counts from there the next time.
                if ($state !== $before) {
                    set_config('alertstate', json_encode($state), 'tool_siteguardian');
                }
                return null;
            }
            $result = webhook::send($events);
            if (!$result['ok']) {
                // Nothing is remembered, so the same message is tried again next time.
                return 'Not delivered: ' . get_string($result['error'], 'tool_siteguardian', $result['status']);
            }
            set_config('alertstate', json_encode($state), 'tool_siteguardian');
            return count($events) . ' alerts sent.';
        } finally {
            $lock->release();
        }
    }

    /**
     * Findings to report, one for each rule.
     *
     * @param finding[] $findings
     * @return array[] By key, with "finding", "count" and "mark"
     */
    public static function open(array $findings): array {
        $levels = get_config('tool_siteguardian', 'alertlevel') === 'error'
            ? [finding::ERROR] : [finding::ERROR, finding::WARNING];
        $open = [];
        foreach ($findings as $finding) {
            if (!in_array($finding->rule, self::RULES, true) || !in_array($finding->level, $levels, true)) {
                continue;
            }
            $key = $finding->rule . (isset($finding->values['key']) ? ':' . $finding->values['key'] : '');
            $open[$key] ??= ['finding' => $finding, 'count' => 0, 'mark' => $finding->values['mark'] ?? ''];
            $open[$key]['count'] += $finding->values['count'] ?? 1;
        }
        return $open;
    }

    /**
     * Compares the findings with what was sent before.
     *
     * @param array[] $open Result of open()
     * @param array[] $state What was sent before, by key
     * @param int $now
     * @return array[] Events and the new state
     */
    public static function changes(array $open, array $state, int $now): array {
        $events = [];
        $repeat = config::number('alertrepeat') * HOURSECS;
        foreach ($open as $key => ['finding' => $finding, 'count' => $count, 'mark' => $mark]) {
            $before = $state[$key] ?? null;
            unset($state[$key]['gone']);
            $strict = in_array($finding->rule, self::STRICT, true);
            // An exam is announced once. Its number of learners changes all the time.
            $once = isset($finding->values['key']);
            $change = match (true) {
                !$before => 'new',
                $once => null,
                $strict && ($count > $before['count'] || $mark !== $before['mark']), $count >= 2 * $before['count'] => 'more',
                $now - $before['time'] >= $repeat => 'still',
                default => null,
            };
            if ($change) {
                $events[] = self::event($finding, $change);
                $state[$key] = ['count' => $count, 'mark' => $mark, 'time' => $now, 'level' => $finding->level];
            } else if ($strict && $count < $before['count']) {
                // One less now, one more later: that one is new again.
                $state[$key]['count'] = $count;
            }
        }
        foreach (array_diff_key($state, $open) as $key => $before) {
            [$rule] = explode(':', $key);
            if (in_array($rule, self::MOVING, true)) {
                // A queue around its limit would else be new and solved in turns, every five minutes.
                $state[$key]['gone'] ??= $now;
                if ($now - $state[$key]['gone'] < self::QUIET) {
                    continue;
                }
            }
            if ($rule === $key && isset(rules::RULES[$rule])) {
                $events[] = self::event(new finding($rule, $before['level']), 'solved');
                unset($state[$key]);
            } else if ($now - $before['time'] > 4 * DAYSECS) {
                unset($state[$key]);
            }
        }
        return [$events, $state];
    }

    /**
     * One entry of a message. It consists of texts of this plugin, numbers and technical names, never of texts that people wrote.
     *
     * @param finding $finding
     * @param string $state new, more, still, solved or test
     * @return array
     */
    public static function event(finding $finding, string $state): array {
        $solved = $state === 'solved';
        $title = rules::title($finding->rule);
        return [
            'rule' => $finding->rule,
            'state' => $state,
            'level' => $finding->level,
            'label' => get_string('alert_' . $state, 'tool_siteguardian', $title),
            'title' => $title,
            'message' => $solved ? get_string('alert_solved_text', 'tool_siteguardian') : $finding->message(),
            'todo' => $solved ? '' : rules::todo($finding->rule),
            'url' => rules::url($finding->rule)->out(false),
        ];
    }
}
