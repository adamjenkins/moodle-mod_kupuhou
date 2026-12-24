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
 * Restore structure step for mod_kupuhou.
 *
 * @package    mod_kupuhou
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

use mod_kupuhou\local\appearance;
use mod_kupuhou\local\content;
use mod_kupuhou\local\engine;

/**
 * Restores kupuhou.xml: the instance, its versions, cards and options and (with user data) the learners' sessions,
 * presentations, choices, responses, playback, progress and learner rows.
 *
 * Every id is remapped. Stable ids (the id of the first row of a card or option, kept by its copies in later
 * versions) are remapped consistently: an old stable id becomes the new id of the card whose old id was that stable
 * id when that card is restored, else the new id of the first restored card that carried it. The same rule applies
 * to options. Card and option stable ids and the cards' equivalents lists are written in after_execute(), once
 * every card and option is known; the user data that refers to stable ids comes after the content in the file, so
 * the map is complete when it is read.
 *
 * Without user data the new activity starts with no history: retired versions (kept only because history referred
 * to them) are not restored, and no session, playback, progress or learner row is.
 *
 * The appearance of the original course is applied only to a course that has none of its own, and only when the person
 * restoring may change it.
 *
 * @package    mod_kupuhou
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class restore_kupuhou_activity_structure_step extends restore_activity_structure_step {
    /** @var int old id of the published version */
    protected $oldcurrentversionid = 0;

    /** @var int[] old card stable id => new id of the restored card whose old id was that stable id */
    protected $cardstableexact = [];

    /** @var int[] old card stable id => new id of the first restored card carrying it */
    protected $cardstablefirst = [];

    /** @var int[] old option stable id => new id of the restored option whose old id was that stable id */
    protected $optionstableexact = [];

    /** @var int[] old option stable id => new id of the first restored option carrying it */
    protected $optionstablefirst = [];

    /** @var array[] new card id => ['stable' => old stable id, 'equivalents' => old list] */
    protected $restoredcards = [];

    /** @var array[] new option id => ['stable' => old stable id, 'source' => old source stable id] */
    protected $restoredoptions = [];

    /** @var string[]|null colours of the original course's appearance to apply, null for none */
    protected $coursecolours = null;

    /** @var bool[] status => true for the draft and published versions already restored */
    protected $seenstatus = [];

    /**
     * The paths to process.
     *
     * @return restore_path_element[]
     */
    protected function define_structure() {
        $paths = [];
        $userinfo = $this->get_setting_value('userinfo');

        $paths[] = new restore_path_element('kupuhou', '/activity/kupuhou');
        $paths[] = new restore_path_element('kupuhou_version', '/activity/kupuhou/versions/version');
        $paths[] = new restore_path_element('kupuhou_card', '/activity/kupuhou/versions/version/cards/card');
        $paths[] = new restore_path_element('kupuhou_option', '/activity/kupuhou/versions/version/cards/card/options/option');
        $paths[] = new restore_path_element('kupuhou_courseappearance', '/activity/kupuhou/kupuhouappearance');
        if ($userinfo) {
            $paths[] = new restore_path_element('kupuhou_session', '/activity/kupuhou/sessions/session');
            $paths[] = new restore_path_element('kupuhou_pres', '/activity/kupuhou/sessions/session/presentations/pres');
            $paths[] = new restore_path_element(
                'kupuhou_choice',
                '/activity/kupuhou/sessions/session/presentations/pres/choices/choice'
            );
            $paths[] = new restore_path_element('kupuhou_response', '/activity/kupuhou/sessions/session/responses/response');
            $paths[] = new restore_path_element('kupuhou_playback', '/activity/kupuhou/playbacks/playback');
            $paths[] = new restore_path_element('kupuhou_progress', '/activity/kupuhou/progressrows/progressrow');
            $paths[] = new restore_path_element('kupuhou_learner', '/activity/kupuhou/learners/learner');
        }

        return $this->prepare_activity_structure($paths);
    }

    /**
     * Restore the instance. The published version is set in after_execute(), once the versions are restored.
     *
     * @param array $data element data
     * @return void
     */
    protected function process_kupuhou($data) {
        global $CFG, $DB;
        require_once($CFG->dirroot . '/mod/kupuhou/lib.php');
        $data = (object) $data;
        $this->oldcurrentversionid = (int) ($data->currentversionid ?? 0);
        // A backup file is input: clamp the settings as the activity form does.
        foreach ((array) kupuhou_clean_settings($data) as $field => $value) {
            $data->$field = $value;
        }
        $data->course = $this->get_courseid();
        $data->currentversionid = 0;
        $data->timecreated = $data->timecreated ?? time();
        $data->timemodified = time();
        $newid = $DB->insert_record('kupuhou', $data);
        $this->apply_activity_instance($newid);
    }

    /**
     * Restore one content version.
     *
     * @param array $data element data
     * @return void
     */
    protected function process_kupuhou_version($data) {
        global $DB;
        $data = (object) $data;
        $oldid = (int) $data->id;
        $status = (int) $data->status;
        if (!in_array($status, [content::STATUS_DRAFT, content::STATUS_PUBLISHED, content::STATUS_RETIRED], true)) {
            $status = content::STATUS_RETIRED;
        }
        // At most one draft and one published version per activity.
        if ($status === content::STATUS_DRAFT && isset($this->seenstatus[$status])) {
            return;
        }
        if ($status === content::STATUS_PUBLISHED && isset($this->seenstatus[$status])) {
            $status = content::STATUS_RETIRED;
        }
        // Retired versions are kept only for the history that refers to them.
        if ($status === content::STATUS_RETIRED && !$this->get_setting_value('userinfo')) {
            return;
        }
        if ($status !== content::STATUS_RETIRED) {
            $this->seenstatus[$status] = true;
        }
        $data->kupuhouid = $this->get_new_parentid('kupuhou');
        $data->status = $status;
        $data->versionnum = max(0, (int) $data->versionnum);
        $data->cardcount = max(0, (int) $data->cardcount);
        $data->materialchange = empty($data->materialchange) ? 0 : 1;
        $data->completionpolicy = (int) $data->completionpolicy === content::POLICY_REEVALUATE ? content::POLICY_REEVALUATE
            : content::POLICY_KEEP;
        if (isset($data->settings) && $data->settings !== '' && !is_array(json_decode((string) $data->settings, true))) {
            $data->settings = null;
        }
        $data->publishedby = (int) $this->get_mappingid('user', (int) ($data->publishedby ?? 0), 0);
        $newid = $DB->insert_record('kupuhou_version', $data);
        $this->set_mapping('kupuhou_version', $oldid, $newid);
    }

    /**
     * Restore one card. Its stable id and equivalents are written in after_execute().
     *
     * @param array $data element data
     * @return void
     */
    protected function process_kupuhou_card($data) {
        global $DB;
        $data = (object) $data;
        $oldid = (int) $data->id;
        $versionid = (int) $this->get_mappingid('kupuhou_version', (int) $data->versionid);
        if (!$versionid) {
            return;
        }
        $oldstable = (int) $data->stableid ?: $oldid;
        $card = $this->clean_card($data);
        $card->kupuhouid = $this->get_new_parentid('kupuhou');
        $card->versionid = $versionid;
        $card->stableid = 0;
        $card->sortorder = (int) ($data->sortorder ?? 0);
        $hash = trim((string) ($data->materialhash ?? ''));
        $card->materialhash = preg_match('/^[0-9a-f]{40}$/', $hash) ? $hash : null;
        $card->timecreated = (int) ($data->timecreated ?? time());
        $card->timemodified = (int) ($data->timemodified ?? time());
        $newid = (int) $DB->insert_record('kupuhou_card', $card);
        $this->set_mapping('kupuhou_card', $oldid, $newid, true);

        if ($oldid === $oldstable) {
            $this->cardstableexact[$oldstable] = $newid;
        } else if (!isset($this->cardstablefirst[$oldstable])) {
            $this->cardstablefirst[$oldstable] = $newid;
        }
        $this->restoredcards[$newid] = ['stable' => $oldstable, 'equivalents' => (string) ($data->equivalents ?? '')];
    }

    /**
     * Restore one authored option. Its stable ids are written in after_execute().
     *
     * @param array $data element data
     * @return void
     */
    protected function process_kupuhou_option($data) {
        global $DB;
        $data = (object) $data;
        $oldid = (int) $data->id;
        $cardid = (int) $this->get_mappingid('kupuhou_card', (int) $data->cardid);
        if (!$cardid) {
            return;
        }
        $oldstable = (int) $data->stableid ?: $oldid;
        $source = (int) $data->source;
        if (
            !in_array(
                $source,
                [content::SOURCE_OWN, content::SOURCE_PRIMARY, content::SOURCE_ALT, content::SOURCE_CARD],
                true
            )
        ) {
            $source = content::SOURCE_OWN;
        }
        $option = (object) [
            'cardid' => $cardid,
            'versionid' => (int) $DB->get_field('kupuhou_card', 'versionid', ['id' => $cardid], MUST_EXIST),
            'stableid' => 0,
            'sortorder' => (int) ($data->sortorder ?? 0),
            'iscorrect' => empty($data->iscorrect) ? 0 : 1,
            'source' => $source,
            'sourcestableid' => 0,
            'transcript' => trim(clean_param((string) ($data->transcript ?? ''), PARAM_TEXT)),
            'timecreated' => (int) ($data->timecreated ?? time()),
            'timemodified' => (int) ($data->timemodified ?? time()),
        ];
        $newid = (int) $DB->insert_record('kupuhou_option', $option);
        $this->set_mapping('kupuhou_option', $oldid, $newid, true);

        if ($oldid === $oldstable) {
            $this->optionstableexact[$oldstable] = $newid;
        } else if (!isset($this->optionstablefirst[$oldstable])) {
            $this->optionstablefirst[$oldstable] = $newid;
        }
        $this->restoredoptions[$newid] = ['stable' => $oldstable, 'source' => (int) ($data->sourcestableid ?? 0)];
    }

    /**
     * Restore one learner session (never a staff preview).
     *
     * @param array $data element data
     * @return void
     */
    protected function process_kupuhou_session($data) {
        global $DB;
        $data = (object) $data;
        $oldid = (int) $data->id;
        $type = (int) $data->sessiontype;
        if (!in_array($type, [engine::TYPE_FULL, engine::TYPE_REVISION], true)) {
            return;
        }
        $userid = (int) $this->get_mappingid('user', (int) $data->userid);
        $versionid = (int) $this->get_mappingid('kupuhou_version', (int) $data->versionid);
        if (!$userid || !$versionid) {
            return;
        }
        $status = (int) $data->status;
        $session = (object) [
            'kupuhouid' => $this->get_new_parentid('kupuhou'),
            'userid' => $userid,
            'versionid' => $versionid,
            'sessiontype' => $type,
            'status' => in_array($status, [engine::STATUS_ACTIVE, engine::STATUS_FINISHED, engine::STATUS_ABANDONED], true)
                ? $status : engine::STATUS_ABANDONED,
            'position' => max(0, (int) $data->position),
            'cardcount' => max(0, (int) $data->cardcount),
            'settings' => is_array(json_decode((string) ($data->settings ?? ''), true)) ? $data->settings : null,
            'textsupport' => empty($data->textsupport) ? 0 : 1,
            'basesessionid' => (int) $this->get_mappingid('kupuhou_session', (int) ($data->basesessionid ?? 0), 0),
            'timecreated' => $this->apply_date_offset((int) $data->timecreated),
            'timemodified' => $this->apply_date_offset((int) $data->timemodified),
            'timefinished' => $this->apply_date_offset((int) $data->timefinished),
        ];
        $newid = $DB->insert_record('kupuhou_session', $session);
        $this->set_mapping('kupuhou_session', $oldid, $newid);
    }

    /**
     * Restore one presentation.
     *
     * @param array $data element data
     * @return void
     */
    protected function process_kupuhou_pres($data) {
        global $DB;
        $data = (object) $data;
        $oldid = (int) $data->id;
        $sessionid = (int) $this->get_mappingid('kupuhou_session', (int) $data->sessionid);
        $cardid = (int) $this->get_mappingid('kupuhou_card', (int) $data->cardid);
        if (!$sessionid || !$cardid) {
            return;
        }
        $pres = (object) [
            'sessionid' => $sessionid,
            'cardid' => $cardid,
            'stableid' => $this->map_card_stableid((int) $data->stableid),
            'position' => max(0, (int) $data->position),
            'firstseen' => $this->apply_date_offset((int) $data->firstseen),
            'attempts' => max(0, (int) $data->attempts),
            'incorrect' => max(0, (int) $data->incorrect),
            'firstcorrect' => max(-1, min(1, (int) $data->firstcorrect)),
            'attemptstomatch' => max(0, (int) $data->attemptstomatch),
            'matched' => $this->apply_date_offset((int) $data->matched),
            'skipped' => empty($data->skipped) ? 0 : 1,
            'timemodified' => $this->apply_date_offset((int) $data->timemodified),
        ];
        $newid = $DB->insert_record('kupuhou_pres', $pres);
        $this->set_mapping('kupuhou_pres', $oldid, $newid);
    }

    /**
     * Restore one choice shown on a presentation. The recording's item id is remapped by its file area.
     *
     * @param array $data element data
     * @return void
     */
    protected function process_kupuhou_choice($data) {
        global $DB;
        $data = (object) $data;
        $oldid = (int) $data->id;
        $presid = (int) $this->get_mappingid('kupuhou_pres', (int) $data->presid);
        $sessionid = (int) $this->get_mappingid('kupuhou_session', (int) $data->sessionid);
        if (!$presid || !$sessionid) {
            return;
        }
        $optionid = 0;
        if ((int) $data->optionid) {
            $optionid = (int) $this->get_mappingid('kupuhou_option', (int) $data->optionid);
            if (!$optionid) {
                return;
            }
        }
        $filearea = (string) $data->filearea;
        if (in_array($filearea, [content::AREA_IMAGE, content::AREA_PRIMARY, content::AREA_ALT], true)) {
            $fileitemid = (int) $this->get_mappingid('kupuhou_card', (int) $data->fileitemid);
        } else if ($filearea === content::AREA_OPTION) {
            $fileitemid = (int) $this->get_mappingid('kupuhou_option', (int) $data->fileitemid);
        } else {
            return;
        }
        if (!$fileitemid) {
            return;
        }
        $kind = (int) $data->kind;
        $label = trim(clean_param((string) ($data->label ?? ''), PARAM_TEXT));
        $choice = (object) [
            'presid' => $presid,
            'sessionid' => $sessionid,
            'displayorder' => max(0, (int) $data->displayorder),
            'kind' => in_array(
                $kind,
                [engine::KIND_OPTION, engine::KIND_PRIMARY, engine::KIND_ALT, engine::KIND_DISTRACTOR],
                true
            ) ? $kind : engine::KIND_OPTION,
            'optionid' => $optionid,
            'optionstableid' => $this->map_option_stableid((int) $data->optionstableid),
            'sourcestableid' => $this->map_card_stableid((int) $data->sourcestableid),
            'filearea' => $filearea,
            'fileitemid' => $fileitemid,
            'label' => $label === '' ? null : \core_text::substr($label, 0, 255),
            'iscorrect' => empty($data->iscorrect) ? 0 : 1,
        ];
        $newid = $DB->insert_record('kupuhou_choice', $choice);
        $this->set_mapping('kupuhou_choice', $oldid, $newid);
    }

    /**
     * Restore one accepted answer.
     *
     * @param array $data element data
     * @return void
     */
    protected function process_kupuhou_response($data) {
        global $DB;
        $data = (object) $data;
        $sessionid = (int) $this->get_mappingid('kupuhou_session', (int) $data->sessionid);
        $presid = (int) $this->get_mappingid('kupuhou_pres', (int) $data->presid);
        $choiceid = (int) $this->get_mappingid('kupuhou_choice', (int) $data->choiceid);
        $userid = (int) $this->get_mappingid('user', (int) $data->userid);
        $clientkey = $this->clean_key((string) ($data->clientkey ?? ''));
        if (!$sessionid || !$presid || !$choiceid || !$userid || $clientkey === '') {
            return;
        }
        $DB->insert_record('kupuhou_response', (object) [
            'kupuhouid' => $this->get_new_parentid('kupuhou'),
            'userid' => $userid,
            'sessionid' => $sessionid,
            'presid' => $presid,
            'choiceid' => $choiceid,
            'stableid' => $this->map_card_stableid((int) $data->stableid),
            'iscorrect' => empty($data->iscorrect) ? 0 : 1,
            'attemptno' => max(1, (int) $data->attemptno),
            'clientkey' => $clientkey,
            'timecreated' => $this->apply_date_offset((int) $data->timecreated),
        ]);
    }

    /**
     * Restore one playback start (session playback or summary playback with session 0).
     *
     * @param array $data element data
     * @return void
     */
    protected function process_kupuhou_playback($data) {
        global $DB;
        $data = (object) $data;
        $userid = (int) $this->get_mappingid('user', (int) $data->userid);
        $clientkey = $this->clean_key((string) ($data->clientkey ?? ''));
        if (!$userid || $clientkey === '') {
            return;
        }
        $ids = [];
        foreach (
            ['sessionid' => 'kupuhou_session', 'presid' => 'kupuhou_pres', 'choiceid' => 'kupuhou_choice',
                'cardid' => 'kupuhou_card', 'versionid' => 'kupuhou_version'] as $field => $itemname
        ) {
            $old = (int) ($data->$field ?? 0);
            $ids[$field] = $old ? (int) $this->get_mappingid($itemname, $old) : 0;
            if ($old && !$ids[$field]) {
                // It refers to something that was not restored (a preview, a deleted card).
                return;
            }
        }
        $playcontext = (int) $data->playcontext;
        if (!in_array($playcontext, [engine::PLAY_PRIMARY, engine::PLAY_SECONDARY, engine::PLAY_SUMMARY], true)) {
            return;
        }
        $DB->insert_record('kupuhou_playback', (object) ($ids + [
            'kupuhouid' => $this->get_new_parentid('kupuhou'),
            'userid' => $userid,
            'stableid' => $this->map_card_stableid((int) $data->stableid),
            'playcontext' => $playcontext,
            'autoplay' => empty($data->autoplay) ? 0 : 1,
            'clientkey' => $clientkey,
            'timecreated' => $this->apply_date_offset((int) $data->timecreated),
        ]));
    }

    /**
     * Restore one progress row (per learner and card material). Rows of cards that were not restored are dropped.
     *
     * @param array $data element data
     * @return void
     */
    protected function process_kupuhou_progress($data) {
        global $DB;
        $data = (object) $data;
        $userid = (int) $this->get_mappingid('user', (int) $data->userid);
        $stableid = $this->map_card_stableid((int) $data->stableid);
        $hash = trim((string) ($data->materialhash ?? ''));
        if (!$userid || !$stableid || $hash === '') {
            return;
        }
        $kupuhouid = $this->get_new_parentid('kupuhou');
        $key = ['kupuhouid' => $kupuhouid, 'userid' => $userid, 'stableid' => $stableid,
            'materialhash' => \core_text::substr($hash, 0, 40)];
        if ($DB->record_exists('kupuhou_progress', $key)) {
            return;
        }
        $DB->insert_record('kupuhou_progress', (object) ($key + [
            'firstmatched' => $this->apply_date_offset((int) $data->firstmatched),
            'firstinteracted' => $this->apply_date_offset((int) $data->firstinteracted),
            'timemodified' => $this->apply_date_offset((int) $data->timemodified),
        ]));
    }

    /**
     * Restore one learner row (summary unlocked, completion rule met).
     *
     * @param array $data element data
     * @return void
     */
    protected function process_kupuhou_learner($data) {
        global $DB;
        $data = (object) $data;
        $userid = (int) $this->get_mappingid('user', (int) $data->userid);
        if (!$userid) {
            return;
        }
        $kupuhouid = $this->get_new_parentid('kupuhou');
        if ($DB->record_exists('kupuhou_learner', ['kupuhouid' => $kupuhouid, 'userid' => $userid])) {
            return;
        }
        $DB->insert_record('kupuhou_learner', (object) [
            'kupuhouid' => $kupuhouid,
            'userid' => $userid,
            'summaryunlocked' => $this->apply_date_offset((int) $data->summaryunlocked),
            'completionmet' => $this->apply_date_offset((int) $data->completionmet),
            'timemodified' => $this->apply_date_offset((int) $data->timemodified),
        ]);
    }

    /**
     * Note the original course's appearance; after_execute() applies it.
     *
     * @param array $data element data
     * @return void
     */
    protected function process_kupuhou_courseappearance($data) {
        $courseid = (int) $this->get_courseid();
        if (
            $courseid === (int) SITEID
                || appearance::course_has_own($courseid)
                || !has_capability(
                    'mod/kupuhou:manageappearance',
                    context_course::instance($courseid),
                    $this->task->get_userid()
                )
        ) {
            return;
        }
        $colours = json_decode((string) ($data['colours'] ?? ''), true);
        $this->coursecolours = is_array($colours) ? array_filter($colours, 'is_string') : [];
    }

    /**
     * Restore the files, write the stable ids and equivalents, and point the activity at its published version.
     *
     * @return void
     */
    protected function after_execute() {
        global $DB;
        $this->add_related_files('mod_kupuhou', 'intro', null);
        $this->add_related_files('mod_kupuhou', content::AREA_MASCOT, null);
        $this->add_related_files('mod_kupuhou', content::AREA_IMAGE, 'kupuhou_card');
        $this->add_related_files('mod_kupuhou', content::AREA_PRIMARY, 'kupuhou_card');
        $this->add_related_files('mod_kupuhou', content::AREA_ALT, 'kupuhou_card');
        $this->add_related_files('mod_kupuhou', content::AREA_OPTION, 'kupuhou_option');
        if ($this->coursecolours !== null) {
            // The colours are cleaned when saved. The images are in the course context, which restore maps itself.
            appearance::save_course_colours((int) $this->get_courseid(), $this->coursecolours);
            $oldcontextid = (int) $this->task->get_info()->original_course_contextid;
            foreach (appearance::IMAGES as $key) {
                $this->add_related_files('mod_kupuhou', appearance::filearea($key), null, $oldcontextid);
            }
        }

        foreach ($this->restoredcards as $newid => $info) {
            $equivalents = [];
            foreach (content::split_ids($info['equivalents']) as $oldstable) {
                $mapped = $this->map_card_stableid($oldstable);
                if ($mapped) {
                    $equivalents[$mapped] = $mapped;
                }
            }
            sort($equivalents);
            $DB->update_record('kupuhou_card', (object) [
                'id' => $newid,
                'stableid' => $this->map_card_stableid($info['stable']) ?: $newid,
                'equivalents' => $equivalents ? implode(',', $equivalents) : null,
            ]);
        }
        foreach ($this->restoredoptions as $newid => $info) {
            $DB->update_record('kupuhou_option', (object) [
                'id' => $newid,
                'stableid' => $this->map_option_stableid($info['stable']) ?: $newid,
                'sourcestableid' => $this->map_card_stableid($info['source']),
            ]);
        }

        $kupuhouid = (int) $this->task->get_activityid();
        $currentid = (int) $this->get_mappingid('kupuhou_version', $this->oldcurrentversionid, 0);
        if ($currentid && (int) $DB->get_field('kupuhou_version', 'status', ['id' => $currentid]) !== content::STATUS_PUBLISHED) {
            $currentid = 0;
        }
        $DB->set_field('kupuhou', 'currentversionid', $currentid, ['id' => $kupuhouid]);
    }

    /**
     * The new stable id of a card stable id from the backup (0 when no card carrying it was restored).
     *
     * @param int $oldstable old stable id
     * @return int
     */
    protected function map_card_stableid(int $oldstable): int {
        if (!$oldstable) {
            return 0;
        }
        return (int) ($this->cardstableexact[$oldstable] ?? $this->cardstablefirst[$oldstable] ?? 0);
    }

    /**
     * The new stable id of an option stable id from the backup (0 when no option carrying it was restored).
     *
     * @param int $oldstable old stable id
     * @return int
     */
    protected function map_option_stableid(int $oldstable): int {
        if (!$oldstable) {
            return 0;
        }
        return (int) ($this->optionstableexact[$oldstable] ?? $this->optionstablefirst[$oldstable] ?? 0);
    }

    /**
     * A clean idempotency or deduplication key ('' when unusable).
     *
     * @param string $key raw key
     * @return string
     */
    protected function clean_key(string $key): string {
        return substr(clean_param($key, PARAM_ALPHANUMEXT), 0, 64);
    }

    /**
     * The authored fields of a card from a backup, cleaned as the card form cleans them.
     *
     * @param stdClass $data element data
     * @return stdClass card fields (without ids, order, hash and times)
     */
    protected function clean_card(stdClass $data): stdClass {
        $card = new stdClass();
        foreach (['word' => 255, 'cardkey' => 100, 'pool' => 100] as $field => $length) {
            $value = trim(clean_param((string) ($data->$field ?? ''), PARAM_TEXT));
            $card->$field = $value === '' ? null : \core_text::substr($value, 0, $length);
        }
        foreach (['translation', 'notes', 'alttext', 'primarytranscript', 'prompt'] as $field) {
            $card->$field = isset($data->$field) ? trim(clean_param((string) $data->$field, PARAM_TEXT)) : null;
        }
        $lang = (string) ($data->promptlang ?? '');
        $lang = clean_param($lang, PARAM_LANG) ?: clean_param($lang, PARAM_ALPHANUMEXT);
        $card->promptlang = $lang === '' ? null : \core_text::substr($lang, 0, 30);
        $card->decorative = empty($data->decorative) ? 0 : 1;
        $card->excludedistractor = empty($data->excludedistractor) ? 0 : 1;
        $card->fade = (!isset($data->fade) || $data->fade === '') ? null : (empty($data->fade) ? 0 : 1);
        $card->fadewidth = (!isset($data->fadewidth) || $data->fadewidth === '') ? null
            : content::clamp_fade($data->fadewidth);
        $mode = (int) ($data->cardmode ?? 0);
        $card->cardmode = in_array($mode, [content::MODE_FOLLOW, content::MODE_MANUAL, content::MODE_AUTO], true) ? $mode
            : content::MODE_FOLLOW;
        $card->correctsource = (!isset($data->correctsource) || $data->correctsource === '') ? null
            : ((int) $data->correctsource === content::CORRECT_ALT ? content::CORRECT_ALT : content::CORRECT_PRIMARY);
        return $card;
    }
}
