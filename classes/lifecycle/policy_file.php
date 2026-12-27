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
 * Policies and limits as a file for version control.
 *
 * The same content always gives the same text, so that a difference in the file is a difference in the rules. Categories are
 * written with their ID number or their names, because their ids differ from site to site.
 *
 * @package    tool_siteguardian
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class policy_file {
    /** @var string Kind of file */
    private const FORMAT = 'siteguardian-policies';

    /** @var int Version of the format */
    private const VERSION = 1;

    /** @var int Largest file in bytes */
    public const MAXBYTES = 1024 * 1024;

    /** @var int Most policies in one file */
    private const MAXPOLICIES = 500;

    /** @var string[][] Numbers of each type of policy */
    public const NUMBERS = [
        policy::BACKUP => ['inactivedays', 'keepbackups', 'maxagedays'],
        policy::COURSE => ['inactivedays', 'maxenrolments', 'gracedays'],
    ];

    /** @var array Values that a type does not use */
    private const UNUSED = [
        policy::BACKUP => ['basis' => 'lastaccess', 'actionstage' => 'prune', 'maxenrolments' => -1, 'gracedays' => 14],
        policy::COURSE => ['keepbackups' => 1, 'maxagedays' => 0],
    ];

    /**
     * The present policies and limits as text.
     *
     * @return string
     */
    public static function export(): string {
        $policies = array_values(self::by_key(policy::all()));
        $settings = ['shellnames' => config::shell_names()];
        foreach (config::names() as $name) {
            $settings[$name] = config::number($name);
        }
        ksort($settings);
        return \tool_siteguardian\cli\gate::json([
            'format' => self::FORMAT,
            'version' => self::VERSION,
            'settings' => $settings,
            'policies' => array_map([self::class, 'export_policy'], $policies),
        ]);
    }

    /**
     * Puts policies in a fixed order. Type and name tell which policy in a file belongs to which one of the site.
     *
     * @param policy[] $policies
     * @return policy[]
     */
    public static function by_key(array $policies): array {
        $result = [];
        foreach ($policies as $policy) {
            $key = self::key($policy->record->policytype, $policy->record->name);
            if (isset($result[$key])) {
                self::refuse('twice', $policy->record->name);
            }
            $result[$key] = $policy;
        }
        ksort($result, SORT_STRING);
        return $result;
    }

    /**
     * Key of a policy.
     *
     * @param string $type
     * @param string $name
     * @return string
     */
    public static function key(string $type, string $name): string {
        return $type . "\0" . $name;
    }

    /**
     * One policy for the file.
     *
     * @param policy $policy
     * @return array
     */
    private static function export_policy(policy $policy): array {
        $record = $policy->record;
        $data = [
            'name' => $record->name,
            'type' => $record->policytype,
            'category' => self::export_category($record->categoryid, $record->name),
        ];
        if ($record->policytype === policy::COURSE) {
            $data += ['stage' => $record->actionstage, 'basis' => $record->basis];
        }
        foreach (self::NUMBERS[$record->policytype] as $field) {
            $data[$field] = $record->$field;
        }
        return $data + ['enabled' => (bool) $record->enabled];
    }

    /**
     * A category as ID number, or as the names from the top down.
     *
     * @param int $id
     * @param string $policy Name of the policy, for the message
     * @return array|null Null for the whole site
     */
    private static function export_category(int $id, string $policy): ?array {
        global $DB;
        if (!$id) {
            return null;
        }
        $category = $DB->get_record('course_categories', ['id' => $id], 'id, idnumber, path');
        if (!$category) {
            self::refuse('category', $policy);
        }
        $idnumber = (string) $category->idnumber;
        if ($idnumber !== '' && $DB->count_records('course_categories', ['idnumber' => $idnumber]) === 1) {
            return ['idnumber' => $idnumber];
        }
        $ids = array_filter(explode('/', $category->path));
        [$in, $params] = $DB->get_in_or_equal($ids);
        $names = $DB->get_records_select_menu('course_categories', "id $in", $params, '', 'id, name');
        return ['path' => array_map(fn($part) => $names[$part], array_values($ids))];
    }

    /**
     * Reads and checks a file. Nothing is changed. Everything that is not known or not clear is refused.
     *
     * @param string $text
     * @return \stdClass "settings" by name, and "policies" by key with the fields of a policy record
     */
    public static function read(string $text): \stdClass {
        if (strlen($text) > self::MAXBYTES) {
            self::refuse('size', display_size(self::MAXBYTES));
        }
        try {
            $data = json_decode($text, true, 10, JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            self::refuse('json', $e->getMessage());
        }
        $fields = ['format', 'version', 'settings', 'policies'];
        self::check_fields($data, $fields, '');
        if ($data['format'] !== self::FORMAT || $data['version'] !== self::VERSION) {
            self::refuse('format', self::FORMAT . ' ' . self::VERSION);
        }
        if (!is_array($data['policies']) || !array_is_list($data['policies']) || count($data['policies']) > self::MAXPOLICIES) {
            self::refuse('value', 'policies');
        }
        $policies = [];
        foreach ($data['policies'] as $row) {
            $policy = self::read_policy($row);
            $key = self::key($policy->policytype, $policy->name);
            if (isset($policies[$key])) {
                self::refuse('twice', $policy->name);
            }
            $policies[$key] = $policy;
        }
        return (object) ['settings' => self::read_settings($data['settings']), 'policies' => $policies];
    }

    /**
     * Checks the limits. Those that are missing in the file stay as they are.
     *
     * @param mixed $settings
     * @return array
     */
    private static function read_settings($settings): array {
        if (!is_array($settings)) {
            self::refuse('value', 'settings');
        }
        foreach ($settings as $name => $value) {
            if ($name === 'shellnames') {
                $wrong = fn($word) => !is_string($word) || clean_param($word, PARAM_TEXT) !== $word;
                if (!is_array($value) || array_filter($value, $wrong)) {
                    self::refuse('value', $name);
                }
                continue;
            }
            if (!in_array($name, config::names(), true)) {
                self::refuse('unknown', (string) $name);
            }
            [, $min, $max] = config::limits($name);
            if (!is_int($value) || $value < $min || $value > $max) {
                self::refuse('range', (object) ['name' => $name, 'min' => $min, 'max' => $max]);
            }
        }
        return $settings;
    }

    /**
     * Checks one policy.
     *
     * @param mixed $row
     * @return \stdClass
     */
    private static function read_policy($row): \stdClass {
        $type = is_array($row) ? ($row['type'] ?? null) : null;
        if (!is_string($type) || !isset(self::NUMBERS[$type])) {
            self::refuse('value', 'type');
        }
        $texts = $type === policy::COURSE ? ['name', 'stage', 'basis'] : ['name'];
        $fields = ['type', 'category', 'enabled', ...$texts, ...self::NUMBERS[$type]];
        self::check_fields($row, $fields, (string) json_encode($row['name'] ?? ''));
        foreach ($texts as $field) {
            // The form accepts names such as "p<0.05". Every output escapes them.
            $clean = $field === 'name' ? PARAM_RAW_TRIMMED : PARAM_TEXT;
            if (!is_string($row[$field]) || trim(clean_param($row[$field], $clean)) !== $row[$field]) {
                self::refuse('value', $field);
            }
        }
        foreach (self::NUMBERS[$type] as $field) {
            if (!is_int($row[$field])) {
                self::refuse('value', $row['name'] . ': ' . $field);
            }
        }
        if (!is_bool($row['enabled']) || \core_text::strlen($row['name']) > 255) {
            self::refuse('value', $row['name'] . ': enabled, name');
        }
        $data = (object) (array_intersect_key($row, array_flip(self::NUMBERS[$type])) + self::UNUSED[$type] + [
            'name' => $row['name'],
            'policytype' => $type,
            'categoryid' => self::find_category($row['category'], $row['name']),
            'basis' => $row['basis'] ?? '',
            'actionstage' => $row['stage'] ?? '',
            'enabled' => $row['enabled'],
        ]);
        $errors = policy::validate($data);
        if ($errors) {
            $messages = array_map(fn($field, $error) => "$field: $error", array_keys($errors), $errors);
            self::refuse('policy', (object) ['name' => $data->name, 'errors' => implode(' ', $messages)]);
        }
        return $data;
    }

    /**
     * Finds a category. One that is not there or not clear stops the import, because the policy would work somewhere else.
     *
     * @param mixed $category
     * @param string $policy Name of the policy, for the message
     * @return int 0 only if the file says null, which is the whole site
     */
    private static function find_category($category, string $policy): int {
        global $DB;
        if ($category === null) {
            return 0;
        }
        $found = [];
        $kind = is_array($category) && count($category) === 1 ? array_key_first($category) : '';
        $value = $category[$kind] ?? null;
        if ($kind === 'idnumber' && is_string($value) && $value !== '') {
            $found = $DB->get_records('course_categories', ['idnumber' => $value], '', 'id');
        } else if ($kind === 'path' && is_array($value)) {
            $parents = [0];
            foreach ($value as $name) {
                if (!is_string($name) || !$parents) {
                    self::refuse('category', $policy);
                }
                [$in, $params] = $DB->get_in_or_equal($parents);
                $found = $DB->get_records_select('course_categories', "parent $in AND name = ?", [...$params, $name], '', 'id');
                $parents = array_keys($found);
            }
        }
        if (count($found) !== 1) {
            self::refuse('category', $policy);
        }
        return (int) reset($found)->id;
    }

    /**
     * Refuses missing and unknown fields. A word that is written wrongly must not be ignored in silence.
     *
     * @param mixed $data
     * @param string[] $fields
     * @param string $place
     */
    private static function check_fields($data, array $fields, string $place): void {
        if (!is_array($data)) {
            self::refuse('value', $place ?: 'file');
        }
        $wrong = [...array_diff(array_keys($data), $fields), ...array_diff($fields, array_keys($data))];
        if ($wrong) {
            self::refuse('fields', trim($place . ' ' . implode(', ', $wrong)));
        }
    }

    /**
     * Stops with a message.
     *
     * @param string $reason
     * @param mixed $detail
     * @return never
     */
    private static function refuse(string $reason, $detail) {
        throw new \moodle_exception('error_file_' . $reason, 'tool_siteguardian', '', $detail);
    }
}
