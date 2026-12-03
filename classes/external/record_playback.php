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

use context_module;
use core_external\external_api;
use core_external\external_function_parameters;
use core_external\external_single_structure;
use core_external\external_value;
use mod_kupuhou\local\engine;
use mod_kupuhou\local\progress;

/**
 * Record a playback start reported by the browser (card primary, card secondary or summary).
 *
 * @package    mod_kupuhou
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class record_playback extends external_api {
    /**
     * Parameters.
     *
     * @return external_function_parameters
     */
    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters([
            'cmid' => new external_value(PARAM_INT, 'Course module id'),
            'playcontext' => new external_value(PARAM_INT, '1 primary, 2 secondary, 3 summary'),
            'sessionid' => new external_value(PARAM_INT, 'Session id (0 for the summary)', VALUE_DEFAULT, 0),
            'presid' => new external_value(PARAM_INT, 'Presentation id', VALUE_DEFAULT, 0),
            'choiceid' => new external_value(PARAM_INT, 'Choice id (secondary)', VALUE_DEFAULT, 0),
            'cardid' => new external_value(PARAM_INT, 'Card id (summary)', VALUE_DEFAULT, 0),
            'autoplay' => new external_value(PARAM_BOOL, 'Started by autoplay', VALUE_DEFAULT, false),
            'clientkey' => new external_value(PARAM_ALPHANUMEXT, 'Deduplication key'),
        ]);
    }

    /**
     * Record.
     *
     * @param int $cmid course module id
     * @param int $playcontext context
     * @param int $sessionid session
     * @param int $presid presentation
     * @param int $choiceid choice
     * @param int $cardid card
     * @param bool $autoplay autoplay
     * @param string $clientkey key
     * @return array
     */
    public static function execute(
        int $cmid,
        int $playcontext,
        int $sessionid,
        int $presid,
        int $choiceid,
        int $cardid,
        bool $autoplay,
        string $clientkey
    ): array {
        global $DB, $USER;
        $p = self::validate_parameters(self::execute_parameters(), [
            'cmid' => $cmid, 'playcontext' => $playcontext, 'sessionid' => $sessionid, 'presid' => $presid,
            'choiceid' => $choiceid, 'cardid' => $cardid, 'autoplay' => $autoplay, 'clientkey' => $clientkey,
        ]);
        [$course, $cm] = get_course_and_cm_from_cmid($p['cmid'], 'kupuhou');
        $context = context_module::instance($cm->id);
        self::validate_context($context);
        require_capability('mod/kupuhou:view', $context);
        if (!engine::is_learner($context)) {
            // Staff previews and summary visits are not recorded.
            return ['recorded' => false];
        }
        if (!in_array($p['playcontext'], [engine::PLAY_PRIMARY, engine::PLAY_SECONDARY, engine::PLAY_SUMMARY], true)) {
            throw new \invalid_parameter_exception('playcontext');
        }
        $kupuhou = $DB->get_record('kupuhou', ['id' => $cm->instance], '*', MUST_EXIST);
        if ($p['playcontext'] === engine::PLAY_SUMMARY && !progress::summary_unlocked($kupuhou, (int) $USER->id)) {
            return ['recorded' => false];
        }
        $recorded = engine::record_playback(
            $kupuhou,
            $context,
            (int) $USER->id,
            $p['playcontext'],
            $p['sessionid'],
            $p['presid'],
            $p['choiceid'],
            $p['cardid'],
            $p['autoplay'],
            $p['clientkey']
        );
        return ['recorded' => $recorded];
    }

    /**
     * Returns.
     *
     * @return external_single_structure
     */
    public static function execute_returns(): external_single_structure {
        return new external_single_structure([
            'recorded' => new external_value(PARAM_BOOL, 'A new playback start was recorded'),
        ]);
    }
}
