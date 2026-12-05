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
 * Vocabulary summary grid, unlocked by finishing the first full practice session.
 *
 * Visiting it creates no session and no answer; playback on it is recorded as summary playback.
 *
 * @package    mod_kupuhou
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require(__DIR__ . '/../../config.php');
require_once(__DIR__ . '/lib.php');
require_once($CFG->dirroot . '/course/lib.php');

use mod_kupuhou\local\appearance;
use mod_kupuhou\local\content;
use mod_kupuhou\local\engine;
use mod_kupuhou\local\progress;
use mod_kupuhou\output\learner_view;

$id = required_param('id', PARAM_INT);
$sessionid = optional_param('session', 0, PARAM_INT);
[$course, $cm] = get_course_and_cm_from_cmid($id, 'kupuhou');
$kupuhou = $DB->get_record('kupuhou', ['id' => $cm->instance], '*', MUST_EXIST);
require_login($course, false, $cm);
$context = context_module::instance($cm->id);
require_capability('mod/kupuhou:view', $context);

$viewurl = new moodle_url('/mod/kupuhou/view.php', ['id' => $cm->id]);
$learner = engine::is_learner($context);
if ($learner && !progress::summary_unlocked($kupuhou, (int) $USER->id)) {
    redirect($viewurl, get_string('summarylocked', 'mod_kupuhou'));
}
if (!$learner && !engine::can_preview($context)) {
    redirect($viewurl);
}
$version = content::get_current_version($kupuhou);
if (!$version) {
    redirect($viewurl);
}

$message = '';
if ($sessionid && $learner) {
    $session = $DB->get_record('kupuhou_session', ['id' => $sessionid, 'userid' => $USER->id,
        'kupuhouid' => $kupuhou->id]);
    if ($session && (int) $session->status === engine::STATUS_FINISHED) {
        $presentations = engine::get_presentations((int) $session->id);
        $a = (object) [
            'count' => count($presentations),
            'matched' => count(array_filter($presentations, fn($p) => (bool) $p->matched)),
            'firsttime' => count(array_filter($presentations, fn($p) => (int) $p->firstcorrect === 1)),
        ];
        $message = get_string(
            (int) $session->sessiontype === engine::TYPE_REVISION ? 'revisionfinished' : 'sessionfinished',
            'mod_kupuhou',
            $a
        );
    }
}

$tiles = [];
foreach (content::get_cards((int) $version->id) as $card) {
    $image = content::get_file_url($context, content::AREA_IMAGE, (int) $card->id);
    $audio = content::get_file_url($context, content::AREA_PRIMARY, (int) $card->id);
    if (!$image || !$audio) {
        continue;
    }
    $description = !empty($card->decorative) ? '' : trim((string) $card->alttext);
    $word = !empty($kupuhou->showwordsummary) ? (string) $card->word : '';
    $name = $word !== '' ? $word : ($description !== '' ? $description : get_string(
        'cardnumber',
        'mod_kupuhou',
        count($tiles) + 1
    ));
    $tiles[] = [
        'cardid' => (int) $card->id,
        'imageurl' => $image->out(false),
        'alttext' => $description,
        'audiourl' => $audio->out(false),
        'word' => $word,
        'playlabel' => get_string('playsummary', 'mod_kupuhou', $name),
    ];
}

$PAGE->set_url('/mod/kupuhou/summary.php', ['id' => $cm->id]);
$PAGE->set_title(format_string($kupuhou->name));
$PAGE->set_heading(format_string($course->fullname));
$PAGE->activityheader->disable();

$difficult = $learner && !empty($kupuhou->enablerevision) ? progress::difficult_words($kupuhou, (int) $USER->id) : null;
$data = [
    'uniqid' => html_writer::random_id('kupuhou-summary'),
    'cmid' => $cm->id,
    'heading' => get_string('summaryheading', 'mod_kupuhou', format_string($kupuhou->name)),
    'message' => $message,
    'tiles' => $tiles,
    'progress' => ($learner && !empty($kupuhou->showprogress))
        ? learner_view::progress_context(progress::learner_summary($kupuhou, (int) $USER->id)) : null,
    'learner' => $learner,
    'sesskey' => sesskey(),
    'practiceurl' => (new moodle_url('/mod/kupuhou/practice.php'))->out(false),
    'revisionenabled' => !empty($kupuhou->enablerevision),
    'difficultcount' => $difficult ? count($difficult['stableids']) : 0,
    'revisionnone' => $difficult && $difficult['baseline'] && !$difficult['stableids'],
    'courseurl' => course_get_url($course)->out(false),
    'contentlang' => (string) $kupuhou->contentlang,
];
$data += appearance::template_context((int) $course->id);

echo $OUTPUT->header();
echo $OUTPUT->render_from_template('mod_kupuhou/summary', $data);
echo $OUTPUT->footer();
