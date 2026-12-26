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

namespace tool_siteguardian;

defined('MOODLE_INTERNAL') || die();

require_once($CFG->libdir . '/adminlib.php');

/**
 * Setting for a list of IP addresses and networks, one in each line, also of version 6.
 *
 * @package    tool_siteguardian
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class admin_setting_addresses extends \admin_setting_configtextarea {
    #[\Override]
    public function validate($data) {
        $wrong = [];
        foreach (preg_split('/\R/', (string) $data) as $line) {
            $address = trim(explode('#', $line)[0]);
            $valid = \core\ip_utils::is_ip_address($address) || \core\ip_utils::is_ipv4_range($address)
                || \core\ip_utils::is_ipv6_range($address);
            if ($address !== '' && !$valid) {
                $wrong[] = $address;
            }
        }
        return $wrong ? get_string('validateiperror', 'admin', implode(', ', $wrong)) : true;
    }
}
