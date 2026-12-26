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

namespace tool_siteguardian\drift;

/**
 * Compares two states of the configuration.
 *
 * @package    tool_siteguardian
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class config_diff {
    /** @var int Largest file in bytes */
    public const MAXBYTES = 20 * 1024 * 1024;

    /** @var string[] Changes in these parts are about who may do what */
    private const RIGHTS = ['roles', 'services', 'oauth2'];

    /** @var string Settings of Moodle that decide who gets in and what is allowed */
    private const IMPORTANT = '/^(siteadmins|auth|forcelogin\w*|guestloginbutton|passwordpolicy|minpassword\w*|enablewebservices'
        . '|webserviceprotocols|curlsecurity\w+|allowframembedding|cookiesecure|cookiehttponly|trusttext\w*|enabletrusttext'
        . '|registerauth|lockout\w+|\w*roleid|preventexecpath|noemailever|debug\w*|loginhttps|allowaccountssameemail'
        . '|allowobjectembed|disablelogintoken|cronclionly|cronremotepassword|opentowebcrawlers|allowthemechangeonurl)$/';

    /**
     * Reads and checks a file.
     *
     * @param string $text
     * @return array
     */
    public static function read(string $text): array {
        if (strlen($text) > self::MAXBYTES) {
            throw new \moodle_exception('error_file_size', 'tool_siteguardian', '', display_size(self::MAXBYTES));
        }
        try {
            $data = json_decode($text, true, 12, JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            throw new \moodle_exception('error_file_json', 'tool_siteguardian', '', $e->getMessage());
        }
        $fields = ['format', 'version', 'secretkey', ...config_state::SECTIONS];
        if (
            !is_array($data) || ($data['format'] ?? '') !== config_state::FORMAT
            || ($data['version'] ?? 0) !== config_state::VERSION
        ) {
            $format = config_state::FORMAT . ' ' . config_state::VERSION;
            throw new \moodle_exception('error_file_format', 'tool_siteguardian', '', $format);
        }
        $wrong = [...array_diff(array_keys($data), $fields), ...array_diff($fields, array_keys($data))];
        foreach (config_state::SECTIONS as $section) {
            if (!is_array($data[$section] ?? null)) {
                $wrong[] = $section;
            }
        }
        if ($wrong || !is_string($data['secretkey'])) {
            throw new \moodle_exception('error_file_fields', 'tool_siteguardian', '', implode(', ', array_unique($wrong)));
        }
        return $data;
    }

    /**
     * Differences between two states.
     *
     * @param array $old
     * @param array $new
     * @param string[] $ignore Names that do not matter, also with * for any text
     * @return \stdClass[] With "section", "key", "change" (added, removed, changed), "old", "new" and "important"
     */
    public static function compare(array $old, array $new, array $ignore = []): array {
        $samekey = $old['secretkey'] === $new['secretkey'];
        $items = [];
        foreach (config_state::SECTIONS as $section) {
            $before = self::flatten($old[$section]);
            $after = self::flatten($new[$section]);
            foreach ($before + $after as $key => $unused) {
                $key = (string) $key;
                $a = $before[$key] ?? null;
                $b = $after[$key] ?? null;
                // A setting that is empty and one that was never saved work in the same way.
                if ((string) $a === (string) $b || self::is_ignored($key, $ignore)) {
                    continue;
                }
                // Two sites have different keys, so only an empty secret can be told from one that is set.
                if (!$samekey && redactor::is_fingerprint($a) && redactor::is_fingerprint($b)) {
                    continue;
                }
                $items[] = (object) [
                    'section' => $section,
                    'key' => $key,
                    'change' => $a === null ? 'added' : ($b === null ? 'removed' : 'changed'),
                    'old' => $a,
                    'new' => $b,
                    'important' => self::is_important($section, $key, $b),
                ];
            }
        }
        usort($items, fn($a, $b) => [$b->important, $a->section, $a->key] <=> [$a->important, $b->section, $b->key]);
        return $items;
    }

    /**
     * Whether a difference is about rights.
     *
     * @param \stdClass $item
     * @return bool
     */
    public static function is_right(\stdClass $item): bool {
        return in_array($item->section, self::RIGHTS, true) || $item->section === 'config' && $item->key === 'siteadmins';
    }

    /**
     * Turns a tree into one row for each value.
     *
     * @param array $tree
     * @param string $prefix
     * @return string[]
     */
    private static function flatten(array $tree, string $prefix = ''): array {
        $rows = [];
        foreach ($tree as $name => $value) {
            if (!is_array($value)) {
                $rows[$prefix . $name] = is_bool($value) ? ($value ? 'yes' : 'no') : (string) $value;
            } else if (array_is_list($value) && array_filter($value, 'is_scalar') === $value) {
                foreach ($value as $entry) {
                    $rows[$prefix . $name . ' > ' . $entry] = 'yes';
                }
            } else {
                $rows += self::flatten($value, $prefix . $name . ' > ');
            }
        }
        return $rows;
    }

    /**
     * Whether a name is on the list.
     *
     * @param string $key
     * @param string[] $ignore
     * @return bool
     */
    private static function is_ignored(string $key, array $ignore): bool {
        $parts = explode(' > ', $key);
        foreach ($ignore as $pattern) {
            $regex = '~^' . str_replace('\*', '.*', preg_quote($pattern, '~')) . '$~i';
            if (preg_match($regex, $key) || preg_match($regex, end($parts)) || preg_match($regex, implode('/', $parts))) {
                return true;
            }
        }
        return false;
    }

    /**
     * Whether a difference can open a door: more rights, other ways to log in, other services.
     *
     * @param string $section
     * @param string $key
     * @param string|null $new
     * @return bool
     */
    private static function is_important(string $section, string $key, ?string $new): bool {
        if ($section === 'config') {
            return (bool) preg_match(self::IMPORTANT, $key);
        }
        if ($section === 'roles') {
            $parts = explode(' > ', $key);
            // A right that was taken away, or a role that is gone, is worth a look but no danger.
            return match ($parts[1] ?? '') {
                'permissions' => $new === 'allow' && self::is_risky(end($parts)),
                'assign', 'override', 'switch' => $new !== null,
                default => false,
            };
        }
        return in_array($section, ['services', 'oauth2'], true) && $new !== null
            || $section === 'plugins' && str_starts_with($key, 'auth_');
    }

    /**
     * Whether Moodle marks a capability as dangerous. A capability that is not known counts as dangerous.
     *
     * @param string $capability
     * @return bool
     */
    private static function is_risky(string $capability): bool {
        $info = get_capability_info($capability, false);
        return !$info || (int) $info->riskbitmask & (RISK_CONFIG | RISK_XSS | RISK_DATALOSS | RISK_PERSONAL | RISK_MANAGETRUST);
    }
}
