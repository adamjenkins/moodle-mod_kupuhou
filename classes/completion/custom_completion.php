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

namespace mod_kupuhou\completion;

use core_completion\activity_custom_completion;
use mod_kupuhou\local\progress;

/**
 * Custom completion: one rule per activity (all cards matched, all cards interacted with, or summary reached).
 *
 * @package    mod_kupuhou
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class custom_completion extends activity_custom_completion {
    /**
     * Fetches the completion state for a given completion rule.
     *
     * @param string $rule The completion rule.
     * @return int The completion state.
     */
    public function get_state(string $rule): int {
        global $DB;
        $this->validate_rule($rule);
        $kupuhou = $DB->get_record('kupuhou', ['id' => $this->cm->instance], '*', MUST_EXIST);
        return progress::completion_state($kupuhou, $this->userid) ? COMPLETION_COMPLETE : COMPLETION_INCOMPLETE;
    }

    /**
     * Fetch the list of custom completion rules that this module defines.
     *
     * @return array
     */
    public static function get_defined_custom_rules(): array {
        return ['completionmode'];
    }

    /**
     * Returns an associative array of the descriptions of custom completion rules.
     *
     * @return array
     */
    public function get_custom_rule_descriptions(): array {
        $mode = (int) ($this->cm->customdata['customcompletionrules']['completionmode'] ?? 0);
        $key = [
            progress::RULE_ALLMATCHED => 'completiondetail:allmatched',
            progress::RULE_INTERACTED => 'completiondetail:interacted',
            progress::RULE_SUMMARY => 'completiondetail:summary',
        ][$mode] ?? 'completiondetail:allmatched';
        return ['completionmode' => get_string($key, 'mod_kupuhou')];
    }

    /**
     * Returns an array of all completion rules, in the order they should be displayed to users.
     *
     * @return array
     */
    public function get_sort_order(): array {
        return ['completionview', 'completionmode'];
    }
}
