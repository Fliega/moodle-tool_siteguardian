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
 * Writes the audit log. Entries are never changed or deleted by the plugin; only a request for the erasure of personal data
 * removes the link to a person.
 *
 * @package    tool_siteguardian
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class audit_log {
    /** @var string Table */
    public const TABLE = 'tool_siteguardian_auditlog';

    /**
     * Adds an entry.
     *
     * @param string $action
     * @param string $summary Must not contain names of people
     * @param int $items
     * @param int $bytes
     * @param bool $dryrun
     * @param int $userid 0 for the command line and for policies
     * @param int|null $targetid
     * @param int|null $relateduserid Person who is affected
     */
    public static function add(
        string $action,
        string $summary,
        int $items,
        int $bytes,
        bool $dryrun,
        int $userid,
        ?int $targetid = null,
        ?int $relateduserid = null
    ): void {
        global $DB;
        $DB->insert_record(self::TABLE, (object) [
            'userid' => $userid,
            'relateduserid' => $relateduserid,
            'actiontype' => $action,
            'targetid' => $targetid,
            'targetsummary' => $summary,
            'itemcount' => $items,
            'bytesreclaimed' => $bytes,
            'isdryrun' => (int) $dryrun,
            'timecreated' => time(),
        ]);
    }

    /**
     * Entries, the newest first.
     *
     * @param int $offset
     * @param int $limit 0 for all
     * @return \moodle_recordset
     */
    public static function read(int $offset, int $limit): \moodle_recordset {
        global $DB;
        $user = \core_user\fields::for_name()->get_sql('u', false, '', '', true)->selects;
        return $DB->get_recordset_sql(
            "SELECT a.* $user
               FROM {" . self::TABLE . "} a
          LEFT JOIN {user} u ON u.id = a.userid
           ORDER BY a.timecreated DESC, a.id DESC",
            [],
            $offset,
            $limit
        );
    }

    /**
     * Time of the last entry for a target.
     *
     * @param string $action
     * @param int $targetid
     * @return int 0 if there is none
     */
    public static function last(string $action, int $targetid): int {
        global $DB;
        return (int) $DB->get_field(self::TABLE, 'MAX(timecreated)', ['actiontype' => $action, 'targetid' => $targetid]);
    }
}
