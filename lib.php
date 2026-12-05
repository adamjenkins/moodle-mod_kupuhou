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
 * Library of functions for mod_kupuhou.
 *
 * @package    mod_kupuhou
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

use mod_kupuhou\local\appearance;
use mod_kupuhou\local\content;
use mod_kupuhou\local\engine;
use mod_kupuhou\local\progress;

/**
 * Features this module supports.
 *
 * @param string $feature FEATURE_xx constant
 * @return mixed
 */
function kupuhou_supports($feature) {
    switch ($feature) {
        case FEATURE_MOD_INTRO:
        case FEATURE_SHOW_DESCRIPTION:
        case FEATURE_COMPLETION_TRACKS_VIEWS:
        case FEATURE_COMPLETION_HAS_RULES:
        case FEATURE_BACKUP_MOODLE2:
            return true;
        case FEATURE_GRADE_HAS_GRADE:
        case FEATURE_GRADE_OUTCOMES:
        case FEATURE_ADVANCED_GRADING:
        case FEATURE_RATE:
        case FEATURE_COMMENT:
            return false;
        case FEATURE_GROUPS:
        case FEATURE_GROUPINGS:
            return true;
        case FEATURE_MOD_PURPOSE:
            return MOD_PURPOSE_INTERACTIVECONTENT;
        default:
            return null;
    }
}

/**
 * The activity fields the form edits (all but the bookkeeping ones).
 *
 * @return string[]
 */
function kupuhou_setting_fields(): array {
    return ['contentlang', 'shufflecards', 'shuffleoptions', 'autoplay', 'numoptions', 'distractormode', 'correctsource',
        'requirecorrect', 'autoadvance', 'showwordcards', 'showwordsummary', 'allowresume', 'enablerevision',
        'showprogress', 'textsupport', 'fade', 'fadewidth', 'mascotmode', 'completionmode'];
}

/**
 * Normalise the settings of a form submission.
 *
 * @param stdClass $data form data
 * @return stdClass record fields
 */
function kupuhou_clean_settings(stdClass $data): stdClass {
    $record = new stdClass();
    foreach (kupuhou_setting_fields() as $field) {
        if (!property_exists($data, $field)) {
            continue;
        }
        if ($field === 'contentlang') {
            // Any language in the menu, installed as a language pack or not.
            $lang = (string) $data->contentlang;
            $record->contentlang = array_key_exists($lang, get_string_manager()->get_list_of_languages()) ? $lang : null;
        } else if ($field === 'numoptions') {
            $record->numoptions = max(content::MIN_OPTIONS, min(content::MAX_OPTIONS, (int) $data->numoptions));
        } else if ($field === 'fadewidth') {
            $record->fadewidth = content::clamp_fade($data->fadewidth);
        } else if ($field === 'mascotmode') {
            $record->mascotmode = max(0, min(2, (int) $data->mascotmode));
        } else if ($field === 'completionmode') {
            $record->completionmode = max(0, min(3, (int) $data->completionmode));
        } else {
            $record->$field = empty($data->$field) ? 0 : 1;
        }
    }
    // The custom completion rule applies only to automatic completion.
    if (isset($data->completion) && (int) $data->completion !== COMPLETION_TRACKING_AUTOMATIC) {
        $record->completionmode = 0;
    }
    return $record;
}

/**
 * Add a new instance.
 *
 * @param stdClass $data form data
 * @param mod_kupuhou_mod_form|null $mform the form
 * @return int new instance id
 */
function kupuhou_add_instance(stdClass $data, $mform = null): int {
    global $DB;
    $record = kupuhou_clean_settings($data);
    $record->course = $data->course;
    $record->name = $data->name;
    $record->intro = $data->intro ?? '';
    $record->introformat = $data->introformat ?? FORMAT_HTML;
    $record->currentversionid = 0;
    $record->timecreated = time();
    $record->timemodified = $record->timecreated;
    $record->id = $DB->insert_record('kupuhou', $record);
    kupuhou_save_mascot($data, (int) $record->id);
    return (int) $record->id;
}

/**
 * Update an instance.
 *
 * Changing the completion rule clears the remembered "rule met" of every learner, so the new rule is evaluated
 * from the next check on (core also resets completion data when staff unlock the completion settings).
 *
 * @param stdClass $data form data
 * @param mod_kupuhou_mod_form|null $mform the form
 * @return bool
 */
function kupuhou_update_instance(stdClass $data, $mform = null): bool {
    global $DB;
    $old = $DB->get_record('kupuhou', ['id' => $data->instance], '*', MUST_EXIST);
    $record = kupuhou_clean_settings($data);
    $record->id = $data->instance;
    $record->name = $data->name;
    $record->intro = $data->intro ?? '';
    $record->introformat = $data->introformat ?? FORMAT_HTML;
    $record->timemodified = time();
    $DB->update_record('kupuhou', $record);
    if (isset($record->completionmode) && (int) $record->completionmode !== (int) $old->completionmode) {
        $DB->set_field('kupuhou', 'completionmode', $record->completionmode, ['id' => $old->id]);
        $DB->set_field('kupuhou_learner', 'completionmet', 0, ['kupuhouid' => $old->id]);
    }
    kupuhou_save_mascot($data, (int) $old->id);
    return true;
}

/**
 * Save the activity's own mascot image from the form.
 *
 * @param stdClass $data form data
 * @param int $instanceid instance id
 * @return void
 */
function kupuhou_save_mascot(stdClass $data, int $instanceid): void {
    if (!isset($data->mascotfile) || empty($data->coursemodule)) {
        return;
    }
    $context = context_module::instance($data->coursemodule);
    file_save_draft_area_files(
        $data->mascotfile,
        $context->id,
        'mod_kupuhou',
        content::AREA_MASCOT,
        0,
        content::filemanager_options(content::AREA_MASCOT)
    );
}

/**
 * Delete an instance and everything in it.
 *
 * @param int $id instance id
 * @return bool
 */
function kupuhou_delete_instance($id): bool {
    global $DB;
    $kupuhou = $DB->get_record('kupuhou', ['id' => $id]);
    if (!$kupuhou) {
        return false;
    }
    progress::delete_all_user_data($kupuhou);
    $cm = get_coursemodule_from_instance('kupuhou', $id, 0, false, IGNORE_MISSING);
    if ($cm) {
        $context = context_module::instance($cm->id);
        get_file_storage()->delete_area_files($context->id, 'mod_kupuhou');
    }
    $cardids = $DB->get_fieldset_select('kupuhou_card', 'id', 'kupuhouid = ?', [$id]);
    if ($cardids) {
        foreach (array_chunk($cardids, 500) as $chunk) {
            [$insql, $params] = $DB->get_in_or_equal($chunk);
            $DB->delete_records_select('kupuhou_option', "cardid $insql", $params);
        }
    }
    $DB->delete_records('kupuhou_card', ['kupuhouid' => $id]);
    $DB->delete_records('kupuhou_version', ['kupuhouid' => $id]);
    $DB->delete_records('kupuhou', ['id' => $id]);
    return true;
}

/**
 * Course module info: custom completion rule for the course page.
 *
 * @param stdClass $coursemodule course module record
 * @return cached_cm_info|false
 */
function kupuhou_get_coursemodule_info($coursemodule) {
    global $DB;
    $kupuhou = $DB->get_record(
        'kupuhou',
        ['id' => $coursemodule->instance],
        'id, name, intro, introformat, completionmode'
    );
    if (!$kupuhou) {
        return false;
    }
    $info = new cached_cm_info();
    $info->name = $kupuhou->name;
    if ($coursemodule->showdescription) {
        $info->content = format_module_intro('kupuhou', $kupuhou, $coursemodule->id, false);
    }
    if ($coursemodule->completion == COMPLETION_TRACKING_AUTOMATIC && (int) $kupuhou->completionmode > 0) {
        $info->customdata['customcompletionrules']['completionmode'] = (int) $kupuhou->completionmode;
    }
    return $info;
}

/**
 * Serve the activity's files.
 *
 * Card media is served to anyone who may view the activity. A choice's recording ("choice" area, item = choice id)
 * is served only to the owner of the session it belongs to; it is looked up from the choice, so its URL does not
 * reveal which recording it is.
 *
 * @param stdClass $course course
 * @param stdClass $cm course module
 * @param context $context context
 * @param string $filearea file area
 * @param array $args remaining path
 * @param bool $forcedownload force download
 * @param array $options options
 * @return bool false when not found
 */
function kupuhou_pluginfile($course, $cm, $context, $filearea, $args, $forcedownload, array $options = []) {
    global $DB, $USER;
    if ($context->contextlevel == CONTEXT_SYSTEM && $filearea === 'defaultmascot') {
        // The site's default mascot image (admin setting), shown to anyone logged in.
        require_login();
        $filename = array_pop($args);
        $file = get_file_storage()->get_file($context->id, 'mod_kupuhou', 'defaultmascot', 0, '/', $filename);
        if (!$file || $file->is_directory()) {
            return false;
        }
        $isimage = content::type_allowed(content::AREA_MASCOT, content::sniff_media_type(content::read_head($file)));
        send_stored_file($file, DAYSECS, 0, $forcedownload || !$isimage, $options);
        return true;
    }
    if (appearance::image_key($filearea) !== null) {
        // Appearance images: the site's (system context) to anyone logged in, a course's to whoever may enter it.
        if ($context->contextlevel == CONTEXT_SYSTEM) {
            require_login();
        } else if ($context->contextlevel == CONTEXT_COURSE) {
            require_course_login($course, true);
        } else {
            return false;
        }
        $filename = array_pop($args);
        $file = get_file_storage()->get_file($context->id, 'mod_kupuhou', $filearea, 0, '/', $filename);
        if (!$file || $file->is_directory() || !appearance::is_image($file)) {
            return false;
        }
        send_stored_file($file, DAYSECS, 0, $forcedownload, $options);
        return true;
    }
    if ($context->contextlevel != CONTEXT_MODULE) {
        return false;
    }
    $areas = [content::AREA_IMAGE, content::AREA_PRIMARY, content::AREA_ALT, content::AREA_OPTION, content::AREA_MASCOT,
        'choice'];
    if (!in_array($filearea, $areas, true)) {
        return false;
    }
    require_course_login($course, true, $cm);
    require_capability('mod/kupuhou:view', $context);
    $target = kupuhou_pluginfile_target($cm, $context, $filearea, $args);
    if (!$target) {
        return false;
    }
    [$file, $lifetime, $download, $sendoptions] = $target;
    send_stored_file($file, $lifetime, 0, $forcedownload || $download, $sendoptions + $options);
    return true;
}

/**
 * The file kupuhou_pluginfile() serves for a request of the current user, after the course login and view checks.
 *
 * Card media is served to anyone who may view the activity, except option and alternative recordings and draft
 * cards, which only staff reach. A choice's recording ("choice" area, item = choice id) is served only to the owner
 * of the session it belongs to; it is looked up from the choice, so its URL does not reveal which recording it is.
 *
 * @param stdClass|cm_info $cm course module
 * @param context $context module context
 * @param string $filearea file area
 * @param array $args remaining path (item id, file name)
 * @return array|null [stored_file, cache lifetime, force download, send options], or null when refused or not found
 */
function kupuhou_pluginfile_target($cm, $context, string $filearea, array $args): ?array {
    global $DB, $USER;
    if (count($args) < 2) {
        return null;
    }
    $itemid = (int) array_shift($args);
    $filename = array_pop($args);
    $fs = get_file_storage();

    if ($filearea === 'choice') {
        $choice = $DB->get_record('kupuhou_choice', ['id' => $itemid]);
        if (!$choice) {
            return null;
        }
        $session = $DB->get_record('kupuhou_session', ['id' => $choice->sessionid]);
        if (!$session || (int) $session->userid !== (int) $USER->id || (int) $session->kupuhouid !== (int) $cm->instance) {
            return null;
        }
        $file = content::get_file($context, $choice->filearea, (int) $choice->fileitemid);
        if (!$file) {
            return null;
        }
        // Not cached by shared caches: the URL names a session, not a recording.
        $extension = pathinfo($file->get_filename(), PATHINFO_EXTENSION);
        return [$file, 0, !kupuhou_is_media($file, $choice->filearea), ['filename' => 'audio.' . $extension]];
    }

    if (
        in_array($filearea, [content::AREA_ALT, content::AREA_OPTION], true)
            && !has_any_capability(
                ['mod/kupuhou:managecards', 'mod/kupuhou:viewreports', 'mod/kupuhou:exportcards'],
                $context
            )
    ) {
        // Learners reach option recordings only through their own session's choices.
        return null;
    }
    if ($itemid > 0 && in_array($filearea, [content::AREA_IMAGE, content::AREA_PRIMARY], true)) {
        // A learner sees only cards of a published version: the current one or a retired one.
        if (!has_any_capability(['mod/kupuhou:managecards', 'mod/kupuhou:viewreports'], $context)) {
            $card = $DB->get_record('kupuhou_card', ['id' => $itemid, 'kupuhouid' => $cm->instance]);
            if (!$card) {
                return null;
            }
            $version = $DB->get_record('kupuhou_version', ['id' => $card->versionid]);
            if (!$version || (int) $version->status === content::STATUS_DRAFT) {
                return null;
            }
        }
    }
    $file = $fs->get_file($context->id, 'mod_kupuhou', $filearea, $itemid, '/', $filename);
    if (!$file || $file->is_directory()) {
        return null;
    }
    return [$file, DAYSECS, !kupuhou_is_media($file, $filearea), []];
}

/**
 * Whether a stored file may be served inline: its name and its content are both a media type of its area.
 *
 * Files saved through the card form and the importer are checked when saved; the mascot and restored files are not,
 * so the content is checked here too.
 *
 * @param stored_file $file the file
 * @param string $filearea its file area
 * @return bool
 */
function kupuhou_is_media(stored_file $file, string $filearea): bool {
    $ext = strtolower(pathinfo($file->get_filename(), PATHINFO_EXTENSION));
    $ext = ['jpeg' => 'jpg', 'oga' => 'ogg'][$ext] ?? $ext;
    $types = content::area_kind($filearea) === 'image' ? content::IMAGE_TYPES : content::AUDIO_TYPES;
    if (!in_array($ext, $types, true)) {
        return false;
    }
    return content::type_allowed($filearea, content::sniff_media_type(content::read_head($file)));
}

/**
 * File areas for the file browser.
 *
 * @param stdClass $course course
 * @param stdClass $cm course module
 * @param stdClass $context context
 * @return array
 */
function kupuhou_get_file_areas($course, $cm, $context): array {
    return [
        content::AREA_IMAGE => get_string('area_image', 'mod_kupuhou'),
        content::AREA_PRIMARY => get_string('area_primaryaudio', 'mod_kupuhou'),
        content::AREA_ALT => get_string('area_altaudio', 'mod_kupuhou'),
        content::AREA_OPTION => get_string('area_optionaudio', 'mod_kupuhou'),
        content::AREA_MASCOT => get_string('area_mascot', 'mod_kupuhou'),
    ];
}

/**
 * Add the activity's pages to the settings navigation.
 *
 * @param settings_navigation $settings settings navigation
 * @param navigation_node $node the activity's node
 * @return void
 */
function kupuhou_extend_settings_navigation(settings_navigation $settings, navigation_node $node): void {
    $cm = $settings->get_page()->cm;
    if (!$cm) {
        return;
    }
    $context = context_module::instance($cm->id);
    if (has_capability('mod/kupuhou:managecards', $context)) {
        $node->add(
            get_string('managecards', 'mod_kupuhou'),
            new moodle_url('/mod/kupuhou/manage.php', ['id' => $cm->id]),
            navigation_node::TYPE_SETTING,
            null,
            'kupuhoumanage'
        );
    }
    if (has_capability('mod/kupuhou:importcards', $context)) {
        $node->add(
            get_string('importcards', 'mod_kupuhou'),
            new moodle_url('/mod/kupuhou/import.php', ['id' => $cm->id]),
            navigation_node::TYPE_SETTING,
            null,
            'kupuhouimport'
        );
    }
    if (has_capability('mod/kupuhou:exportcards', $context)) {
        $node->add(
            get_string('exportcards', 'mod_kupuhou'),
            new moodle_url('/mod/kupuhou/export.php', ['id' => $cm->id]),
            navigation_node::TYPE_SETTING,
            null,
            'kupuhouexport'
        );
    }
    if (has_capability('mod/kupuhou:viewreports', $context)) {
        $node->add(
            get_string('reports', 'mod_kupuhou'),
            new moodle_url('/mod/kupuhou/report.php', ['id' => $cm->id]),
            navigation_node::TYPE_SETTING,
            null,
            'kupuhoureports'
        );
    }
    $coursecontext = context_course::instance($cm->course);
    if (has_capability('mod/kupuhou:manageappearance', $coursecontext)) {
        $node->add(
            get_string('courseappearance', 'mod_kupuhou'),
            new moodle_url('/mod/kupuhou/appearance.php', ['id' => $cm->course]),
            navigation_node::TYPE_SETTING,
            null,
            'kupuhouappearance'
        );
    }
}

/**
 * Add the course's Kupu Hou appearance page to the course navigation.
 *
 * @param navigation_node $navigation the course's node
 * @param stdClass $course course
 * @param context_course $context course context
 * @return void
 */
function kupuhou_extend_navigation_course(navigation_node $navigation, stdClass $course, context_course $context): void {
    if ($course->id == SITEID || !has_capability('mod/kupuhou:manageappearance', $context)) {
        return;
    }
    $navigation->add(
        get_string('courseappearance', 'mod_kupuhou'),
        new moodle_url('/mod/kupuhou/appearance.php', ['id' => $course->id]),
        navigation_node::TYPE_SETTING,
        null,
        'kupuhoucourseappearance',
        new pix_icon('monologo', '', 'mod_kupuhou')
    );
}

/**
 * Course reset form elements.
 *
 * @param MoodleQuickForm $mform form
 * @return void
 */
function kupuhou_reset_course_form_definition(&$mform): void {
    $mform->addElement('header', 'kupuhouheader', get_string('modulenameplural', 'mod_kupuhou'));
    $mform->addElement('advcheckbox', 'reset_kupuhou_all', get_string('resetallprogress', 'mod_kupuhou'));
}

/**
 * Course reset form defaults.
 *
 * @param stdClass $course course
 * @return array
 */
function kupuhou_reset_course_form_defaults($course): array {
    return ['reset_kupuhou_all' => 1];
}

/**
 * Course reset: delete learners' sessions, answers, playback and progress.
 *
 * @param stdClass $data reset form data
 * @return array status items
 */
function kupuhou_reset_userdata($data): array {
    global $DB;
    $status = [];
    if (!empty($data->reset_kupuhou_all)) {
        foreach ($DB->get_records('kupuhou', ['course' => $data->courseid]) as $kupuhou) {
            progress::delete_all_user_data($kupuhou);
        }
        $status[] = [
            'component' => get_string('modulenameplural', 'mod_kupuhou'),
            'item' => get_string('resetallprogress', 'mod_kupuhou'),
            'error' => false,
        ];
    }
    return $status;
}

/**
 * Mark the activity viewed (completion and event).
 *
 * @param stdClass $kupuhou activity record
 * @param stdClass $course course
 * @param cm_info|stdClass $cm course module
 * @param context_module $context context
 * @return void
 */
function kupuhou_view(stdClass $kupuhou, stdClass $course, $cm, context_module $context): void {
    global $CFG;
    require_once($CFG->libdir . '/completionlib.php');
    $event = \mod_kupuhou\event\course_module_viewed::create([
        'objectid' => $kupuhou->id,
        'context' => $context,
    ]);
    $event->add_record_snapshot('course', $course);
    $event->add_record_snapshot('kupuhou', $kupuhou);
    $event->trigger();
    $completion = new completion_info($course);
    $completion->set_module_viewed($cm);
}
