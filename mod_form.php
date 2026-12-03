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
 * Activity settings form of mod_kupuhou.
 *
 * @package    mod_kupuhou
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

require_once($CFG->dirroot . '/course/moodleform_mod.php');

use mod_kupuhou\local\content;

/**
 * Activity settings form.
 */
class mod_kupuhou_mod_form extends moodleform_mod {
    /**
     * Form definition.
     *
     * @return void
     */
    public function definition() {
        $mform = $this->_form;
        $config = get_config('mod_kupuhou');
        $yesno = [0 => get_string('no'), 1 => get_string('yes')];

        $mform->addElement('header', 'general', get_string('general', 'form'));
        $mform->addElement('text', 'name', get_string('name'), ['size' => '64']);
        $mform->setType('name', PARAM_TEXT);
        $mform->addRule('name', null, 'required', null, 'client');
        $mform->addRule('name', get_string('maximumchars', '', 255), 'maxlength', 255, 'client');
        $this->standard_intro_elements();

        $languages = ['' => get_string('contentlang_course', 'mod_kupuhou')] + get_string_manager()->get_list_of_languages();
        $mform->addElement('select', 'contentlang', get_string('contentlang', 'mod_kupuhou'), $languages);
        $mform->addHelpButton('contentlang', 'contentlang', 'mod_kupuhou');

        // Practice behaviour.
        $mform->addElement('header', 'practiceheader', get_string('practicesettings', 'mod_kupuhou'));
        foreach (['shufflecards', 'shuffleoptions', 'autoplay'] as $name) {
            $mform->addElement('select', $name, get_string($name, 'mod_kupuhou'), $yesno);
            $mform->addHelpButton($name, $name, 'mod_kupuhou');
            $mform->setDefault($name, (int) ($config->$name ?? 1));
        }
        $mform->addElement(
            'static',
            'secondaryautoplay',
            get_string('secondaryautoplay', 'mod_kupuhou'),
            get_string('secondaryautoplay_value', 'mod_kupuhou')
        );
        $mform->addElement(
            'static',
            'attemptsinfo',
            get_string('attempts', 'mod_kupuhou'),
            get_string('attempts_value', 'mod_kupuhou')
        );
        foreach (['requirecorrect', 'autoadvance', 'allowresume'] as $name) {
            $mform->addElement('select', $name, get_string($name, 'mod_kupuhou'), $yesno);
            $mform->addHelpButton($name, $name, 'mod_kupuhou');
            $mform->setDefault($name, (int) ($config->$name ?? ($name === 'autoadvance' ? 0 : 1)));
        }

        // Matching.
        $mform->addElement('header', 'matchingheader', get_string('matchingsettings', 'mod_kupuhou'));
        $numbers = [];
        for ($i = content::MIN_OPTIONS; $i <= content::MAX_OPTIONS; $i++) {
            $numbers[$i] = $i;
        }
        $mform->addElement('select', 'numoptions', get_string('numoptions', 'mod_kupuhou'), $numbers);
        $mform->addHelpButton('numoptions', 'numoptions', 'mod_kupuhou');
        $mform->setDefault('numoptions', (int) ($config->numoptions ?? 3));

        $modes = [content::DISTRACTORS_MANUAL => get_string('distractormode_manual', 'mod_kupuhou')];
        $current = $this->current->distractormode ?? null;
        if (!isset($config->allowauto) || !empty($config->allowauto) || (int) $current === content::DISTRACTORS_AUTO) {
            $modes[content::DISTRACTORS_AUTO] = get_string('distractormode_auto', 'mod_kupuhou');
        }
        $mform->addElement('select', 'distractormode', get_string('distractormode', 'mod_kupuhou'), $modes);
        $mform->addHelpButton('distractormode', 'distractormode', 'mod_kupuhou');
        $mform->setDefault('distractormode', (int) ($config->distractormode ?? 0));

        $mform->addElement('select', 'correctsource', get_string('correctsource', 'mod_kupuhou'), [
            content::CORRECT_PRIMARY => get_string('correctsource_primary', 'mod_kupuhou'),
            content::CORRECT_ALT => get_string('correctsource_alt', 'mod_kupuhou'),
        ]);
        $mform->addHelpButton('correctsource', 'correctsource', 'mod_kupuhou');
        $mform->setDefault('correctsource', (int) ($config->correctsource ?? 0));

        // Display.
        $mform->addElement('header', 'displayheader', get_string('displaysettings', 'mod_kupuhou'));
        foreach (['showwordcards', 'showwordsummary', 'textsupport', 'enablerevision', 'showprogress', 'fade'] as $name) {
            $mform->addElement('select', $name, get_string($name, 'mod_kupuhou'), $yesno);
            $mform->addHelpButton($name, $name, 'mod_kupuhou');
            $default = in_array($name, ['showwordcards', 'showwordsummary', 'fade'], true) ? 0 : 1;
            $mform->setDefault($name, (int) ($config->$name ?? $default));
        }
        $mform->addElement('text', 'fadewidth', get_string('fadewidth', 'mod_kupuhou'), ['size' => 4]);
        $mform->setType('fadewidth', PARAM_INT);
        $mform->addHelpButton('fadewidth', 'fadewidth', 'mod_kupuhou');
        $mform->setDefault('fadewidth', (int) ($config->fadewidth ?? 15));
        $mform->hideIf('fadewidth', 'fade', 'eq', 0);

        $mform->addElement('select', 'mascotmode', get_string('mascotmode', 'mod_kupuhou'), [
            0 => get_string('mascotmode_none', 'mod_kupuhou'),
            1 => get_string('mascotmode_site', 'mod_kupuhou'),
            2 => get_string('mascotmode_own', 'mod_kupuhou'),
        ]);
        $mform->addHelpButton('mascotmode', 'mascotmode', 'mod_kupuhou');
        $mform->setDefault('mascotmode', (int) ($config->mascotmode ?? 0));
        $mform->addElement(
            'filemanager',
            'mascotfile',
            get_string('mascotfile', 'mod_kupuhou'),
            null,
            content::filemanager_options(content::AREA_MASCOT)
        );
        $mform->hideIf('mascotfile', 'mascotmode', 'neq', 2);

        $this->standard_coursemodule_elements();
        $this->add_action_buttons();
    }

    /**
     * Prepare the mascot file manager and the completion default.
     *
     * @param array $defaultvalues default values
     * @return void
     */
    public function data_preprocessing(&$defaultvalues) {
        $draftitemid = file_get_submitted_draft_itemid('mascotfile');
        file_prepare_draft_area(
            $draftitemid,
            $this->context ? $this->context->id : null,
            'mod_kupuhou',
            content::AREA_MASCOT,
            0,
            content::filemanager_options(content::AREA_MASCOT)
        );
        $defaultvalues['mascotfile'] = $draftitemid;
        if (empty($this->_instance)) {
            $config = get_config('mod_kupuhou');
            $defaultvalues['completionmode' . $this->get_suffix()] = (int) ($config->completionmode ?? 1);
        }
    }

    /**
     * Validation.
     *
     * @param array $data submitted data
     * @param array $files files
     * @return array errors
     */
    public function validation($data, $files) {
        $errors = parent::validation($data, $files);
        $width = (int) ($data['fadewidth'] ?? 0);
        if ($width < 0 || $width > 50) {
            $errors['fadewidth'] = get_string('errorfadewidth', 'mod_kupuhou');
        }
        return $errors;
    }

    /**
     * Custom completion rule: one rule chosen from a list.
     *
     * @return string[] element names
     */
    public function add_completion_rules() {
        $mform = $this->_form;
        $suffix = $this->get_suffix();
        $element = 'completionmode' . $suffix;
        $mform->addElement('select', $element, get_string('completionmode', 'mod_kupuhou'), [
            0 => get_string('completionmode_none', 'mod_kupuhou'),
            1 => get_string('completionmode_allmatched', 'mod_kupuhou'),
            2 => get_string('completionmode_interacted', 'mod_kupuhou'),
            3 => get_string('completionmode_summary', 'mod_kupuhou'),
        ]);
        $mform->addHelpButton($element, 'completionmode', 'mod_kupuhou');
        return [$element];
    }

    /**
     * Whether the custom completion rule is enabled.
     *
     * @param array $data form data
     * @return bool
     */
    public function completion_rule_enabled($data) {
        return !empty($data['completionmode' . $this->get_suffix()]);
    }

    /**
     * Keep the rule off when completion is unlocked and switched off.
     *
     * @param stdClass $data form data
     * @return void
     */
    public function data_postprocessing($data) {
        parent::data_postprocessing($data);
        $suffix = $this->get_suffix();
        if (isset($data->{'completionmode' . $suffix})) {
            $data->completionmode = (int) $data->{'completionmode' . $suffix};
        }
        if (!empty($data->completionunlocked)) {
            $autocompletion = !empty($data->{'completion' . $suffix})
                && (int) $data->{'completion' . $suffix} === COMPLETION_TRACKING_AUTOMATIC;
            if (!$autocompletion) {
                $data->completionmode = 0;
            }
        }
    }
}
