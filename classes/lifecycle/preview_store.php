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

/**
 * Keeps what somebody has seen in a preview. A cleanup needs the token of a preview, and each token works once.
 *
 * @package    tool_siteguardian
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class preview_store {
    /** @var string Table */
    public const TABLE = 'tool_siteguardian_previews';

    /** @var int Seconds during which a preview can be confirmed */
    public const LIFETIME = 30 * MINSECS;

    /**
     * Stores a preview.
     *
     * @param string $action
     * @param int $policyid
     * @param string[] $ids Candidates
     * @param int $userid
     * @return string Token. Only a hash of it is stored.
     */
    public static function add(string $action, int $policyid, array $ids, int $userid): string {
        global $DB;
        $token = random_string(40);
        $DB->insert_record(self::TABLE, (object) [
            'tokenhash' => hash('sha256', $token),
            'userid' => $userid,
            'actiontype' => $action,
            'policyid' => $policyid,
            'itemsjson' => json_encode(array_map('strval', array_values($ids))),
            'timecreated' => time(),
        ]);
        return $token;
    }

    /**
     * Takes a preview out of the store.
     *
     * @param string $token
     * @param string $action
     * @param int $policyid
     * @param int $userid
     * @return string[] Candidates
     */
    public static function take(string $token, string $action, int $policyid, int $userid): array {
        global $DB;
        // Without the lock two requests at the same time could both use the token.
        $lock = \core\lock\lock_config::get_lock_factory('tool_siteguardian')->get_lock('preview_' . $userid, 10);
        if (!$lock) {
            throw new \moodle_exception('error_busy', 'tool_siteguardian');
        }
        try {
            $record = $DB->get_record(self::TABLE, ['tokenhash' => hash('sha256', $token)]);
            if (
                !$record || (int) $record->userid !== $userid || $record->actiontype !== $action
                || (int) $record->policyid !== $policyid || (int) $record->timecreated < time() - self::LIFETIME
            ) {
                throw new \moodle_exception('error_token', 'tool_siteguardian');
            }
            $DB->delete_records(self::TABLE, ['id' => $record->id]);
        } finally {
            $lock->release();
        }
        return (array) json_decode($record->itemsjson, true);
    }

    /**
     * Removes previews that can no longer be confirmed.
     */
    public static function prune(): void {
        global $DB;
        $DB->delete_records_select(self::TABLE, 'timecreated < ?', [time() - self::LIFETIME]);
    }
}
