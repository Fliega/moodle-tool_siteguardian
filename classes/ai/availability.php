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

use core_ai\aiactions\generate_text;
use core_ai\manager;

/**
 * Tells whether the AI of the site can be used here.
 *
 * @package    tool_siteguardian
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class availability {
    /**
     * Whether the present person can ask the AI provider of the site.
     *
     * @return bool
     */
    public static function is_available(): bool {
        if (!\tool_siteguardian\config::switched_on('enableai') || !class_exists(manager::class)) {
            return false;
        }
        if (!has_capability('tool/siteguardian:useai', \core\context\system::instance())) {
            return false;
        }
        return self::has_provider();
    }

    /**
     * Whether a provider for texts is switched on and set up.
     *
     * @return bool
     */
    private static function has_provider(): bool {
        // The method is static in Moodle 4.5 and needs an object since 5.0. An object works for both.
        return \core\di::get(manager::class)->is_action_available(generate_text::class);
    }

    /**
     * Whether a person has accepted the AI policy of the site.
     *
     * @param int $userid
     * @return bool
     */
    public static function policy_accepted(int $userid): bool {
        return (bool) manager::get_user_policy_status($userid);
    }
}
