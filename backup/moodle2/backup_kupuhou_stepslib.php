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
 * Backup structure step for mod_kupuhou.
 *
 * @package    mod_kupuhou
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

/**
 * Defines the kupuhou.xml structure: the instance, every content version with its cards and options, and (with
 * user data) the learners' sessions, presentations, choices, responses, playback, progress and learner rows.
 *
 * Staff preview sessions are never backed up: they are not learner data. Every element carries the ids of the rows
 * it refers to (versionid, cardid, presid ...), so restore maps each reference explicitly instead of trusting the
 * position of the element in the tree.
 *
 * The course's Kupu Hou appearance (colours and images) goes with every activity, because Moodle gives activity plugins
 * no place of their own in a course's backup.
 *
 * @package    mod_kupuhou
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class backup_kupuhou_activity_structure_step extends backup_activity_structure_step {
    /**
     * Define the structure.
     *
     * @return backup_nested_element
     */
    protected function define_structure() {
        $userinfo = $this->get_setting_value('userinfo');
        $coursecontext = context_course::instance($this->get_courseid());

        $kupuhou = new backup_nested_element('kupuhou', ['id'], [
            'name', 'intro', 'introformat', 'contentlang', 'shufflecards', 'shuffleoptions', 'autoplay', 'numoptions',
            'distractormode', 'correctsource', 'requirecorrect', 'autoadvance', 'showwordcards', 'showwordsummary',
            'allowresume', 'enablerevision', 'showprogress', 'textsupport', 'fade', 'fadewidth', 'mascotmode',
            'completionmode', 'currentversionid', 'timecreated', 'timemodified',
        ]);

        // Content: versions, their cards and the cards' authored options.
        $versions = new backup_nested_element('versions');
        $version = new backup_nested_element('version', ['id'], [
            'versionnum', 'status', 'settings', 'cardcount', 'materialchange', 'completionpolicy', 'timecreated',
            'timepublished', 'publishedby',
        ]);
        $cards = new backup_nested_element('cards');
        $card = new backup_nested_element('card', ['id'], [
            'versionid', 'stableid', 'cardkey', 'sortorder', 'word', 'translation', 'notes', 'alttext', 'decorative',
            'fade', 'fadewidth', 'primarytranscript', 'prompt', 'promptlang', 'cardmode', 'correctsource', 'pool',
            'excludedistractor', 'equivalents', 'materialhash', 'timecreated', 'timemodified',
        ]);
        $options = new backup_nested_element('options');
        $option = new backup_nested_element('option', ['id'], [
            'cardid', 'versionid', 'stableid', 'sortorder', 'iscorrect', 'source', 'sourcestableid', 'transcript',
            'timecreated', 'timemodified',
        ]);

        // User data: sessions with their presentations, choices and responses.
        $sessions = new backup_nested_element('sessions');
        $session = new backup_nested_element('session', ['id'], [
            'userid', 'versionid', 'sessiontype', 'status', 'position', 'cardcount', 'settings', 'textsupport',
            'basesessionid', 'timecreated', 'timemodified', 'timefinished',
        ]);
        $presentations = new backup_nested_element('presentations');
        $pres = new backup_nested_element('pres', ['id'], [
            'sessionid', 'cardid', 'stableid', 'position', 'firstseen', 'attempts', 'incorrect', 'firstcorrect',
            'attemptstomatch', 'matched', 'skipped', 'timemodified',
        ]);
        $choices = new backup_nested_element('choices');
        $choice = new backup_nested_element('choice', ['id'], [
            'presid', 'sessionid', 'displayorder', 'kind', 'optionid', 'optionstableid', 'sourcestableid', 'filearea',
            'fileitemid', 'label', 'iscorrect',
        ]);
        $responses = new backup_nested_element('responses');
        $response = new backup_nested_element('response', ['id'], [
            'userid', 'sessionid', 'presid', 'choiceid', 'stableid', 'iscorrect', 'attemptno', 'clientkey', 'timecreated',
        ]);

        // User data kept per activity: playback (session playback and summary playback), progress, learner rows.
        $playbacks = new backup_nested_element('playbacks');
        $playback = new backup_nested_element('playback', ['id'], [
            'userid', 'sessionid', 'presid', 'choiceid', 'cardid', 'stableid', 'versionid', 'playcontext', 'autoplay',
            'clientkey', 'timecreated',
        ]);
        $progressrows = new backup_nested_element('progressrows');
        $progressrow = new backup_nested_element('progressrow', ['id'], [
            'userid', 'stableid', 'materialhash', 'firstmatched', 'firstinteracted', 'timemodified',
        ]);
        $learners = new backup_nested_element('learners');
        $learner = new backup_nested_element('learner', ['id'], [
            'userid', 'summaryunlocked', 'completionmet', 'timemodified',
        ]);

        // The look the course gives its Kupu Hou activities. Its images are in the course context.
        $courseappearance = new backup_nested_element('kupuhouappearance', ['id'], ['colours']);

        // Build the tree. Content comes first, so restore maps every version, card and option before the user data
        // that refers to them; within a session the presentations and choices come before the responses.
        $kupuhou->add_child($versions);
        $versions->add_child($version);
        $version->add_child($cards);
        $cards->add_child($card);
        $card->add_child($options);
        $options->add_child($option);

        $kupuhou->add_child($sessions);
        $sessions->add_child($session);
        $session->add_child($presentations);
        $presentations->add_child($pres);
        $pres->add_child($choices);
        $choices->add_child($choice);
        $session->add_child($responses);
        $responses->add_child($response);

        $kupuhou->add_child($playbacks);
        $playbacks->add_child($playback);
        $kupuhou->add_child($progressrows);
        $progressrows->add_child($progressrow);
        $kupuhou->add_child($learners);
        $learners->add_child($learner);
        $kupuhou->add_child($courseappearance);

        // Sources. Ordered by id, so restore meets the first row of every card (its stable id) before its copies.
        $kupuhou->set_source_table('kupuhou', ['id' => backup::VAR_ACTIVITYID]);
        $version->set_source_table('kupuhou_version', ['kupuhouid' => backup::VAR_PARENTID], 'id ASC');
        $card->set_source_table('kupuhou_card', ['versionid' => backup::VAR_PARENTID], 'id ASC');
        $option->set_source_table('kupuhou_option', ['cardid' => backup::VAR_PARENTID], 'id ASC');
        $courseappearance->set_source_table('kupuhou_appearance', ['courseid' => backup::VAR_COURSEID]);

        if ($userinfo) {
            // Staff previews are not learner data and are never backed up.
            $session->set_source_sql(
                'SELECT *
                   FROM {kupuhou_session}
                  WHERE kupuhouid = ? AND sessiontype <> ?
               ORDER BY id ASC',
                [backup::VAR_PARENTID, backup_helper::is_sqlparam(\mod_kupuhou\local\engine::TYPE_PREVIEW)]
            );
            $pres->set_source_table('kupuhou_pres', ['sessionid' => backup::VAR_PARENTID], 'id ASC');
            $choice->set_source_table('kupuhou_choice', ['presid' => backup::VAR_PARENTID], 'id ASC');
            $response->set_source_table('kupuhou_response', ['sessionid' => backup::VAR_PARENTID], 'id ASC');
            // Previews never record playback (engine::record_playback()), so every playback row is learner data.
            $playback->set_source_table('kupuhou_playback', ['kupuhouid' => backup::VAR_PARENTID], 'id ASC');
            $progressrow->set_source_table('kupuhou_progress', ['kupuhouid' => backup::VAR_PARENTID], 'id ASC');
            $learner->set_source_table('kupuhou_learner', ['kupuhouid' => backup::VAR_PARENTID], 'id ASC');
        }

        // Id annotations. The publisher is user data: annotated only when users are included.
        if ($userinfo) {
            $version->annotate_ids('user', 'publishedby');
        }
        $session->annotate_ids('user', 'userid');
        $response->annotate_ids('user', 'userid');
        $playback->annotate_ids('user', 'userid');
        $progressrow->annotate_ids('user', 'userid');
        $learner->annotate_ids('user', 'userid');

        // File annotations.
        $kupuhou->annotate_files('mod_kupuhou', 'intro', null);
        $kupuhou->annotate_files('mod_kupuhou', 'mascot', null);
        $card->annotate_files('mod_kupuhou', 'image', 'id');
        $card->annotate_files('mod_kupuhou', 'primaryaudio', 'id');
        $card->annotate_files('mod_kupuhou', 'altaudio', 'id');
        $option->annotate_files('mod_kupuhou', 'optionaudio', 'id');
        foreach (\mod_kupuhou\local\appearance::IMAGES as $key) {
            $filearea = \mod_kupuhou\local\appearance::filearea($key);
            $courseappearance->annotate_files('mod_kupuhou', $filearea, null, $coursecontext->id);
        }

        return $this->prepare_activity_structure($kupuhou);
    }
}
