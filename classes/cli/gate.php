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

namespace tool_siteguardian\cli;

use tool_siteguardian\advice\finding;
use tool_siteguardian\advice\rules;

/**
 * Turns findings into exit codes and into the formats of build pipelines.
 *
 * @package    tool_siteguardian
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class gate {
    /** @var string[] Formats that both scripts know. "table" is the name that text had in version 1.0 */
    public const FORMATS = ['text', 'table', 'json', 'github', 'sarif'];

    /** @var string[] Command of GitHub Actions for each level */
    private const COMMANDS = [finding::ERROR => 'error', finding::WARNING => 'warning', finding::NOTICE => 'notice'];

    /** @var string[] Level in SARIF */
    private const SARIF = [finding::ERROR => 'error', finding::WARNING => 'warning', finding::NOTICE => 'note'];

    /**
     * Exit code in strict mode.
     *
     * @param finding[] $findings
     * @param bool $failonwarn
     * @return int 0 passed, 1 errors, 2 warnings
     */
    public static function exit_code(array $findings, bool $failonwarn): int {
        $levels = array_column($findings, 'level');
        if (in_array(finding::ERROR, $levels, true)) {
            return 1;
        }
        return $failonwarn && in_array(finding::WARNING, $levels, true) ? 2 : 0;
    }

    /**
     * Findings as data.
     *
     * @param finding[] $findings
     * @return array[]
     */
    public static function rows(array $findings): array {
        return array_map(fn($finding) => [
            'rule' => $finding->rule,
            'level' => $finding->level,
            'message' => $finding->message(),
            'path' => $finding->path,
            'todo' => rules::todo($finding->rule),
            'page' => rules::url($finding->rule)->out_as_local_url(false),
        ], $findings);
    }

    /**
     * Findings as lines of text.
     *
     * @param finding[] $findings
     * @return string
     */
    public static function text(array $findings): string {
        return implode("\n", array_map(
            fn($finding) => str_pad(strtoupper($finding->level), 9) . self::line($finding->message())
                . "\n         " . rules::todo($finding->rule) . "\n         " . rules::url($finding->rule)->out(false),
            $findings
        ));
    }

    /**
     * Findings as annotations of GitHub Actions.
     *
     * @param finding[] $findings
     * @return string
     */
    public static function github(array $findings): string {
        $lines = array_map(fn($finding) => sprintf(
            '::%s %stitle=%s::%s',
            self::COMMANDS[$finding->level],
            $finding->path === '' ? '' : 'file=' . self::property($finding->path . '/version.php') . ',',
            self::property(rules::title($finding->rule)),
            self::escape($finding->message() . ' ' . rules::todo($finding->rule))
        ), $findings);
        $counts = array_count_values(array_column($findings, 'level'));
        $lines[] = sprintf('Site Guardian: %d errors, %d warnings.', $counts['error'] ?? 0, $counts['warning'] ?? 0);
        return implode("\n", $lines);
    }

    /**
     * Findings as SARIF 2.1.0. The address of the site is left out, because these files are uploaded to other services.
     *
     * @param finding[] $findings
     * @param string $script Name of the script
     * @param string $release Release of this plugin
     * @return array
     */
    public static function sarif(array $findings, string $script, string $release): array {
        $names = array_values(array_unique(array_column($findings, 'rule')));
        return [
            '$schema' => 'https://json.schemastore.org/sarif-2.1.0.json',
            'version' => '2.1.0',
            'runs' => [[
                'tool' => ['driver' => [
                    'name' => 'Site Guardian',
                    'version' => $release,
                    'informationUri' => 'https://github.com/Fliega/moodle-tool_siteguardian',
                    'rules' => array_map(fn($name) => [
                        'id' => $name,
                        'shortDescription' => ['text' => rules::title($name)],
                        'fullDescription' => ['text' => rules::why($name)],
                        'help' => ['text' => rules::todo($name)],
                    ], $names),
                ]],
                'automationDetails' => ['id' => 'siteguardian/' . $script . '/'],
                'results' => array_map(fn($finding) => [
                    'ruleId' => $finding->rule,
                    'ruleIndex' => (int) array_search($finding->rule, $names, true),
                    'level' => self::SARIF[$finding->level],
                    'message' => ['text' => $finding->message()],
                    'locations' => [['physicalLocation' => [
                        // Code scanning refuses results without a file, so findings about the site point to the one of Moodle.
                        'artifactLocation' => ['uri' => ltrim($finding->path . '/version.php', '/')],
                        'region' => ['startLine' => 1],
                    ]]],
                    'partialFingerprints' => [
                        'siteguardian/v1' => hash('sha256', $finding->rule . '|' . $finding->path . '|'
                            . ($finding->values['component'] ?? $finding->values['name'] ?? '')),
                    ],
                ], $findings),
            ]],
        ];
    }

    /**
     * Prints findings in one of the formats for pipelines.
     *
     * @param finding[] $findings
     * @param string $format github or sarif
     * @param string $script Name of the script
     */
    public static function write(array $findings, string $format, string $script): void {
        $release = (string) \core_plugin_manager::instance()->get_plugin_info('tool_siteguardian')->release;
        cli_writeln($format === 'github' ? self::github($findings) : self::json(self::sarif($findings, $script, $release)));
    }

    /**
     * Encodes data for people and programs.
     *
     * @param array $data
     * @return string
     */
    public static function json(array $data): string {
        return json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR
            | JSON_INVALID_UTF8_SUBSTITUTE);
    }

    /**
     * Keeps a text on one line, so that it cannot start a command of its own in the log of a pipeline.
     *
     * @param string $text
     * @return string
     */
    private static function line(string $text): string {
        return trim(preg_replace('/[\x00-\x1F\x7F]+/', ' ', $text));
    }

    /**
     * Escapes a message for GitHub Actions.
     *
     * @param string $text
     * @return string
     */
    private static function escape(string $text): string {
        return strtr($text, ['%' => '%25', "\r" => '%0D', "\n" => '%0A']);
    }

    /**
     * Escapes a property for GitHub Actions.
     *
     * @param string $text
     * @return string
     */
    private static function property(string $text): string {
        return strtr($text, ['%' => '%25', "\r" => '%0D', "\n" => '%0A', ':' => '%3A', ',' => '%2C']);
    }
}
