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

namespace tool_siteguardian\audit;

use tool_siteguardian\config;

/**
 * Finds far-reaching rights: who has them, which are new since the last review, and which accounts are not used.
 *
 * Names and ids are read when somebody opens the page. Snapshots contain numbers only, and the reviewed state is kept as
 * keyed hashes that do not tell who is meant.
 *
 * @package    tool_siteguardian
 * @copyright  2026 Fliega {@link http://fliega.com}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class security_scanner {
    /** @var string[] Capabilities with which somebody can take over accounts or the site */
    public const CAPABILITIES = [
        'moodle/site:config',
        'moodle/user:loginas',
        'moodle/role:assign',
        'moodle/restore:restoreactivity',
    ];

    /** @var string[] Archetypes that always count as elevated */
    private const ARCHETYPES = ['manager', 'coursecreator'];

    /** @var string Kind of snapshot with the reviewed state */
    private const BASELINE = 'baseline';

    /**
     * Counts the findings.
     *
     * @return array
     */
    public static function scan(): array {
        $assignments = self::assignments();
        $drift = self::drift($assignments);
        $dormant = array_filter($assignments, fn($assignment) => $assignment->dormant);
        $open = self::open_roles();
        return [
            'assignments' => count($assignments),
            'drift' => count($drift),
            'dormant' => count(array_unique(array_map(fn($assignment) => (int) $assignment->userid, $dormant))),
            'openroles' => count($open),
            'baseline' => snapshot_store::latest(self::BASELINE)['timecreated'] ?? 0,
            'alerts' => count($drift) + count(array_unique(array_column($dormant, 'userid'))) + count($open),
            'dormantdays' => config::number('dormantdays'),
        ];
    }

    /**
     * Roles with one of the capabilities, or with an elevated archetype.
     *
     * @return array[] Names of the capabilities by role id
     */
    public static function elevated_roles(): array {
        global $DB;
        $roles = [];
        $context = \core\context\system::instance();
        foreach (self::CAPABILITIES as $capability) {
            [$needed, $forbidden] = get_roles_with_cap_in_context($context, $capability);
            foreach (array_diff_key($needed, $forbidden) as $roleid) {
                $roles[(int) $roleid][] = $capability;
            }
        }
        [$in, $params] = $DB->get_in_or_equal(self::ARCHETYPES);
        foreach ($DB->get_fieldset_select('role', 'id', "archetype $in", $params) as $roleid) {
            $roles[(int) $roleid] ??= [];
        }
        // Teachers may restore activities in their own course; only roles of the site and of categories are looked at.
        return $roles;
    }

    /**
     * Everybody with an elevated role in the site or in a category, and the site administrators.
     *
     * @return \stdClass[] By a key such as "role:12" or "admin:2"
     */
    public static function assignments(): array {
        global $CFG, $DB;
        $roles = self::elevated_roles();
        $userfields = \core_user\fields::for_name()->get_sql('u', false, '', '', true)->selects;
        $result = [];
        if ($roles) {
            [$in, $params] = $DB->get_in_or_equal(array_keys($roles), SQL_PARAMS_NAMED, 'role');
            $records = $DB->get_records_sql(
                "SELECT ra.id, ra.userid, ra.roleid, ra.contextid, ra.component, ra.timemodified, ctx.contextlevel, ctx.instanceid,
                        u.username, u.suspended, u.lastaccess, u.currentlogin, u.timecreated, r.shortname, r.name AS rolename,
                        r.archetype $userfields
                   FROM {role_assignments} ra
                   JOIN {context} ctx ON ctx.id = ra.contextid
                   JOIN {user} u ON u.id = ra.userid
                   JOIN {role} r ON r.id = ra.roleid
                  WHERE ctx.contextlevel IN (:system, :category) AND u.deleted = 0 AND ra.roleid $in
               ORDER BY ra.id",
                $params + ['system' => CONTEXT_SYSTEM, 'category' => CONTEXT_COURSECAT]
            );
            foreach ($records as $record) {
                $record->capabilities = $roles[(int) $record->roleid];
                $record->isadmin = false;
                $result['role:' . $record->id] = $record;
            }
        }
        [$in, $params] = $DB->get_in_or_equal(array_filter(array_map('intval', explode(',', $CFG->siteadmins))) ?: [0]);
        $admins = $DB->get_records_sql(
            "SELECT u.id, u.id AS userid, u.username, u.suspended, u.lastaccess, u.currentlogin, u.timecreated $userfields
               FROM {user} u
              WHERE u.deleted = 0 AND u.id $in
           ORDER BY u.id",
            $params
        );
        foreach ($admins as $record) {
            $record->capabilities = self::CAPABILITIES;
            $record->isadmin = true;
            $record->component = '';
            $record->roleid = 0;
            $record->contextid = SYSCONTEXTID;
            $record->contextlevel = CONTEXT_SYSTEM;
            $result['admin:' . $record->userid] = $record;
        }
        $cutoff = config::cutoff('dormantdays');
        foreach ($result as $record) {
            $record->lastseen = max((int) $record->lastaccess, (int) $record->currentlogin);
            // An account that nobody has used yet is dormant only when it is old enough.
            $record->dormant = max($record->lastseen, (int) $record->timecreated) < $cutoff;
        }
        return $result;
    }

    /**
     * Permissions for one of the capabilities that were added in a category only.
     *
     * @return \stdClass[]
     */
    public static function category_overrides(): array {
        global $DB;
        [$in, $params] = $DB->get_in_or_equal(self::CAPABILITIES, SQL_PARAMS_NAMED, 'cap');
        return $DB->get_records_sql(
            "SELECT rc.id, rc.roleid, rc.contextid, rc.capability, rc.timemodified, r.shortname, r.name AS rolename, r.archetype
               FROM {role_capabilities} rc
               JOIN {context} ctx ON ctx.id = rc.contextid
               JOIN {role} r ON r.id = rc.roleid
              WHERE ctx.contextlevel = :category AND rc.permission = :allow AND rc.capability $in
           ORDER BY rc.id",
            $params + ['category' => CONTEXT_COURSECAT, 'allow' => CAP_ALLOW]
        );
    }

    /**
     * Roles that everybody gets and that contain one of the capabilities.
     *
     * @return array[] Capabilities by role id
     */
    public static function open_roles(): array {
        global $CFG;
        $defaults = array_filter([
            (int) ($CFG->defaultuserroleid ?? 0),
            (int) ($CFG->guestroleid ?? 0),
            (int) ($CFG->notloggedinroleid ?? 0),
            (int) ($CFG->defaultfrontpageroleid ?? 0),
        ]);
        return array_filter(array_intersect_key(self::elevated_roles(), array_flip($defaults)));
    }

    /**
     * What is there now and was not there at the last review. Without a review there is nothing to compare with.
     *
     * @param \stdClass[]|null $assignments Result of assignments(), to save reading it twice
     * @return \stdClass[] Assignments and permissions by key
     */
    public static function drift(?array $assignments = null): array {
        $baseline = snapshot_store::latest(self::BASELINE);
        if (!$baseline) {
            return [];
        }
        $known = array_flip($baseline['metrics']['keys'] ?? []);
        $new = [];
        foreach (self::state($assignments ?? self::assignments()) as $key => [$hash, $record]) {
            if (!isset($known[$hash])) {
                $new[$key] = $record;
            }
        }
        return $new;
    }

    /**
     * Time of the last review.
     *
     * @return int 0 if there was none
     */
    public static function reviewed(): int {
        return snapshot_store::latest(self::BASELINE)['timecreated'] ?? 0;
    }

    /**
     * Identifies the present state, so that only what a person has seen can be accepted.
     *
     * @param \stdClass[]|null $assignments Result of assignments(), to save reading it twice
     * @return string
     */
    public static function mark(?array $assignments = null): string {
        $keys = array_column(self::state($assignments ?? self::assignments()), 0);
        sort($keys, SORT_STRING);
        return self::hash('state:' . implode(',', $keys));
    }

    /**
     * Marks everything that is there now as expected.
     *
     * @param \stdClass[]|null $assignments Result of assignments(), if it was checked before
     */
    public static function accept(?array $assignments = null): void {
        $state = self::state($assignments ?? self::assignments());
        snapshot_store::save(self::BASELINE, ['keys' => array_values(array_column($state, 0))]);
        set_config('alertedroles', '', 'tool_siteguardian');
    }

    /**
     * Hash and record of everything that is compared.
     *
     * @param \stdClass[] $assignments
     * @return array[]
     */
    private static function state(array $assignments): array {
        $state = [];
        foreach ($assignments as $key => $record) {
            $state[$key] = [self::hash("a:{$record->userid}:{$record->roleid}:{$record->contextid}"), $record];
        }
        foreach (self::category_overrides() as $record) {
            $state['override:' . $record->id] = [
                self::hash("o:{$record->roleid}:{$record->contextid}:{$record->capability}"),
                $record,
            ];
        }
        return $state;
    }

    /**
     * Keyed hash, so that the stored state cannot be turned back into user ids by trying all numbers.
     *
     * @param string $value
     * @return string
     */
    private static function hash(string $value): string {
        $secret = get_config('tool_siteguardian', 'hashsecret');
        if (!$secret) {
            $secret = random_string(64);
            set_config('hashsecret', $secret, 'tool_siteguardian');
        }
        return hash_hmac('sha256', $value, $secret);
    }

    /**
     * New far-reaching rights that the administrators have not heard of yet.
     *
     * @return \stdClass[]
     */
    public static function unreported(): array {
        $reported = array_filter(explode(',', (string) get_config('tool_siteguardian', 'alertedroles')));
        $drift = self::drift();
        return array_intersect_key($drift, array_diff(self::short_hashes($drift), $reported));
    }

    /**
     * Remembers that the administrators have heard of all new rights.
     */
    public static function mark_reported(): void {
        set_config('alertedroles', implode(',', self::short_hashes(self::drift())), 'tool_siteguardian');
    }

    /**
     * Short hashes are enough to tell findings apart, and the setting stays small.
     *
     * @param array $drift
     * @return string[] By key of the finding
     */
    private static function short_hashes(array $drift): array {
        return array_map(fn($key) => substr(self::hash($key), 0, 16), array_combine(array_keys($drift), array_keys($drift)));
    }
}
