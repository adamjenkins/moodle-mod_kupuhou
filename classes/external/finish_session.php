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
use moodle_url;

/**
 * Finish the session (the final Next) and return where to go next.
 *
 * @package    mod_kupuhou
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class finish_session extends session_api {
    /**
     * Parameters.
     *
     * @return external_function_parameters
     */
    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters([
            'sessionid' => new external_value(PARAM_INT, 'Session id'),
        ]);
    }

    /**
     * Finish.
     *
     * @param int $sessionid session id
     * @return array
     */
    public static function execute(int $sessionid): array {
        ['sessionid' => $sessionid] = self::validate_parameters(self::execute_parameters(), ['sessionid' => $sessionid]);
        [$session, $kupuhou, $cm, $context] = self::load_session($sessionid);
        $session = engine::finish($session, $kupuhou, $context);
        if ((int) $session->sessiontype === engine::TYPE_PREVIEW) {
            $url = new moodle_url('/mod/kupuhou/view.php', ['id' => $cm->id]);
        } else {
            $url = new moodle_url('/mod/kupuhou/summary.php', ['id' => $cm->id, 'session' => $session->id]);
        }
        return ['redirect' => $url->out(false)];
    }

    /**
     * Returns.
     *
     * @return external_single_structure
     */
    public static function execute_returns(): external_single_structure {
        return new external_single_structure([
            'redirect' => new external_value(PARAM_URL, 'Where to go next'),
        ]);
    }
}
