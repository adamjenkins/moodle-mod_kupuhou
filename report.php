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
 * Staff reports: activity overview, card report with drill-down, learner roster with drill-down, and CSV exports
 * (normal, anonymised and raw answer events).
 *
 * @package    mod_kupuhou
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

use mod_kupuhou\form\report_filter_form;
use mod_kupuhou\local\content;
use mod_kupuhou\local\csv_writer;
use mod_kupuhou\local\report_data;
use mod_kupuhou\local\report_export;
use mod_kupuhou\local\report_filter;
use mod_kupuhou\local\report_sort;
use mod_kupuhou\output\report_page;

require(__DIR__ . '/../../config.php');
require_once($CFG->dirroot . '/mod/kupuhou/lib.php');

$id = required_param('id', PARAM_INT);
$view = optional_param('view', report_page::VIEW_OVERVIEW, PARAM_ALPHA);
$cardid = optional_param('cardid', 0, PARAM_INT);
$userid = optional_param('userid', 0, PARAM_INT);
$download = optional_param('download', '', PARAM_ALPHA);
$anonymised = optional_param('anon', 0, PARAM_BOOL);
$sort = optional_param('tsort', '', PARAM_ALPHA);
$desc = optional_param('tdir', 'asc', PARAM_ALPHA) === 'desc';
$page = optional_param('page', 0, PARAM_INT);

[$course, $cm] = get_course_and_cm_from_cmid($id, 'kupuhou');
require_login($course, false, $cm);
$context = context_module::instance($cm->id);
require_capability('mod/kupuhou:viewreports', $context);
$kupuhou = content::get_instance((int) $cm->instance);

$views = [report_page::VIEW_OVERVIEW, report_page::VIEW_CARDS, report_page::VIEW_CARD, report_page::VIEW_LEARNERS,
    report_page::VIEW_LEARNER, report_page::VIEW_EVENTS];
if (!in_array($view, $views, true)) {
    $view = report_page::VIEW_OVERVIEW;
}
if ($view === report_page::VIEW_CARD && !$cardid) {
    $view = report_page::VIEW_CARDS;
}
if ($view === report_page::VIEW_LEARNER && !$userid) {
    $view = report_page::VIEW_LEARNERS;
}
if (in_array($view, [report_page::VIEW_LEARNERS, report_page::VIEW_LEARNER, report_page::VIEW_EVENTS], true)) {
    require_capability('mod/kupuhou:viewlearnerreports', $context);
}
if ($view === report_page::VIEW_EVENTS && $download !== 'csv') {
    // Raw events exist only as a download.
    $view = report_page::VIEW_OVERVIEW;
}
if ($download !== '') {
    require_capability('mod/kupuhou:exportreports', $context);
}

$filter = report_filter::from_request($kupuhou, $cm, $context);
$extraparams = [];
if ($view === report_page::VIEW_CARD) {
    $card = $DB->get_record('kupuhou_card', ['id' => $cardid, 'kupuhouid' => $kupuhou->id], '*', MUST_EXIST);
    $versionids = $filter->get_versionids();
    if ($versionids !== null && !in_array((int) $card->versionid, $versionids, true)) {
        // Show the card in its own version.
        $params = ['id' => $cm->id, 'view' => $view, 'cardid' => $cardid] + $filter->get_params();
        $params['version'] = (int) $card->versionid === (int) $kupuhou->currentversionid
            ? report_filter::VERSION_CURRENT : (int) $card->versionid;
        redirect(new moodle_url('/mod/kupuhou/report.php', $params));
    }
    $extraparams['cardid'] = $cardid;
} else if ($view === report_page::VIEW_LEARNER) {
    $extraparams['userid'] = $userid;
}

$baseurl = new moodle_url('/mod/kupuhou/report.php', ['id' => $cm->id, 'view' => $view] + $extraparams);
$url = $filter->add_to_url($baseurl);
$data = new report_data($kupuhou, $course, $cm, $context, $filter);
if ($view === report_page::VIEW_LEARNER && !isset($data->get_learners()[$userid])) {
    // Checked before the view is logged, so the event never names a user outside the report.
    throw new moodle_exception('report_notlearner', 'mod_kupuhou');
}

\mod_kupuhou\event\report_viewed::create([
    'objectid' => $kupuhou->id,
    'context' => $context,
    'relateduserid' => $view === report_page::VIEW_LEARNER ? $userid : null,
    'other' => ['view' => $view, 'download' => $download !== '', 'anonymised' => (bool) $anonymised],
])->trigger();

if ($download === 'csv') {
    $export = new report_export($data, $kupuhou, (bool) $anonymised, $sort, $desc);
    switch ($view) {
        case report_page::VIEW_CARDS:
            $rows = $export->cards();
            break;
        case report_page::VIEW_CARD:
            $rows = $export->card($cardid);
            break;
        case report_page::VIEW_LEARNERS:
            $rows = $export->learners();
            break;
        case report_page::VIEW_LEARNER:
            $rows = $export->learner($userid);
            break;
        case report_page::VIEW_EVENTS:
            $rows = $export->events();
            break;
        default:
            $rows = $export->overview();
    }
    $filename = format_string($kupuhou->name, true, ['context' => $context, 'escape' => false]) . '-'
        . get_string('report_view' . $view, 'mod_kupuhou') . ($anonymised ? '-' . get_string(
            'report_anonymised',
            'mod_kupuhou'
        ) : '');
    csv_writer::send($filename, csv_writer::build($rows));
    die();
}

$PAGE->set_url($url);
$PAGE->set_pagelayout('incourse');
$PAGE->set_title(format_string($kupuhou->name) . ': ' . get_string('reports', 'mod_kupuhou'));
$PAGE->set_heading(format_string($course->fullname));
$PAGE->activityheader->disable();
$filterform = report_filter_form::handle($baseurl, $filter);

$renderer = $PAGE->get_renderer('core');
$canreset = has_capability('mod/kupuhou:resetprogress', $context);
$body = '';
$charts = [];
$sortparams = [];
switch ($view) {
    case report_page::VIEW_CARDS:
        $rows = $data->cards();
        $sortparams = report_sort::cards($sort, $desc)->get_params();
        $body = $renderer->render_from_template(
            'mod_kupuhou/report_table',
            report_page::cards_table($rows, $url, $sort, $desc, $page)
        );
        $body .= $renderer->paging_bar(
            count($rows),
            report_page::current_page(count($rows), $page),
            report_page::PERPAGE,
            new moodle_url($url, $sortparams)
        );
        break;
    case report_page::VIEW_CARD:
        $sortparams = report_sort::options($sort, $desc)->get_params();
        $carddetail = report_page::card($data->card_detail($cardid), $url, $sort, $desc);
        $charts = $carddetail['charts'];
        $body = 'card';
        break;
    case report_page::VIEW_LEARNERS:
        $rows = $data->learners();
        $sortparams = report_sort::learners($sort, $desc)->get_params();
        $body = $renderer->render_from_template(
            'mod_kupuhou/report_table',
            report_page::learners_table($rows, $url, $canreset, (int) $cm->id, $sort, $desc, $page)
        );
        $body .= $renderer->paging_bar(
            count($rows),
            report_page::current_page(count($rows), $page),
            report_page::PERPAGE,
            new moodle_url($url, $sortparams)
        );
        if ($canreset) {
            $body .= html_writer::div(html_writer::link(
                new moodle_url('/mod/kupuhou/reset.php', ['id' => $cm->id, 'all' => 1]),
                get_string('reset_all', 'mod_kupuhou'),
                ['class' => 'btn btn-outline-danger']
            ), 'mb-3');
        }
        break;
    case report_page::VIEW_LEARNER:
        $body = $renderer->render_from_template(
            'mod_kupuhou/report_learner',
            report_page::learner($data->learner_detail($userid), $canreset, (int) $cm->id)
        );
        break;
    default:
        $overview = report_page::overview($data->overview());
        $charts = $overview['charts'];
        $body = 'overview';
}
$chartshtml = '';
foreach ($charts as $chart) {
    $chartshtml .= html_writer::div($OUTPUT->render($chart), 'mb-4');
}
if ($body === 'card') {
    $body = $renderer->render_from_template('mod_kupuhou/report_card', $carddetail['context'] + ['chartshtml' => $chartshtml]);
} else if ($body === 'overview') {
    $body = $renderer->render_from_template(
        'mod_kupuhou/report_overview',
        $overview['context'] + ['chartshtml' => $chartshtml]
    );
}

echo $OUTPUT->header();
echo $OUTPUT->heading(format_string($kupuhou->name) . ': ' . get_string('reports', 'mod_kupuhou'), 2);
echo $renderer->render_from_template('mod_kupuhou/report_nav', report_page::nav(
    $url,
    $view,
    $context,
    $data,
    $extraparams + $sortparams
));
$filterform->display();
if ($filter->get_groupmode() === SEPARATEGROUPS && !$filter->sees_all_groups() && !$filter->get_groups()) {
    echo $OUTPUT->notification(get_string('report_notingroup', 'mod_kupuhou'), 'info');
}
echo $body;
echo $OUTPUT->footer();
