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
 * Authorised progress reset of one learner, or of every learner of the activity.
 *
 * Policy: a reset removes the learner's history (sessions, presented cards and choices, answers, playback starts,
 * progress and summary unlock) rather than starting a new reporting epoch; Moodle completion is then re-evaluated.
 * Each reset learner gets a progress_reset event. A learner's own "Start again" is never a reset.
 *
 * @package    mod_kupuhou
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

use mod_kupuhou\local\content;
use mod_kupuhou\local\learner_reset;
use mod_kupuhou\local\progress;

require(__DIR__ . '/../../config.php');
require_once($CFG->dirroot . '/mod/kupuhou/lib.php');

$id = required_param('id', PARAM_INT);
$userid = optional_param('userid', 0, PARAM_INT);
$all = optional_param('all', 0, PARAM_BOOL);
$confirm = optional_param('confirm', 0, PARAM_BOOL);

[$course, $cm] = get_course_and_cm_from_cmid($id, 'kupuhou');
require_login($course, false, $cm);
$context = context_module::instance($cm->id);
require_capability('mod/kupuhou:resetprogress', $context);
$kupuhou = content::get_instance((int) $cm->instance);

$url = new moodle_url('/mod/kupuhou/reset.php', ['id' => $cm->id] + ($all ? ['all' => 1] : ['userid' => $userid]));
$PAGE->set_url($url);
$PAGE->set_pagelayout('incourse');
$PAGE->set_title(format_string($kupuhou->name) . ': ' . get_string('reset_title', 'mod_kupuhou'));
$PAGE->set_heading(format_string($course->fullname));
$PAGE->activityheader->disable();

if ($all) {
    $returnurl = new moodle_url('/mod/kupuhou/report.php', ['id' => $cm->id, 'view' => 'learners']);
    $affected = learner_reset::resettable_users($kupuhou, $cm, $context);
    if ($confirm) {
        require_sesskey();
        if (!optional_param('understood', 0, PARAM_BOOL)) {
            redirect($url, get_string('reset_allnotticked', 'mod_kupuhou'), null, \core\output\notification::NOTIFY_ERROR);
        }
        $affected = learner_reset::reset_all($kupuhou, $context, $cm);
        redirect(
            $returnurl,
            get_string('reset_alldone', 'mod_kupuhou', count($affected)),
            null,
            \core\output\notification::NOTIFY_SUCCESS
        );
    }
    echo $OUTPUT->header();
    echo $OUTPUT->heading(get_string('reset_all', 'mod_kupuhou'), 2);
    echo $OUTPUT->notification(get_string('reset_allwarning', 'mod_kupuhou', ['name' => format_string($kupuhou->name),
        'count' => count($affected)]), 'warning', false);
    // A stronger confirmation than for one learner: the box must be ticked.
    $form = html_writer::start_tag('form', ['method' => 'post', 'action' => $url->out_omit_querystring()]);
    $form .= html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'id', 'value' => $cm->id]);
    $form .= html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'all', 'value' => 1]);
    $form .= html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'confirm', 'value' => 1]);
    $form .= html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'sesskey', 'value' => sesskey()]);
    $form .= html_writer::div(
        html_writer::empty_tag('input', ['type' => 'checkbox', 'name' => 'understood', 'value' => 1,
            'id' => 'mod-kupuhou-reset-understood', 'class' => 'form-check-input', 'required' => 'required'])
        . html_writer::label(
            get_string('reset_allunderstood', 'mod_kupuhou'),
            'mod-kupuhou-reset-understood',
            false,
            ['class' => 'form-check-label']
        ),
        'form-check mb-3'
    );
    $form .= html_writer::tag(
        'button',
        get_string('reset_allbutton', 'mod_kupuhou'),
        ['type' => 'submit', 'class' => 'btn btn-danger me-2']
    );
    $form .= html_writer::link($returnurl, get_string('cancel'), ['class' => 'btn btn-secondary']);
    $form .= html_writer::end_tag('form');
    echo $form;
    echo $OUTPUT->footer();
    exit;
}

// One learner: only one the viewer may see in the reports (groups respected). With no learner named, the
// learners report is where one is chosen.
if (!$userid) {
    redirect(new moodle_url('/mod/kupuhou/report.php', ['id' => $cm->id, 'view' => 'learners']));
}
$user = core_user::get_user($userid, '*', MUST_EXIST);
if (!learner_reset::can_reset_user($kupuhou, $cm, $context, (int) $user->id)) {
    throw new moodle_exception('report_notlearner', 'mod_kupuhou');
}
$returnurl = new moodle_url('/mod/kupuhou/report.php', ['id' => $cm->id, 'view' => 'learner', 'userid' => $user->id]);

if ($confirm) {
    require_sesskey();
    progress::reset_user($kupuhou, $context, (int) $user->id);
    redirect(
        new moodle_url('/mod/kupuhou/report.php', ['id' => $cm->id, 'view' => 'learners']),
        get_string('reset_done', 'mod_kupuhou', s(fullname($user))),
        null,
        \core\output\notification::NOTIFY_SUCCESS
    );
}

echo $OUTPUT->header();
echo $OUTPUT->heading(get_string('reset_learner', 'mod_kupuhou'), 2);
echo $OUTPUT->confirm(
    get_string('reset_confirm', 'mod_kupuhou', ['name' => s(fullname($user)), 'activity' => format_string($kupuhou->name)]),
    new single_button(new moodle_url($url, ['confirm' => 1, 'sesskey' => sesskey()]), get_string(
        'reset_button',
        'mod_kupuhou'
    ), 'post', single_button::BUTTON_DANGER),
    $returnurl
);
echo $OUTPUT->footer();
