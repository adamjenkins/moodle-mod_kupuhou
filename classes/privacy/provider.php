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

namespace mod_kupuhou\privacy;

use context;
use context_module;
use core_privacy\local\metadata\collection;
use core_privacy\local\request\approved_contextlist;
use core_privacy\local\request\approved_userlist;
use core_privacy\local\request\contextlist;
use core_privacy\local\request\helper;
use core_privacy\local\request\transform;
use core_privacy\local\request\userlist;
use core_privacy\local\request\writer;
use mod_kupuhou\local\engine;
use mod_kupuhou\local\progress;
use stdClass;

/**
 * Privacy provider: practice sessions, answers, playback starts, progress and learner state are personal data.
 *
 * Retention: the records are kept until the activity is deleted, the course is reset, an authorised person resets
 * the learner's progress, or a privacy deletion removes them. Staff preview sessions are deleted by the cleanup task
 * after a day.
 *
 * @package    mod_kupuhou
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class provider implements
    \core_privacy\local\metadata\provider,
    \core_privacy\local\request\core_userlist_provider,
    \core_privacy\local\request\plugin\provider {
    /** @var string[] the tables that hold a userid column, with the activity in kupuhouid */
    const USER_TABLES = ['kupuhou_session', 'kupuhou_response', 'kupuhou_playback', 'kupuhou_progress', 'kupuhou_learner'];

    /**
     * Describe the personal data stored.
     *
     * @param collection $collection the collection to add to
     * @return collection
     */
    public static function get_metadata(collection $collection): collection {
        $collection->add_database_table('kupuhou_session', [
            'userid' => 'privacy:metadata:kupuhou_session:userid',
            'versionid' => 'privacy:metadata:kupuhou_session:versionid',
            'sessiontype' => 'privacy:metadata:kupuhou_session:sessiontype',
            'status' => 'privacy:metadata:kupuhou_session:status',
            'position' => 'privacy:metadata:kupuhou_session:position',
            'cardcount' => 'privacy:metadata:kupuhou_session:cardcount',
            'settings' => 'privacy:metadata:kupuhou_session:settings',
            'textsupport' => 'privacy:metadata:kupuhou_session:textsupport',
            'basesessionid' => 'privacy:metadata:kupuhou_session:basesessionid',
            'timecreated' => 'privacy:metadata:kupuhou_session:timecreated',
            'timemodified' => 'privacy:metadata:kupuhou_session:timemodified',
            'timefinished' => 'privacy:metadata:kupuhou_session:timefinished',
        ], 'privacy:metadata:kupuhou_session');

        $collection->add_database_table('kupuhou_pres', [
            'sessionid' => 'privacy:metadata:kupuhou_pres:sessionid',
            'cardid' => 'privacy:metadata:kupuhou_pres:cardid',
            'position' => 'privacy:metadata:kupuhou_pres:position',
            'firstseen' => 'privacy:metadata:kupuhou_pres:firstseen',
            'attempts' => 'privacy:metadata:kupuhou_pres:attempts',
            'incorrect' => 'privacy:metadata:kupuhou_pres:incorrect',
            'firstcorrect' => 'privacy:metadata:kupuhou_pres:firstcorrect',
            'attemptstomatch' => 'privacy:metadata:kupuhou_pres:attemptstomatch',
            'matched' => 'privacy:metadata:kupuhou_pres:matched',
            'skipped' => 'privacy:metadata:kupuhou_pres:skipped',
            'timemodified' => 'privacy:metadata:kupuhou_pres:timemodified',
        ], 'privacy:metadata:kupuhou_pres');

        $collection->add_database_table('kupuhou_choice', [
            'sessionid' => 'privacy:metadata:kupuhou_choice:sessionid',
            'presid' => 'privacy:metadata:kupuhou_choice:presid',
            'displayorder' => 'privacy:metadata:kupuhou_choice:displayorder',
            'label' => 'privacy:metadata:kupuhou_choice:label',
            'iscorrect' => 'privacy:metadata:kupuhou_choice:iscorrect',
        ], 'privacy:metadata:kupuhou_choice');

        $collection->add_database_table('kupuhou_response', [
            'userid' => 'privacy:metadata:kupuhou_response:userid',
            'sessionid' => 'privacy:metadata:kupuhou_response:sessionid',
            'presid' => 'privacy:metadata:kupuhou_response:presid',
            'choiceid' => 'privacy:metadata:kupuhou_response:choiceid',
            'stableid' => 'privacy:metadata:kupuhou_response:stableid',
            'iscorrect' => 'privacy:metadata:kupuhou_response:iscorrect',
            'attemptno' => 'privacy:metadata:kupuhou_response:attemptno',
            'clientkey' => 'privacy:metadata:kupuhou_response:clientkey',
            'timecreated' => 'privacy:metadata:kupuhou_response:timecreated',
        ], 'privacy:metadata:kupuhou_response');

        $collection->add_database_table('kupuhou_playback', [
            'userid' => 'privacy:metadata:kupuhou_playback:userid',
            'sessionid' => 'privacy:metadata:kupuhou_playback:sessionid',
            'presid' => 'privacy:metadata:kupuhou_playback:presid',
            'choiceid' => 'privacy:metadata:kupuhou_playback:choiceid',
            'cardid' => 'privacy:metadata:kupuhou_playback:cardid',
            'stableid' => 'privacy:metadata:kupuhou_playback:stableid',
            'versionid' => 'privacy:metadata:kupuhou_playback:versionid',
            'playcontext' => 'privacy:metadata:kupuhou_playback:playcontext',
            'autoplay' => 'privacy:metadata:kupuhou_playback:autoplay',
            'clientkey' => 'privacy:metadata:kupuhou_playback:clientkey',
            'timecreated' => 'privacy:metadata:kupuhou_playback:timecreated',
        ], 'privacy:metadata:kupuhou_playback');

        $collection->add_database_table('kupuhou_progress', [
            'userid' => 'privacy:metadata:kupuhou_progress:userid',
            'stableid' => 'privacy:metadata:kupuhou_progress:stableid',
            'materialhash' => 'privacy:metadata:kupuhou_progress:materialhash',
            'firstmatched' => 'privacy:metadata:kupuhou_progress:firstmatched',
            'firstinteracted' => 'privacy:metadata:kupuhou_progress:firstinteracted',
            'timemodified' => 'privacy:metadata:kupuhou_progress:timemodified',
        ], 'privacy:metadata:kupuhou_progress');

        $collection->add_database_table('kupuhou_learner', [
            'userid' => 'privacy:metadata:kupuhou_learner:userid',
            'summaryunlocked' => 'privacy:metadata:kupuhou_learner:summaryunlocked',
            'completionmet' => 'privacy:metadata:kupuhou_learner:completionmet',
            'timemodified' => 'privacy:metadata:kupuhou_learner:timemodified',
        ], 'privacy:metadata:kupuhou_learner');

        $collection->add_database_table('kupuhou_version', [
            'publishedby' => 'privacy:metadata:kupuhou_version:publishedby',
            'versionnum' => 'privacy:metadata:kupuhou_version:versionnum',
            'timepublished' => 'privacy:metadata:kupuhou_version:timepublished',
        ], 'privacy:metadata:kupuhou_version');

        return $collection;
    }

    /**
     * Contexts in which the user has any session, answer, playback, progress or learner row, or published content.
     *
     * @param int $userid user id
     * @return contextlist
     */
    public static function get_contexts_for_userid(int $userid): contextlist {
        $contextlist = new contextlist();
        foreach (self::USER_TABLES as $table) {
            $sql = "SELECT ctx.id
                      FROM {context} ctx
                      JOIN {course_modules} cm ON cm.id = ctx.instanceid AND ctx.contextlevel = :contextlevel
                      JOIN {modules} m ON m.id = cm.module AND m.name = :modname
                      JOIN {{$table}} t ON t.kupuhouid = cm.instance
                     WHERE t.userid = :userid";
            $contextlist->add_from_sql($sql, [
                'contextlevel' => CONTEXT_MODULE,
                'modname' => 'kupuhou',
                'userid' => $userid,
            ]);
        }
        $sql = "SELECT ctx.id
                  FROM {context} ctx
                  JOIN {course_modules} cm ON cm.id = ctx.instanceid AND ctx.contextlevel = :contextlevel
                  JOIN {modules} m ON m.id = cm.module AND m.name = :modname
                  JOIN {kupuhou_version} v ON v.kupuhouid = cm.instance
                 WHERE v.publishedby = :userid";
        $contextlist->add_from_sql($sql, [
            'contextlevel' => CONTEXT_MODULE,
            'modname' => 'kupuhou',
            'userid' => $userid,
        ]);
        return $contextlist;
    }

    /**
     * Users who have data in a context.
     *
     * @param userlist $userlist the userlist to fill
     * @return void
     */
    public static function get_users_in_context(userlist $userlist) {
        $context = $userlist->get_context();
        if (!$context instanceof context_module) {
            return;
        }
        foreach (self::USER_TABLES as $table) {
            $sql = "SELECT t.userid
                      FROM {course_modules} cm
                      JOIN {modules} m ON m.id = cm.module AND m.name = :modname
                      JOIN {{$table}} t ON t.kupuhouid = cm.instance
                     WHERE cm.id = :cmid";
            $userlist->add_from_sql('userid', $sql, ['modname' => 'kupuhou', 'cmid' => $context->instanceid]);
        }
        $sql = "SELECT v.publishedby
                  FROM {course_modules} cm
                  JOIN {modules} m ON m.id = cm.module AND m.name = :modname
                  JOIN {kupuhou_version} v ON v.kupuhouid = cm.instance
                 WHERE cm.id = :cmid AND v.publishedby > 0";
        $userlist->add_from_sql('publishedby', $sql, ['modname' => 'kupuhou', 'cmid' => $context->instanceid]);
    }

    /**
     * Export the user's sessions (with each card and answer), playback, progress, learner state and the content
     * versions the user published.
     *
     * @param approved_contextlist $contextlist approved contexts
     * @return void
     */
    public static function export_user_data(approved_contextlist $contextlist) {
        global $DB;
        $user = $contextlist->get_user();
        $userid = (int) $user->id;
        foreach ($contextlist->get_contexts() as $context) {
            $kupuhouid = self::get_instanceid($context);
            if (!$kupuhouid) {
                continue;
            }
            [$words, $wordsbystable] = self::get_words($kupuhouid);
            $versionnums = $DB->get_records_menu('kupuhou_version', ['kupuhouid' => $kupuhouid], '', 'id, versionnum');

            $sessions = self::export_sessions($kupuhouid, $userid, $words, $wordsbystable, $versionnums);

            $playback = [];
            $conditions = ['kupuhouid' => $kupuhouid, 'userid' => $userid];
            $rows = $DB->get_records('kupuhou_playback', $conditions, 'timecreated ASC, id ASC');
            foreach ($rows as $row) {
                $playback[] = (object) [
                    'time' => transform::datetime($row->timecreated),
                    'where' => self::play_context_name((int) $row->playcontext),
                    'word' => self::word_of($words, $wordsbystable, (int) $row->cardid, (int) $row->stableid),
                    'autoplay' => transform::yesno($row->autoplay),
                ];
            }

            $cardprogress = [];
            $rows = $DB->get_records('kupuhou_progress', ['kupuhouid' => $kupuhouid, 'userid' => $userid], 'id ASC');
            foreach ($rows as $row) {
                $cardprogress[] = (object) [
                    'word' => self::word_of($words, $wordsbystable, 0, (int) $row->stableid),
                    'firstinteracted' => $row->firstinteracted ? transform::datetime($row->firstinteracted) : null,
                    'firstmatched' => $row->firstmatched ? transform::datetime($row->firstmatched) : null,
                    'timemodified' => transform::datetime($row->timemodified),
                ];
            }

            $learner = $DB->get_record('kupuhou_learner', ['kupuhouid' => $kupuhouid, 'userid' => $userid]);

            $published = [];
            $conditions = ['kupuhouid' => $kupuhouid, 'publishedby' => $userid];
            $rows = $DB->get_records('kupuhou_version', $conditions, 'versionnum ASC, id ASC');
            foreach ($rows as $row) {
                $published[] = (object) [
                    'contentversion' => (int) $row->versionnum,
                    'published' => $row->timepublished ? transform::datetime($row->timepublished) : null,
                    'cardcount' => (int) $row->cardcount,
                ];
            }

            if (!$sessions && !$playback && !$cardprogress && !$learner && !$published) {
                continue;
            }
            $data = helper::get_context_data($context, $user);
            helper::export_context_files($context, $user);
            writer::with_context($context)->export_data([], $data);
            if ($sessions) {
                writer::with_context($context)->export_data(
                    [get_string('privacy:path:sessions', 'mod_kupuhou')],
                    (object) ['sessions' => $sessions]
                );
            }
            if ($playback) {
                writer::with_context($context)->export_data(
                    [get_string('privacy:path:playback', 'mod_kupuhou')],
                    (object) ['count' => count($playback), 'playback' => $playback]
                );
            }
            if ($cardprogress || $learner) {
                writer::with_context($context)->export_data(
                    [get_string('privacy:path:progress', 'mod_kupuhou')],
                    (object) [
                        'summaryunlocked' => ($learner && $learner->summaryunlocked) ?
                            transform::datetime($learner->summaryunlocked) : null,
                        'completionmet' => ($learner && $learner->completionmet) ?
                            transform::datetime($learner->completionmet) : null,
                        'cards' => $cardprogress,
                    ]
                );
            }
            if ($published) {
                writer::with_context($context)->export_data(
                    [get_string('privacy:path:versions', 'mod_kupuhou')],
                    (object) ['versions' => $published]
                );
            }
        }
    }

    /**
     * The user's sessions in an activity, each with its cards in session order and the answers given on them.
     *
     * @param int $kupuhouid activity id
     * @param int $userid user id
     * @param string[] $words card id => word
     * @param string[] $wordsbystable stable id => word
     * @param array $versionnums version id => version number
     * @return stdClass[]
     */
    protected static function export_sessions(
        int $kupuhouid,
        int $userid,
        array $words,
        array $wordsbystable,
        array $versionnums
    ): array {
        global $DB;
        $exported = [];
        $sessions = $DB->get_records('kupuhou_session', ['kupuhouid' => $kupuhouid, 'userid' => $userid], 'id ASC');
        foreach ($sessions as $session) {
            $choices = $DB->get_records('kupuhou_choice', ['sessionid' => $session->id], 'presid, displayorder');
            $answers = [];
            $responses = $DB->get_records(
                'kupuhou_response',
                ['sessionid' => $session->id, 'userid' => $userid],
                'timecreated ASC, id ASC'
            );
            foreach ($responses as $response) {
                $choice = $choices[(int) $response->choiceid] ?? null;
                $answers[(int) $response->presid][] = (object) [
                    'time' => transform::datetime($response->timecreated),
                    'attempt' => (int) $response->attemptno,
                    'chosen' => $choice ? self::choice_label($choice, $wordsbystable) : null,
                    'correct' => transform::yesno($response->iscorrect),
                ];
            }
            $cards = [];
            foreach (engine::get_presentations((int) $session->id) as $pres) {
                $cards[] = (object) [
                    'position' => (int) $pres->position + 1,
                    'word' => self::word_of($words, $wordsbystable, (int) $pres->cardid, (int) $pres->stableid),
                    'firstseen' => $pres->firstseen ? transform::datetime($pres->firstseen) : null,
                    'attempts' => (int) $pres->attempts,
                    'incorrect' => (int) $pres->incorrect,
                    'firstanswercorrect' => (int) $pres->firstcorrect < 0 ? null : transform::yesno($pres->firstcorrect),
                    'matched' => $pres->matched ? transform::datetime($pres->matched) : null,
                    'attemptstomatch' => (int) $pres->attemptstomatch,
                    'skipped' => transform::yesno($pres->skipped),
                    'answers' => $answers[(int) $pres->id] ?? [],
                ];
            }
            $exported[] = (object) [
                'type' => self::session_type_name((int) $session->sessiontype),
                'status' => self::session_status_name((int) $session->status),
                'contentversion' => isset($versionnums[$session->versionid]) ? (int) $versionnums[$session->versionid] : null,
                'textsupport' => transform::yesno($session->textsupport),
                'started' => transform::datetime($session->timecreated),
                'lastaction' => transform::datetime($session->timemodified),
                'finished' => $session->timefinished ? transform::datetime($session->timefinished) : null,
                'position' => (int) $session->position + 1,
                'cardcount' => (int) $session->cardcount,
                'cards' => $cards,
            ];
        }
        return $exported;
    }

    /**
     * Delete every user's data in a context. The content versions stay, with no publisher recorded.
     *
     * @param context $context the context
     * @return void
     */
    public static function delete_data_for_all_users_in_context(context $context) {
        global $DB;
        $kupuhouid = self::get_instanceid($context);
        if (!$kupuhouid) {
            return;
        }
        $kupuhou = $DB->get_record('kupuhou', ['id' => $kupuhouid]);
        if ($kupuhou) {
            progress::delete_all_user_data($kupuhou);
        }
        $DB->set_field('kupuhou_version', 'publishedby', 0, ['kupuhouid' => $kupuhouid]);
    }

    /**
     * Delete one user's data in the approved contexts.
     *
     * @param approved_contextlist $contextlist approved contexts
     * @return void
     */
    public static function delete_data_for_user(approved_contextlist $contextlist) {
        $userid = (int) $contextlist->get_user()->id;
        foreach ($contextlist->get_contexts() as $context) {
            $kupuhouid = self::get_instanceid($context);
            if ($kupuhouid) {
                self::delete_user_data($kupuhouid, $userid);
            }
        }
    }

    /**
     * Delete the data of several users in one context.
     *
     * @param approved_userlist $userlist approved users
     * @return void
     */
    public static function delete_data_for_users(approved_userlist $userlist) {
        $kupuhouid = self::get_instanceid($userlist->get_context());
        if (!$kupuhouid) {
            return;
        }
        foreach ($userlist->get_userids() as $userid) {
            self::delete_user_data($kupuhouid, (int) $userid);
        }
    }

    /**
     * Delete everything one user recorded in one activity (sessions with their presentations, choices, answers and
     * playback; summary playback; progress; learner row). The content versions the user published stay, with no
     * publisher recorded. No event and no completion update: core's privacy subsystem deletes the completion data
     * itself.
     *
     * @param int $kupuhouid activity id
     * @param int $userid user id
     * @return void
     */
    protected static function delete_user_data(int $kupuhouid, int $userid): void {
        global $DB;
        $where = 'kupuhouid = ? AND userid = ?';
        $sessionids = $DB->get_fieldset_select('kupuhou_session', 'id', $where, [$kupuhouid, $userid]);
        engine::delete_sessions($sessionids);
        foreach (['kupuhou_playback', 'kupuhou_response', 'kupuhou_progress', 'kupuhou_learner'] as $table) {
            $DB->delete_records($table, ['kupuhouid' => $kupuhouid, 'userid' => $userid]);
        }
        $DB->set_field('kupuhou_version', 'publishedby', 0, ['kupuhouid' => $kupuhouid, 'publishedby' => $userid]);
    }

    /**
     * The activity id of a module context of this module, or 0.
     *
     * @param context $context the context
     * @return int
     */
    protected static function get_instanceid(context $context): int {
        if (!$context instanceof context_module) {
            return 0;
        }
        $cm = get_coursemodule_from_id('kupuhou', $context->instanceid, 0, false, IGNORE_MISSING);
        return $cm ? (int) $cm->instance : 0;
    }

    /**
     * The words of every card of an activity, by card id and by stable id (the newest card row wins).
     *
     * @param int $kupuhouid activity id
     * @return array [card id => word, stable id => word]
     */
    protected static function get_words(int $kupuhouid): array {
        global $DB;
        $byid = [];
        $bystable = [];
        foreach ($DB->get_records('kupuhou_card', ['kupuhouid' => $kupuhouid], 'id ASC', 'id, stableid, word') as $card) {
            $word = (string) $card->word;
            $byid[(int) $card->id] = $word;
            if ($word !== '') {
                $bystable[(int) $card->stableid] = $word;
            }
        }
        return [$byid, $bystable];
    }

    /**
     * The word of a card: of its own row when it still exists, else of the newest row with its stable id.
     *
     * @param string[] $words card id => word
     * @param string[] $wordsbystable stable id => word
     * @param int $cardid card id (0 = unknown)
     * @param int $stableid stable id (0 = unknown)
     * @return string|null
     */
    protected static function word_of(array $words, array $wordsbystable, int $cardid, int $stableid): ?string {
        if ($cardid && isset($words[$cardid]) && $words[$cardid] !== '') {
            return $words[$cardid];
        }
        return $wordsbystable[$stableid] ?? null;
    }

    /**
     * What a choice was, for the learner: its written word, else the word of the card the recording belongs to,
     * else its number on the card.
     *
     * @param stdClass $choice choice record
     * @param string[] $wordsbystable stable id => word
     * @return string
     */
    protected static function choice_label(stdClass $choice, array $wordsbystable): string {
        $label = trim((string) $choice->label);
        if ($label !== '') {
            return $label;
        }
        if (!empty($wordsbystable[(int) $choice->sourcestableid])) {
            return $wordsbystable[(int) $choice->sourcestableid];
        }
        return get_string('privacy:choicenumber', 'mod_kupuhou', (int) $choice->displayorder + 1);
    }

    /**
     * Name of a session type.
     *
     * @param int $type engine::TYPE_*
     * @return string
     */
    protected static function session_type_name(int $type): string {
        switch ($type) {
            case engine::TYPE_REVISION:
                return get_string('privacy:sessiontype:revision', 'mod_kupuhou');
            case engine::TYPE_PREVIEW:
                return get_string('privacy:sessiontype:preview', 'mod_kupuhou');
            default:
                return get_string('privacy:sessiontype:full', 'mod_kupuhou');
        }
    }

    /**
     * Name of a session status.
     *
     * @param int $status engine::STATUS_*
     * @return string
     */
    protected static function session_status_name(int $status): string {
        switch ($status) {
            case engine::STATUS_FINISHED:
                return get_string('privacy:sessionstatus:finished', 'mod_kupuhou');
            case engine::STATUS_ABANDONED:
                return get_string('privacy:sessionstatus:abandoned', 'mod_kupuhou');
            default:
                return get_string('privacy:sessionstatus:active', 'mod_kupuhou');
        }
    }

    /**
     * Name of a playback context.
     *
     * @param int $playcontext engine::PLAY_*
     * @return string
     */
    protected static function play_context_name(int $playcontext): string {
        switch ($playcontext) {
            case engine::PLAY_SECONDARY:
                return get_string('privacy:playcontext:secondary', 'mod_kupuhou');
            case engine::PLAY_SUMMARY:
                return get_string('privacy:playcontext:summary', 'mod_kupuhou');
            default:
                return get_string('privacy:playcontext:primary', 'mod_kupuhou');
        }
    }
}
