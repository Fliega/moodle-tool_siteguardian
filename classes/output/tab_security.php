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
use tool_siteguardian\audit\security_scanner;
use tool_siteguardian\config;
use tool_siteguardian\lifecycle\action\role_revocation;
use tool_siteguardian\text;

/**
 * Tab about far-reaching rights. Reads the present state, because snapshots contain no names.
 *
 * @package    tool_siteguardian
 * @copyright  2026 Fliega {@link http://fliega.com}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class tab_security extends tab {
    #[\Override]
    public function export_for_template(renderer_base $output): array {
        global $DB;
        $assignments = security_scanner::assignments();
        $drift = security_scanner::drift($assignments);
        $dormant = array_filter($assignments, fn($assignment) => $assignment->dormant);
        $reviewed = security_scanner::reviewed();
        $open = [];
        foreach (security_scanner::open_roles() as $roleid => $capabilities) {
            $role = $DB->get_record('role', ['id' => $roleid], '*', MUST_EXIST);
            $open[] = [
                'role' => html_entity_decode(role_get_name($role), ENT_QUOTES),
                'capabilities' => implode(', ', $capabilities),
            ];
        }
        return [
            'reviewed' => $reviewed ? self::date($reviewed) : '',
            'drift' => $this->rows($drift),
            'hasdrift' => (bool) $drift,
            'dormant' => $this->rows($dormant),
            'hasdormant' => (bool) $dormant,
            'dormantdays' => config::number('dormantdays'),
            'all' => $this->rows($assignments),
            'count' => count($assignments),
            'mark' => security_scanner::mark($assignments),
            'more' => max(count($assignments), count($drift), count($dormant)) > self::ROWS
                ? get_string('morerows', 'tool_siteguardian', self::ROWS) : '',
            'openroles' => $open,
            'hasopen' => (bool) $open,
            'config' => self::config_changes(true),
            'adminsurl' => self::link('/admin/roles/admins.php'),
        ];
    }

    /**
     * Rows of a table.
     *
     * @param \stdClass[] $records
     * @return array[]
     */
    private function rows(array $records): array {
        $rows = [];
        foreach (array_slice($records, 0, self::ROWS, true) as $record) {
            $context = \core\context::instance_by_id((int) $record->contextid, IGNORE_MISSING);
            if (!$context) {
                continue;
            }
            $place = html_entity_decode($context->get_context_name(false), ENT_QUOTES);
            if (isset($record->capability)) {
                $rows[] = [
                    'name' => get_string('override', 'tool_siteguardian'),
                    'role' => text::role($record, $context),
                    'place' => $place,
                    'capabilities' => $record->capability,
                    'manageurl' => self::link('/admin/roles/permissions.php', ['contextid' => $context->id]),
                ];
                continue;
            }
            $protection = role_revocation::protection($record);
            $rows[] = [
                'id' => $record->isadmin ? '' : (int) $record->id,
                'name' => fullname($record),
                'username' => $record->username,
                'suspended' => (bool) $record->suspended,
                'profileurl' => self::link('/user/profile.php', ['id' => $record->userid]),
                'role' => $record->isadmin
                    ? get_string('protection_siteadmin', 'tool_siteguardian')
                    : text::role($record, $context),
                'place' => $place,
                'capabilities' => implode(', ', $record->capabilities),
                'lastseen' => self::date($record->lastseen),
                'canrevoke' => $protection === null,
                'protection' => $protection ? get_string('protection_' . $protection, 'tool_siteguardian') : '',
                'manageurl' => $record->isadmin
                    ? self::link('/admin/roles/admins.php')
                    : self::link('/admin/roles/assign.php', ['contextid' => $context->id, 'roleid' => $record->roleid]),
            ];
        }
        return $rows;
    }
}
