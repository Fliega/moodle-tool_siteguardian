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

namespace tool_siteguardian\lifecycle\action;

use tool_siteguardian\audit\security_scanner;
use tool_siteguardian\lifecycle\candidate;

/**
 * Takes far-reaching roles away from accounts that nobody uses. The accounts and everything they did stay.
 *
 * Site administrators are never changed here, and neither are roles that an enrolment or a sync has given: it would give
 * them back.
 *
 * @package    tool_siteguardian
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class role_revocation extends base {
    #[\Override]
    public function needs_choice(): bool {
        return true;
    }

    #[\Override]
    public function log_each(): bool {
        return true;
    }

    #[\Override]
    public function find(?array $ids = null): iterable {
        $wanted = $ids === null ? null : array_flip($ids);
        $assignable = [];
        foreach (security_scanner::assignments() as $assignment) {
            if ($assignment->isadmin || !$assignment->dormant || $wanted !== null && !isset($wanted[$assignment->id])) {
                continue;
            }
            $reason = self::protection($assignment);
            if ($reason !== null) {
                $this->skip($reason);
                continue;
            }
            $context = \core\context::instance_by_id((int) $assignment->contextid);
            $assignable[$context->id] ??= get_assignable_roles($context, ROLENAME_SHORT);
            if (!isset($assignable[$context->id][$assignment->roleid])) {
                $this->skip('notassignable');
                continue;
            }
            yield new candidate(
                (string) $assignment->id,
                fullname($assignment) . ' (' . $assignment->username . ')',
                role_get_name((object) [
                    'id' => $assignment->roleid, 'name' => $assignment->rolename, 'shortname' => $assignment->shortname,
                    'archetype' => $assignment->archetype,
                ], $context) . ', ' . $context->get_context_name(false, false, false),
                0,
                (int) $assignment->id,
                (int) $assignment->userid
            );
        }
    }

    /**
     * Why a role must not be taken away here.
     *
     * @param \stdClass $assignment
     * @return string|null
     */
    public static function protection(\stdClass $assignment): ?string {
        global $USER;
        return match (true) {
            is_siteadmin((int) $assignment->userid) => 'siteadmin',
            (int) $assignment->userid === (int) $USER->id => 'self',
            $assignment->component !== '' => 'synced',
            default => null,
        };
    }

    #[\Override]
    public function execute(candidate $candidate, int $userid): int {
        global $DB;
        $assignment = $DB->get_record('role_assignments', ['id' => $candidate->targetid, 'component' => '']);
        if ($assignment) {
            role_unassign((int) $assignment->roleid, (int) $assignment->userid, (int) $assignment->contextid);
        }
        return 0;
    }
}
