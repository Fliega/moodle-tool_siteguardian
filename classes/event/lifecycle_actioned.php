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

namespace tool_siteguardian\event;

/**
 * A course was archived, announced, queued for its deletion or shown again.
 *
 * @package    tool_siteguardian
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class lifecycle_actioned extends \core\event\base {
    #[\Override]
    protected function init() {
        $this->data['crud'] = 'u';
        $this->data['edulevel'] = self::LEVEL_OTHER;
        $this->data['objecttable'] = 'course';
    }

    /**
     * Triggers the event.
     *
     * @param int $courseid
     * @param string $stage archived, restored, announced, notified or queued
     * @param int $policyid 0 when a person chose the course
     */
    public static function fire(int $courseid, string $stage, int $policyid): void {
        self::create([
            'context' => \core\context\course::instance($courseid),
            'objectid' => $courseid,
            'other' => ['stage' => $stage, 'policyid' => $policyid],
        ])->trigger();
    }

    #[\Override]
    public static function get_name() {
        return get_string('event_lifecycle', 'tool_siteguardian');
    }

    #[\Override]
    public function get_description() {
        return "The course with id '{$this->objectid}' reached the stage '{$this->other['stage']}' "
            . "(policy '{$this->other['policyid']}', user '{$this->userid}').";
    }

    #[\Override]
    public function get_url() {
        return new \moodle_url('/admin/tool/siteguardian/index.php', ['tab' => 'lifecycle']);
    }

    #[\Override]
    public static function get_objectid_mapping() {
        return ['db' => 'course', 'restore' => 'course'];
    }

    #[\Override]
    public static function get_other_mapping() {
        return false;
    }
}
