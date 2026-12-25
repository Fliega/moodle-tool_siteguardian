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
use tool_siteguardian\audit\plugin_scanner;
use tool_siteguardian\audit\snapshot_store;

/**
 * The page: four key figures, tabs and the content of one tab.
 *
 * @package    tool_siteguardian
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class dashboard implements \renderable, \templatable {
    /** @var string[] Class of each tab */
    public const TABS = [
        'storage' => tab_storage::class,
        'lifecycle' => tab_lifecycle::class,
        'upgrade' => tab_upgrade::class,
        'triage' => tab_triage::class,
        'security' => tab_security::class,
        'log' => tab_log::class,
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
        $tabs = [];
        foreach (array_keys(self::TABS) as $name) {
            $tabs[] = [
                'name' => get_string('tab_' . $name, 'tool_siteguardian'),
                'url' => (new \moodle_url($this->url, ['tab' => $name]))->out(false),
                'active' => $name === $this->tab,
            ];
        }
        $latest = snapshot_store::latest('storage');
        $class = self::TABS[$this->tab];
        $context = \core\context\system::instance();
        return [
            'version' => (string) get_config('tool_siteguardian', 'version'),
            'scanned' => $latest ? userdate($latest['timecreated']) : '',
            'hasscan' => (bool) $latest,
            'cards' => self::cards(),
            'tabs' => $tabs,
            'content' => $output->render_from_template(
                'tool_siteguardian/tab_' . $this->tab,
                (new $class($this->url, $this->page))->export_for_template($output) + [
                    'canexecute' => has_capability('tool/siteguardian:executecleanup', $context),
                    'canmanage' => has_capability('tool/siteguardian:managepolicies', $context),
                ]
            ),
        ];
    }

    /**
     * The four key figures.
     *
     * @return array[]
     */
    private static function cards(): array {
        $storage = snapshot_store::metrics('storage');
        $lifecycle = snapshot_store::metrics('lifecycle');
        $upgrade = snapshot_store::metrics('upgrade');
        $security = snapshot_store::metrics('security');
        $share = !empty($storage['physical']) ? round(100 * $storage['reclaimable'] / $storage['physical'], 1) : 0;
        $alerts = $security['alerts'] ?? 0;
        $stopped = $upgrade && ($upgrade['blockers'] || $upgrade['environment']['known'] && !$upgrade['environment']['passed']);
        return [
            self::card(
                'storage',
                $storage ? display_size($storage['reclaimable']) : null,
                $share >= 10 ? 'warning' : 'success',
                $share
            ),
            self::card(
                'lifecycle',
                $lifecycle ? (string) $lifecycle['inactive'] : null,
                'info',
                $lifecycle['inactivedays'] ?? 0
            ),
            self::card(
                'upgrade',
                $upgrade ? $upgrade['score'] . ' %' : null,
                $stopped ? 'danger' : 'success',
                (object) [
                    'target' => plugin_scanner::branch_name((int) ($upgrade['target'] ?? 0)),
                    'unused' => $upgrade['unused'] ?? 0,
                    'blockers' => $upgrade['blockers'] ?? 0,
                ]
            ),
            self::card('security', $security ? (string) $alerts : null, $alerts ? 'danger' : 'success', (object) [
                'drift' => $security['drift'] ?? 0,
                'dormant' => $security['dormant'] ?? 0,
            ]),
        ];
    }

    /**
     * One key figure.
     *
     * @param string $name Name of the tab
     * @param string|null $value Null if there is no scan yet
     * @param string $level
     * @param mixed $detail Values for the text below
     * @return array
     */
    private static function card(string $name, ?string $value, string $level, $detail): array {
        return [
            'title' => get_string('card_' . $name, 'tool_siteguardian'),
            'value' => $value ?? get_string('notscanned', 'tool_siteguardian'),
            'level' => $value === null ? 'none' : $level,
            'detail' => $value === null ? '' : get_string('card_' . $name . '_detail', 'tool_siteguardian', $detail),
            'url' => (new \moodle_url('/admin/tool/siteguardian/index.php', ['tab' => $name]))->out(false),
        ];
    }
}
