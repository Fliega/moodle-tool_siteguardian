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
 * Failed tasks were told to run again.
 *
 * @package    tool_siteguardian
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class task_retried extends \core\event\base {
    #[\Override]
    protected function init() {
        $this->data['crud'] = 'u';
        $this->data['edulevel'] = self::LEVEL_OTHER;
        $this->context = \core\context\system::instance();
    }

    /**
     * Triggers the event.
     *
     * @param string $classname
     * @param int $count
     */
    public static function fire(string $classname, int $count): void {
        self::create(['other' => ['classname' => $classname, 'count' => $count]])->trigger();
    }

    #[\Override]
    public static function get_name() {
        return get_string('event_retry', 'tool_siteguardian');
    }

    #[\Override]
    public function get_description() {
        return "The user with id '{$this->userid}' let {$this->other['count']} tasks of '{$this->other['classname']}' run again.";
    }

    #[\Override]
    public function get_url() {
        return new \moodle_url('/admin/tool/siteguardian/index.php', ['tab' => 'triage']);
    }
}
