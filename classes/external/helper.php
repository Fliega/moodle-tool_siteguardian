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

namespace tool_siteguardian\external;

use core_external\external_api;

/**
 * Common part of the web services.
 *
 * @package    tool_siteguardian
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
abstract class helper extends external_api {
    /**
     * Checks the context and the capabilities.
     *
     * @param string ...$capabilities Short names, all are needed
     */
    protected static function check(string ...$capabilities): void {
        $context = \core\context\system::instance();
        self::validate_context($context);
        foreach (['view', ...$capabilities] as $capability) {
            require_capability('tool/siteguardian:' . $capability, $context);
        }
    }
}
