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

namespace mod_kupuhou\external;

use core_external\external_function_parameters;
use core_external\external_single_structure;
use core_external\external_value;
use mod_kupuhou\local\engine;

/**
 * Move to another card of the session (Previous, Next, or a position dot). Never submits.
 *
 * @package    mod_kupuhou
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class go_to_card extends session_api {
    /**
     * Parameters.
     *
     * @return external_function_parameters
     */
    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters([
            'sessionid' => new external_value(PARAM_INT, 'Session id'),
            'position' => new external_value(PARAM_INT, 'Target position (from 0)'),
        ]);
    }

    /**
     * Move.
     *
     * @param int $sessionid session id
     * @param int $position target position
     * @return array
     */
    public static function execute(int $sessionid, int $position): array {
        $params = self::validate_parameters(self::execute_parameters(), ['sessionid' => $sessionid,
            'position' => $position]);
        [$session, $kupuhou, , $context] = self::load_session($params['sessionid']);
        engine::go_to($session, $params['position']);
        return self::state($session, $kupuhou, $context);
    }

    /**
     * Returns.
     *
     * @return external_single_structure
     */
    public static function execute_returns(): external_single_structure {
        return self::state_structure();
    }
}
