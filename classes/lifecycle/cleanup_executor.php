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

namespace tool_siteguardian\lifecycle;

use tool_siteguardian\config;

/**
 * Previews cleanups and runs them. This is the only way to run an action, so each one is logged.
 *
 * @package    tool_siteguardian
 * @copyright  2026 Fliega {@link http://fliega.com}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class cleanup_executor {
    /** @var int Ids that are written into one entry of the audit log */
    private const LOGGED = 100;

    /** @var int Number of failures whose reasons are kept */
    private const REASONS = 20;

    /**
     * Finds what an action would change and stores that for the confirmation.
     *
     * @param string $name
     * @param policy|null $policy
     * @param int $userid
     * @param string[]|null $ids Choice of the person, null for all
     * @param int $limit Number of things that can be confirmed at once, 0 for the setting
     * @return \stdClass "token", "candidates", "total", "bytes" of the candidates, "totalbytes" and "skipped"
     */
    public static function preview(string $name, ?policy $policy, int $userid, ?array $ids = null, int $limit = 0): \stdClass {
        $action = action_factory::create($name, $policy);
        if ($action->needs_choice() && !$ids) {
            throw new \moodle_exception('error_nochoice', 'tool_siteguardian');
        }
        $limit = $limit ?: self::limit($policy);
        $result = (object) ['token' => '', 'candidates' => [], 'total' => 0, 'bytes' => 0, 'totalbytes' => 0];
        foreach ($action->find($ids) as $candidate) {
            $result->total++;
            $result->totalbytes += $candidate->bytes;
            if (count($result->candidates) < $limit) {
                $result->candidates[$candidate->id] = $candidate;
                $result->bytes += $candidate->bytes;
            }
        }
        $result->skipped = $action->skipped();
        $policyid = $policy ? $policy->record->id : 0;
        $result->token = preview_store::add($name, $policyid, array_keys($result->candidates), $userid);
        audit_log::add(
            $name,
            self::summary($policy, array_keys($result->candidates)),
            count($result->candidates),
            $result->bytes,
            true,
            $userid,
            $policyid ?: null
        );
        return $result;
    }

    /**
     * Number of things that one run handles. For policies about courses, it is as many as one night handles.
     *
     * @param policy|null $policy
     * @return int
     */
    private static function limit(?policy $policy): int {
        $limit = config::number('batchsize');
        return $policy && $policy->record->policytype === policy::COURSE ? min($limit, config::number('coursesperrun')) : $limit;
    }

    /**
     * Runs what was previewed. Things that do not match the conditions any more are left alone.
     *
     * @param string $name
     * @param policy|null $policy
     * @param string $token
     * @param int $userid
     * @return \stdClass "done", "failed" and "bytes"
     */
    public static function execute(string $name, ?policy $policy, string $token, int $userid): \stdClass {
        if ($policy && !$policy->is_effective()) {
            throw new \moodle_exception('error_policyoff', 'tool_siteguardian');
        }
        $ids = preview_store::take($token, $name, $policy ? $policy->record->id : 0, $userid);
        $result = self::process($name, $policy, $ids, count($ids), $userid);
        foreach ($result->errors as $error) {
            // The page only says how many failed and refers to the log of the server, because the reason can hold paths.
            // phpcs:ignore moodle.PHP.ForbiddenFunctions.FoundWithAlternative
            error_log('Site Guardian: ' . preg_replace('/[\x00-\x1F\x7F]+/', ' ', $error));
        }
        return $result;
    }

    /**
     * Runs an action without a preview: for policies that were switched on after their preview, and for the command line.
     *
     * @param string $name
     * @param policy|null $policy
     * @param int $limit 0 for the setting
     * @return \stdClass "done", "failed", "bytes" and "errors", the reasons of the first failures
     */
    public static function run(string $name, ?policy $policy, int $limit): \stdClass {
        return self::process($name, $policy, null, $limit ?: self::limit($policy), 0);
    }

    /**
     * Runs an action.
     *
     * @param string $name
     * @param policy|null $policy
     * @param string[]|null $ids
     * @param int $limit
     * @param int $userid
     * @return \stdClass
     */
    private static function process(string $name, ?policy $policy, ?array $ids, int $limit, int $userid): \stdClass {
        $result = (object) ['done' => 0, 'failed' => 0, 'bytes' => 0, 'errors' => []];
        $action = action_factory::create($name, $policy);
        if ($action->needs_choice() && $ids === null) {
            throw new \coding_exception('This action needs a choice');
        }
        $lock = \core\lock\lock_config::get_lock_factory('tool_siteguardian')->get_lock('cleanup', 10);
        if (!$lock) {
            throw new \moodle_exception('error_busy', 'tool_siteguardian');
        }
        try {
            \core_php_time_limit::raise();
            // Everything is read first: some databases do not like changes to a table that is still being read.
            $candidates = $ids === [] ? [] : self::first($action->find($ids), $limit);
            $done = self::execute_all($name, $action, $policy, $candidates, $userid, $result);
        } finally {
            $lock->release();
        }
        if ($candidates) {
            $policyid = $policy ? $policy->record->id : 0;
            if (!$action->log_each()) {
                $summary = self::summary($policy, $done);
                audit_log::add($name, $summary, $result->done, $result->bytes, false, $userid, $policyid ?: null);
            }
            \tool_siteguardian\event\cleanup_executed::fire($name, $result, $policyid);
        }
        return $result;
    }

    /**
     * Changes one thing after the other. A failure does not stop the others.
     *
     * @param string $name
     * @param action\base $action
     * @param policy|null $policy
     * @param candidate[] $candidates
     * @param int $userid
     * @param \stdClass $result Is filled
     * @return string[] Ids of what was changed
     */
    private static function execute_all(
        string $name,
        action\base $action,
        ?policy $policy,
        array $candidates,
        int $userid,
        \stdClass $result
    ): array {
        $done = [];
        foreach ($candidates as $candidate) {
            try {
                $bytes = $action->execute($candidate, $userid);
            } catch (\Throwable $e) {
                $result->failed++;
                if (count($result->errors) < self::REASONS) {
                    $result->errors[] = "$name of {$candidate->id}: " . $e->getMessage();
                }
                continue;
            }
            $result->bytes += $bytes;
            $done[] = $candidate->id;
            if ($action->log_each()) {
                $summary = self::summary($policy, [$candidate->id]);
                audit_log::add($name, $summary, 1, $bytes, false, $userid, $candidate->targetid, $candidate->relateduserid ?: null);
            }
        }
        $result->done = count($done);
        return $done;
    }

    /**
     * Reads the first candidates.
     *
     * @param iterable $candidates
     * @param int $limit
     * @return candidate[]
     */
    private static function first(iterable $candidates, int $limit): array {
        $result = [];
        foreach ($candidates as $candidate) {
            if (count($result) >= $limit) {
                break;
            }
            $result[] = $candidate;
        }
        return $result;
    }

    /**
     * Text for the audit log: ids only, names of people never.
     *
     * @param policy|null $policy
     * @param string[] $ids
     * @return string
     */
    private static function summary(?policy $policy, array $ids): string {
        $text = $policy ? 'Policy ' . $policy->record->id . ' "' . $policy->record->name . '". ' : '';
        $text .= 'Ids: ' . (implode(', ', array_slice($ids, 0, self::LOGGED)) ?: '-');
        return $text . (count($ids) > self::LOGGED ? ' ...' : '');
    }
}
