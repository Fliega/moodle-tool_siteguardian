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

namespace tool_siteguardian\output;

use renderer_base;
use tool_siteguardian\advice\advisor;
use tool_siteguardian\advice\finding;
use tool_siteguardian\advice\rules;
use tool_siteguardian\audit\snapshot_store;

/**
 * First tab: the state of all areas, and what to do next.
 *
 * @package    tool_siteguardian
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class tab_overview extends tab {
    /** @var int Findings that are listed for each entry */
    private const ITEMS = 5;

    #[\Override]
    public function export_for_template(renderer_base $output): array {
        if (!snapshot_store::latest('storage') && !snapshot_store::overdue()) {
            return ['hasscan' => false];
        }
        $findings = advisor::current();
        $groups = [];
        foreach ($findings as $finding) {
            $groups[$finding->rule][] = $finding;
        }
        $count = count($groups);
        return [
            'hasscan' => true,
            'headline' => match ($count) {
                0 => get_string('overview_clear', 'tool_siteguardian'),
                1 => get_string('overview_count_one', 'tool_siteguardian'),
                default => get_string('overview_count', 'tool_siteguardian', $count),
            },
            'clear' => !$count,
            'cards' => board::cards($findings),
            'steps' => array_map([self::class, 'step'], array_values($groups)),
        ];
    }

    /**
     * All findings of one rule as one step.
     *
     * @param finding[] $findings
     * @return array
     */
    private static function step(array $findings): array {
        [$first] = $findings;
        $rest = count($findings) - self::ITEMS;
        return [
            'level' => board::COLOURS[$first->level],
            'levelname' => get_string(board::NAMES[$first->level], 'tool_siteguardian'),
            'title' => rules::title($first->rule),
            'single' => count($findings) === 1 ? $first->message() : '',
            'why' => rules::why($first->rule),
            'todo' => rules::todo($first->rule),
            'items' => array_map(fn($finding) => $finding->message(), array_slice($findings, 0, self::ITEMS)),
            'count' => count($findings),
            'more' => $rest > 0 ? get_string('overview_more', 'tool_siteguardian', $rest) : '',
            'url' => rules::url($first->rule)->out(false),
            'button' => get_string('goto', 'tool_siteguardian', get_string('tab_' . rules::tab($first->rule), 'tool_siteguardian')),
        ];
    }
}
