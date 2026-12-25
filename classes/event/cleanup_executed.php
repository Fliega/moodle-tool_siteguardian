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
 * Files, backups or roles were removed, or courses were moved to their next stage.
 *
 * @package    tool_siteguardian
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class cleanup_executed extends \core\event\base {
    #[\Override]
    protected function init() {
        $this->data['crud'] = 'd';
        $this->data['edulevel'] = self::LEVEL_OTHER;
        $this->context = \core\context\system::instance();
    }

    /**
     * Triggers the event.
     *
     * @param string $action
     * @param \stdClass $result With "done", "failed" and "bytes"
     * @param int $policyid 0 if this was no policy
     */
    public static function fire(string $action, \stdClass $result, int $policyid): void {
        self::create(['other' => [
            'action' => $action, 'items' => $result->done, 'failed' => $result->failed, 'bytes' => $result->bytes,
            'policyid' => $policyid,
        ]])->trigger();
    }

    #[\Override]
    public static function get_name() {
        return get_string('event_cleanup', 'tool_siteguardian');
    }

    #[\Override]
    public function get_description() {
        return "The user with id '{$this->userid}' ran the cleanup '{$this->other['action']}': {$this->other['items']} items, "
            . "{$this->other['bytes']} bytes freed, {$this->other['failed']} failed.";
    }

    #[\Override]
    public function get_url() {
        return new \moodle_url('/admin/tool/siteguardian/index.php', ['tab' => 'log']);
    }

    #[\Override]
    public static function get_other_mapping() {
        return false;
    }
}
