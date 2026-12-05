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

namespace mod_kupuhou\admin;

use mod_kupuhou\local\appearance;

defined('MOODLE_INTERNAL') || die();

require_once($CFG->libdir . '/adminlib.php');

/**
 * A colour picker setting that accepts only a hex colour (#rgb or #rrggbb) or nothing ("use the built-in colour"),
 * so the contrast of the colours can be checked.
 *
 * @package    mod_kupuhou
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class setting_hexcolour extends \admin_setting_configcolourpicker {
    /**
     * Validate the entered colour.
     *
     * @param string $data the entered value
     * @return string|false the colour as #rrggbb, '' for none, or false when it is not a hex colour
     */
    protected function validate($data) {
        $data = trim((string) $data);
        if ($data === '') {
            return '';
        }
        return appearance::clean_colour($data[0] === '#' ? $data : '#' . $data) ?? false;
    }
}
