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
 * Manage the cards of the draft version: list, problems, reorder, duplicate, delete, preview, publish, discard.
 *
 * Learners keep seeing the published version until the draft is published.
 *
 * @package    mod_kupuhou
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require(__DIR__ . '/../../config.php');
require_once(__DIR__ . '/lib.php');

use core\output\notification;
use mod_kupuhou\local\content;

$id = required_param('id', PARAM_INT);
$action = optional_param('action', '', PARAM_ALPHA);
$cardid = optional_param('cardid', 0, PARAM_INT);
$confirm = optional_param('confirm', 0, PARAM_BOOL);
[$course, $cm] = get_course_and_cm_from_cmid($id, 'kupuhou');
$kupuhou = $DB->get_record('kupuhou', ['id' => $cm->instance], '*', MUST_EXIST);
require_login($course, false, $cm);
$context = context_module::instance($cm->id);
require_capability('mod/kupuhou:managecards', $context);

$baseurl = new moodle_url('/mod/kupuhou/manage.php', ['id' => $cm->id]);
$PAGE->set_url($baseurl);
$PAGE->set_title(format_string($kupuhou->name));
$PAGE->set_heading(format_string($course->fullname));

/**
 * A card of this activity's draft, or an exception.
 *
 * @param int $cardid card id
 * @param stdClass $draft draft version
 * @return stdClass
 */
function kupuhou_manage_draft_card(int $cardid, stdClass $draft): stdClass {
    $card = content::get_card($cardid);
    if ((int) $card->versionid !== (int) $draft->id) {
        throw new moodle_exception('invalidrecord', 'error');
    }
    return $card;
}

$draft = content::get_draft_version($context, $kupuhou);

if ($action !== '') {
    require_sesskey();
}

switch ($action) {
    case 'moveup':
    case 'movedown':
        kupuhou_manage_draft_card($cardid, $draft);
        content::move_card($cardid, $action === 'moveup' ? -1 : 1);
        redirect($baseurl);
        break;
    case 'duplicate':
        kupuhou_manage_draft_card($cardid, $draft);
        content::duplicate_card($context, $cardid);
        redirect($baseurl, get_string('cardduplicated', 'mod_kupuhou'), null, notification::NOTIFY_SUCCESS);
        break;
    case 'delete':
    case 'bulkdelete':
        $ids = $action === 'delete' ? [$cardid] : optional_param_array('cardids', [], PARAM_INT);
        $ids = array_values(array_filter(array_map('intval', $ids)));
        if (!$ids) {
            redirect($baseurl, get_string('nocardsselected', 'mod_kupuhou'), null, notification::NOTIFY_WARNING);
        }
        foreach ($ids as $deleteid) {
            kupuhou_manage_draft_card($deleteid, $draft);
        }
        if ($confirm) {
            content::delete_cards($context, $ids);
            redirect($baseurl, get_string('cardsdeleted', 'mod_kupuhou', count($ids)), null, notification::NOTIFY_SUCCESS);
        }
        $params = ['id' => $cm->id, 'action' => 'bulkdelete', 'confirm' => 1, 'sesskey' => sesskey()];
        foreach ($ids as $index => $deleteid) {
            $params["cardids[$index]"] = $deleteid;
        }
        echo $OUTPUT->header();
        echo $OUTPUT->confirm(
            get_string('confirmdeletecards', 'mod_kupuhou', count($ids)),
            new moodle_url('/mod/kupuhou/manage.php', $params),
            $baseurl
        );
        echo $OUTPUT->footer();
        exit;
    case 'discard':
        if ($confirm) {
            content::discard_draft($context, $kupuhou);
            redirect($baseurl, get_string('draftdiscarded', 'mod_kupuhou'), null, notification::NOTIFY_SUCCESS);
        }
        echo $OUTPUT->header();
        echo $OUTPUT->confirm(
            get_string('confirmdiscard', 'mod_kupuhou'),
            new moodle_url($baseurl, ['action' => 'discard', 'confirm' => 1, 'sesskey' => sesskey()]),
            $baseurl
        );
        echo $OUTPUT->footer();
        exit;
    case 'publish':
        $problems = content::version_problems($context, $kupuhou, (int) $draft->id);
        if ($problems['cards'] || $problems['global']) {
            redirect($baseurl, get_string('publishblocked', 'mod_kupuhou'), null, notification::NOTIFY_ERROR);
        }
        if ($confirm) {
            $policy = optional_param('policy', content::POLICY_KEEP, PARAM_INT) === content::POLICY_REEVALUATE
                ? content::POLICY_REEVALUATE : content::POLICY_KEEP;
            $version = content::publish($context, $kupuhou, $policy);
            redirect(
                $baseurl,
                get_string('published', 'mod_kupuhou', $version->versionnum),
                null,
                notification::NOTIFY_SUCCESS
            );
        }
        $changes = content::compare_with_current($context, $kupuhou, (int) $draft->id);
        $current = content::get_current_version($kupuhou);
        $names = fn(array $cards) => implode(', ', array_map(fn($c) => s(trim((string) $c->word) !== '' ? $c->word
            : (trim((string) $c->alttext) !== '' ? $c->alttext : '#' . $c->stableid)), $cards));
        $data = [
            'actionurl' => $baseurl->out(false),
            'cancelurl' => $baseurl->out(false),
            'cmid' => $cm->id,
            'sesskey' => sesskey(),
            'first' => !$current,
            'material' => $changes['material'],
            'learners' => $current && $DB->record_exists('kupuhou_progress', ['kupuhouid' => $kupuhou->id]),
            'added' => count($changes['added']),
            'addednames' => $names($changes['added']),
            'removed' => count($changes['removed']),
            'removednames' => $names($changes['removed']),
            'changed' => count($changes['changed']),
            'changednames' => $names($changes['changed']),
            'keep' => content::POLICY_KEEP,
            'reevaluate' => content::POLICY_REEVALUATE,
        ];
        echo $OUTPUT->header();
        echo $OUTPUT->heading(get_string('publishdraft', 'mod_kupuhou'));
        echo $OUTPUT->render_from_template('mod_kupuhou/publish_confirm', $data);
        echo $OUTPUT->footer();
        exit;
    case '':
        break;
    default:
        throw new moodle_exception('invalidparameter', 'debug');
}

// The list.
$cards = content::get_cards((int) $draft->id);
$options = content::get_options_for_version((int) $draft->id);
$problems = content::version_problems($context, $kupuhou, (int) $draft->id);
$current = content::get_current_version($kupuhou);
$rows = [];
$number = 0;
$count = count($cards);
foreach ($cards as $card) {
    $number++;
    $image = content::get_file_url($context, content::AREA_IMAGE, (int) $card->id);
    $cardproblems = array_map(
        fn($p) => ['text' => get_string($p['key'], 'mod_kupuhou', $p['a'])],
        $problems['cards'][(int) $card->id] ?? []
    );
    $actionurl = fn(string $action) => (new moodle_url($baseurl, ['action' => $action, 'cardid' => $card->id,
        'sesskey' => sesskey()]))->out(false);
    $auto = content::is_auto($card, $kupuhou);
    $rows[] = [
        'cardid' => $card->id,
        'number' => $number,
        'thumb' => $image ? $image->out(false) : '',
        'word' => trim((string) $card->word),
        'alttext' => trim((string) $card->alttext),
        'mode' => get_string($auto ? 'distractormode_auto' : 'distractormode_manual', 'mod_kupuhou'),
        'optioncount' => $auto ? '' : count($options[(int) $card->id] ?? []),
        'hasproblems' => (bool) $cardproblems,
        'problems' => $cardproblems,
        'editurl' => (new moodle_url('/mod/kupuhou/card.php', ['id' => $cm->id, 'cardid' => $card->id]))->out(false),
        'duplicateurl' => $actionurl('duplicate'),
        'deleteurl' => $actionurl('delete'),
        'moveupurl' => $number > 1 ? $actionurl('moveup') : '',
        'movedownurl' => $number < $count ? $actionurl('movedown') : '',
        'label' => get_string('cardlabel', 'mod_kupuhou', (object) ['number' => $number,
            'name' => trim((string) $card->word) !== '' ? $card->word : (trim((string) $card->alttext) ?: '')]),
    ];
}

$data = [
    'cmid' => $cm->id,
    'sesskey' => sesskey(),
    'manageurl' => $baseurl->out(false),
    'practiceurl' => (new moodle_url('/mod/kupuhou/practice.php'))->out(false),
    'addurl' => (new moodle_url('/mod/kupuhou/card.php', ['id' => $cm->id]))->out(false),
    'importurl' => has_capability('mod/kupuhou:importcards', $context)
        ? (new moodle_url('/mod/kupuhou/import.php', ['id' => $cm->id]))->out(false) : '',
    'exporturl' => has_capability('mod/kupuhou:exportcards', $context)
        ? (new moodle_url('/mod/kupuhou/export.php', ['id' => $cm->id]))->out(false) : '',
    'cards' => $rows,
    'hascards' => (bool) $rows,
    'cardcount' => $count,
    'globalproblems' => array_map(
        fn($p) => ['text' => get_string($p['key'], 'mod_kupuhou', $p['a'])],
        $problems['global']
    ),
    'hasproblems' => $problems['cards'] || $problems['global'],
    'problemcount' => count($problems['cards']),
    'publishedversion' => $current ? (int) $current->versionnum : 0,
    'publishedcount' => $current ? (int) $current->cardcount : 0,
    'haschanges' => content::draft_has_changes($context, $kupuhou),
    'discardurl' => (new moodle_url($baseurl, ['action' => 'discard', 'sesskey' => sesskey()]))->out(false),
    'publishurl' => (new moodle_url($baseurl, ['action' => 'publish', 'sesskey' => sesskey()]))->out(false),
];

echo $OUTPUT->header();
echo $OUTPUT->heading(get_string('managecards', 'mod_kupuhou'));
echo $OUTPUT->render_from_template('mod_kupuhou/manage', $data);
echo $OUTPUT->footer();
