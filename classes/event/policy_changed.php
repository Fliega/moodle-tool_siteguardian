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
 * A policy was created, changed, switched on or off, or deleted.
 *
 * @package    tool_siteguardian
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class policy_changed extends \core\event\base {
    #[\Override]
    protected function init() {
        $this->data['crud'] = 'u';
        $this->data['edulevel'] = self::LEVEL_OTHER;
        $this->data['objecttable'] = 'tool_siteguardian_policies';
        $this->context = \core\context\system::instance();
    }

    /**
     * Triggers the event.
     *
     * @param int $id
     * @param string $action created, updated, enabled, disabled or deleted
     */
    public static function fire(int $id, string $action): void {
        self::create(['objectid' => $id, 'other' => ['action' => $action]])->trigger();
    }

    #[\Override]
    public static function get_name() {
        return get_string('event_policy', 'tool_siteguardian');
    }

    #[\Override]
    public function get_description() {
        return "The user with id '{$this->userid}' changed the policy with id '{$this->objectid}': {$this->other['action']}.";
    }

    #[\Override]
    public function get_url() {
        return new \moodle_url('/admin/tool/siteguardian/index.php', ['tab' => 'lifecycle']);
    }
}
