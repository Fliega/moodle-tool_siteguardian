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

defined('MOODLE_INTERNAL') || die();

require_once(__DIR__ . '/../siteguardian_testcase.php');

/**
 * Tests for the search for risky patterns in the code of plugins.
 *
 * @package    tool_siteguardian
 * @category   test
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers \tool_siteguardian\audit\code_scanner
 */
final class code_scanner_test extends \tool_siteguardian\siteguardian_testcase {
    /**
     * Code and what is found in it.
     *
     * @return array[]
     */
    public static function samples(): array {
        $page = "require('../../config.php');\n";
        return [
            'parameter in SQL' => ['$DB->execute("DELETE FROM {x} WHERE id = " . optional_param("id", 0, 0));', ['sqlinput' => 1]],
            'request in SQL' => ['$DB->get_records_sql("SELECT * FROM {x} WHERE a = \'{$_GET[\'a\']}\'");', ['sqlinput' => 1]],
            'variable in SQL' => ['$DB->get_records_sql("SELECT * FROM {x} WHERE id = $id");', ['sqltext' => 1]],
            'joined variable' => ['$DB->get_record_sql("SELECT 1 FROM {x} WHERE id = " . $user->id, []);', ['sqltext' => 1]],
            'placeholders' => ['$DB->get_records_sql("SELECT * FROM {x} WHERE id $insql", $params);', []],
            'variable in the values' => ['$DB->get_records_sql("SELECT 1 FROM {x} WHERE a = ?", ["$id"]);', []],
            'another object' => ['$other->execute("x $id");', []],
            'open page' => [$page . 'echo 1;', ['login' => 1]],
            'closed page' => [$page . 'require_login();', []],
            'page that writes' => [
                $page . 'require_login(); $id = required_param("id", PARAM_INT); $DB->delete_records("x", ["id" => $id]);',
                ['sesskey' => 1],
            ],
            'page that writes and checks' => [
                $page . 'require_login(); $id = required_param("id", 0); require_sesskey(); $DB->delete_records("x", []);', [],
            ],
            'script for the command line' => ['define("CLI_SCRIPT", true); ' . $page, []],
            'eval' => ['eval($x);', ['eval' => 1]],
            'only a comment and a text' => ['// eval($x); utf8_encode();' . "\n" . 'echo "eval($x)";', []],
            'old PHP' => ['echo utf8_encode($x) . "${x}";', ['php' => 2]],
            'hidden null' => [
                'function a(int $x = null, ?int $y = null, $z = null, int|null $u = null, mixed $m = null) {}', ['php' => 1],
            ],
            'hidden null in a class' => ['class a { function __construct(private readonly \stdClass $x = null) {} }', ['php' => 1]],
            'own method with an old name' => ['class a { function each() { return $this->each(); } }', []],
        ];
    }

    /**
     * Each sample gives exactly its hits.
     *
     * @param string $code
     * @param int[] $expected
     * @dataProvider samples
     */
    public function test_samples(string $code, array $expected): void {
        $scanner = new code_scanner();
        $scanner->file("<?php\n" . $code, 'page.php');
        $this->assertSame($expected, array_filter($scanner->hits()));
    }

    /**
     * Folders are read without tests and libraries, links are not followed, and broken code does no harm.
     */
    public function test_folder(): void {
        $folder = make_request_directory();
        mkdir("$folder/tests");
        mkdir("$folder/vendor");
        foreach (['a.php', 'tests/b.php', 'vendor/c.php', 'd.txt'] as $name) {
            file_put_contents("$folder/$name", '<?php eval($x);');
        }
        file_put_contents("$folder/broken.php", "<?php function ( { \$DB->execute( \"\0 \${");
        symlink("$folder/tests/b.php", "$folder/link.php");
        $result = code_scanner::scan($folder);
        $this->assertSame(1, $result['hits']['eval']);
        $this->assertSame(['a.php:1'], $result['places']['eval']);
        $this->assertSame([], array_filter(code_scanner::scan('')['hits']));
    }

    /**
     * This plugin itself has no risky pattern except for SQL that is made of its own constants.
     */
    public function test_own_code(): void {
        $hits = code_scanner::scan(\core\component::get_component_directory('tool_siteguardian'));
        unset($hits['hits']['sqltext']);
        $this->assertSame([], array_filter($hits['hits']), json_encode($hits['places']));
    }
}
