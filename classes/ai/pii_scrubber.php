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

namespace tool_siteguardian\ai;

/**
 * Removes personal data and secrets from a log before it leaves the site.
 *
 * Addresses, tokens and paths are found by their form. Names and usernames are found by comparing the words of the log with
 * the accounts of this site. A name of somebody without an account cannot be recognised.
 *
 * @package    tool_siteguardian
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class pii_scrubber {
    /** @var int Longest text that is looked at */
    private const MAXLENGTH = 65536;

    /** @var string[] Replacement by pattern, in this order */
    private const PATTERNS = [
        // Connection strings and links with a password.
        '~\b([a-z][a-z0-9+.\-]*://)[^\s/:@]+:[^\s/@]+@~i' => '$1[CREDENTIALS]@',
        '~[\p{L}\p{N}._%+\-]+@[\p{L}\p{N}.\-]+\.\p{L}{2,}~u' => '[EMAIL]',
        // Values behind a name that says that they are secret.
        '~\b((?:auth|access|refresh|bearer|ws|private|csrf|api|session|sess|moodle)?[_\-]?(?:token|sesskey|session|sessionid|sid|'
            . 'password|passwd|pwd|pass|secret|apikey|api_key|key|authorization|cookie|MoodleSession\w*))'
            . '(["\']?\s*(?:=>|[=:])\s*["\']?)(?:Bearer\s+|Basic\s+)?[^\s"\'&,;)\]}]+~i' => '$1$2[SECRET]',
        '~\b(Bearer|Basic)\s+[A-Za-z0-9._\-+/=]{8,}~i' => '$1 [SECRET]',
        '~\beyJ[A-Za-z0-9_\-]+\.[A-Za-z0-9_\-]+(?:\.[A-Za-z0-9_\-]*)?~' => '[TOKEN]',
        // Values behind a name that says that they belong to a person.
        '~\b(user(?:name|id)?|login|firstname|lastname|fullname|idnumber|phone\d?|address|recipient)'
            . '(["\']?\s*(?:=>|[=:])\s*)(?:"[^"\n]*"|\'[^\'\n]*\'|[^\s,;)\]}&]+)~i' => '$1$2[USER]',
        // IPv6 before IPv4, because an address can contain both.
        '~(?<![\w:.])(?:(?:[0-9a-f]{1,4}:){7}[0-9a-f]{1,4}|(?:[0-9a-f]{1,4}:){1,7}:(?:[0-9a-f]{1,4}(?::[0-9a-f]{1,4}){0,6})?'
            . '|::(?:ffff:)?(?:\d{1,3}\.){3}\d{1,3}'
            . '|::(?:[0-9a-f]{1,4}(?::[0-9a-f]{1,4}){0,6})?(?=[\s,;)\]/%"\']|$))(?:%\w+)?~i' => '[IP]',
        '~(?<![\d.])(?:(?:25[0-5]|2[0-4]\d|1?\d?\d)\.){3}(?:25[0-5]|2[0-4]\d|1?\d?\d)(?![\d.]*\d)~' => '[IP]',
        // Long random texts: session ids, hashes, keys.
        '~\b(?=[A-Za-z0-9_\-]*\d)(?=[A-Za-z0-9_\-]*[A-Za-z])[A-Za-z0-9_\-]{24,}\b~' => '[TOKEN]',
        '~\b[0-9a-f]{16,}\b~i' => '[TOKEN]',
        // Home directories contain the name of an account.
        '~(/home/|/Users/|C:\\\\Users\\\\)[^/\\\\\s:]+~i' => '$1[USER]',
        // The query of a link can contain anything.
        '~(https?://[^\s?"\'<>]+)\?[^\s"\'<>]*~i' => '$1?[QUERY]',
    ];

    /**
     * Removes everything that can be recognised.
     *
     * @param string $text
     * @return string
     */
    public static function scrub(string $text): string {
        $text = fix_utf8($text);
        if (\core_text::strlen($text) > self::MAXLENGTH) {
            $text = \core_text::substr($text, -self::MAXLENGTH);
            // The first line may be half an address that no pattern recognises any more.
            $text = (string) preg_replace('/^[^\n]*\n/', '', $text, 1);
        }
        $text = self::paths($text);
        foreach (self::PATTERNS as $pattern => $replacement) {
            // An error of the regular expression must not let the text through as it is.
            $text = preg_replace($pattern, $replacement, $text) ?? throw new \moodle_exception('error_scrub', 'tool_siteguardian');
        }
        return self::people($text);
    }

    /**
     * Replaces the folders and the address of this site.
     *
     * @param string $text
     * @return string
     */
    private static function paths(string $text): string {
        global $CFG;
        $places = array_filter([
            (string) ($CFG->dataroot ?? '') => '[MOODLEDATA]',
            (string) ($CFG->tempdir ?? '') => '[MOODLEDATA]/temp',
            (string) ($CFG->cachedir ?? '') => '[MOODLEDATA]/cache',
            (string) ($CFG->localcachedir ?? '') => '[MOODLEDATA]/localcache',
            (string) ($CFG->backuptempdir ?? '') => '[MOODLEDATA]/temp/backup',
            (string) ($CFG->dirroot ?? '') => '[MOODLE_ROOT]',
            (string) ($CFG->root ?? '') => '[MOODLE_ROOT]',
            (string) ($CFG->wwwroot ?? '') => '[SITE]',
            (string) ($CFG->dbhost ?? '') . ':' => '[DBHOST]:',
        ], fn($place) => strlen((string) $place) > 3, ARRAY_FILTER_USE_KEY);
        foreach (array_keys($places) as $place) {
            $real = realpath((string) $place);
            if ($real && !isset($places[$real])) {
                $places[$real] = $places[$place];
            }
        }
        // The longest first, because one folder can be inside of another.
        uksort($places, fn($a, $b) => strlen((string) $b) <=> strlen((string) $a));
        return str_replace(array_map('strval', array_keys($places)), array_values($places), $text);
    }

    /**
     * Replaces usernames and names of accounts of this site.
     *
     * @param string $text
     * @return string
     */
    private static function people(string $text): string {
        global $DB;
        preg_match_all('/[\p{L}\p{N}][\p{L}\p{M}\p{N}._\'\-]*[\p{L}\p{M}\p{N}]/u', $text, $matches);
        $words = array_values(array_unique($matches[0]));
        $lower = array_values(array_unique(array_map([\core_text::class, 'strtolower'], $words)));
        $replace = [];
        foreach (array_chunk($lower, 500) as $chunk) {
            [$in, $params] = $DB->get_in_or_equal($chunk);
            foreach ($DB->get_fieldset_select('user', 'username', "username $in", $params) as $username) {
                if (\core_text::strlen($username) > 2 && !in_array($username, ['guest', 'admin', 'user'], true)) {
                    $replace[] = $username;
                }
            }
        }
        foreach (array_chunk($words, 500) as $chunk) {
            [$in, $params] = $DB->get_in_or_equal($chunk, SQL_PARAMS_NAMED, 'word');
            // Only names of which both parts are in the text, else words such as "Backup" could count as a name.
            [$in2, $params2] = $DB->get_in_or_equal($words, SQL_PARAMS_NAMED, 'other');
            $records = $DB->get_recordset_sql(
                "SELECT DISTINCT firstname, lastname FROM {user} WHERE deleted = 0 AND lastname $in AND firstname $in2",
                $params + $params2,
                0,
                1000
            );
            foreach ($records as $record) {
                array_push($replace, $record->firstname, $record->lastname);
            }
            $records->close();
        }
        // Names of several words, such as "Anna Maria", are not found word by word.
        foreach (array_chunk(self::phrases($text), 500) as $chunk) {
            [$in, $params] = $DB->get_in_or_equal($chunk, SQL_PARAMS_NAMED, 'name');
            [$in2, $params2] = $DB->get_in_or_equal($chunk, SQL_PARAMS_NAMED, 'full');
            $names = $DB->get_fieldset_select('user', $DB->sql_concat('firstname', "' '", 'lastname'), 'deleted = 0 AND ('
                . $DB->sql_concat('firstname', "' '", 'lastname') . " $in OR "
                . $DB->sql_concat('lastname', "', '", 'firstname') . " $in2)", $params + $params2);
            foreach ($names as $name) {
                array_push($replace, $name, ...explode(' ', $name));
            }
        }
        return self::replace_words($text, $replace);
    }

    /**
     * Groups of two to six words that stand together and have a capital letter.
     *
     * @param string $text
     * @return string[]
     */
    private static function phrases(string $text): array {
        preg_match_all('/\p{L}[\p{L}\p{M}\'\-]*+(?:,? \p{L}[\p{L}\p{M}\'\-]*+)++/u', $text, $matches);
        $phrases = [];
        foreach (array_unique($matches[0]) as $match) {
            $words = explode(' ', $match);
            for ($start = 0; $start < count($words) - 1; $start++) {
                for ($length = 2; $length <= 6 && $start + $length <= count($words); $length++) {
                    $phrase = rtrim(implode(' ', array_slice($words, $start, $length)), ',');
                    if ($phrase !== \core_text::strtolower($phrase)) {
                        $phrases[$phrase] = true;
                    }
                }
            }
        }
        // The end of a log says most, so the last groups are the ones that count.
        return array_map('strval', array_slice(array_keys($phrases), -10000));
    }

    /**
     * Replaces whole words.
     *
     * @param string $text
     * @param string[] $words
     * @return string
     */
    private static function replace_words(string $text, array $words): string {
        $words = array_unique(array_filter($words, fn($word) => \core_text::strlen(trim((string) $word)) > 1));
        usort($words, fn($a, $b) => strlen($b) <=> strlen($a));
        foreach (array_chunk($words, 200) as $chunk) {
            $group = implode('|', array_map(fn($word) => preg_quote($word, '/'), $chunk));
            $pattern = '/(?<![\p{L}\p{N}\[])(?:' . $group . ')(?![\p{L}\p{N}])/iu';
            $text = preg_replace($pattern, '[USER]', $text) ?? throw new \moodle_exception('error_scrub', 'tool_siteguardian');
        }
        return $text;
    }
}
