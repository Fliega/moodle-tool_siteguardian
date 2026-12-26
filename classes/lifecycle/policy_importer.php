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

use tool_siteguardian\config;

/**
 * Brings the site to the state of a file with policies.
 *
 * An import never switches a policy on. New and changed policies are off afterwards. To switch them on, a person who may run
 * cleanups sees their previews first and confirms them with a code, as on the dashboard.
 *
 * @package    tool_siteguardian
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class policy_importer {
    /** @var string[] Settings that decide how much is deleted: a higher number, a lower number, or a shorter time than before */
    private const DELETING = [
        'archivedays' => 'time', 'logarchivemonths' => 'time', 'logkeepmonths' => 'time', 'recentdays' => 'less',
        'coursesperrun' => 'more',
    ];

    /** @var string Kind of preview that belongs to an import */
    private const APPROVAL = 'policy_import';

    /** @var policy[] Policies of the site by key */
    private array $present;

    /**
     * Constructor.
     *
     * @param \stdClass $file Result of policy_file::read()
     */
    public function __construct(
        /** @var \stdClass Result of policy_file::read() */
        private readonly \stdClass $file
    ) {
        $this->present = policy_file::by_key(policy::all());
    }

    /**
     * Settings of the file with which more would be deleted. Like policies, they need an approval.
     *
     * @return int[][] Old and new value by name
     */
    public function held(): array {
        $held = [];
        foreach (self::DELETING as $name => $direction) {
            $old = config::number($name);
            $new = $this->file->settings[$name] ?? $old;
            $ismore = match ($direction) {
                'more' => $new > $old,
                'less' => $new < $old,
                // 0 means never.
                default => $new && (!$old || $new < $old),
            };
            if ($ismore) {
                $held[$name] = [$old, $new];
            }
        }
        return $held;
    }

    /**
     * What an import would do.
     *
     * @return \stdClass[] With "kind" (setting or policy), "name", "action" (add, change, off or extra) and "fields" with the old
     *                     and the new value of each
     */
    public function changes(): array {
        $changes = [];
        foreach ($this->file->settings as $name => $value) {
            $old = $name === 'shellnames' ? config::shell_names() : config::number($name);
            $new = $name === 'shellnames' ? config::clean_words($value) : $value;
            if ($old !== $new) {
                $fields = [$name => [$old, $new]];
                $changes[] = (object) ['kind' => 'setting', 'name' => $name, 'action' => 'change', 'fields' => $fields];
            }
        }
        foreach ($this->file->policies as $key => $data) {
            $policy = $this->present[$key] ?? null;
            $fields = $policy ? self::compare($policy, $data) : [];
            $action = match (true) {
                !$policy => 'add',
                (bool) $fields => 'change',
                $policy->record->enabled && !$data->enabled => 'off',
                default => '',
            };
            if ($action) {
                $changes[] = (object) [
                    'kind' => 'policy', 'name' => $data->name, 'action' => $action, 'fields' => $fields, 'key' => $key,
                ];
            }
        }
        foreach (array_diff_key($this->present, $this->file->policies) as $policy) {
            $changes[] = (object) ['kind' => 'policy', 'name' => $policy->record->name, 'action' => 'extra', 'fields' => []];
        }
        return $changes;
    }

    /**
     * Rules that differ.
     *
     * @param policy $policy
     * @param \stdClass $data
     * @return array[] Old and new value by field
     */
    private static function compare(policy $policy, \stdClass $data): array {
        $names = [...policy_file::NUMBERS[$data->policytype], 'categoryid'];
        if ($data->policytype === policy::COURSE) {
            array_push($names, 'basis', 'actionstage');
        }
        $fields = [];
        foreach ($names as $name) {
            if ($policy->record->$name !== $data->$name) {
                $fields[$name] = [$policy->record->$name, $data->$name];
            }
        }
        return $fields;
    }

    /**
     * Carries out the changes, all of them or none. Policies that the file does not contain stay, and settings with which more
     * would be deleted wait for the approval.
     *
     * @param int $userid 0 for the command line
     * @return int Number of changes
     */
    public function apply(int $userid): int {
        global $DB;
        $held = $this->held();
        $changes = array_filter(
            $this->changes(),
            fn($change) => $change->action !== 'extra' && ($change->kind !== 'setting' || !isset($held[$change->name]))
        );
        if (!$changes) {
            return 0;
        }
        $transaction = $DB->start_delegated_transaction();
        try {
            foreach ($changes as $change) {
                if ($change->kind === 'setting') {
                    $value = $this->file->settings[$change->name];
                    self::set($change->name, is_array($value) ? implode("\n", $value) : (string) $value);
                } else if ($change->action === 'off') {
                    $this->present[$change->key]->disable();
                } else {
                    $data = clone $this->file->policies[$change->key];
                    $data->id = isset($this->present[$change->key]) ? $this->present[$change->key]->record->id : 0;
                    policy::save($data, $userid);
                }
            }
            $names = array_map(fn($change) => $change->action . ' ' . $change->kind . ' "' . $change->name . '"', $changes);
            audit_log::add('policy_import', implode(', ', $names), count($changes), 0, false, $userid);
            $transaction->allow_commit();
        } catch (\Throwable $e) {
            // The settings are cached outside of the database.
            \cache_helper::invalidate_by_definition('core', 'config', [], 'tool_siteguardian');
            $transaction->rollback($e);
        }
        $this->present = policy_file::by_key(policy::all());
        return count($changes);
    }

    /**
     * Stores a setting and writes it to the report about changes of settings.
     *
     * @param string $name
     * @param string $value
     */
    private static function set(string $name, string $value): void {
        $old = get_config('tool_siteguardian', $name);
        set_config($name, $value, 'tool_siteguardian');
        add_to_config_log($name, $old === false ? null : $old, $value, 'tool_siteguardian');
    }

    /**
     * Policies that are on in the file but not on the site.
     *
     * @return policy[]
     */
    public function waiting(): array {
        $wanted = array_filter($this->file->policies, fn($data) => $data->enabled);
        return array_values(array_filter(
            array_intersect_key($this->present, $wanted),
            fn($policy) => !$policy->is_effective()
        ));
    }

    /**
     * Shows what the waiting policies would do today.
     *
     * @param int $userid Person who is going to confirm it
     * @return \stdClass "code" for approve(), and "previews": results of the previews by name of the policy
     */
    public function preview(int $userid): \stdClass {
        self::check_person($userid);
        $previews = [];
        $ids = [];
        foreach ($this->waiting() as $policy) {
            $previews[$policy->record->name] = cleanup_executor::preview($policy->action(), $policy, $userid);
            $ids[] = self::fingerprint($policy);
        }
        $ids[] = $this->held_fingerprint();
        return (object) ['code' => preview_store::add(self::APPROVAL, 0, $ids, $userid), 'previews' => $previews];
    }

    /**
     * Switches the waiting policies on, if they are still the ones that were previewed.
     *
     * @param string $code Works once and for 30 minutes
     * @param int $userid
     * @return string[] Names of the policies and settings
     */
    public function approve(string $code, int $userid): array {
        global $DB;
        self::check_person($userid);
        $seen = preview_store::take($code, self::APPROVAL, 0, $userid);
        $waiting = $this->waiting();
        $held = $this->held();
        if (!in_array($this->held_fingerprint(), $seen, true)) {
            throw new \moodle_exception('error_token', 'tool_siteguardian');
        }
        foreach ($waiting as $policy) {
            if (!in_array(self::fingerprint($policy), $seen, true)) {
                throw new \moodle_exception('error_token', 'tool_siteguardian');
            }
        }
        $transaction = $DB->start_delegated_transaction();
        foreach ($held as $name => [, $value]) {
            self::set($name, (string) $value);
        }
        if ($held) {
            audit_log::add('policy_import', 'change setting ' . implode(', ', array_keys($held)), count($held), 0, false, $userid);
        }
        foreach ($waiting as $policy) {
            $policy->enable($userid);
        }
        $transaction->allow_commit();
        $this->present = policy_file::by_key(policy::all());
        return [...array_map(fn($policy) => $policy->record->name, $waiting), ...array_keys($held)];
    }

    /**
     * Changes as soon as one of the held settings changes, on the site or in the file.
     *
     * @return string
     */
    private function held_fingerprint(): string {
        return hash('sha256', 'settings' . json_encode($this->held(), JSON_THROW_ON_ERROR));
    }

    /**
     * Refuses people who may not switch policies on.
     *
     * @param int $userid
     */
    private static function check_person(int $userid): void {
        $context = \core\context\system::instance();
        if (!policy::may_execute($userid) || !has_capability('tool/siteguardian:managepolicies', $context, $userid)) {
            throw new \moodle_exception('error_approver', 'tool_siteguardian');
        }
    }

    /**
     * Changes as soon as a rule of the policy changes.
     *
     * @param policy $policy
     * @return string
     */
    private static function fingerprint(policy $policy): string {
        $rules = array_diff_key((array) $policy->record, array_flip(['enabled', 'approvedby', 'timeapproved', 'usermodified']));
        return hash('sha256', json_encode($rules, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE));
    }
}
