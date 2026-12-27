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

/**
 * Looks for risky patterns in the code of a plugin. Nothing of the plugin is run.
 *
 * It finds patterns, not proven holes: each hit is a reason for somebody to look at the place.
 *
 * @package    tool_siteguardian
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class code_scanner {
    /** @var int Files that are read for each plugin */
    private const FILES = 3000;

    /** @var int Largest file in bytes */
    private const BYTES = 1048576;

    /** @var string Folders without code of the plugin itself */
    private const SKIPPED = '~/(vendor|node_modules|thirdparty|tests|lang|\.git)/~';

    /** @var string[] Methods of $DB whose first argument is SQL */
    private const SQL = [
        'execute', 'get_records_sql', 'get_record_sql', 'get_recordset_sql', 'get_field_sql', 'get_fieldset_sql',
        'count_records_sql', 'record_exists_sql', 'get_records_sql_menu',
    ];

    /** @var string Names of variables that usually hold parts of a query, not values */
    private const HELPERS = '/sql|in|where|join|select|from|order|sort|field|cond|like|param|table|concat|name|group/i';

    /** @var string[] Functions that hand over what somebody has sent */
    private const INPUT = ['optional_param', 'required_param', 'optional_param_array', 'required_param_array'];

    /** @var string[] Functions that check who somebody is */
    private const LOGIN = [
        'require_login', 'require_course_login', 'require_admin', 'admin_externalpage_setup', 'require_user_key_login',
        'isloggedin', 'require_capability', 'validate_context',
    ];

    /** @var string[] Methods that change something */
    private const WRITES = [
        'insert_record', 'insert_records', 'update_record', 'delete_records', 'delete_records_select', 'set_field', 'execute',
        'set_field_select',
    ];

    /** @var string[] Functions that PHP has removed or is about to remove */
    private const OLDPHP = ['utf8_encode', 'utf8_decode', 'strftime', 'gmstrftime', 'create_function', 'each', 'money_format'];

    /** @var bool[] Names of outdated functions of Moodle */
    private static array $outdated = [];

    /** @var int[] Hits by kind */
    private array $hits = [
        'sqlinput' => 0, 'sqltext' => 0, 'login' => 0, 'sesskey' => 0, 'eval' => 0, 'outdated' => 0, 'php' => 0,
    ];

    /** @var string[] Places by kind, a few of each */
    private array $places = [];

    /**
     * Reads the code of a plugin.
     *
     * @param string $folder
     * @return array "hits" and "places"
     */
    public static function scan(string $folder): array {
        $scanner = new self();
        $count = 0;
        if ($folder !== '' && is_dir($folder) && is_readable($folder)) {
            $flags = \FilesystemIterator::SKIP_DOTS;
            // A folder that the web server may not open, such as a .git of somebody else, is left out.
            $files = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($folder, $flags),
                \RecursiveIteratorIterator::LEAVES_ONLY,
                \RecursiveIteratorIterator::CATCH_GET_CHILD
            );
            foreach ($files as $file) {
                $name = substr($file->getPathname(), strlen($folder));
                if ($file->isLink() || $file->getExtension() !== 'php' || preg_match(self::SKIPPED, $name)) {
                    continue;
                }
                if (++$count > self::FILES) {
                    break;
                }
                if ($file->getSize() <= self::BYTES && $file->isReadable()) {
                    $scanner->file((string) file_get_contents($file->getPathname()), ltrim($name, '/'));
                }
            }
        }
        return ['hits' => $scanner->hits, 'places' => $scanner->places];
    }

    /**
     * Reads one file.
     *
     * @param string $code
     * @param string $name
     */
    public function file(string $code, string $name): void {
        $tokens = [];
        foreach (\PhpToken::tokenize($code) as $token) {
            if (!$token->isIgnorable() || $token->is(T_OPEN_TAG)) {
                $tokens[] = $token;
            }
        }
        $outdated = self::outdated();
        $seen = [];
        foreach ($tokens as $i => $token) {
            if ($token->is(T_EVAL)) {
                $this->hit('eval', $name, $token->line);
            } else if ($token->is(T_DOLLAR_OPEN_CURLY_BRACES)) {
                $this->hit('php', $name, $token->line);
            } else if ($token->is(T_FUNCTION) || $token->is(T_FN)) {
                $this->parameters($tokens, $i, $name);
            } else if ($token->is([T_STRING, T_NAME_FULLY_QUALIFIED]) && ($tokens[$i + 1]->text ?? '') === '(') {
                $function = strtolower(ltrim($token->text, '\\'));
                $before = $tokens[$i - 1] ?? null;
                if ($before && $before->is([T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR])) {
                    if (($tokens[$i - 2]->text ?? '') === '$DB') {
                        $seen['db:' . $function] = true;
                        $this->query($tokens, $i, $function, $name);
                    } else {
                        $seen['method:' . $function] = true;
                    }
                } else if (!$before || !$before->is([T_FUNCTION, T_NEW, T_DOUBLE_COLON])) {
                    $seen[$function] = true;
                    if (isset($outdated[$function])) {
                        $this->hit('outdated', $name, $token->line);
                    } else if (in_array($function, self::OLDPHP, true)) {
                        $this->hit('php', $name, $token->line);
                    }
                } else if ($before->is(T_DOUBLE_COLON)) {
                    $seen[$function] = true;
                }
            }
        }
        $this->page($code, $name, $seen);
    }

    /**
     * Checks a file that a browser can open.
     *
     * @param string $code
     * @param string $name
     * @param bool[] $seen Functions that are called
     */
    private function page(string $code, string $name, array $seen): void {
        $ispage = preg_match('~(require|include)(_once)?\b[^;]*config\.php~', $code) && !preg_match('/\bCLI_SCRIPT\b/', $code);
        if (!$ispage || preg_match('~^(db|classes|cli)/~', $name)) {
            return;
        }
        if (!array_intersect_key($seen, array_flip(self::LOGIN)) && !str_contains($code, 'NO_MOODLE_COOKIES')) {
            $this->hit('login', $name, 1);
        }
        $writes = array_filter(self::WRITES, fn($method) => isset($seen['db:' . $method]));
        $input = array_intersect_key($seen, array_flip(self::INPUT)) || preg_match('/\$_(GET|POST|REQUEST)\b/', $code);
        // A form of Moodle checks the session by itself when its data is read.
        $checked = isset($seen['require_sesskey']) || isset($seen['confirm_sesskey']) || isset($seen['method:get_data']);
        if ($writes && $input && !$checked) {
            $this->hit('sesskey', $name, 1);
        }
    }

    /**
     * Checks the SQL of a query.
     *
     * @param \PhpToken[] $tokens
     * @param int $start Position of the method
     * @param string $method
     * @param string $name
     */
    private function query(array $tokens, int $start, string $method, string $name): void {
        if (!in_array($method, self::SQL, true)) {
            return;
        }
        $depth = 0;
        $variables = false;
        for ($i = $start + 1; isset($tokens[$i]); $i++) {
            $text = $tokens[$i]->text;
            $depth += (int) in_array($text, ['(', '[', '{', '${'], true) - (int) in_array($text, [')', ']', '}'], true);
            if ($depth === 0 || $depth === 1 && $text === ',') {
                break;
            }
            if (in_array(strtolower($text), self::INPUT, true) || preg_match('/^\$_(GET|POST|REQUEST|COOKIE|SERVER)$/', $text)) {
                $this->hit('sqlinput', $name, $tokens[$i]->line);
                return;
            }
            // A variable inside of a text, or joined to one. Names such as $insql and $where come from Moodle's own helpers.
            $joined = $tokens[$i - 1]->text === '.' || $tokens[$i - 1]->is([T_ENCAPSED_AND_WHITESPACE, T_CURLY_OPEN]);
            $variables = $variables || $joined && $tokens[$i]->is(T_VARIABLE) && !preg_match(self::HELPERS, $text);
        }
        if ($variables) {
            $this->hit('sqltext', $name, $tokens[$start]->line);
        }
    }

    /**
     * Looks for parameters such as "int $x = null", which PHP 8.4 no longer wants.
     *
     * @param \PhpToken[] $tokens
     * @param int $start Position of "function"
     * @param string $name
     */
    private function parameters(array $tokens, int $start, string $name): void {
        for ($i = $start; isset($tokens[$i]) && $tokens[$i]->text !== '('; $i++) {
            if ($i > $start + 3) {
                return;
            }
        }
        $depth = 0;
        for (; isset($tokens[$i]); $i++) {
            $depth += (int) ($tokens[$i]->text === '(') - (int) ($tokens[$i]->text === ')');
            if ($depth === 0) {
                return;
            }
            $isnull = $tokens[$i]->is(T_VARIABLE) && ($tokens[$i + 1]->text ?? '') === '='
                && strtolower($tokens[$i + 2]->text ?? '') === 'null';
            if (!$isnull) {
                continue;
            }
            $type = '';
            for ($j = $i - 1; $j > $start && !in_array($tokens[$j]->text, ['(', ',', '&', '...'], true); $j--) {
                $type = $tokens[$j]->text . $type;
            }
            $type = strtolower(preg_replace('/^(public|protected|private|readonly)+/i', '', $type));
            if ($type !== '' && $type !== 'mixed' && $type[0] !== '?' && !preg_match('/\bnull\b|\]$/', $type)) {
                $this->hit('php', $name, $tokens[$i]->line);
            }
        }
    }

    /**
     * Notes a hit.
     *
     * @param string $kind
     * @param string $name
     * @param int $line
     */
    private function hit(string $kind, string $name, int $line): void {
        $this->hits[$kind]++;
        if (count($this->places[$kind] ?? []) < 3) {
            $this->places[$kind][] = "$name:$line";
        }
    }

    /**
     * Functions that Moodle keeps only for old code.
     *
     * @return bool[] By name
     */
    private static function outdated(): array {
        global $CFG;
        if (!self::$outdated) {
            $code = (string) file_get_contents($CFG->libdir . '/deprecatedlib.php');
            preg_match_all('/^function\s+&?(\w+)\s*\(/m', $code, $matches);
            self::$outdated = array_fill_keys(array_map('strtolower', $matches[1]), true) + ['' => true];
        }
        return self::$outdated;
    }

    /**
     * What was found.
     *
     * @return int[]
     */
    public function hits(): array {
        return $this->hits;
    }
}
