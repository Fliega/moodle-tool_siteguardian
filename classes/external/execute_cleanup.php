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

namespace tool_siteguardian\external;

use core_external\external_function_parameters;
use core_external\external_multiple_structure;
use core_external\external_single_structure;
use core_external\external_value;
use tool_siteguardian\config;
use tool_siteguardian\lifecycle\action_factory;
use tool_siteguardian\lifecycle\cleanup_executor;
use tool_siteguardian\lifecycle\policy;

/**
 * Previews a cleanup, or runs one that was previewed.
 *
 * @package    tool_siteguardian
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class execute_cleanup extends helper {
    /** @var int Things that the preview lists; the numbers are always complete */
    private const SHOWN = 100;

    /**
     * Parameters.
     *
     * @return external_function_parameters
     */
    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters([
            'name' => new external_value(PARAM_ALPHAEXT, 'Name of the action'),
            'dryrun' => new external_value(PARAM_BOOL, 'True for the preview', VALUE_DEFAULT, true),
            'policyid' => new external_value(PARAM_INT, 'Id of the policy, 0 for none', VALUE_DEFAULT, 0),
            'token' => new external_value(PARAM_ALPHANUM, 'Token of the preview', VALUE_DEFAULT, ''),
            'ids' => new external_multiple_structure(
                new external_value(PARAM_RAW_TRIMMED, 'Id of a candidate'),
                'Choice for actions that need one',
                VALUE_DEFAULT,
                []
            ),
        ]);
    }

    /**
     * Previews a cleanup, or runs one that was previewed.
     *
     * @param string $name
     * @param bool $dryrun
     * @param int $policyid
     * @param string $token
     * @param array $ids
     * @return array
     */
    public static function execute(
        string $name,
        bool $dryrun = true,
        int $policyid = 0,
        string $token = '',
        array $ids = []
    ): array {
        ['name' => $name, 'dryrun' => $dryrun, 'policyid' => $policyid, 'token' => $token, 'ids' => $ids] =
            self::validate_parameters(self::execute_parameters(), [
                'name' => $name, 'dryrun' => $dryrun, 'policyid' => $policyid, 'token' => $token, 'ids' => $ids,
            ]);
        global $USER;
        self::check(...self::capabilities($name, $dryrun));
        if (count($ids) > config::number('batchsize')) {
            throw new \moodle_exception('error_toomany', 'tool_siteguardian', '', config::number('batchsize'));
        }
        $policy = $policyid ? policy::get($policyid) : null;
        if ($dryrun) {
            return self::preview($name, $policy, $ids ?: null);
        }
        $result = cleanup_executor::execute($name, $policy, $token, (int) $USER->id);
        return [
            'token' => '', 'total' => $result->done, 'batch' => $result->done, 'failed' => $result->failed,
            'bytes' => $result->bytes, 'size' => display_size($result->bytes), 'items' => [], 'skipped' => [],
        ];
    }

    /**
     * Capabilities for an action. Who manages policies may see their preview, but not run them.
     *
     * @param string $name
     * @param bool $dryrun
     * @return string[]
     */
    private static function capabilities(string $name, bool $dryrun): array {
        $managers = $dryrun && action_factory::needs_policy($name)
            && has_capability('tool/siteguardian:managepolicies', \core\context\system::instance());
        return [$managers ? 'managepolicies' : 'executecleanup'];
    }

    /**
     * Runs the preview.
     *
     * @param string $name
     * @param policy|null $policy
     * @param string[]|null $ids
     * @return array
     */
    private static function preview(string $name, ?policy $policy, ?array $ids): array {
        global $USER;
        $preview = cleanup_executor::preview($name, $policy, (int) $USER->id, $ids);
        $items = [];
        foreach (array_slice($preview->candidates, 0, self::SHOWN) as $candidate) {
            $items[] = [
                'label' => $candidate->label,
                'detail' => $candidate->detail,
                'size' => $candidate->bytes ? display_size($candidate->bytes) : '',
            ];
        }
        $skipped = [];
        foreach ($preview->skipped as $reason => $count) {
            $skipped[] = get_string('skipped_' . $reason, 'tool_siteguardian', $count);
        }
        return [
            'token' => $preview->token, 'total' => $preview->total, 'batch' => count($preview->candidates), 'failed' => 0,
            'bytes' => $preview->bytes, 'size' => $preview->bytes ? display_size($preview->bytes) : '',
            'items' => $items, 'skipped' => $skipped,
        ];
    }

    /**
     * Result.
     *
     * @return external_single_structure
     */
    public static function execute_returns(): external_single_structure {
        return new external_single_structure([
            'token' => new external_value(PARAM_ALPHANUM, 'Token for the confirmation, empty after it'),
            'total' => new external_value(PARAM_INT, 'Number of things that match, or that were changed'),
            'batch' => new external_value(PARAM_INT, 'Number of things that the confirmation changes'),
            'failed' => new external_value(PARAM_INT, 'Number of things that could not be changed'),
            'bytes' => new external_value(PARAM_INT, 'Size of the files in the batch, or what was freed'),
            'size' => new external_value(PARAM_TEXT, 'The same for people'),
            'items' => new external_multiple_structure(new external_single_structure([
                'label' => new external_value(PARAM_RAW, 'Plain text'),
                'detail' => new external_value(PARAM_RAW, 'Plain text'),
                'size' => new external_value(PARAM_TEXT, 'Size, empty if this is not about files'),
            ])),
            'skipped' => new external_multiple_structure(new external_value(PARAM_TEXT, 'What was left out and why')),
        ]);
    }
}
