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

namespace mod_kupuhou\form;

use mod_kupuhou\local\appearance;

defined('MOODLE_INTERNAL') || die();

require_once($CFG->libdir . '/formslib.php');
require_once($CFG->dirroot . '/repository/lib.php');

/**
 * The course's appearance for its Kupu Hou activities: colours and images, each empty to use the site's.
 *
 * Custom data: 'inherited' => key => the value used when the field is empty (colours), 'courseid'.
 *
 * @package    mod_kupuhou
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class appearance_form extends \moodleform {
    /**
     * The file manager options of an appearance image.
     *
     * @return array
     */
    public static function filemanager_options(): array {
        return ['subdirs' => 0, 'maxfiles' => 1, 'maxbytes' => 2 * 1024 * 1024,
            'accepted_types' => appearance::ACCEPTED_TYPES, 'return_types' => FILE_INTERNAL];
    }

    /**
     * Define the form.
     *
     * @return void
     */
    protected function definition(): void {
        $mform = $this->_form;
        $inherited = $this->_customdata['inherited'] ?? [];
        $mform->addElement('hidden', 'id', $this->_customdata['courseid'] ?? 0);
        $mform->setType('id', PARAM_INT);

        $mform->addElement('header', 'colourshdr', get_string('appearancecolours', 'mod_kupuhou'));
        $mform->setExpanded('colourshdr');
        $mform->addElement('static', 'coloursinfo', '', get_string('courseappearance_colours_desc', 'mod_kupuhou'));
        foreach (array_keys(appearance::COLOURS) as $key) {
            $name = 'colour_' . $key;
            $placeholder = ($inherited[$key] ?? '') !== '' ? $inherited[$key] : get_string('none');
            $mform->addElement(
                'text',
                $name,
                get_string('colour_' . $key, 'mod_kupuhou'),
                ['size' => 9, 'maxlength' => 7, 'placeholder' => $placeholder, 'pattern' => '#?([0-9A-Fa-f]{3}){1,2}']
            );
            $mform->setType($name, PARAM_RAW_TRIMMED);
            $mform->addHelpButton($name, 'colour_' . $key, 'mod_kupuhou');
        }

        $mform->addElement('header', 'imageshdr', get_string('appearanceimages', 'mod_kupuhou'));
        $mform->setExpanded('imageshdr');
        $mform->addElement('static', 'imagesinfo', '', get_string('courseappearance_images_desc', 'mod_kupuhou'));
        foreach (appearance::IMAGES as $key) {
            $mform->addElement(
                'filemanager',
                'image_' . $key,
                get_string('image_' . $key, 'mod_kupuhou'),
                null,
                self::filemanager_options()
            );
        }

        $this->add_action_buttons(true, get_string('savechanges'));
    }

    /**
     * Validate the colours: each is empty or a hex colour.
     *
     * @param array $data submitted data
     * @param array $files files
     * @return array errors
     */
    public function validation($data, $files): array {
        $errors = parent::validation($data, $files);
        foreach (array_keys(appearance::COLOURS) as $key) {
            $value = trim((string) ($data['colour_' . $key] ?? ''));
            if ($value === '') {
                continue;
            }
            if (appearance::clean_colour($value[0] === '#' ? $value : '#' . $value) === null) {
                $errors['colour_' . $key] = get_string('errorcolour', 'mod_kupuhou');
            }
        }
        return $errors;
    }
}
