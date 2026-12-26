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
 * Tests for the risk of plugins and for large tables.
 *
 * @package    tool_siteguardian
 * @category   test
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers \tool_siteguardian\audit\plugin_risk
 * @covers \tool_siteguardian\audit\plugin_catalogue
 * @covers \tool_siteguardian\audit\upgrade_load
 * @covers \tool_siteguardian\advice\advisor
 */
final class plugin_risk_test extends \tool_siteguardian\siteguardian_testcase {
    /** @var array A plugin without any fault */
    private const FINE = ['component' => 'mod_xy', 'path' => 'mod/x', 'name' => 'X', 'verdict' => 'ready', 'drift' => [],
        'privacy' => 'null', 'usage' => 5, 'update' => false, 'places' => []];

    /**
     * Calculates the risk of a plugin.
     *
     * @param array $row
     * @param int $months Age of the last release
     * @param int[] $hits
     * @param bool $deprecated
     * @return array
     */
    private function risk(array $row = [], int $months = 0, array $hits = [], bool $deprecated = false): array {
        $entry = ['released' => time() - $months * 30 * DAYSECS - HOURSECS, 'deprecated' => $deprecated];
        return plugin_risk::assess($row + self::FINE, $entry, $hits, time());
    }

    /**
     * Each signal adds points, and the reasons explain the score.
     */
    public function test_score(): void {
        $this->assertSame([0, 'low', ''], array_values(array_diff_key($this->risk([], 12), ['reasons' => 1])));
        $this->assertSame(0, $this->risk([], 24)['score']);
        $this->assertSame(20, $this->risk([], 25)['score']);
        $this->assertSame(30, $this->risk([], 37)['score']);
        $this->assertSame('medium', $this->risk([], 37)['level']);
        $high = $this->risk(['verdict' => 'incompatible', 'usage' => 0], 37);
        $this->assertSame([55, 'high', 'remove'], [$high['score'], $high['level'], $high['advice']]);
        $worst = $this->risk(['verdict' => 'incompatible', 'usage' => 450], 40, ['sqlinput' => 9, 'login' => 9], true);
        $this->assertSame([100, 'critical', 'look'], [$worst['score'], $worst['level'], $worst['advice']]);
        $this->assertSame(['deprecated', 'sqlinput', 'age', 'login', 'target', 'usage'], array_keys($worst['reasons']));
        $this->assertCount(6, plugin_risk::texts($worst));
        // The use alone is not a risk.
        $this->assertSame(0, $this->risk(['usage' => 5000])['score']);
        // Without any date nothing is said about the age.
        $this->assertSame([], plugin_risk::assess(self::FINE, ['released' => 0, 'deprecated' => false], [], time())['reasons']);
    }

    /**
     * High risks stop a pipeline, old plugins only warn.
     */
    public function test_findings(): void {
        $rules = function (array $risk): array {
            $section = [
                'plugins' => [['risk' => $risk] + self::FINE], 'target' => 503,
                'environment' => ['known' => true, 'problems' => []],
            ];
            $findings = \tool_siteguardian\advice\advisor::from_sections(['upgrade' => $section]);
            return array_map(fn($finding) => [$finding->rule, $finding->level], $findings);
        };
        $this->assertSame([], $rules($this->risk()));
        $this->assertContains(['plugin_abandoned', 'warning'], $rules($this->risk([], 30)));
        $this->assertContains(['plugin_risk', 'error'], $rules($this->risk([], 40, ['sqlinput' => 1])));
    }

    /**
     * Files that are wrong in any way are refused as a whole.
     */
    public function test_catalogue(): void {
        $file = fn($plugins) => json_encode(['format' => 'siteguardian-plugins', 'version' => 1, 'plugins' => $plugins]);
        $entries = plugin_catalogue::read($file(['mod_xy' => ['released' => '2020-02-01', 'deprecated' => true]]));
        $this->assertSame(['mod_xy' => ['released' => 1580515200, 'deprecated' => true]], $entries);
        plugin_catalogue::import($entries);
        $this->assertSame($entries, snapshot_store::metrics('catalogue'));
        json_decode(json_encode(plugin_catalogue::export()), false, 512, JSON_THROW_ON_ERROR);
        $wrong = [
            '', '[]', '{"format":"x"}', $file(['../x' => ['released' => '2020-01-01']]), $file(['mod_xy' => 'x']),
            $file(['mod_xy' => ['released' => 'yesterday']]), $file(['mod_xy' => ['released' => '2999-01-01']]),
            $file(['mod_xy' => ['released' => '2020-01-01', 'url' => 'https://evil.example']]),
            $file(['mod_xy' => ['released' => '2020-01-01', 'deprecated' => 'no']]),
            str_repeat(' ', plugin_catalogue::MAXBYTES + 1),
        ];
        foreach ($wrong as $text) {
            try {
                plugin_catalogue::read($text);
                $this->fail('Accepted: ' . substr($text, 0, 100));
            } catch (\moodle_exception $e) {
                $this->assertStringStartsWith('error_file', $e->errorcode);
            }
        }
    }

    /**
     * Only large tables are named, and those that the upgrade changes come first.
     */
    public function test_large_tables(): void {
        set_config('branch', '405');
        $tables = [
            ['name' => 'logstore_standard_log', 'rows' => 50000000, 'bytes' => 30 * 1024 ** 3],
            ['name' => 'grade_grades', 'rows' => 20000000, 'bytes' => 4 * 1024 ** 3],
            ['name' => 'user', 'rows' => 100, 'bytes' => 1000],
            ['name' => 'h5p', 'rows' => 11000000, 'bytes' => 1024 ** 3],
        ];
        $large = upgrade_load::check($tables, 500);
        $this->assertSame(['grade_grades', 'logstore_standard_log', 'h5p'], array_column($large, 'name'));
        $this->assertSame([true, false, false], array_column($large, 'changes'));
        $this->assertSame(3, $large[0]['minutes']);
        $this->assertSame(['grade_grades', 'h5p'], array_column(array_filter(
            upgrade_load::check($tables, 503),
            fn($table) => $table['changes']
        ), 'name'));
        set_config('branch', '503');
        $this->assertSame([false, false, false], array_column(upgrade_load::check($tables, 503), 'changes'));
    }
}
