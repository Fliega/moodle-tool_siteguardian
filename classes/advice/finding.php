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

namespace tool_siteguardian\advice;

/**
 * One thing that needs attention. The dashboard, the command line and the alerts all use the same findings.
 *
 * @package    tool_siteguardian
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class finding {
    /** @var string Has to be solved */
    public const ERROR = 'error';

    /** @var string Should be looked at */
    public const WARNING = 'warning';

    /** @var string Good to know */
    public const NOTICE = 'notice';

    /**
     * Constructor.
     *
     * @param string $rule Name from the list in rules
     * @param string $level
     * @param array $values Values for the text. Must not contain personal data
     * @param string $path Folder of the plugin that this is about, seen from the folder of the Moodle code
     */
    public function __construct(
        /** @var string Name from the list in rules */
        public readonly string $rule,
        /** @var string Level */
        public readonly string $level,
        /** @var array Values for the text */
        public readonly array $values = [],
        /** @var string Folder of a plugin */
        public readonly string $path = ''
    ) {
    }

    /**
     * What was found, as plain text.
     *
     * @return string
     */
    public function message(): string {
        return get_string('finding_' . $this->rule, 'tool_siteguardian', (object) $this->values);
    }
}
