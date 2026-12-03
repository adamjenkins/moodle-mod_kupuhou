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
 * Import cards from a ZIP or many images and audio files: upload and check, review and correct, confirm.
 *
 * Step 1 (import_form) stages the upload in the teacher's own draft area and shows the review in the same
 * request. Step 2 (step=review, sesskey) rebuilds the plan from that stage, applies the corrections and either
 * shows the review again ("Check again", or a confirm while a card still has a blocking error) or writes the
 * cards into the activity's draft. Nothing is published by an import.
 *
 * Adapted from the import page of mod_whakaharatau (same author).
 *
 * @package    mod_kupuhou
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require(__DIR__ . '/../../config.php');

use mod_kupuhou\form\import_form;
use mod_kupuhou\local\content;
use mod_kupuhou\local\importer;
use mod_kupuhou\output\import_review;

$id = required_param('id', PARAM_INT);
$step = optional_param('step', '', PARAM_ALPHA);

[$course, $cm] = get_course_and_cm_from_cmid($id, 'kupuhou');
require_login($course, false, $cm);
$context = context_module::instance($cm->id);
require_capability('mod/kupuhou:importcards', $context);
$kupuhou = content::get_instance((int) $cm->instance);

$url = new moodle_url('/mod/kupuhou/import.php', ['id' => $cm->id]);
$manageurl = new moodle_url('/mod/kupuhou/manage.php', ['id' => $cm->id]);
$PAGE->set_url($url);
$PAGE->set_context($context);
$PAGE->set_title(format_string($kupuhou->name) . ': ' . get_string('importcards', 'mod_kupuhou'));
$PAGE->set_heading(format_string($course->fullname));
$PAGE->set_pagelayout('incourse');
$PAGE->activityheader->disable();
navigation_node::override_active_url($url);

// Show the review page and stop.
$showreview = function (import_review $review, ?string $notice = null): void {
    global $OUTPUT;
    echo $OUTPUT->header();
    echo $OUTPUT->heading(get_string('importreviewheading', 'mod_kupuhou'));
    if ($notice !== null) {
        echo $OUTPUT->notification($notice, \core\output\notification::NOTIFY_ERROR);
    }
    echo $OUTPUT->render_from_template('mod_kupuhou/import_review', $review->export_for_template($OUTPUT));
    echo $OUTPUT->footer();
    exit;
};

// Step 2: corrections, confirm or cancel of a reviewed import.
if ($step === 'review') {
    require_sesskey();
    $stageid = required_param('stage', PARAM_INT);
    $rejected = $SESSION->mod_kupuhou_importrejected[$stageid] ?? [];
    // Buttons are read as raw text and only tested for presence.
    if (optional_param('cancelimport', '', PARAM_RAW) !== '') {
        importer::discard_stage($stageid);
        unset($SESSION->mod_kupuhou_importrejected[$stageid]);
        redirect($url, get_string('importcancelled', 'mod_kupuhou'), null, \core\output\notification::NOTIFY_INFO);
    }
    $mode = required_param('importmode', PARAM_ALPHA);
    if (!in_array($mode, [import_form::MODE_APPEND, import_form::MODE_REPLACE], true)) {
        throw new moodle_exception('invalidparameter', 'debug');
    }
    $replace = $mode === import_form::MODE_REPLACE;
    $files = importer::get_staged_files($stageid);
    $plan = importer::build_plan($stageid);
    if (!$files || required_param('planhash', PARAM_ALPHANUM) !== importer::plan_hash($plan)) {
        importer::discard_stage($stageid);
        unset($SESSION->mod_kupuhou_importrejected[$stageid]);
        redirect($url, get_string('importexpired', 'mod_kupuhou'), null, \core\output\notification::NOTIFY_ERROR);
    }

    $include = optional_param_array('include', [], PARAM_BOOL);
    $word = optional_param_array('word', [], PARAM_TEXT);
    $alttext = optional_param_array('alttext', [], PARAM_TEXT);
    $decorative = optional_param_array('decorative', [], PARAM_BOOL);
    $correct = optional_param_array('correct', [], PARAM_INT);
    $primaryfromcorrect = optional_param_array('primaryfromcorrect', [], PARAM_BOOL);
    $cardmode = optional_param_array('cardmode', [], PARAM_ALPHA);
    $matchaction = optional_param_array('matchaction', [], PARAM_ALPHA);
    $choices = [];
    foreach (array_keys($plan['cards']) as $index) {
        $choice = [];
        foreach (
            [
            'include' => $include,
            'word' => $word,
            'alttext' => $alttext,
            'decorative' => $decorative,
            'correct' => $correct,
            'primaryfromcorrect' => $primaryfromcorrect,
            'mode' => $cardmode,
            'matchaction' => $matchaction,
            ] as $name => $values
        ) {
            if (array_key_exists($index, $values)) {
                $choice[$name] = $values[$index];
            }
        }
        $choices[$index] = $choice;
    }
    $plan = importer::apply_choices($plan, $choices);
    $plan = importer::check($plan, $context, $kupuhou, $replace, $files);
    $review = new import_review((int) $cm->id, $stageid, $mode, $plan, $rejected, $kupuhou);

    if (optional_param('confirm', '', PARAM_RAW) === '') {
        // Check again.
        $showreview($review);
    }
    if (importer::has_blocking($plan)) {
        $showreview($review, get_string('importblockednotice', 'mod_kupuhou'));
    }
    $result = importer::apply($context, $kupuhou, $stageid, $plan, $replace);
    unset($SESSION->mod_kupuhou_importrejected[$stageid]);
    redirect(
        $manageurl,
        get_string('importdone', 'mod_kupuhou', (object) $result),
        null,
        \core\output\notification::NOTIFY_SUCCESS
    );
}

// Step 1: upload.
$maxbytes = get_user_max_upload_file_size($context, $CFG->maxbytes, $course->maxbytes);
$exampleurl = new moodle_url('/mod/kupuhou/export.php', ['id' => $cm->id, 'example' => 1, 'sesskey' => sesskey()]);
$mform = new import_form($url, [
    'cmid' => $cm->id,
    'maxbytes' => $maxbytes,
    'cardcount' => count(importer::existing_cards($context, $kupuhou)),
    'exampleurl' => $exampleurl,
]);
if ($mform->is_cancelled()) {
    redirect($manageurl);
}
$stageerrors = [];
if ($data = $mform->get_data()) {
    $staged = importer::stage((int) $data->importfiles, (int) $maxbytes);
    if ($staged['errors']) {
        // A problem with the whole upload: nothing of it is kept.
        importer::discard_stage($staged['draftitemid']);
        $stageerrors = $staged;
    } else {
        $stageid = (int) $staged['draftitemid'];
        $mode = (string) $data->importmode === import_form::MODE_REPLACE ? import_form::MODE_REPLACE : import_form::MODE_APPEND;
        if (!isset($SESSION->mod_kupuhou_importrejected) || !is_array($SESSION->mod_kupuhou_importrejected)) {
            $SESSION->mod_kupuhou_importrejected = [];
        }
        $SESSION->mod_kupuhou_importrejected[$stageid] = $staged['rejected'];
        $plan = importer::build_plan($stageid);
        $plan = importer::check(
            $plan,
            $context,
            $kupuhou,
            $mode === import_form::MODE_REPLACE,
            importer::get_staged_files($stageid)
        );
        $showreview(new import_review((int) $cm->id, $stageid, $mode, $plan, $staged['rejected'], $kupuhou));
    }
}

echo $OUTPUT->header();
echo $OUTPUT->heading(get_string('importcards', 'mod_kupuhou'));
if ($stageerrors) {
    $limits = importer::limits();
    foreach ($stageerrors['errors'] as $key) {
        echo $OUTPUT->notification(get_string($key, 'mod_kupuhou', $limits), \core\output\notification::NOTIFY_ERROR);
    }
    if ($stageerrors['rejected']) {
        $items = array_map(
            fn($r) => s($r['name']) . ': ' . s(get_string($r['reason'], 'mod_kupuhou')),
            $stageerrors['rejected']
        );
        echo html_writer::tag('h3', s(get_string('importrejected', 'mod_kupuhou')), ['class' => 'h5']);
        echo html_writer::alist($items);
    }
}
$mform->display();
echo $OUTPUT->footer();
