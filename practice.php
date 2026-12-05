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
 * The practice player: starts a session (POST) and shows it.
 *
 * @package    mod_kupuhou
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require(__DIR__ . '/../../config.php');
require_once(__DIR__ . '/lib.php');

use mod_kupuhou\local\appearance;
use mod_kupuhou\local\content;
use mod_kupuhou\local\engine;

$id = required_param('id', PARAM_INT);
$sessionid = optional_param('session', 0, PARAM_INT);
$action = optional_param('action', '', PARAM_ALPHA);
[$course, $cm] = get_course_and_cm_from_cmid($id, 'kupuhou');
$kupuhou = $DB->get_record('kupuhou', ['id' => $cm->instance], '*', MUST_EXIST);
require_login($course, false, $cm);
$context = context_module::instance($cm->id);
require_capability('mod/kupuhou:view', $context);

$viewurl = new moodle_url('/mod/kupuhou/view.php', ['id' => $cm->id]);
$learner = engine::is_learner($context);

if ($action === 'start') {
    require_sesskey();
    $type = required_param('type', PARAM_INT);
    $draft = optional_param('draft', 0, PARAM_BOOL);
    $versionid = null;
    if ($type === engine::TYPE_PREVIEW) {
        if (!engine::can_preview($context)) {
            throw new required_capability_exception($context, 'mod/kupuhou:managecards', 'nopermissions', '');
        }
        if ($draft) {
            require_capability('mod/kupuhou:managecards', $context);
            $draftversion = content::get_draft_version($context, $kupuhou);
            $problems = content::version_problems($context, $kupuhou, (int) $draftversion->id);
            if ($problems['cards'] || $problems['global']) {
                redirect(
                    new moodle_url('/mod/kupuhou/manage.php', ['id' => $cm->id]),
                    get_string('previewblocked', 'mod_kupuhou'),
                    null,
                    \core\output\notification::NOTIFY_WARNING
                );
            }
            $versionid = (int) $draftversion->id;
        }
    } else if (!$learner) {
        throw new required_capability_exception($context, 'mod/kupuhou:practise', 'nopermissions', '');
    } else if (!in_array($type, [engine::TYPE_FULL, engine::TYPE_REVISION], true)) {
        throw new moodle_exception('invalidparameter', 'debug');
    }
    $textsupport = optional_param('textsupport', 0, PARAM_BOOL);
    try {
        $session = engine::start_session($kupuhou, $context, (int) $USER->id, $type, (bool) $textsupport, $versionid);
    } catch (moodle_exception $e) {
        redirect($viewurl, $e->getMessage(), null, \core\output\notification::NOTIFY_WARNING);
    }
    redirect(new moodle_url('/mod/kupuhou/practice.php', ['id' => $cm->id, 'session' => $session->id]));
}

if (!$sessionid) {
    redirect($viewurl);
}
$session = engine::get_session($sessionid);
engine::require_own_session($session, $kupuhou, (int) $USER->id, false);
if ((int) $session->sessiontype === engine::TYPE_PREVIEW) {
    if (!engine::can_preview($context)) {
        redirect($viewurl);
    }
} else if (!$learner) {
    redirect($viewurl);
}
if (engine::close_if_resume_not_allowed($session, $kupuhou, (int) ($USER->currentlogin ?? 0))) {
    redirect($viewurl, get_string('resumenotallowed', 'mod_kupuhou'));
}
if ((int) $session->status !== engine::STATUS_ACTIVE) {
    if ((int) $session->status === engine::STATUS_FINISHED && (int) $session->sessiontype !== engine::TYPE_PREVIEW) {
        redirect(new moodle_url('/mod/kupuhou/summary.php', ['id' => $cm->id]));
    }
    redirect($viewurl, get_string('sessionclosed', 'mod_kupuhou'));
}
// Make sure the current card counts as displayed.
engine::go_to($session, (int) $session->position);

$PAGE->set_url('/mod/kupuhou/practice.php', ['id' => $cm->id, 'session' => $session->id]);
$PAGE->set_title(format_string($kupuhou->name));
$PAGE->set_heading(format_string($course->fullname));
$PAGE->activityheader->disable();
$PAGE->add_body_class('kupuhou-practice');

$strings = [];
foreach (
    ['correct' => 'feedbackcorrect', 'incorrect' => 'feedbackincorrect', 'notsaved' => 'feedbacknotsaved',
        'playfailed' => 'feedbackplayfailed', 'next' => 'next', 'finish' => 'finish', 'mustmatch' => 'mustmatchhint',
        'counter' => 'counter', 'progress' => 'progresstext', 'gotocard' => 'gotocard',
        'playoption' => 'playoption'] as $key => $identifier
) {
    $strings[$key] = get_string($identifier, 'mod_kupuhou');
}
// Raw placeholders for the JS to fill.
$strings['counter'] = get_string('counter', 'mod_kupuhou', (object) ['number' => '{$a->number}', 'count' => '{$a->count}']);
$strings['progress'] = get_string(
    'progresstext',
    'mod_kupuhou',
    (object) ['matched' => '{$a->matched}', 'visited' => '{$a->visited}', 'count' => '{$a->count}']
);
$strings['gotocard'] = get_string('gotocard', 'mod_kupuhou', '{$a}');
$strings['playoption'] = get_string('playoption', 'mod_kupuhou', '{$a}');

$mascot = content::mascot_url($context, $kupuhou);
$data = [
    'uniqid' => html_writer::random_id('kupuhou-player'),
    'cmid' => $cm->id,
    'sessionid' => $session->id,
    'strings' => json_encode($strings, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT),
    'name' => format_string($kupuhou->name),
    'preview' => (int) $session->sessiontype === engine::TYPE_PREVIEW,
    'revision' => (int) $session->sessiontype === engine::TYPE_REVISION,
    'mascoturl' => $mascot ? $mascot->out(false) : '',
    'contentlang' => (string) $kupuhou->contentlang,
    'exiturl' => $viewurl->out(false),
];
$data += appearance::template_context((int) $course->id);
$data['iconsjson'] = json_encode($data['iconset'], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);

echo $OUTPUT->header();
echo $OUTPUT->render_from_template('mod_kupuhou/player', $data);
echo $OUTPUT->footer();
