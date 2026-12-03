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
 * Behat data generator for mod_kupuhou.
 *
 * Usage:
 *     And the following "mod_kupuhou > cards" exist:
 *       | activity | word  | alttext | options | correctoption | transcripts         |
 *       | KUPU1    | ngeru | A cat   | 3       | 1             | ngeru,kurī,hōiho    |
 *     And the following "mod_kupuhou > publications" exist:
 *       | activity |
 *       | KUPU1    |
 *
 * "activity" is the activity's idnumber or name. "correctoption" is 1-based.
 *
 * @package    mod_kupuhou
 * @category   test
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class behat_mod_kupuhou_generator extends behat_generator_base {
    /**
     * Entities this generator can create.
     *
     * @return array
     */
    protected function get_creatable_entities(): array {
        return [
            'cards' => [
                'singular' => 'card',
                'datagenerator' => 'behat_card',
                'required' => ['activity'],
                'switchids' => ['activity' => 'kupuhouid'],
            ],
            'publications' => [
                'singular' => 'publication',
                'datagenerator' => 'publication',
                'required' => ['activity'],
                'switchids' => ['activity' => 'kupuhouid'],
            ],
        ];
    }

    /**
     * Instance id of an activity from its idnumber or name.
     *
     * @param string $identifier idnumber or name
     * @return int kupuhou id
     */
    protected function get_activity_id(string $identifier): int {
        $cm = $this->get_cm_by_activity_name('kupuhou', $identifier);
        return (int) $cm->instance;
    }

    /**
     * Turn the Behat columns into create_card() fields.
     *
     * @param array $data row data
     * @return array
     */
    protected function preprocess_behat_card(array $data): array {
        if (array_key_exists('correctoption', $data)) {
            $data['correct'] = (int) $data['correctoption'] - 1;
            unset($data['correctoption']);
        }
        if (array_key_exists('options', $data)) {
            $data['options'] = (int) $data['options'];
        }
        return $data;
    }
}
