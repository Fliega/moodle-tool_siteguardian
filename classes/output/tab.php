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

/**
 * Common part of the tabs.
 *
 * @package    tool_siteguardian
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
abstract class tab implements \renderable, \templatable {
    /** @var int Rows of a list */
    protected const ROWS = 100;

    /**
     * Constructor.
     *
     * @param \moodle_url $url
     * @param int $page
     */
    public function __construct(
        /** @var \moodle_url Address of the page */
        protected readonly \moodle_url $url,
        /** @var int Page of a long list */
        protected readonly int $page = 0
    ) {
    }

    /**
     * Name of a course or category for a template, which escapes it.
     *
     * @param string $name
     * @return string
     */
    protected static function plain(string $name): string {
        return format_string($name, true, ['context' => \core\context\system::instance(), 'escape' => false]);
    }

    /**
     * Short date and time.
     *
     * @param int $time
     * @return string
     */
    protected static function date(int $time): string {
        return $time ? userdate($time, get_string('strftimedatetimeshort', 'langconfig')) : get_string('never');
    }

    /**
     * Address of a page of Moodle for a template.
     *
     * @param string $path
     * @param array $params
     * @return string
     */
    protected static function link(string $path, array $params = []): string {
        return (new \moodle_url($path, $params))->out(false);
    }

    /**
     * Name of a role.
     *
     * @param \stdClass $record With roleid, rolename, shortname and archetype
     * @param \context $context
     * @return string
     */
    protected static function role(\stdClass $record, \context $context): string {
        return html_entity_decode(role_get_name((object) [
            'id' => $record->roleid, 'name' => $record->rolename, 'shortname' => $record->shortname,
            'archetype' => $record->archetype,
        ], $context), ENT_QUOTES);
    }
}
