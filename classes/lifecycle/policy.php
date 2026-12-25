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

namespace tool_siteguardian\lifecycle;

/**
 * A rule for old backups or old courses.
 *
 * A policy does nothing until somebody has seen its preview and switched it on. Every change switches it off again.
 *
 * @package    tool_siteguardian
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class policy {
    /** @var string Table */
    public const TABLE = 'tool_siteguardian_policies';

    /** @var string Rule for backups */
    public const BACKUP = 'backup';

    /** @var string Rule for courses */
    public const COURSE = 'course';

    /** @var string[] Action of each stage */
    public const STAGES = [
        'prune' => 'backup_retention',
        'archive' => 'course_archive',
        'notice' => 'course_notice',
        'delete' => 'course_delete',
    ];

    /** @var string[] What the age is counted from */
    public const BASES = ['enddate', 'lastaccess', 'timecreated'];

    /** @var int[] Shortest age in days that a rule for courses may have */
    public const MINDAYS = ['archive' => 30, 'notice' => 90, 'delete' => 180];

    /**
     * Constructor.
     *
     * @param \stdClass $record
     */
    private function __construct(
        /** @var \stdClass Row of the table with numbers as int */
        public readonly \stdClass $record
    ) {
    }

    /**
     * Creates the object for a row.
     *
     * @param \stdClass $record
     * @return self
     */
    private static function from_record(\stdClass $record): self {
        foreach ((array) $record as $field => $value) {
            if (!in_array($field, ['name', 'policytype', 'basis', 'actionstage'], true)) {
                $record->$field = (int) $value;
            }
        }
        return new self($record);
    }

    /**
     * Reads a policy.
     *
     * @param int $id
     * @return self
     */
    public static function get(int $id): self {
        global $DB;
        return self::from_record($DB->get_record(self::TABLE, ['id' => $id], '*', MUST_EXIST));
    }

    /**
     * Reads a policy that may have been deleted.
     *
     * @param int $id
     * @return self|null
     */
    public static function find(int $id): ?self {
        global $DB;
        $record = $DB->get_record(self::TABLE, ['id' => $id]);
        return $record ? self::from_record($record) : null;
    }

    /**
     * All policies.
     *
     * @param string|null $type
     * @return self[]
     */
    public static function all(?string $type = null): array {
        global $DB;
        $records = $DB->get_records(self::TABLE, $type ? ['policytype' => $type] : [], 'policytype, inactivedays, id');
        return array_map(fn($record) => self::from_record($record), array_values($records));
    }

    /**
     * Policies that are switched on by somebody who may still do so.
     *
     * @param string $type
     * @return self[]
     */
    public static function enabled(string $type): array {
        return array_values(array_filter(self::all($type), fn($policy) => $policy->is_effective()));
    }

    /**
     * Whether the policy is switched on and the person who did it still has the right to delete.
     *
     * @return bool
     */
    public function is_effective(): bool {
        return $this->record->enabled && self::may_execute($this->record->approvedby);
    }

    /**
     * Whether a person may run cleanups at this moment.
     *
     * @param int $userid
     * @return bool
     */
    public static function may_execute(int $userid): bool {
        $user = $userid ? \core_user::get_user($userid, 'id, deleted, suspended') : false;
        return $user && !$user->deleted && !$user->suspended
            && has_capability('tool/siteguardian:executecleanup', \core\context\system::instance(), $userid);
    }

    /**
     * Stores a policy, switched off.
     *
     * @param \stdClass $data Fields from the form, "id" to change a policy
     * @param int $userid
     * @return int
     */
    public static function save(\stdClass $data, int $userid): int {
        global $DB;
        $errors = self::validate($data);
        if ($errors) {
            throw new \invalid_parameter_exception(implode(' ', $errors));
        }
        $backup = $data->policytype === self::BACKUP;
        $record = (object) [
            'name' => \core_text::substr(trim($data->name), 0, 255),
            'policytype' => $data->policytype,
            'categoryid' => (int) $data->categoryid,
            'basis' => $backup ? 'lastaccess' : $data->basis,
            'inactivedays' => (int) $data->inactivedays,
            'maxenrolments' => $backup ? -1 : (int) $data->maxenrolments,
            'actionstage' => $backup ? 'prune' : $data->actionstage,
            'keepbackups' => (int) $data->keepbackups,
            'maxagedays' => (int) $data->maxagedays,
            'gracedays' => (int) $data->gracedays,
            'enabled' => 0,
            'approvedby' => 0,
            'timeapproved' => 0,
            'usermodified' => $userid,
            'timemodified' => time(),
        ];
        if (!empty($data->id)) {
            $record->id = self::get((int) $data->id)->record->id;
            $DB->update_record(self::TABLE, $record);
            // A preview of the old conditions must not switch on the new ones.
            $DB->delete_records(preview_store::TABLE, ['policyid' => $record->id]);
            $action = 'updated';
        } else {
            $record->timecreated = time();
            $record->id = $DB->insert_record(self::TABLE, $record);
            $action = 'created';
        }
        \tool_siteguardian\event\policy_changed::fire((int) $record->id, $action);
        return (int) $record->id;
    }

    /**
     * Checks the fields of a policy.
     *
     * @param \stdClass $data
     * @return string[] Messages by field
     */
    public static function validate(\stdClass $data): array {
        global $DB;
        $errors = [];
        if (trim((string) $data->name) === '') {
            $errors['name'] = get_string('required');
        }
        if ((int) $data->categoryid && !$DB->record_exists('course_categories', ['id' => (int) $data->categoryid])) {
            $errors['categoryid'] = get_string('error_category', 'tool_siteguardian');
        }
        foreach (['inactivedays', 'keepbackups', 'maxagedays'] as $field) {
            if ((int) $data->$field < 0 || (int) $data->$field > 36500) {
                $errors[$field] = get_string('error_range', 'tool_siteguardian', (object) ['min' => 0, 'max' => 36500]);
            }
        }
        if ($data->policytype === self::BACKUP) {
            if ((int) $data->keepbackups === 0 && (int) $data->maxagedays === 0) {
                $errors['maxagedays'] = get_string('error_allbackups', 'tool_siteguardian');
            }
            return $errors;
        }
        return $errors + self::validate_course($data);
    }

    /**
     * Checks the fields of a policy for courses.
     *
     * @param \stdClass $data
     * @return string[]
     */
    private static function validate_course(\stdClass $data): array {
        $errors = [];
        if ($data->policytype !== self::COURSE) {
            $errors['policytype'] = get_string('error_type', 'tool_siteguardian');
        }
        if (!in_array($data->basis, self::BASES, true)) {
            $errors['basis'] = get_string('error_type', 'tool_siteguardian');
        }
        $min = self::MINDAYS[$data->actionstage] ?? null;
        if ($min === null) {
            $errors['actionstage'] = get_string('error_type', 'tool_siteguardian');
        } else if ((int) $data->inactivedays < $min) {
            $errors['inactivedays'] = get_string('error_range', 'tool_siteguardian', (object) ['min' => $min, 'max' => 36500]);
        }
        if ((int) $data->gracedays < 7 || (int) $data->gracedays > 365) {
            $errors['gracedays'] = get_string('error_range', 'tool_siteguardian', (object) ['min' => 7, 'max' => 365]);
        }
        if ((int) $data->maxenrolments < -1) {
            $errors['maxenrolments'] = get_string('error_range', 'tool_siteguardian', (object) ['min' => -1, 'max' => 1000000]);
        }
        return $errors;
    }

    /**
     * Switches the policy on. The caller has checked the preview.
     *
     * @param int $userid
     */
    public function enable(int $userid): void {
        $this->set_state(1, $userid, time(), 'enabled');
    }

    /**
     * Switches the policy off.
     */
    public function disable(): void {
        $this->set_state(0, 0, 0, 'disabled');
    }

    /**
     * Stores whether the policy is on.
     *
     * @param int $enabled
     * @param int $userid
     * @param int $time
     * @param string $action
     */
    private function set_state(int $enabled, int $userid, int $time, string $action): void {
        global $DB;
        $DB->update_record(self::TABLE, (object) [
            'id' => $this->record->id,
            'enabled' => $enabled,
            'approvedby' => $userid,
            'timeapproved' => $time,
        ]);
        \tool_siteguardian\event\policy_changed::fire($this->record->id, $action);
    }

    /**
     * Deletes the policy. Courses that were announced by it are not deleted any more.
     */
    public function delete(): void {
        global $DB;
        $DB->delete_records(self::TABLE, ['id' => $this->record->id]);
        \tool_siteguardian\event\policy_changed::fire($this->record->id, 'deleted');
    }

    /**
     * Name of the action that this policy runs.
     *
     * @return string
     */
    public function action(): string {
        return self::STAGES[$this->record->actionstage];
    }

    /**
     * Adds the recommended policies, switched off.
     *
     * @param int $userid
     * @return int[] Ids
     */
    public static function add_presets(int $userid): array {
        $defaults = [
            'categoryid' => 0, 'basis' => 'enddate', 'maxenrolments' => -1, 'keepbackups' => 1, 'maxagedays' => 0,
            'gracedays' => 14,
        ];
        $presets = [
            'backup' => ['policytype' => self::BACKUP, 'actionstage' => 'prune', 'inactivedays' => 365],
            'archive' => ['policytype' => self::COURSE, 'actionstage' => 'archive', 'inactivedays' => 183],
            'notice' => ['policytype' => self::COURSE, 'actionstage' => 'notice', 'inactivedays' => 548],
            'delete' => ['policytype' => self::COURSE, 'actionstage' => 'delete', 'inactivedays' => 730],
        ];
        $ids = [];
        foreach ($presets as $name => $preset) {
            $title = get_string('preset_' . $name, 'tool_siteguardian');
            $ids[] = self::save((object) ($preset + $defaults + ['name' => $title]), $userid);
        }
        return $ids;
    }
}
