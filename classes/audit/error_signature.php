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

namespace tool_siteguardian\audit;

/**
 * Finds the exception in the log of a task, and a form of its message without ids, times and paths.
 *
 * @package    tool_siteguardian
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class error_signature {
    /**
     * Constructor.
     *
     * @param string $exception Class or kind of the error
     * @param string $message Message for people
     * @param string $signature Message without the parts that change
     */
    private function __construct(
        /** @var string Class or kind of the error */
        public readonly string $exception,
        /** @var string Message for people */
        public readonly string $message,
        /** @var string Message without the parts that change */
        public readonly string $signature
    ) {
    }

    /**
     * Reads a log.
     *
     * @param string $log
     * @return self
     */
    public static function from_log(string $log): self {
        $exception = '';
        $message = '';
        foreach (array_reverse(preg_split('/\R/', $log)) as $line) {
            $line = trim($line);
            if (preg_match('/^(?:Scheduled|Adhoc) task failed:.*?,\s*(.+)$/i', $line, $match)) {
                $message = $match[1];
                break;
            }
            if (preg_match('/^(?:Default exception handler|Uncaught|PHP Fatal error|Fatal error)\b[:\s]*(.+)$/i', $line, $match)) {
                $message = $match[1];
                break;
            }
        }
        $pattern = '/\b((?:\\\\?[a-z_][a-z0-9_]*\\\\)*[a-z_][a-z0-9_]*(?:exception|error))\b/i';
        if (preg_match($pattern, $message . "\n" . $log, $match)) {
            $exception = ltrim($match[1], '\\');
        }
        if ($message === '') {
            $message = self::last_line($log);
        }
        $message = \core_text::substr(trim($message), 0, 500);
        return new self($exception, $message, self::normalise($message));
    }

    /**
     * The last line that is more than a separator.
     *
     * @param string $log
     * @return string
     */
    private static function last_line(string $log): string {
        foreach (array_reverse(preg_split('/\R/', $log)) as $line) {
            if (preg_match('/\p{L}{3}/u', $line) && !preg_match('/^\s*(?:\.\.\. used|\* line|Backtrace)/', $line)) {
                return trim($line);
            }
        }
        return '';
    }

    /**
     * Replaces what differs from run to run.
     *
     * @param string $message
     * @return string
     */
    private static function normalise(string $message): string {
        $message = preg_replace('/([\'"\x60]).*?\1/su', '?', $message) ?? $message;
        $message = preg_replace('~(?:/[\w.\-]+){2,}~', '/path', $message) ?? $message;
        $message = preg_replace('/\b(?=[0-9a-f]*\d)[0-9a-f]{8,}\b/i', '#', $message) ?? $message;
        $message = preg_replace('/\d+/', '#', $message) ?? $message;
        return \core_text::strtolower(trim(preg_replace('/\s+/u', ' ', $message) ?? $message));
    }
}
