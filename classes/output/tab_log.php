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
use tool_siteguardian\lifecycle\audit_log;

/**
 * Tab with everything that was previewed and done.
 *
 * @package    tool_siteguardian
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class tab_log extends tab {
    /** @var int Entries on a page */
    private const PERPAGE = 50;

    #[\Override]
    public function export_for_template(renderer_base $output): array {
        global $DB;
        $rows = [];
        $entries = audit_log::read($this->page * self::PERPAGE, self::PERPAGE);
        foreach ($entries as $entry) {
            $rows[] = [
                'time' => self::date((int) $entry->timecreated),
                'user' => self::person($entry),
                'action' => self::action($entry->actiontype),
                'summary' => $entry->targetsummary,
                'items' => (int) $entry->itemcount,
                'size' => $entry->bytesreclaimed ? display_size((int) $entry->bytesreclaimed) : '',
                'dryrun' => (bool) $entry->isdryrun,
            ];
        }
        $entries->close();
        return [
            'entries' => $rows,
            'hasentries' => (bool) $rows,
            'exporturl' => self::link('/admin/tool/siteguardian/export.php', ['report' => 'log', 'sesskey' => sesskey()]),
            'paging' => $output->render(new \paging_bar(
                $DB->count_records(audit_log::TABLE),
                $this->page,
                self::PERPAGE,
                new \moodle_url($this->url, ['tab' => 'log'])
            )),
        ];
    }

    /**
     * Who did it.
     *
     * @param \stdClass $entry
     * @return string
     */
    public static function person(\stdClass $entry): string {
        return match (true) {
            !$entry->userid => get_string('system', 'tool_siteguardian'),
            $entry->lastname === null => get_string('deleteduser', 'tool_siteguardian', $entry->userid),
            default => fullname($entry),
        };
    }

    /**
     * Name of an action.
     *
     * @param string $name
     * @return string
     */
    public static function action(string $name): string {
        return get_string_manager()->string_exists('action_' . $name, 'tool_siteguardian')
            ? get_string('action_' . $name, 'tool_siteguardian')
            : $name;
    }
}
