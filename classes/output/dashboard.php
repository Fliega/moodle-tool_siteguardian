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
use tool_siteguardian\advice\rules;
use tool_siteguardian\audit\scan_runner;
use tool_siteguardian\audit\snapshot_store;

/**
 * The page: the way through all parts of the plugin, and the content of one tab.
 *
 * @package    tool_siteguardian
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class dashboard implements \renderable, \templatable {
    /** @var string[] Class of each tab */
    public const TABS = [
        'overview' => tab_overview::class,
        'triage' => tab_triage::class,
        'exams' => tab_exams::class,
        'upgrade' => tab_upgrade::class,
        'storage' => tab_storage::class,
        'lifecycle' => tab_lifecycle::class,
        'security' => tab_security::class,
        'monitoring' => tab_monitoring::class,
        'log' => tab_log::class,
    ];

    /** @var string[][] Tabs in each entry of the navigation, so that the first row stays short */
    private const GROUPS = [
        'overview' => ['overview'],
        'operation' => ['triage', 'exams'],
        'change' => ['upgrade'],
        'cleanup' => ['storage', 'lifecycle'],
        'rights' => ['security'],
        'connect' => ['monitoring', 'log'],
    ];

    /** @var string[][] Tabs that people often need next */
    private const RELATED = [
        'overview' => [],
        'triage' => ['exams', 'monitoring'],
        'exams' => ['triage', 'monitoring'],
        'upgrade' => ['security', 'triage'],
        'storage' => ['lifecycle', 'triage'],
        'lifecycle' => ['storage', 'log'],
        'security' => ['upgrade', 'log'],
        'monitoring' => ['triage', 'exams'],
        'log' => ['lifecycle', 'security'],
    ];

    /**
     * Constructor.
     *
     * @param string $tab
     * @param \moodle_url $url
     * @param int $page Page of a long list
     */
    public function __construct(
        /** @var string Name of the open tab */
        private readonly string $tab,
        /** @var \moodle_url Address of this page */
        private readonly \moodle_url $url,
        /** @var int Page of a long list */
        private readonly int $page = 0
    ) {
    }

    #[\Override]
    public function export_for_template(renderer_base $output): array {
        $latest = snapshot_store::latest('storage') || snapshot_store::overdue();
        $class = self::TABS[$this->tab];
        $context = \core\context\system::instance();
        return [
            'version' => (string) get_config('tool_siteguardian', 'version'),
            'scanned' => $latest ? userdate(snapshot_store::oldest() ?? snapshot_store::oldest(true)) : '',
            'hasscan' => (bool) $latest,
            'scans' => implode(',', scan_runner::names()),
            'where' => $this->where((bool) $latest),
            'content' => $output->render_from_template(
                'tool_siteguardian/tab_' . $this->tab,
                (new $class($this->url, $this->page))->export_for_template($output) + [
                    'canexecute' => has_capability('tool/siteguardian:executecleanup', $context),
                    'canmanage' => has_capability('tool/siteguardian:managepolicies', $context),
                ]
            ),
        ] + $this->navigation();
    }

    /**
     * Both rows of the navigation. The second one shows the tabs of the open group.
     *
     * @return array
     */
    private function navigation(): array {
        $groups = [];
        $tabs = [];
        foreach (self::GROUPS as $name => $members) {
            $active = in_array($this->tab, $members, true);
            $groups[] = [
                // A group with one tab has the name of that tab.
                'name' => get_string(count($members) > 1 ? 'group_' . $name : 'tab_' . $members[0], 'tool_siteguardian'),
                'url' => $this->address($members[0]),
                'active' => $active,
            ];
            if ($active && count($members) > 1) {
                $tabs = array_map(fn($tab) => $this->tab_link($tab) + ['active' => $tab === $this->tab], $members);
            }
        }
        return ['groups' => $groups, 'tabs' => $tabs, 'hastabs' => (bool) $tabs];
    }

    /**
     * Strip above every tab but the first: what is open here, where to go next, and the way back.
     *
     * @param bool $scanned
     * @return array Empty on the first tab
     */
    private function where(bool $scanned): array {
        if ($this->tab === 'overview') {
            return [];
        }
        $here = [];
        $all = [];
        foreach ($scanned ? advisor::current() : [] as $finding) {
            $all[$finding->rule] = true;
            if (rules::tab($finding->rule) === $this->tab) {
                $here[$finding->rule] ??= [
                    'title' => rules::title($finding->rule),
                    'level' => board::COLOURS[$finding->level],
                    'levelname' => get_string(board::NAMES[$finding->level], 'tool_siteguardian'),
                    'url' => rules::url($finding->rule)->out(false),
                ];
            }
        }
        return [
            'backurl' => $this->address('overview'),
            'open' => count($all),
            'here' => array_values($here),
            'hashere' => (bool) $here,
            'fine' => $scanned && !$here,
            'related' => array_map([$this, 'tab_link'], self::RELATED[$this->tab]),
        ];
    }

    /**
     * Name and address of a tab.
     *
     * @param string $tab
     * @return array
     */
    private function tab_link(string $tab): array {
        return ['name' => get_string('tab_' . $tab, 'tool_siteguardian'), 'url' => $this->address($tab)];
    }

    /**
     * Address of a tab.
     *
     * @param string $tab
     * @return string
     */
    private function address(string $tab): string {
        return (new \moodle_url($this->url, ['tab' => $tab]))->out(false);
    }
}
