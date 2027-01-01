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

namespace tool_siteguardian;

/**
 * Names that people have typed, as plain text. Templates and messages escape them once.
 *
 * @package    tool_siteguardian
 * @copyright  2026 Fliega {@link http://fliega.com}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class text {
    /**
     * Name of a course, category or activity.
     *
     * Only names in several languages need the filters. The cleaning of format_string() would cut "Doses <2 mg" to "Doses ".
     *
     * @param string $name
     * @param \core\context|null $context Null for the whole site
     * @return string
     */
    public static function name(string $name, ?\core\context $context = null): string {
        if (!preg_match('/<span[^>]+(multilang|lang=)|<lang\b|\{mlang\b/i', $name)) {
            return $name;
        }
        return format_string($name, true, ['context' => $context ?? \core\context\system::instance(), 'escape' => false]);
    }

    /**
     * Name of a role. Moodle returns it as HTML.
     *
     * @param \stdClass $record With roleid, rolename, shortname and archetype
     * @param \core\context $context
     * @return string
     */
    public static function role(\stdClass $record, \core\context $context): string {
        return html_entity_decode(role_get_name((object) [
            'id' => $record->roleid, 'name' => $record->rolename, 'shortname' => $record->shortname,
            'archetype' => $record->archetype,
        ], $context), ENT_QUOTES);
    }
}
