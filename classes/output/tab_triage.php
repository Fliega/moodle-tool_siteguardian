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
use tool_siteguardian\ai\availability;
use tool_siteguardian\ai\pii_scrubber;
use tool_siteguardian\audit\queue_monitor;
use tool_siteguardian\audit\task_scanner;
use tool_siteguardian\config;

/**
 * Tab about failed tasks.
 *
 * @package    tool_siteguardian
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class tab_triage extends tab {
    #[\Override]
    public function export_for_template(renderer_base $output): array {
        global $USER;
        $clusters = array_values(task_scanner::clusters());
        $rows = self::without_secrets(array_slice($clusters, 0, self::ROWS));
        $canask = availability::is_available();
        return [
            'queue' => self::queue(),
            'days' => config::number('taskdays'),
            'clusters' => array_map([self::class, 'cluster'], $rows),
            'hasclusters' => (bool) $clusters,
            'useai' => $canask,
            'policyaccepted' => $canask && availability::policy_accepted((int) $USER->id),
        ];
    }

    /**
     * Tasks that wait at this moment.
     *
     * @return array
     */
    private static function queue(): array {
        $queue = queue_monitor::read();
        $canopen = has_capability('moodle/site:config', \core\context\system::instance());
        return [
            'depth' => $queue['depth'],
            'oldest' => $queue['oldest'] ? format_time($queue['oldest']) : '-',
            'stale' => $queue['stale'],
            'scheduledurl' => $canopen ? self::link('/admin/tool/task/scheduledtasks.php') : '',
            'adhocurl' => $canopen ? self::link('/admin/tool/task/adhoctasks.php') : '',
        ];
    }

    /**
     * Removes passwords, addresses and names from the messages. Only administrators may read the logs of tasks.
     *
     * @param \stdClass[] $clusters
     * @return \stdClass[]
     */
    private static function without_secrets(array $clusters): array {
        $messages = array_column($clusters, 'message');
        // All at once, to ask the database for names only once.
        $clean = explode("\n", pii_scrubber::scrub(implode("\n", $messages)));
        if (count($clean) !== count($messages)) {
            $clean = array_map([pii_scrubber::class, 'scrub'], $messages);
        }
        foreach ($clusters as $index => $cluster) {
            $cluster->message = $clean[$index];
        }
        return $clusters;
    }

    /**
     * A problem.
     *
     * @param \stdClass $cluster
     * @return array
     */
    private static function cluster(\stdClass $cluster): array {
        $level = match (true) {
            $cluster->resolved => 'resolved',
            $cluster->critical => 'critical',
            default => 'warning',
        };
        return [
            'key' => $cluster->key,
            'classname' => $cluster->classname,
            'component' => $cluster->component,
            'exception' => $cluster->exception,
            'message' => $cluster->message ?: get_string('nomessage', 'tool_siteguardian'),
            'count' => $cluster->count,
            'last' => self::date($cluster->last),
            'level' => $level,
            'levelname' => get_string('level_' . $level, 'tool_siteguardian'),
            'kind' => $cluster->adhoc ? 'adhoc' : 'scheduled',
            'kindname' => get_string($cluster->adhoc ? 'kind_adhoc' : 'kind_scheduled', 'tool_siteguardian'),
            'canretry' => $cluster->pending > 0,
            'resolved' => $cluster->resolved,
            'logurl' => has_capability('moodle/site:config', \core\context\system::instance())
                ? self::link('/admin/tasklogs.php', ['logid' => $cluster->logid])
                : '',
        ];
    }
}
