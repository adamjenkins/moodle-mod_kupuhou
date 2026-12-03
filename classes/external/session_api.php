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
use core_external\external_multiple_structure;
use core_external\external_single_structure;
use core_external\external_value;
use mod_kupuhou\local\engine;
use moodle_exception;
use stdClass;

/**
 * Shared checks and return structures of the player's external functions.
 *
 * @package    mod_kupuhou
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
abstract class session_api extends external_api {
    /**
     * Load and check a session of the current user: context, view capability, ownership, and either the learner
     * capability or (for a preview) a staff capability.
     *
     * @param int $sessionid session id
     * @param bool $mustbeactive refuse a closed session
     * @return array [stdClass $session, stdClass $kupuhou, \cm_info $cm, context_module $context]
     */
    protected static function load_session(int $sessionid, bool $mustbeactive = true): array {
        global $DB, $USER;
        $session = engine::get_session($sessionid);
        $kupuhou = $DB->get_record('kupuhou', ['id' => $session->kupuhouid], '*', MUST_EXIST);
        [$course, $cm] = get_course_and_cm_from_instance($kupuhou->id, 'kupuhou');
        $context = context_module::instance($cm->id);
        self::validate_context($context);
        require_capability('mod/kupuhou:view', $context);
        engine::require_own_session($session, $kupuhou, (int) $USER->id, $mustbeactive);
        if ($mustbeactive && engine::close_if_resume_not_allowed($session, $kupuhou, (int) ($USER->currentlogin ?? 0))) {
            throw new moodle_exception('resumenotallowed', 'mod_kupuhou');
        }
        if ((int) $session->sessiontype === engine::TYPE_PREVIEW) {
            if (!engine::can_preview($context)) {
                throw new moodle_exception('nopermissions', 'error', '', 'preview');
            }
        } else if (!engine::is_learner($context)) {
            throw new moodle_exception('nopermissions', 'error', '', 'practise');
        }
        return [$session, $kupuhou, $cm, $context];
    }

    /**
     * Return structure of a session state (engine::export_state()).
     *
     * @return external_single_structure
     */
    public static function state_structure(): external_single_structure {
        return new external_single_structure([
            'sessionid' => new external_value(PARAM_INT, 'Session id'),
            'sessiontype' => new external_value(PARAM_INT, 'Session type'),
            'status' => new external_value(PARAM_INT, 'Session status'),
            'position' => new external_value(PARAM_INT, 'Current position'),
            'count' => new external_value(PARAM_INT, 'Number of cards'),
            'matchedcount' => new external_value(PARAM_INT, 'Cards matched in this session'),
            'visitedcount' => new external_value(PARAM_INT, 'Cards visited in this session'),
            'requirecorrect' => new external_value(PARAM_BOOL, 'Next needs a correct match'),
            'autoadvance' => new external_value(PARAM_BOOL, 'Advance after a correct match'),
            'autoplay' => new external_value(PARAM_BOOL, 'Play the primary recording on entry'),
            'textsupport' => new external_value(PARAM_BOOL, 'Written-word practice alternative'),
            'cards' => new external_multiple_structure(new external_single_structure([
                'presid' => new external_value(PARAM_INT, 'Presentation id'),
                'position' => new external_value(PARAM_INT, 'Position'),
                'number' => new external_value(PARAM_INT, 'Position from 1'),
                'imageurl' => new external_value(PARAM_URL, 'Image URL'),
                'alttext' => new external_value(PARAM_TEXT, 'Image description'),
                'decorative' => new external_value(PARAM_BOOL, 'Decorative image'),
                'primaryurl' => new external_value(PARAM_URL, 'Primary recording URL'),
                'fade' => new external_value(PARAM_BOOL, 'Fade the image edges'),
                'fadewidth' => new external_value(PARAM_INT, 'Fade width'),
                'word' => new external_value(PARAM_TEXT, 'Word (text support only)'),
                'transcript' => new external_value(PARAM_TEXT, 'Transcript (text support only)'),
                'translation' => new external_value(PARAM_TEXT, 'Translation (text support only)'),
                'choices' => new external_multiple_structure(new external_single_structure([
                    'choiceid' => new external_value(PARAM_INT, 'Choice id'),
                    'letter' => new external_value(PARAM_ALPHA, 'Neutral label'),
                    'label' => new external_value(PARAM_TEXT, 'Written word when shown'),
                    'haslabel' => new external_value(PARAM_BOOL, 'Whether a word is shown'),
                    'audiourl' => new external_value(PARAM_URL, 'Recording URL'),
                ])),
                'seen' => new external_value(PARAM_BOOL, 'Displayed before'),
                'attempts' => new external_value(PARAM_INT, 'Submitted answers'),
                'matched' => new external_value(PARAM_BOOL, 'Matched in this session'),
                'matchedchoiceid' => new external_value(PARAM_INT, 'Matched choice'),
                'skipped' => new external_value(PARAM_BOOL, 'Skipped'),
                'lastincorrect' => new external_value(PARAM_BOOL, 'Last answer was not a match'),
                'lastchoiceid' => new external_value(PARAM_INT, 'Last submitted choice'),
            ])),
        ]);
    }

    /**
     * Export a session's state.
     *
     * @param stdClass $session session
     * @param stdClass $kupuhou activity
     * @param context_module $context context
     * @return array
     */
    protected static function state(stdClass $session, stdClass $kupuhou, context_module $context): array {
        return engine::export_state(engine::get_session((int) $session->id), $kupuhou, $context);
    }
}
