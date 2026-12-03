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

/**
 * External functions of mod_kupuhou (the player's AJAX calls).
 *
 * @package    mod_kupuhou
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

$functions = [
    'mod_kupuhou_get_state' => [
        'classname' => \mod_kupuhou\external\get_state::class,
        'description' => 'Return the state of the current user\'s practice session.',
        'type' => 'read',
        'ajax' => true,
        'capabilities' => 'mod/kupuhou:view',
    ],
    'mod_kupuhou_submit_answer' => [
        'classname' => \mod_kupuhou\external\submit_answer::class,
        'description' => 'Record one deliberate Submit of the selected recording.',
        'type' => 'write',
        'ajax' => true,
        'capabilities' => 'mod/kupuhou:view',
    ],
    'mod_kupuhou_go_to_card' => [
        'classname' => \mod_kupuhou\external\go_to_card::class,
        'description' => 'Move to another card of the session.',
        'type' => 'write',
        'ajax' => true,
        'capabilities' => 'mod/kupuhou:view',
    ],
    'mod_kupuhou_finish_session' => [
        'classname' => \mod_kupuhou\external\finish_session::class,
        'description' => 'Finish the session.',
        'type' => 'write',
        'ajax' => true,
        'capabilities' => 'mod/kupuhou:view',
    ],
    'mod_kupuhou_record_playback' => [
        'classname' => \mod_kupuhou\external\record_playback::class,
        'description' => 'Record a playback start.',
        'type' => 'write',
        'ajax' => true,
        'capabilities' => 'mod/kupuhou:view',
    ],
];
