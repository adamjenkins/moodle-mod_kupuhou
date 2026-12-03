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
 * Record one deliberate Submit of the selected choice.
 *
 * @package    mod_kupuhou
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class submit_answer extends session_api {
    /**
     * Parameters.
     *
     * @return external_function_parameters
     */
    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters([
            'sessionid' => new external_value(PARAM_INT, 'Session id'),
            'presid' => new external_value(PARAM_INT, 'Presentation id'),
            'choiceid' => new external_value(PARAM_INT, 'Selected choice id'),
            'clientkey' => new external_value(PARAM_ALPHANUMEXT, 'Idempotency key of this submission'),
        ]);
    }

    /**
     * Record the answer.
     *
     * @param int $sessionid session id
     * @param int $presid presentation id
     * @param int $choiceid choice id
     * @param string $clientkey idempotency key
     * @return array
     */
    public static function execute(int $sessionid, int $presid, int $choiceid, string $clientkey): array {
        $params = self::validate_parameters(self::execute_parameters(), [
            'sessionid' => $sessionid, 'presid' => $presid, 'choiceid' => $choiceid, 'clientkey' => $clientkey,
        ]);
        [$session, $kupuhou, , $context] = self::load_session($params['sessionid']);
        $result = engine::submit(
            $session,
            $kupuhou,
            $context,
            $params['presid'],
            $params['choiceid'],
            $params['clientkey']
        );
        return [
            'correct' => $result['correct'],
            'matched' => $result['matched'],
            'attempts' => $result['attempts'],
            'duplicate' => $result['duplicate'],
            'state' => self::state($session, $kupuhou, $context),
        ];
    }

    /**
     * Returns.
     *
     * @return external_single_structure
     */
    public static function execute_returns(): external_single_structure {
        return new external_single_structure([
            'correct' => new external_value(PARAM_BOOL, 'The answer matched'),
            'matched' => new external_value(PARAM_BOOL, 'The card is matched in this session'),
            'attempts' => new external_value(PARAM_INT, 'Submitted answers on this card in this session'),
            'duplicate' => new external_value(PARAM_BOOL, 'The same submission was already recorded'),
            'state' => self::state_structure(),
        ]);
    }
}
