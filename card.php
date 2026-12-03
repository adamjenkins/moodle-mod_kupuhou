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
 * Add or edit one card of the draft.
 *
 * @package    mod_kupuhou
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require(__DIR__ . '/../../config.php');
require_once(__DIR__ . '/lib.php');

use mod_kupuhou\form\card_form;
use mod_kupuhou\local\content;

$id = required_param('id', PARAM_INT);
$cardid = optional_param('cardid', 0, PARAM_INT);
[$course, $cm] = get_course_and_cm_from_cmid($id, 'kupuhou');
$kupuhou = $DB->get_record('kupuhou', ['id' => $cm->instance], '*', MUST_EXIST);
require_login($course, false, $cm);
$context = context_module::instance($cm->id);
require_capability('mod/kupuhou:managecards', $context);

$manageurl = new moodle_url('/mod/kupuhou/manage.php', ['id' => $cm->id]);
$draft = content::get_draft_version($context, $kupuhou);
$card = null;
if ($cardid) {
    $card = content::get_card($cardid);
    if ((int) $card->versionid !== (int) $draft->id || (int) $card->kupuhouid !== (int) $kupuhou->id) {
        // Only cards of this activity's draft can be edited.
        throw new moodle_exception('invalidrecord', 'error', $manageurl);
    }
}

$PAGE->set_url('/mod/kupuhou/card.php', ['id' => $cm->id, 'cardid' => $cardid]);
$PAGE->set_title(format_string($kupuhou->name));
$PAGE->set_heading(format_string($course->fullname));

// The other cards of the draft, by stable id, for reuse and equivalents.
$others = [];
$takenkeys = [];
$number = 0;
foreach (content::get_cards((int) $draft->id) as $other) {
    $number++;
    if ($card && (int) $other->id === (int) $card->id) {
        continue;
    }
    $others[(int) $other->stableid] = content::card_menu_label($other, $number);
    if (trim((string) $other->cardkey) !== '') {
        $takenkeys[] = core_text::strtolower(trim($other->cardkey));
    }
}

// Automatic distractors: when the site no longer allows them, only a card that already uses them keeps them.
$allowauto = content::auto_allowed() || ($card && (int) $card->cardmode === content::MODE_AUTO);
$form = new card_form($PAGE->url, ['cards' => $others, 'takenkeys' => $takenkeys, 'allowauto' => $allowauto]);

if ($form->is_cancelled()) {
    redirect($manageurl);
}

if ($data = $form->get_data()) {
    $fields = (object) [
        'word' => $data->word,
        'translation' => $data->translation,
        'primarytranscript' => $data->primarytranscript,
        'notes' => $data->notes,
        'cardkey' => $data->cardkey,
        'alttext' => $data->alttext,
        'decorative' => $data->decorative,
        'fade' => $data->fade,
        'fadewidth' => $data->fadewidth,
        'cardmode' => $data->cardmode,
        'correctsource' => $data->autocorrectsource,
        'pool' => $data->pool,
        'excludedistractor' => $data->excludedistractor,
        'equivalents' => $data->equivalents ?? [],
    ];
    if ($card) {
        content::update_card((int) $card->id, $fields);
        $savedid = (int) $card->id;
    } else {
        $savedid = content::create_card($kupuhou, (int) $draft->id, $fields);
    }

    $warnings = [];
    $mediafields = [content::AREA_IMAGE => 'image', content::AREA_PRIMARY => 'primaryaudio', content::AREA_ALT => 'altaudio'];
    foreach ($mediafields as $area => $field) {
        try {
            content::save_file_from_draft($context, $area, $savedid, (int) $data->$field);
        } catch (moodle_exception $e) {
            $warnings[] = get_string('area_' . $area, 'mod_kupuhou') . ': ' . $e->getMessage();
        }
    }

    // Authored options: one per used slot, in slot order. Each slot keeps the option it was loaded with (its
    // stable id), checked against the card's own options; a slot without one creates a new option.
    $existing = content::get_options($savedid);
    $kept = [];
    $position = 0;
    $correctslot = (int) ($data->correctslot ?? -1);
    for ($i = 0; $i < content::MAX_OPTIONS; $i++) {
        $source = $data->slotsource[$i] ?? card_form::SLOT_UNUSED;
        if ($source === card_form::SLOT_UNUSED) {
            continue;
        }
        $option = (object) [
            'sortorder' => $position,
            'iscorrect' => $i === $correctslot ? 1 : 0,
            'source' => (int) $source,
            'sourcestableid' => (int) $source === content::SOURCE_CARD ? (int) ($data->slotcard[$i] ?? 0) : 0,
            'transcript' => $data->slottranscript[$i] ?? '',
        ];
        $slotoption = (int) ($data->slotoption[$i] ?? 0);
        if ($slotoption && isset($existing[$slotoption]) && !isset($kept[$slotoption])) {
            $optionid = $slotoption;
            content::update_option($optionid, $option);
        } else {
            $optionid = content::create_option($savedid, $option);
        }
        $kept[$optionid] = true;
        try {
            if ((int) $source === content::SOURCE_OWN) {
                content::save_file_from_draft($context, content::AREA_OPTION, $optionid, (int) ($data->slotfile[$i] ?? 0));
            } else {
                get_file_storage()->delete_area_files($context->id, 'mod_kupuhou', content::AREA_OPTION, $optionid);
            }
        } catch (moodle_exception $e) {
            $warnings[] = get_string('optionslot', 'mod_kupuhou', $i + 1) . ': ' . $e->getMessage();
        }
        $position++;
    }
    foreach ($existing as $old) {
        if (!isset($kept[(int) $old->id])) {
            content::delete_option($context, (int) $old->id);
        }
    }

    if ($warnings) {
        $backurl = new moodle_url('/mod/kupuhou/card.php', ['id' => $cm->id, 'cardid' => $savedid]);
        $message = implode('<br>', array_map('s', $warnings));
        redirect($backurl, $message, null, \core\output\notification::NOTIFY_WARNING);
    }
    redirect($manageurl, get_string('cardsaved', 'mod_kupuhou'), null, \core\output\notification::NOTIFY_SUCCESS);
}

// Defaults.
$defaults = [
    'id' => $cm->id,
    'cardid' => $cardid,
    'cardmode' => content::MODE_FOLLOW,
    'correctslot' => -1,
    'fade' => '',
    'autocorrectsource' => '',
];
$options = $card ? array_values(content::get_options((int) $card->id)) : [];
if ($card) {
    $copyfields = ['word', 'translation', 'primarytranscript', 'notes', 'cardkey', 'alttext', 'decorative', 'pool',
        'excludedistractor', 'cardmode'];
    foreach ($copyfields as $field) {
        $defaults[$field] = $card->$field;
    }
    $defaults['fade'] = $card->fade === null ? '' : (string) (int) $card->fade;
    $defaults['fadewidth'] = $card->fadewidth === null ? '' : (string) $card->fadewidth;
    $defaults['autocorrectsource'] = $card->correctsource === null ? '' : (string) (int) $card->correctsource;
    $defaults['equivalents'] = content::split_ids($card->equivalents);
}
$defaults['image'] = content::prepare_draft($card ? $context : null, content::AREA_IMAGE, $cardid);
$defaults['primaryaudio'] = content::prepare_draft($card ? $context : null, content::AREA_PRIMARY, $cardid);
$defaults['altaudio'] = content::prepare_draft($card ? $context : null, content::AREA_ALT, $cardid);
$numoptions = max(content::MIN_OPTIONS, min(content::MAX_OPTIONS, (int) $kupuhou->numoptions));
for ($i = 0; $i < content::MAX_OPTIONS; $i++) {
    $option = $options[$i] ?? null;
    $defaults["slotoption[$i]"] = $option ? (int) $option->id : 0;
    if ($option) {
        $defaults["slotsource[$i]"] = (string) (int) $option->source;
        $defaults["slotcard[$i]"] = (int) $option->sourcestableid;
        $defaults["slottranscript[$i]"] = $option->transcript;
        if (!empty($option->iscorrect)) {
            $defaults['correctslot'] = $i;
        }
    } else {
        $defaults["slotsource[$i]"] = (!$card && $i < $numoptions) ? (string) content::SOURCE_OWN : card_form::SLOT_UNUSED;
    }
    $optionitemid = $option ? (int) $option->id : 0;
    $defaults["slotfile[$i]"] = content::prepare_draft($option ? $context : null, content::AREA_OPTION, $optionitemid);
}
$form->set_data($defaults);

echo $OUTPUT->header();
echo $OUTPUT->heading($card ? get_string('editcard', 'mod_kupuhou') : get_string('addcard', 'mod_kupuhou'));
echo html_writer::tag('p', get_string('draftnotice', 'mod_kupuhou'), ['class' => 'text-muted']);
if ($card) {
    $problems = content::card_problems($context, $card, $options, content::get_cards((int) $draft->id), $kupuhou);
    if ($problems) {
        $items = array_map(fn($p) => html_writer::tag('li', get_string($p['key'], 'mod_kupuhou', $p['a'])), $problems);
        echo $OUTPUT->notification(get_string('cardproblems', 'mod_kupuhou') .
            html_writer::tag('ul', implode('', $items), ['class' => 'mb-0']), \core\output\notification::NOTIFY_WARNING);
    }
}
$form->display();
echo $OUTPUT->footer();
