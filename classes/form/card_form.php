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

defined('MOODLE_INTERNAL') || die();

require_once($CFG->libdir . '/formslib.php');
require_once($CFG->dirroot . '/repository/lib.php');

use mod_kupuhou\local\content;

/**
 * Edit one card of the draft: texts, media, options (manual) or distractor settings (automatic).
 *
 * Custom data: 'cards' => stableid => label of the other cards of the draft (for reuse and equivalents),
 * 'numoptions' => default number of option slots for a new card, 'allowauto' => whether Automatic may be chosen
 * (the site allows it, or the card already uses it; default: the site setting).
 *
 * @package    mod_kupuhou
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class card_form extends \moodleform {
    /** @var string Option slot source: not used. */
    const SLOT_UNUSED = 'none';

    /**
     * Definition.
     *
     * @return void
     */
    protected function definition() {
        $mform = $this->_form;
        $othercards = $this->_customdata['cards'] ?? [];

        $mform->addElement('hidden', 'id');
        $mform->setType('id', PARAM_INT);
        $mform->addElement('hidden', 'cardid');
        $mform->setType('cardid', PARAM_INT);

        $mform->addElement('header', 'wordheader', get_string('cardword', 'mod_kupuhou'));
        $mform->addElement('text', 'word', get_string('word', 'mod_kupuhou'), ['size' => 50]);
        $mform->setType('word', PARAM_TEXT);
        $mform->addHelpButton('word', 'word', 'mod_kupuhou');
        $mform->addElement('text', 'translation', get_string('translation', 'mod_kupuhou'), ['size' => 50]);
        $mform->setType('translation', PARAM_TEXT);
        $mform->addElement('text', 'primarytranscript', get_string('primarytranscript', 'mod_kupuhou'), ['size' => 50]);
        $mform->setType('primarytranscript', PARAM_TEXT);
        $mform->addHelpButton('primarytranscript', 'primarytranscript', 'mod_kupuhou');
        $mform->addElement('textarea', 'notes', get_string('notes', 'mod_kupuhou'), ['rows' => 2, 'cols' => 50]);
        $mform->setType('notes', PARAM_TEXT);
        $mform->addElement('text', 'cardkey', get_string('cardkey', 'mod_kupuhou'), ['size' => 20]);
        $mform->setType('cardkey', PARAM_TEXT);
        $mform->addHelpButton('cardkey', 'cardkey', 'mod_kupuhou');

        $mform->addElement('header', 'mediaheader', get_string('cardmedia', 'mod_kupuhou'));
        $mform->setExpanded('mediaheader');
        $mform->addElement(
            'filemanager',
            'image',
            get_string('image', 'mod_kupuhou'),
            null,
            content::filemanager_options(content::AREA_IMAGE)
        );
        $mform->addElement('textarea', 'alttext', get_string('alttext', 'mod_kupuhou'), ['rows' => 2, 'cols' => 50]);
        $mform->setType('alttext', PARAM_TEXT);
        $mform->addHelpButton('alttext', 'alttext', 'mod_kupuhou');
        $mform->addElement('advcheckbox', 'decorative', get_string('decorative', 'mod_kupuhou'));
        $mform->addHelpButton('decorative', 'decorative', 'mod_kupuhou');
        $mform->addElement('select', 'fade', get_string('fade', 'mod_kupuhou'), [
            '' => get_string('followactivity', 'mod_kupuhou'),
            '1' => get_string('yes'),
            '0' => get_string('no'),
        ]);
        $mform->addElement('text', 'fadewidth', get_string('fadewidth', 'mod_kupuhou'), ['size' => 4]);
        // Text, not PARAM_INT: blank means "follow the activity", which PARAM_INT would turn into 0. Checked in
        // validation() and clamped by content::clamp_fade().
        $mform->setType('fadewidth', PARAM_RAW_TRIMMED);
        $mform->hideIf('fadewidth', 'fade', 'neq', '1');
        $mform->addElement(
            'filemanager',
            'primaryaudio',
            get_string('primaryaudio', 'mod_kupuhou'),
            null,
            content::filemanager_options(content::AREA_PRIMARY)
        );
        $mform->addHelpButton('primaryaudio', 'primaryaudio', 'mod_kupuhou');
        $mform->addElement(
            'filemanager',
            'altaudio',
            get_string('altaudio', 'mod_kupuhou'),
            null,
            content::filemanager_options(content::AREA_ALT)
        );
        $mform->addHelpButton('altaudio', 'altaudio', 'mod_kupuhou');

        $mform->addElement('header', 'matchheader', get_string('cardmatching', 'mod_kupuhou'));
        $mform->setExpanded('matchheader');
        $cardmodes = [
            content::MODE_FOLLOW => get_string('cardmode_follow', 'mod_kupuhou'),
            content::MODE_MANUAL => get_string('distractormode_manual', 'mod_kupuhou'),
        ];
        if ($this->auto_allowed()) {
            $cardmodes[content::MODE_AUTO] = get_string('distractormode_auto', 'mod_kupuhou');
        }
        $mform->addElement('select', 'cardmode', get_string('cardmode', 'mod_kupuhou'), $cardmodes);
        $mform->addHelpButton('cardmode', 'cardmode', 'mod_kupuhou');

        $sources = [
            self::SLOT_UNUSED => get_string('slot_unused', 'mod_kupuhou'),
            (string) content::SOURCE_OWN => get_string('slot_own', 'mod_kupuhou'),
            (string) content::SOURCE_PRIMARY => get_string('slot_primary', 'mod_kupuhou'),
            (string) content::SOURCE_ALT => get_string('slot_alt', 'mod_kupuhou'),
        ];
        if ($othercards) {
            $sources[(string) content::SOURCE_CARD] = get_string('slot_card', 'mod_kupuhou');
        }
        $correct = [];
        for ($i = 0; $i < content::MAX_OPTIONS; $i++) {
            $n = $i + 1;
            $mform->addElement('static', "slotheading$i", '', \html_writer::tag(
                'strong',
                get_string('optionslot', 'mod_kupuhou', $n)
            ));
            // The option this slot edits, so removing another slot never moves an option's identity.
            $mform->addElement('hidden', "slotoption[$i]", 0);
            $mform->setType("slotoption[$i]", PARAM_INT);
            $mform->addElement('select', "slotsource[$i]", get_string('slotsource', 'mod_kupuhou', $n), $sources);
            $mform->addElement(
                'filemanager',
                "slotfile[$i]",
                get_string('slotfile', 'mod_kupuhou', $n),
                null,
                content::filemanager_options(content::AREA_OPTION)
            );
            $mform->hideIf("slotfile[$i]", "slotsource[$i]", 'neq', (string) content::SOURCE_OWN);
            if ($othercards) {
                $mform->addElement('select', "slotcard[$i]", get_string('slotcard', 'mod_kupuhou', $n), $othercards);
                $mform->hideIf("slotcard[$i]", "slotsource[$i]", 'neq', (string) content::SOURCE_CARD);
            }
            $mform->addElement(
                'text',
                "slottranscript[$i]",
                get_string('slottranscript', 'mod_kupuhou', $n),
                ['size' => 40]
            );
            $mform->setType("slottranscript[$i]", PARAM_TEXT);
            $mform->hideIf("slottranscript[$i]", "slotsource[$i]", 'eq', self::SLOT_UNUSED);
            foreach (["slotheading$i", "slotsource[$i]", "slotfile[$i]", "slottranscript[$i]"] as $element) {
                $mform->hideIf($element, 'cardmode', 'eq', (string) content::MODE_AUTO);
            }
            if ($othercards) {
                $mform->hideIf("slotcard[$i]", 'cardmode', 'eq', (string) content::MODE_AUTO);
            }
            $correct[$i] = get_string('optionslot', 'mod_kupuhou', $n);
        }
        $mform->addElement(
            'select',
            'correctslot',
            get_string('correctslot', 'mod_kupuhou'),
            [-1 => get_string('choosedots')] + $correct
        );
        $mform->addHelpButton('correctslot', 'correctslot', 'mod_kupuhou');
        $mform->hideIf('correctslot', 'cardmode', 'eq', (string) content::MODE_AUTO);

        $mform->addElement('static', 'autoinfo', '', get_string('autoinfo', 'mod_kupuhou'));
        $mform->addElement('select', 'autocorrectsource', get_string('correctsource', 'mod_kupuhou'), [
            '' => get_string('followactivity', 'mod_kupuhou'),
            (string) content::CORRECT_PRIMARY => get_string('correctsource_primary', 'mod_kupuhou'),
            (string) content::CORRECT_ALT => get_string('correctsource_alt', 'mod_kupuhou'),
        ]);
        $mform->addElement('text', 'pool', get_string('pool', 'mod_kupuhou'), ['size' => 20]);
        $mform->setType('pool', PARAM_TEXT);
        $mform->addHelpButton('pool', 'pool', 'mod_kupuhou');
        $mform->addElement('advcheckbox', 'excludedistractor', get_string('excludedistractor', 'mod_kupuhou'));
        $mform->addHelpButton('excludedistractor', 'excludedistractor', 'mod_kupuhou');
        if ($othercards) {
            $mform->addElement(
                'autocomplete',
                'equivalents',
                get_string('equivalents', 'mod_kupuhou'),
                $othercards,
                ['multiple' => true]
            );
            $mform->addHelpButton('equivalents', 'equivalents', 'mod_kupuhou');
        }

        $this->add_action_buttons(true, get_string('savecard', 'mod_kupuhou'));
    }

    /**
     * Validation: the correct option must be a used slot, the fade width 0-50, the key unique.
     *
     * @param array $data submitted data
     * @param array $files files
     * @return array errors
     */
    public function validation($data, $files) {
        $errors = parent::validation($data, $files);
        $correct = (int) ($data['correctslot'] ?? -1);
        if ($correct >= 0 && (($data['slotsource'][$correct] ?? self::SLOT_UNUSED) === self::SLOT_UNUSED)) {
            $errors['correctslot'] = get_string('errorcorrectunused', 'mod_kupuhou');
        }
        $width = trim((string) ($data['fadewidth'] ?? ''));
        if ($width !== '' && (!is_numeric($width) || (int) $width < 0 || (int) $width > 50)) {
            $errors['fadewidth'] = get_string('errorfadewidth', 'mod_kupuhou');
        }
        if ((int) ($data['cardmode'] ?? 0) === content::MODE_AUTO && !$this->auto_allowed()) {
            $errors['cardmode'] = get_string('errorautonotallowed', 'mod_kupuhou');
        }
        $key = trim((string) ($data['cardkey'] ?? ''));
        $taken = $this->_customdata['takenkeys'] ?? [];
        if ($key !== '' && in_array(\core_text::strtolower($key), $taken, true)) {
            $errors['cardkey'] = get_string('errorcardkeytaken', 'mod_kupuhou');
        }
        return $errors;
    }

    /**
     * Whether Automatic may be chosen for this card.
     *
     * @return bool
     */
    private function auto_allowed(): bool {
        return (bool) ($this->_customdata['allowauto'] ?? content::auto_allowed());
    }
}
