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
 * Does the steps of a task one after the other. A step that fails does not keep the others from running, but the task fails at
 * the end, so that somebody notices and Moodle tries again.
 *
 * @package    tool_siteguardian
 * @copyright  2026 Fliega {@link http://fliega.com}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class steps {
    /** @var \Throwable|null The first problem */
    private ?\Throwable $problem = null;

    /**
     * Does one step.
     *
     * @param string $name For the log of the task
     * @param callable $step
     * @return mixed What the step returned, or null after a problem
     */
    public function try(string $name, callable $step) {
        try {
            return $step();
        } catch (\Throwable $e) {
            mtrace("$name failed: " . $e->getMessage());
            $this->problem ??= $e;
            return null;
        }
    }

    /**
     * Ends the task with the first problem, if there was one.
     */
    public function finish(): void {
        if ($this->problem) {
            throw $this->problem;
        }
    }
}
