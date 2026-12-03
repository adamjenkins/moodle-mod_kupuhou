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

namespace mod_kupuhou\local;

use context_module;
use stdClass;

/**
 * Learner progress: per-card matches and interactions, completion, difficult words, the learner's own summary and
 * authorised resets.
 *
 * Completion mapping across versions: a learner's match is stored against the card's stable id AND its material
 * hash ({@see content::material_hash()}). A card counts as matched in the current version only when the learner
 * matched a version of it with the same material hash, so changing a card's recordings or answer needs a new
 * match, while fixing its text or image does not. Cards are never credited by text or position.
 *
 * Completion once earned is kept ({@see self::COMPLETION_MET}): further practice and content changes do not
 * revoke it unless staff publish with the "re-evaluate" policy or reset the learner.
 *
 * @package    mod_kupuhou
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class progress {
    /** @var int Completion rule: none. */
    const RULE_NONE = 0;
    /** @var int Completion rule: every card matched at least once. */
    const RULE_ALLMATCHED = 1;
    /** @var int Completion rule: every card interacted with. */
    const RULE_INTERACTED = 2;
    /** @var int Completion rule: summary reached after a full session. */
    const RULE_SUMMARY = 3;

    /**
     * Record that the learner answered or matched a card.
     *
     * Only a submitted answer counts for the "answer every card" rule: playing a recording does not.
     *
     * @param stdClass $kupuhou activity record
     * @param int $userid user
     * @param int $cardid card row id (its version's material hash is used)
     * @param bool $matched a correct answer
     * @param bool $answered a submitted answer (any)
     * @return void
     */
    public static function record_card_activity(
        stdClass $kupuhou,
        int $userid,
        int $cardid,
        bool $matched,
        bool $answered
    ): void {
        global $DB;
        $card = $DB->get_record('kupuhou_card', ['id' => $cardid], 'id, stableid, materialhash');
        if (!$card || (string) $card->materialhash === '') {
            return;
        }
        $now = time();
        $key = ['kupuhouid' => $kupuhou->id, 'userid' => $userid, 'stableid' => $card->stableid,
            'materialhash' => $card->materialhash];
        $row = $DB->get_record('kupuhou_progress', $key);
        if (!$row) {
            $row = (object) ($key + ['firstmatched' => 0, 'firstinteracted' => 0, 'timemodified' => $now]);
            try {
                $row->id = $DB->insert_record('kupuhou_progress', $row);
            } catch (\dml_write_exception $e) {
                $row = $DB->get_record('kupuhou_progress', $key, '*', MUST_EXIST);
            }
        }
        $update = [];
        if ($answered && !$row->firstinteracted) {
            $update['firstinteracted'] = $now;
        }
        if ($matched && !$row->firstmatched) {
            $update['firstmatched'] = $now;
        }
        if ($update) {
            $update['id'] = $row->id;
            $update['timemodified'] = $now;
            $DB->update_record('kupuhou_progress', (object) $update);
        }
    }

    /**
     * The learner's row of per-activity state, created when missing.
     *
     * @param stdClass $kupuhou activity record
     * @param int $userid user
     * @return stdClass
     */
    public static function get_learner(stdClass $kupuhou, int $userid): stdClass {
        global $DB;
        $row = $DB->get_record('kupuhou_learner', ['kupuhouid' => $kupuhou->id, 'userid' => $userid]);
        if ($row) {
            return $row;
        }
        $row = (object) ['kupuhouid' => $kupuhou->id, 'userid' => $userid, 'summaryunlocked' => 0, 'completionmet' => 0,
            'timemodified' => time()];
        try {
            $row->id = $DB->insert_record('kupuhou_learner', $row);
        } catch (\dml_write_exception $e) {
            $row = $DB->get_record('kupuhou_learner', ['kupuhouid' => $kupuhou->id, 'userid' => $userid], '*', MUST_EXIST);
        }
        return $row;
    }

    /**
     * Whether the learner has unlocked the summary (finished a full session once).
     *
     * @param stdClass $kupuhou activity record
     * @param int $userid user
     * @return bool
     */
    public static function summary_unlocked(stdClass $kupuhou, int $userid): bool {
        global $DB;
        return (bool) $DB->get_field('kupuhou_learner', 'summaryunlocked', ['kupuhouid' => $kupuhou->id,
            'userid' => $userid]);
    }

    /**
     * Unlock the summary after the first finished full session.
     *
     * @param stdClass $kupuhou activity record
     * @param int $userid user
     * @return void
     */
    public static function unlock_summary(stdClass $kupuhou, int $userid): void {
        global $DB;
        $row = self::get_learner($kupuhou, $userid);
        if (!$row->summaryunlocked) {
            $DB->update_record('kupuhou_learner', (object) ['id' => $row->id, 'summaryunlocked' => time(),
                'timemodified' => time()]);
        }
    }

    /**
     * Whether the learner meets the activity's custom completion rule now.
     *
     * @param stdClass $kupuhou activity record
     * @param int $userid user
     * @return bool
     */
    public static function rule_met(stdClass $kupuhou, int $userid): bool {
        global $DB;
        $mode = (int) $kupuhou->completionmode;
        if ($mode === self::RULE_NONE) {
            return false;
        }
        $version = content::get_current_version($kupuhou);
        if (!$version) {
            return false;
        }
        if ($mode === self::RULE_SUMMARY) {
            return self::summary_unlocked($kupuhou, $userid);
        }
        $cards = content::get_cards((int) $version->id);
        if (!$cards) {
            return false;
        }
        $field = $mode === self::RULE_ALLMATCHED ? 'firstmatched' : 'firstinteracted';
        $done = [];
        foreach (
            $DB->get_records_select(
                'kupuhou_progress',
                "kupuhouid = ? AND userid = ? AND $field > 0",
                [$kupuhou->id, $userid],
                '',
                'id, stableid, materialhash'
            ) as $row
        ) {
            $done[$row->stableid . '/' . $row->materialhash] = true;
        }
        foreach ($cards as $card) {
            if (!isset($done[$card->stableid . '/' . $card->materialhash])) {
                return false;
            }
        }
        return true;
    }

    /**
     * The completion state of the custom rule, remembering a met rule.
     *
     * @param stdClass $kupuhou activity record
     * @param int $userid user
     * @return bool complete
     */
    public static function completion_state(stdClass $kupuhou, int $userid): bool {
        global $DB;
        if ((int) $kupuhou->completionmode === self::RULE_NONE) {
            return false;
        }
        $met = $DB->get_field('kupuhou_learner', 'completionmet', ['kupuhouid' => $kupuhou->id, 'userid' => $userid]);
        if ($met) {
            return true;
        }
        if (!self::rule_met($kupuhou, $userid)) {
            return false;
        }
        $row = self::get_learner($kupuhou, $userid);
        $DB->update_record('kupuhou_learner', (object) ['id' => $row->id, 'completionmet' => time(),
            'timemodified' => time()]);
        return true;
    }

    /**
     * Ask core completion to re-check the learner (core calls our custom completion class).
     *
     * @param stdClass $kupuhou activity record
     * @param context_module $context module context
     * @param int $userid user
     * @return void
     */
    public static function update_completion(stdClass $kupuhou, context_module $context, int $userid): void {
        global $CFG;
        if ((int) $kupuhou->completionmode === self::RULE_NONE) {
            return;
        }
        require_once($CFG->libdir . '/completionlib.php');
        [$course, $cm] = get_course_and_cm_from_instance($kupuhou->id, 'kupuhou');
        $completion = new \completion_info($course);
        if ($completion->is_enabled($cm) == COMPLETION_TRACKING_AUTOMATIC) {
            $completion->update_state($cm, COMPLETION_UNKNOWN, $userid);
        }
    }

    /**
     * Re-evaluate completion for every learner with data (the "re-evaluate" publication policy, or a changed rule).
     * This can take completion away from learners who no longer meet the rule; staff choose it explicitly.
     *
     * @param stdClass $kupuhou activity record
     * @param context_module $context module context
     * @return void
     */
    public static function reevaluate_all(stdClass $kupuhou, context_module $context): void {
        global $DB, $CFG;
        $DB->set_field('kupuhou_learner', 'completionmet', 0, ['kupuhouid' => $kupuhou->id]);
        require_once($CFG->libdir . '/completionlib.php');
        [$course, $cm] = get_course_and_cm_from_instance($kupuhou->id, 'kupuhou');
        $completion = new \completion_info($course);
        if ($completion->is_enabled($cm) != COMPLETION_TRACKING_AUTOMATIC) {
            return;
        }
        $userids = $DB->get_fieldset_select('kupuhou_learner', 'userid', 'kupuhouid = ?', [$kupuhou->id]);
        $userids = array_merge($userids, $DB->get_fieldset_select(
            'course_modules_completion',
            'userid',
            'coursemoduleid = ?',
            [$cm->id]
        ));
        foreach (array_unique(array_map('intval', $userids)) as $userid) {
            $completion->update_state($cm, COMPLETION_UNKNOWN, $userid);
        }
    }

    /**
     * The learner's difficult words: cards with an incorrect answer, or without a match, in the newest finished
     * full session of the published version, minus cards cleared in a finished revision session since then
     * (matched there with no incorrect answer).
     *
     * @param stdClass $kupuhou activity record
     * @param int $userid user
     * @return array ['baseline' => session|null, 'stableids' => int[], 'unfinished' => bool (an unfinished full
     *      session exists)]
     */
    public static function difficult_words(stdClass $kupuhou, int $userid): array {
        global $DB;
        $result = ['baseline' => null, 'stableids' => [], 'unfinished' => false];
        $version = content::get_current_version($kupuhou);
        if (!$version) {
            return $result;
        }
        $result['unfinished'] = $DB->record_exists('kupuhou_session', ['kupuhouid' => $kupuhou->id, 'userid' => $userid,
            'sessiontype' => engine::TYPE_FULL, 'status' => engine::STATUS_ACTIVE]);
        $baselines = $DB->get_records('kupuhou_session', [
            'kupuhouid' => $kupuhou->id,
            'userid' => $userid,
            'versionid' => $version->id,
            'sessiontype' => engine::TYPE_FULL,
            'status' => engine::STATUS_FINISHED,
        ], 'timefinished DESC, id DESC', '*', 0, 1);
        if (!$baselines) {
            return $result;
        }
        $baseline = reset($baselines);
        $result['baseline'] = $baseline;
        $pending = [];
        foreach (engine::get_presentations((int) $baseline->id) as $pres) {
            if ($pres->incorrect > 0 || !$pres->matched) {
                $pending[(int) $pres->stableid] = true;
            }
        }
        if (!$pending) {
            return $result;
        }
        $sql = "SELECT p.id, p.stableid, p.matched, p.incorrect
                  FROM {kupuhou_pres} p
                  JOIN {kupuhou_session} s ON s.id = p.sessionid
                 WHERE s.kupuhouid = :kupuhouid AND s.userid = :userid AND s.sessiontype = :type
                       AND s.status = :status AND s.basesessionid = :base";
        $rows = $DB->get_records_sql($sql, ['kupuhouid' => $kupuhou->id, 'userid' => $userid,
            'type' => engine::TYPE_REVISION, 'status' => engine::STATUS_FINISHED, 'base' => $baseline->id]);
        foreach ($rows as $row) {
            if ($row->matched && (int) $row->incorrect === 0) {
                unset($pending[(int) $row->stableid]);
            }
        }
        $result['stableids'] = array_keys($pending);
        return $result;
    }

    /**
     * The learner's own simple progress summary.
     *
     * @param stdClass $kupuhou activity record
     * @param int $userid user
     * @return array ['total', 'practised', 'matched', 'torevisit', 'trend' => [['label', 'rate', 'answered']]]
     */
    public static function learner_summary(stdClass $kupuhou, int $userid): array {
        global $DB;
        $summary = ['total' => 0, 'practised' => 0, 'matched' => 0, 'torevisit' => 0, 'trend' => []];
        $version = content::get_current_version($kupuhou);
        if (!$version) {
            return $summary;
        }
        $cards = content::get_cards((int) $version->id);
        $summary['total'] = count($cards);
        $stableids = array_map(fn($c) => (int) $c->stableid, $cards);
        if (!$stableids) {
            return $summary;
        }
        [$insql, $params] = $DB->get_in_or_equal($stableids, SQL_PARAMS_NAMED);
        $params += ['kupuhouid' => $kupuhou->id, 'userid' => $userid, 'preview' => engine::TYPE_PREVIEW];
        $summary['practised'] = (int) $DB->count_records_sql(
            "SELECT COUNT(DISTINCT r.stableid)
               FROM {kupuhou_response} r
               JOIN {kupuhou_session} s ON s.id = r.sessionid
              WHERE r.kupuhouid = :kupuhouid AND r.userid = :userid AND s.sessiontype <> :preview
                    AND r.stableid $insql",
            $params
        );
        $done = [];
        foreach (
            $DB->get_records_select(
                'kupuhou_progress',
                'kupuhouid = ? AND userid = ? AND firstmatched > 0',
                [$kupuhou->id, $userid],
                '',
                'id, stableid, materialhash'
            ) as $row
        ) {
            $done[$row->stableid . '/' . $row->materialhash] = true;
        }
        foreach ($cards as $card) {
            if (isset($done[$card->stableid . '/' . $card->materialhash])) {
                $summary['matched']++;
            }
        }
        if (!empty($kupuhou->enablerevision)) {
            $summary['torevisit'] = count(self::difficult_words($kupuhou, $userid)['stableids']);
        }
        $sessions = $DB->get_records(
            'kupuhou_session',
            ['kupuhouid' => $kupuhou->id, 'userid' => $userid,
            'versionid' => $version->id, 'sessiontype' => engine::TYPE_FULL, 'status' => engine::STATUS_FINISHED],
            'timefinished DESC, id DESC',
            '*',
            0,
            5
        );
        $trend = [];
        foreach (array_reverse($sessions) as $session) {
            $answered = 0;
            $right = 0;
            foreach (engine::get_presentations((int) $session->id) as $pres) {
                if ((int) $pres->firstcorrect >= 0) {
                    $answered++;
                    $right += (int) $pres->firstcorrect;
                }
            }
            if ($answered > 0) {
                $trend[] = ['answered' => $answered, 'right' => $right, 'rate' => (int) round(100 * $right / $answered)];
            }
        }
        if (count($trend) >= 2) {
            foreach ($trend as $index => $point) {
                $trend[$index]['label'] = get_string('trendsession', 'mod_kupuhou', $index + 1);
            }
            $summary['trend'] = $trend;
        }
        return $summary;
    }

    /**
     * Delete everything one learner recorded in an activity (authorised individual reset). Completion is then
     * re-checked, so the activity's completion rule is no longer met.
     *
     * @param stdClass $kupuhou activity record
     * @param context_module $context module context
     * @param int $userid user
     * @return void
     */
    public static function reset_user(stdClass $kupuhou, context_module $context, int $userid): void {
        global $DB;
        $sessionids = $DB->get_fieldset_select(
            'kupuhou_session',
            'id',
            'kupuhouid = ? AND userid = ?',
            [$kupuhou->id, $userid]
        );
        engine::delete_sessions($sessionids);
        $DB->delete_records('kupuhou_playback', ['kupuhouid' => $kupuhou->id, 'userid' => $userid]);
        $DB->delete_records('kupuhou_response', ['kupuhouid' => $kupuhou->id, 'userid' => $userid]);
        $DB->delete_records('kupuhou_progress', ['kupuhouid' => $kupuhou->id, 'userid' => $userid]);
        $DB->delete_records('kupuhou_learner', ['kupuhouid' => $kupuhou->id, 'userid' => $userid]);
        self::update_completion($kupuhou, $context, $userid);
        \mod_kupuhou\event\progress_reset::create([
            'objectid' => $kupuhou->id,
            'context' => $context,
            'relateduserid' => $userid,
        ])->trigger();
    }

    /**
     * Delete every learner's data in an activity (course reset, activity-level reset). Staff previews go too.
     *
     * @param stdClass $kupuhou activity record
     * @return void
     */
    public static function delete_all_user_data(stdClass $kupuhou): void {
        global $DB;
        $sessionids = $DB->get_fieldset_select('kupuhou_session', 'id', 'kupuhouid = ?', [$kupuhou->id]);
        engine::delete_sessions($sessionids);
        foreach (['kupuhou_playback', 'kupuhou_response', 'kupuhou_progress', 'kupuhou_learner'] as $table) {
            $DB->delete_records($table, ['kupuhouid' => $kupuhou->id]);
        }
    }
}
