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
 * Download the activity's cards as a ZIP with slides.csv, images and recordings (the format the import page
 * reads), or an example manifest.
 *
 * Without a session key the page lists the downloads. With one it sends the file: the published version by
 * default, the draft with version=draft (needs mod/kupuhou:managecards), or the example manifest with
 * example=1 (also for users who may only import). No learner data is exported.
 *
 * @package    mod_kupuhou
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require(__DIR__ . '/../../config.php');
require_once($CFG->libdir . '/filelib.php');

use mod_kupuhou\local\content;
use mod_kupuhou\local\exporter;
use core\output\single_button;

$id = required_param('id', PARAM_INT);
$example = optional_param('example', 0, PARAM_BOOL);
$version = optional_param('version', 'published', PARAM_ALPHA);

[$course, $cm] = get_course_and_cm_from_cmid($id, 'kupuhou');
require_login($course, false, $cm);
$context = context_module::instance($cm->id);
if ($example) {
    if (!has_any_capability(['mod/kupuhou:exportcards', 'mod/kupuhou:importcards'], $context)) {
        require_capability('mod/kupuhou:exportcards', $context);
    }
} else {
    require_capability('mod/kupuhou:exportcards', $context);
}
$kupuhou = content::get_instance((int) $cm->instance);

$url = new moodle_url('/mod/kupuhou/export.php', ['id' => $cm->id]);
$PAGE->set_url($url);
$PAGE->set_context($context);

$candraft = has_capability('mod/kupuhou:managecards', $context);
$draft = $candraft ? content::get_draft_version($context, $kupuhou, false) : null;
$published = content::get_current_version($kupuhou);

if (optional_param('sesskey', '', PARAM_ALPHANUM) !== '') {
    // Building a file is work: only from this site's own links.
    require_sesskey();
    if ($example) {
        \core\session\manager::write_close();
        send_file(exporter::example_manifest(), 'slides.csv', 0, 0, true, true, 'text/csv');
    }
    if ($version === 'draft') {
        require_capability('mod/kupuhou:managecards', $context);
        if (!$draft) {
            redirect($url, get_string('exportnodraft', 'mod_kupuhou'), null, \core\output\notification::NOTIFY_WARNING);
        }
        \core\session\manager::write_close();
        $path = exporter::export_to_file($context, $kupuhou, (int) $draft->id);
        send_temp_file($path, exporter::get_filename($kupuhou, $context, true));
    }
    if (!$published) {
        redirect($url, get_string('exportnothing', 'mod_kupuhou'), null, \core\output\notification::NOTIFY_WARNING);
    }
    \core\session\manager::write_close();
    $path = exporter::export_to_file($context, $kupuhou, (int) $published->id);
    send_temp_file($path, exporter::get_filename($kupuhou, $context));
}

// The list of downloads.
$PAGE->set_title(format_string($kupuhou->name) . ': ' . get_string('exportcards', 'mod_kupuhou'));
$PAGE->set_heading(format_string($course->fullname));
$PAGE->set_pagelayout('incourse');
$PAGE->activityheader->disable();
navigation_node::override_active_url($url);

echo $OUTPUT->header();
echo $OUTPUT->heading(get_string('exportcards', 'mod_kupuhou'));
echo html_writer::tag('p', s(get_string('exportintro', 'mod_kupuhou')));
if (has_capability('mod/kupuhou:exportcards', $context)) {
    if ($published) {
        echo $OUTPUT->single_button(
            new moodle_url($url, ['sesskey' => sesskey()]),
            get_string('exportpublished', 'mod_kupuhou'),
            'get',
            ['type' => single_button::BUTTON_PRIMARY]
        );
    } else {
        echo $OUTPUT->notification(get_string('exportnothing', 'mod_kupuhou'), \core\output\notification::NOTIFY_INFO);
    }
    if ($draft) {
        echo $OUTPUT->single_button(
            new moodle_url($url, ['version' => 'draft', 'sesskey' => sesskey()]),
            get_string('exportdraft', 'mod_kupuhou'),
            'get'
        );
    }
}
echo $OUTPUT->single_button(
    new moodle_url($url, ['example' => 1, 'sesskey' => sesskey()]),
    get_string('exportexample', 'mod_kupuhou'),
    'get'
);
echo $OUTPUT->footer();
