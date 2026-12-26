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

use tool_siteguardian\advice\rules;
use tool_siteguardian\drift\config_baseline;
use tool_siteguardian\drift\config_diff;
use tool_siteguardian\drift\config_state;

/**
 * Common part of the tabs.
 *
 * @package    tool_siteguardian
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
abstract class tab implements \renderable, \templatable {
    /** @var int Rows of a list */
    protected const ROWS = 100;

    /**
     * Constructor.
     *
     * @param \moodle_url $url
     * @param int $page
     */
    public function __construct(
        /** @var \moodle_url Address of the page */
        protected readonly \moodle_url $url,
        /** @var int Page of a long list */
        protected readonly int $page = 0
    ) {
    }

    /**
     * Name of a course or category for a template, which escapes it.
     *
     * @param string $name
     * @return string
     */
    protected static function plain(string $name): string {
        return format_string($name, true, ['context' => \core\context\system::instance(), 'escape' => false]);
    }

    /**
     * Short date and time.
     *
     * @param int $time
     * @return string
     */
    protected static function date(int $time): string {
        return $time ? userdate($time, get_string('strftimedatetimeshort', 'langconfig')) : get_string('never');
    }

    /**
     * Address of a page of Moodle for a template.
     *
     * @param string $path
     * @param array $params
     * @return string
     */
    protected static function link(string $path, array $params = []): string {
        return (new \moodle_url($path, $params))->out(false);
    }

    /**
     * Name of a role.
     *
     * @param \stdClass $record With roleid, rolename, shortname and archetype
     * @param \context $context
     * @return string
     */
    protected static function role(\stdClass $record, \context $context): string {
        return html_entity_decode(role_get_name((object) [
            'id' => $record->roleid, 'name' => $record->rolename, 'shortname' => $record->shortname,
            'archetype' => $record->archetype,
        ], $context), ENT_QUOTES);
    }

    /**
     * Differences between the approved and the present configuration. Only people who may change settings see their values.
     *
     * @param bool $rights Whether to show the part about roles, services and logins, or the rest
     * @return array
     */
    protected static function config_changes(bool $rights): array {
        $canread = has_capability('moodle/site:config', \core\context\system::instance());
        $pinned = config_baseline::pinned();
        $state = config_state::capture();
        $items = array_filter(
            config_baseline::items($state) ?? [],
            fn($item) => config_diff::is_right($item) === $rights
        );
        return [
            'pinned' => $pinned ? self::date($pinned['timecreated']) : '',
            'hash' => $canread ? config_state::hash($state) : '',
            'canread' => $canread,
            'items' => array_map(fn($item) => [
                'section' => get_string('config_' . $item->section, 'tool_siteguardian'),
                'name' => $item->key === '*' ? get_string('config_hashonly', 'tool_siteguardian') : $item->key,
                'change' => get_string('change_' . $item->change, 'tool_siteguardian'),
                'old' => $canread ? shorten_text((string) $item->old, 200, true) : '',
                'new' => $canread ? shorten_text((string) $item->new, 200, true) : '',
                'important' => $item->important,
            ], array_slice(array_values($items), 0, self::ROWS)),
            'hasitems' => (bool) $items,
            'more' => count($items) > self::ROWS ? get_string('morerows', 'tool_siteguardian', self::ROWS) : '',
            'exporturl' => $canread
                ? self::link('/admin/tool/siteguardian/export.php', ['report' => 'config', 'sesskey' => sesskey()]) : '',
            'otherurl' => rules::url($rights ? 'config_drift' : 'rights_drift')->out(false),
        ];
    }
}
