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

namespace tool_siteguardian\lifecycle;

/**
 * Something that a cleanup would change.
 *
 * @package    tool_siteguardian
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class candidate {
    /**
     * Constructor.
     *
     * @param string $id Unique within the action
     * @param string $label Plain text
     * @param string $detail Plain text
     * @param int $bytes Size of the files, 0 if this is not about files
     * @param int $targetid Id of the course, file or assignment
     * @param int $relateduserid Person who is affected, 0 for nobody
     */
    public function __construct(
        /** @var string Unique within the action */
        public readonly string $id,
        /** @var string Plain text */
        public readonly string $label,
        /** @var string Plain text */
        public readonly string $detail = '',
        /** @var int Size of the files */
        public readonly int $bytes = 0,
        /** @var int Id of the course, file or assignment */
        public readonly int $targetid = 0,
        /** @var int Person who is affected */
        public readonly int $relateduserid = 0
    ) {
    }
}
