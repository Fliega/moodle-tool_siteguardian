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

namespace tool_siteguardian\integration;

/**
 * Sends data to an address that an administrator has entered.
 *
 * Only https, no redirects, a short wait, and the list of blocked hosts of Moodle applies. An address can be a secret of its own,
 * so it never appears in a message, a log or an event.
 *
 * @package    tool_siteguardian
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class sender {
    /** @var int Largest answer in bytes. Nobody reads it, but a server could send without end */
    private const MAXANSWER = 65536;

    /**
     * Whether something can be sent to this address at all.
     *
     * @param string $url
     * @return bool
     */
    public static function is_valid(string $url): bool {
        $parts = parse_url($url);
        return is_array($parts) && strtolower($parts['scheme'] ?? '') === 'https' && !empty($parts['host'])
            && !isset($parts['user']) && !isset($parts['pass']) && strlen($url) <= 2000 && !preg_match('/[\s\x00-\x1f\\\\]/', $url);
    }

    /**
     * Host of an address, in lower case.
     *
     * @param string $url
     * @return string
     */
    public static function host(string $url): string {
        return strtolower((string) parse_url($url, PHP_URL_HOST));
    }

    /**
     * Sends JSON.
     *
     * @param string $url
     * @param string $body
     * @param string[] $headers
     * @return array "ok", "status" of the answer, and "error" as a key of a language string, empty if there is none
     */
    public static function post(string $url, string $body, array $headers = []): array {
        global $CFG;
        require_once($CFG->libdir . '/filelib.php');
        if (!self::is_valid($url)) {
            return ['ok' => false, 'status' => 0, 'error' => 'send_address'];
        }
        // Moodle would write a blocked address into its log, so this is checked first.
        if ((new \core\files\curl_security_helper())->url_is_blocked($url)) {
            return ['ok' => false, 'status' => 0, 'error' => 'send_blocked'];
        }
        $curl = new \curl();
        $curl->setHeader(['Content-Type: application/json', 'User-Agent: Moodle Site Guardian', ...$headers]);
        $curl->post($url, $body, [
            'CURLOPT_FOLLOWLOCATION' => 0,
            'CURLOPT_MAXREDIRS' => 0,
            'CURLOPT_CONNECTTIMEOUT' => 5,
            'CURLOPT_TIMEOUT' => 10,
            'CURLOPT_SSL_VERIFYPEER' => 1,
            'CURLOPT_SSL_VERIFYHOST' => 2,
            'CURLOPT_NOPROGRESS' => 0,
            'CURLOPT_PROGRESSFUNCTION' => fn($handle, $total, $received) => $received > self::MAXANSWER ? 1 : 0,
        ]);
        $status = (int) ($curl->get_info()['http_code'] ?? 0);
        $ok = $status >= 200 && $status < 300;
        return ['ok' => $ok, 'status' => $status, 'error' => $ok ? '' : ($status ? 'send_refused' : 'send_unreachable')];
    }
}
