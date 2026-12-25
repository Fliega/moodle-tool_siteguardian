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
 * Remembers where a course is on its way from archiving to deletion.
 *
 * @package    tool_siteguardian
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class course_state {
    /** @var string Table */
    public const TABLE = 'tool_siteguardian_courses';

    /** @var string Nothing is planned */
    public const NONE = 'none';

    /** @var string Hidden and tagged */
    public const ARCHIVED = 'archived';

    /** @var string A backup is being made; the notice follows */
    public const EXPORTING = 'exporting';

    /** @var string Teachers know; the deletion follows after the time that they have */
    public const NOTIFIED = 'notified';

    /** @var string The deletion waits for cron */
    public const QUEUED = 'queued';

    /**
     * Reads the state of a course.
     *
     * @param int $courseid
     * @return \stdClass With defaults when nothing is known about the course
     */
    public static function get(int $courseid): \stdClass {
        global $DB;
        $record = $DB->get_record(self::TABLE, ['courseid' => $courseid]);
        if (!$record) {
            return (object) [
                'id' => 0, 'courseid' => $courseid, 'stage' => self::NONE, 'policyid' => 0, 'actionuserid' => 0, 'exempt' => 0,
                'timearchived' => 0, 'timenotified' => 0, 'timedue' => 0,
            ];
        }
        foreach ((array) $record as $field => $value) {
            $record->$field = $field === 'stage' ? $value : (int) $value;
        }
        return $record;
    }

    /**
     * Changes the state of a course.
     *
     * @param int $courseid
     * @param array $changes
     * @return \stdClass The new state
     */
    public static function set(int $courseid, array $changes): \stdClass {
        global $DB;
        $record = (object) array_merge((array) self::get($courseid), $changes, ['timemodified' => time()]);
        if ($record->id) {
            $DB->update_record(self::TABLE, $record);
        } else {
            unset($record->id);
            $record->id = $DB->insert_record(self::TABLE, $record);
        }
        return $record;
    }

    /**
     * Forgets the notice of a course, for example because somebody uses the course again.
     *
     * @param int $courseid
     */
    public static function cancel(int $courseid): void {
        $state = self::get($courseid);
        if ($state->id) {
            self::set($courseid, [
                'stage' => $state->timearchived ? self::ARCHIVED : self::NONE,
                'policyid' => 0, 'actionuserid' => 0, 'timenotified' => 0, 'timedue' => 0,
            ]);
        }
    }

    /**
     * Keeps a course out of all policies, or takes it back.
     *
     * @param int $courseid
     * @param bool $exempt
     */
    public static function set_exempt(int $courseid, bool $exempt): void {
        if ($exempt) {
            self::cancel($courseid);
        }
        self::set($courseid, ['exempt' => (int) $exempt]);
    }

    /**
     * Removes the state of a deleted course.
     *
     * @param \core\event\course_deleted $event
     */
    public static function course_deleted(\core\event\course_deleted $event): void {
        global $DB;
        $DB->delete_records(self::TABLE, ['courseid' => $event->objectid]);
    }
}
