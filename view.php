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
 * Kupu Hou activity page: start, resume, revision, summary and progress.
 *
 * @package    mod_kupuhou
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require(__DIR__ . '/../../config.php');
require_once(__DIR__ . '/lib.php');

use mod_kupuhou\output\learner_view;

$id = required_param('id', PARAM_INT);
[$course, $cm] = get_course_and_cm_from_cmid($id, 'kupuhou');
$kupuhou = $DB->get_record('kupuhou', ['id' => $cm->instance], '*', MUST_EXIST);
require_login($course, true, $cm);
$context = context_module::instance($cm->id);
require_capability('mod/kupuhou:view', $context);

$PAGE->set_url('/mod/kupuhou/view.php', ['id' => $cm->id]);
$PAGE->set_title(format_string($kupuhou->name));
$PAGE->set_heading(format_string($course->fullname));

kupuhou_view($kupuhou, $course, $cm, $context);

$renderable = new learner_view($kupuhou, $cm, $context, (int) $USER->id);

echo $OUTPUT->header();
echo $OUTPUT->render_from_template('mod_kupuhou/start', $renderable->export_for_template($OUTPUT));
echo $OUTPUT->footer();
