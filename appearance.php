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
 * A course's appearance for its Kupu Hou activities: colours, background and icons over the site's, with a preview.
 *
 * @package    mod_kupuhou
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require(__DIR__ . '/../../config.php');

use mod_kupuhou\form\appearance_form;
use mod_kupuhou\local\appearance;

$courseid = required_param('id', PARAM_INT);
$action = optional_param('action', '', PARAM_ALPHA);
$course = get_course($courseid);
if ((int) $course->id === (int) SITEID) {
    throw new moodle_exception('invalidcourseid');
}
require_login($course);
$context = context_course::instance($course->id);
require_capability('mod/kupuhou:manageappearance', $context);

$url = new moodle_url('/mod/kupuhou/appearance.php', ['id' => $course->id]);
$PAGE->set_url($url);
$PAGE->set_context($context);
$PAGE->set_pagelayout('admin');
$PAGE->set_title(get_string('courseappearance', 'mod_kupuhou'));
$PAGE->set_heading(format_string($course->fullname, true, ['context' => $context]));

if ($action === 'reset') {
    if (optional_param('confirm', 0, PARAM_BOOL) && confirm_sesskey()) {
        appearance::reset_course((int) $course->id);
        redirect(
            $url,
            get_string('courseappearance_resetdone', 'mod_kupuhou'),
            null,
            \core\output\notification::NOTIFY_SUCCESS
        );
    }
    echo $OUTPUT->header();
    echo $OUTPUT->confirm(
        get_string('courseappearance_resetconfirm', 'mod_kupuhou'),
        new moodle_url($url, ['action' => 'reset', 'confirm' => 1, 'sesskey' => sesskey()]),
        $url
    );
    echo $OUTPUT->footer();
    die();
}

// The values an empty field falls back to: the site's, else the built-in look.
$inherited = array_map(fn($colour) => $colour['value'], appearance::effective(0)['colours']);
$form = new appearance_form($url, ['inherited' => $inherited, 'courseid' => $course->id]);

if ($form->is_cancelled()) {
    redirect(new moodle_url('/course/view.php', ['id' => $course->id]));
}
if ($data = $form->get_data()) {
    $colours = [];
    foreach (array_keys(appearance::COLOURS) as $key) {
        $value = trim((string) ($data->{'colour_' . $key} ?? ''));
        $colours[$key] = ($value === '' || $value[0] === '#') ? $value : '#' . $value;
    }
    appearance::save_course_colours((int) $course->id, $colours);
    foreach (appearance::IMAGES as $key) {
        file_save_draft_area_files(
            $data->{'image_' . $key},
            $context->id,
            'mod_kupuhou',
            appearance::filearea($key),
            0,
            appearance_form::filemanager_options()
        );
    }
    redirect($url, get_string('changessaved'), null, \core\output\notification::NOTIFY_SUCCESS);
}

$defaults = ['id' => $course->id];
foreach (appearance::course_colours((int) $course->id) as $key => $colour) {
    $defaults['colour_' . $key] = $colour;
}
foreach (appearance::IMAGES as $key) {
    $draftid = file_get_submitted_draft_itemid('image_' . $key);
    file_prepare_draft_area(
        $draftid,
        $context->id,
        'mod_kupuhou',
        appearance::filearea($key),
        0,
        appearance_form::filemanager_options()
    );
    $defaults['image_' . $key] = $draftid;
}
$form->set_data($defaults);

$effective = appearance::effective((int) $course->id);
$values = array_map(fn($colour) => $colour['value'], $effective['colours']);
$warnings = [];
foreach (appearance::contrast_warnings($values) as $warning) {
    $warnings[] = get_string('contrast_' . $warning['pair'], 'mod_kupuhou', $warning['ratio']);
}
$sources = [];
foreach ($effective['colours'] + $effective['images'] as $key => $value) {
    $sources[] = [
        'name' => get_string(isset(appearance::COLOURS[$key]) ? 'colour_' . $key : 'image_' . $key, 'mod_kupuhou'),
        'value' => isset(appearance::COLOURS[$key]) ? $value['value'] : '',
        'swatch' => isset(appearance::COLOURS[$key]) && $value['value'] !== '',
        'source' => get_string(
            in_array($key, appearance::FOLLOW_PRIMARY, true) && $value['source'] === appearance::SOURCE_BUILTIN
                ? 'appearancesource_followsprimary' : 'appearancesource_' . $value['source'],
            'mod_kupuhou'
        ),
    ];
}

echo $OUTPUT->header();
echo $OUTPUT->heading(get_string('courseappearance', 'mod_kupuhou'));
echo html_writer::tag('p', get_string('courseappearance_intro', 'mod_kupuhou'));
$preview = appearance::template_context((int) $course->id) + [
    'choices' => [
        ['letter' => 'A', 'selected' => false],
        ['letter' => 'E', 'selected' => true],
        ['letter' => 'I', 'selected' => false],
    ],
    'warnings' => $warnings,
    'haswarnings' => (bool) $warnings,
    'sources' => $sources,
];
echo $OUTPUT->render_from_template('mod_kupuhou/appearance_preview', $preview);
$form->display();
echo html_writer::div(
    $OUTPUT->single_button(
        new moodle_url($url, ['action' => 'reset']),
        get_string('courseappearance_reset', 'mod_kupuhou'),
        'get'
    ),
    'mt-3'
);
echo $OUTPUT->footer();
