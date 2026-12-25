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
 * Setting for a whole number between two limits.
 *
 * @package    tool_siteguardian
 * @copyright  2026 Fliega {@link https://github.com/Fliega}
 * @author     Fliega
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class admin_setting_number extends \admin_setting_configtext {
    /**
     * Constructor.
     *
     * @param string $name
     * @param \lang_string $visiblename
     * @param \lang_string $description
     * @param int $default
     * @param int $min
     * @param int $max
     */
    public function __construct(
        $name,
        $visiblename,
        $description,
        $default,
        /** @var int Lowest value */
        protected int $min,
        /** @var int Highest value */
        protected int $max
    ) {
        parent::__construct($name, $visiblename, $description, (string) $default, PARAM_INT, 8);
    }

    /**
     * Refuses numbers outside of the limits.
     *
     * @param string $data
     * @return bool|string True, or the message for the person
     */
    public function validate($data) {
        $valid = parent::validate($data);
        if ($valid !== true) {
            return $valid;
        }
        if ((int) $data < $this->min || (int) $data > $this->max) {
            return get_string('error_range', 'tool_siteguardian', (object) ['min' => $this->min, 'max' => $this->max]);
        }
        return true;
    }
}
