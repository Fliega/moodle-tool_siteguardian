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

namespace tool_siteguardian\lifecycle\action;

use tool_siteguardian\lifecycle\candidate;
use tool_siteguardian\lifecycle\policy;

/**
 * Something that can be previewed and then done.
 *
 * To add one, extend this class and name it in action_factory.
 *
 * @package    tool_siteguardian
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
abstract class base {
    /** @var int[] Number of things that were left out, by reason */
    protected array $skipped = [];

    /**
     * Constructor.
     *
     * @param policy|null $policy Rule with the conditions, if this action needs one
     */
    public function __construct(
        /** @var policy|null Rule with the conditions */
        protected readonly ?policy $policy = null
    ) {
    }

    /**
     * Finds what would be changed. The same conditions are checked again before each change.
     *
     * @param string[]|null $ids Only these candidates, null for all
     * @return iterable|candidate[]
     */
    abstract public function find(?array $ids = null): iterable;

    /**
     * Changes one thing.
     *
     * @param candidate $candidate
     * @param int $userid Person who decided this
     * @return int Bytes that were freed on the disk
     */
    abstract public function execute(candidate $candidate, int $userid): int;

    /**
     * Whether a person has to choose from a list, so that "all" is not possible.
     *
     * @return bool
     */
    public function needs_choice(): bool {
        return false;
    }

    /**
     * Whether each change gets its own entry in the audit log.
     *
     * @return bool
     */
    public function log_each(): bool {
        return false;
    }

    /**
     * How many things were left out because they are protected.
     *
     * @return int[] By reason
     */
    public function skipped(): array {
        return $this->skipped;
    }

    /**
     * Counts something that is left out.
     *
     * @param string $reason
     */
    protected function skip(string $reason): void {
        $this->skipped[$reason] = ($this->skipped[$reason] ?? 0) + 1;
    }

    /**
     * Size that is free after some files were deleted: nothing if another file has the same content.
     *
     * @param string[] $contents Sizes by content hash
     * @return int
     */
    protected static function freed(array $contents): int {
        global $DB;
        $bytes = 0;
        foreach ($contents as $hash => $size) {
            if (!$DB->record_exists('files', ['contenthash' => (string) $hash])) {
                $bytes += (int) $size;
            }
        }
        return $bytes;
    }
}
