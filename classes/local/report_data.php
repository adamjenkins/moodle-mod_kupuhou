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
use moodle_exception;
use stdClass;

/**
 * Every metric of the staff reports, computed from the stored sessions, presentations, choices, responses and
 * playback starts (never from client totals).
 *
 * Scope rules (also given as field definitions on the page and in the CSV):
 * - Learners: users with an active enrolment and mod/kupuhou:practise, in the chosen group(s). Staff previews are
 *   never included.
 * - Version: the published version by default, one older version, or every version.
 * - Session type filter: applies to answer totals, attempts, skipped/unmatched, exposure, option selections and
 *   in-session playback. Recognition is always measured on full practice; revision measures always on revision;
 *   session counts are given per type; summary playback has no session.
 * - Dates: an answer, playback or exposure counts when its own time is in the range; a session when it started in
 *   the range. Initial recognition takes each learner's first full-practice answer to a card over all time and
 *   counts it only when that answer is in the range (a later answer is never reclassified as initial).
 * - A rate with an empty denominator is null (shown as "—"), never 0.
 *
 * @package    mod_kupuhou
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class report_data {
    /** @var string Completion: no recorded activity and not complete. */
    const COMPLETION_NOTSTARTED = 'notstarted';
    /** @var string Completion: activity recorded, not complete. */
    const COMPLETION_INPROGRESS = 'inprogress';
    /** @var string Completion: complete (by the rule, manually or by override). */
    const COMPLETION_COMPLETE = 'complete';
    /** @var string Completion tracking is off for the activity. */
    const COMPLETION_DISABLED = 'disabled';

    /** @var stdClass activity record */
    protected $kupuhou;
    /** @var stdClass course record */
    protected $course;
    /** @var \cm_info|stdClass course module */
    protected $cm;
    /** @var context_module module context */
    protected $context;
    /** @var report_filter filters */
    protected $filter;

    /** @var stdClass[]|null eligible learners, id => user */
    protected $learners = null;
    /** @var stdClass[]|null sessions in scope, id => session */
    protected $sessions = null;
    /** @var stdClass[]|null presentations of those sessions, id => pres */
    protected $pres = null;
    /** @var stdClass[]|null responses of those sessions, id => response, oldest first */
    protected $responses = null;
    /** @var stdClass[]|null playback starts, id => playback */
    protected $playbacks = null;
    /** @var stdClass[]|null cards of the versions in scope, id => card */
    protected $cards = null;
    /** @var stdClass[]|null every learner/card/version's first full-practice answer (no date filter) */
    protected $initialall = null;
    /** @var array|null completion */
    protected $completion = null;

    /**
     * Constructor.
     *
     * @param stdClass $kupuhou activity record
     * @param stdClass $course course record
     * @param \cm_info|stdClass $cm course module
     * @param context_module $context module context
     * @param report_filter $filter filters
     */
    public function __construct(stdClass $kupuhou, stdClass $course, $cm, context_module $context, report_filter $filter) {
        $this->kupuhou = $kupuhou;
        $this->course = $course;
        $this->cm = $cm;
        $this->context = $context;
        $this->filter = $filter;
    }

    /**
     * The filters.
     *
     * @return report_filter
     */
    public function get_filter(): report_filter {
        return $this->filter;
    }

    /**
     * The module context.
     *
     * @return context_module
     */
    public function get_context(): context_module {
        return $this->context;
    }

    // Loading.

    /**
     * SQL conditions on sessions (alias s) for the learners and versions in scope; staff previews excluded.
     *
     * @return array [SQL, named params]
     */
    protected function session_where(): array {
        global $DB;
        [$lsql, $params] = $this->filter->get_learner_sql($this->context);
        $where = "s.kupuhouid = :rkupuhouid AND s.sessiontype <> :rpreview AND s.userid IN ($lsql)";
        $params['rkupuhouid'] = $this->kupuhou->id;
        $params['rpreview'] = engine::TYPE_PREVIEW;
        $versionids = $this->filter->get_versionids();
        if ($versionids !== null) {
            if (!$versionids) {
                $where .= ' AND 1 = 0';
            } else {
                [$vsql, $vparams] = $DB->get_in_or_equal($versionids, SQL_PARAMS_NAMED, 'rver');
                $where .= " AND s.versionid $vsql";
                $params += $vparams;
            }
        }
        return [$where, $params];
    }

    /**
     * Eligible learners, in name order.
     *
     * @return stdClass[] id => user (id, username, email, idnumber, name fields)
     */
    public function get_learners(): array {
        global $DB;
        if ($this->learners === null) {
            [$lsql, $params] = $this->filter->get_learner_sql($this->context);
            $namefields = 'u.' . implode(', u.', \core_user\fields::get_name_fields());
            $this->learners = $DB->get_records_sql(
                "SELECT u.id, u.username, u.email, u.idnumber, $namefields
                   FROM {user} u
                  WHERE u.id IN ($lsql)
               ORDER BY u.lastname, u.firstname, u.id",
                $params
            );
        }
        return $this->learners;
    }

    /**
     * Sessions of the eligible learners in the versions in scope (every type except preview), oldest first.
     *
     * @return stdClass[] id => session
     */
    public function get_sessions(): array {
        global $DB;
        if ($this->sessions === null) {
            [$where, $params] = $this->session_where();
            $sql = "SELECT s.* FROM {kupuhou_session} s WHERE $where ORDER BY s.timecreated, s.id";
            $this->sessions = $DB->get_records_sql($sql, $params);
        }
        return $this->sessions;
    }

    /**
     * Presentations of those sessions.
     *
     * @return stdClass[] id => pres
     */
    protected function get_pres(): array {
        global $DB;
        if ($this->pres === null) {
            [$where, $params] = $this->session_where();
            $this->pres = $DB->get_records_sql(
                "SELECT p.*
                   FROM {kupuhou_pres} p
                   JOIN {kupuhou_session} s ON s.id = p.sessionid
                  WHERE $where
               ORDER BY p.sessionid, p.position",
                $params
            );
        }
        return $this->pres;
    }

    /**
     * Responses (accepted Submits) of those sessions, oldest first.
     *
     * @return stdClass[] id => response
     */
    protected function get_responses(): array {
        global $DB;
        if ($this->responses === null) {
            [$where, $params] = $this->session_where();
            $this->responses = $DB->get_records_sql(
                "SELECT r.*
                   FROM {kupuhou_response} r
                   JOIN {kupuhou_session} s ON s.id = r.sessionid
                  WHERE $where
               ORDER BY r.timecreated, r.id",
                $params
            );
        }
        return $this->responses;
    }

    /**
     * Playback starts: those in the sessions in scope, and summary playback of the eligible learners on cards of the
     * versions in scope.
     *
     * @return stdClass[] id => playback
     */
    protected function get_playbacks(): array {
        global $DB;
        if ($this->playbacks === null) {
            [$where, $params] = $this->session_where();
            $insession = $DB->get_records_sql(
                "SELECT pb.*
                   FROM {kupuhou_playback} pb
                   JOIN {kupuhou_session} s ON s.id = pb.sessionid
                  WHERE $where",
                $params
            );
            [$lsql, $params] = $this->filter->get_learner_sql($this->context);
            $sql = "SELECT pb.*
                      FROM {kupuhou_playback} pb
                     WHERE pb.kupuhouid = :rkupuhouid AND pb.sessionid = 0 AND pb.userid IN ($lsql)";
            $params['rkupuhouid'] = $this->kupuhou->id;
            $versionids = $this->filter->get_versionids();
            if ($versionids !== null) {
                if (!$versionids) {
                    $sql .= ' AND 1 = 0';
                } else {
                    [$vsql, $vparams] = $DB->get_in_or_equal($versionids, SQL_PARAMS_NAMED, 'rver');
                    $sql .= " AND pb.versionid $vsql";
                    $params += $vparams;
                }
            }
            $summary = $DB->get_records_sql($sql, $params);
            $this->playbacks = $insession + $summary;
        }
        return $this->playbacks;
    }

    /**
     * Cards of the versions in scope, newest version first, then in authored order.
     *
     * @return stdClass[] id => card (with versionnum)
     */
    public function get_cards(): array {
        global $DB;
        if ($this->cards === null) {
            $params = ['kupuhouid' => $this->kupuhou->id, 'draft' => content::STATUS_DRAFT];
            $sql = "SELECT c.*, v.versionnum
                      FROM {kupuhou_card} c
                      JOIN {kupuhou_version} v ON v.id = c.versionid
                     WHERE c.kupuhouid = :kupuhouid AND v.status <> :draft";
            $versionids = $this->filter->get_versionids();
            if ($versionids !== null) {
                if (!$versionids) {
                    $this->cards = [];
                    return $this->cards;
                }
                [$vsql, $vparams] = $DB->get_in_or_equal($versionids, SQL_PARAMS_NAMED, 'rver');
                $sql .= " AND c.versionid $vsql";
                $params += $vparams;
            }
            $this->cards = $DB->get_records_sql($sql . ' ORDER BY v.versionnum DESC, c.sortorder, c.id', $params);
        }
        return $this->cards;
    }

    /**
     * The session of a row, when it is in scope.
     *
     * @param int $sessionid session id
     * @return stdClass|null
     */
    protected function session(int $sessionid): ?stdClass {
        return $this->get_sessions()[$sessionid] ?? null;
    }

    /**
     * Whether a response counts in the session-type scope and the dates.
     *
     * @param stdClass $response response
     * @return bool
     */
    protected function response_in_scope(stdClass $response): bool {
        $session = $this->session((int) $response->sessionid);
        return $session && $this->filter->scope_includes((int) $session->sessiontype)
            && $this->filter->in_range((int) $response->timecreated);
    }

    /**
     * Whether a playback start counts: in the dates, and in the session-type scope unless it is summary playback.
     *
     * @param stdClass $playback playback
     * @return bool
     */
    protected function playback_in_scope(stdClass $playback): bool {
        if (!$this->filter->in_range((int) $playback->timecreated)) {
            return false;
        }
        if ((int) $playback->playcontext === engine::PLAY_SUMMARY) {
            return true;
        }
        $session = $this->session((int) $playback->sessionid);
        return $session && $this->filter->scope_includes((int) $session->sessiontype);
    }

    // Shared metrics.

    /**
     * A rate, or null when the denominator is empty.
     *
     * @param int|float $numerator numerator
     * @param int|float $denominator denominator
     * @return float|null 0..1
     */
    public static function rate($numerator, $denominator): ?float {
        return $denominator > 0 ? $numerator / $denominator : null;
    }

    /**
     * Every learner/card/version's first full-practice answer, over all time (unfinished sessions included).
     *
     * @return stdClass[] "userid/stableid/versionid" => (userid, stableid, versionid, correct, time, choiceid)
     */
    protected function initial_all(): array {
        if ($this->initialall === null) {
            $this->initialall = [];
            foreach ($this->get_responses() as $response) {
                $session = $this->session((int) $response->sessionid);
                if (!$session || (int) $session->sessiontype !== engine::TYPE_FULL) {
                    continue;
                }
                $key = $response->userid . '/' . $response->stableid . '/' . $session->versionid;
                if (!isset($this->initialall[$key])) {
                    $this->initialall[$key] = (object) [
                        'userid' => (int) $response->userid,
                        'stableid' => (int) $response->stableid,
                        'versionid' => (int) $session->versionid,
                        'correct' => (int) $response->iscorrect,
                        'time' => (int) $response->timecreated,
                        'choiceid' => (int) $response->choiceid,
                    ];
                }
            }
        }
        return $this->initialall;
    }

    /**
     * Initial first-attempt recognition pairs whose first answer is in the dates.
     *
     * @return stdClass[] key => pair
     */
    public function initial_pairs(): array {
        return array_filter($this->initial_all(), fn($pair) => $this->filter->in_range($pair->time));
    }

    /**
     * Initial recognition summary for a set of pairs.
     *
     * @param stdClass[] $pairs pairs
     * @return array ['right' => int, 'answered' => int, 'rate' => float|null]
     */
    protected static function summarise_pairs(array $pairs): array {
        $right = 0;
        foreach ($pairs as $pair) {
            $right += $pair->correct;
        }
        return ['right' => $right, 'answered' => count($pairs), 'rate' => self::rate($right, count($pairs))];
    }

    /**
     * Session first-attempt recognition by comparable full-session number: each learner's full sessions of a
     * version are numbered 1, 2, 3 ... in start order (every status), and for each number the first submissions
     * of the sessions that started in the dates are pooled. Revision sessions are never included.
     *
     * @param int|null $cardid limit to one card (row id), null for every card
     * @return array[] each ['number', 'sessions', 'answered', 'right', 'rate']
     */
    public function session_trend(?int $cardid = null): array {
        $numbers = [];
        $counter = [];
        foreach ($this->get_sessions() as $session) {
            if ((int) $session->sessiontype !== engine::TYPE_FULL) {
                continue;
            }
            $key = $session->userid . '/' . $session->versionid;
            $counter[$key] = ($counter[$key] ?? 0) + 1;
            $numbers[(int) $session->id] = $counter[$key];
        }
        $pres = $this->get_pres();
        $first = [];
        foreach ($this->get_responses() as $response) {
            if (!isset($first[(int) $response->presid])) {
                $first[(int) $response->presid] = $response;
            }
        }
        $points = [];
        foreach ($first as $presid => $response) {
            $sessionid = (int) $response->sessionid;
            if (!isset($numbers[$sessionid])) {
                continue;
            }
            $session = $this->session($sessionid);
            if (!$this->filter->in_range((int) $session->timecreated)) {
                continue;
            }
            if ($cardid !== null && (!isset($pres[$presid]) || (int) $pres[$presid]->cardid !== $cardid)) {
                continue;
            }
            $number = $numbers[$sessionid];
            $points[$number] = $points[$number] ?? ['number' => $number, 'sessions' => [], 'answered' => 0, 'right' => 0];
            $points[$number]['sessions'][$sessionid] = true;
            $points[$number]['answered']++;
            $points[$number]['right'] += (int) $response->iscorrect;
        }
        ksort($points);
        $result = [];
        foreach ($points as $point) {
            $point['sessions'] = count($point['sessions']);
            $point['rate'] = self::rate($point['right'], $point['answered']);
            $result[] = $point;
        }
        return $result;
    }

    /**
     * Users with any recorded learner activity in the activity (any version, any time): a session (not preview) or a
     * summary playback. Used to tell "not started" from "in progress".
     *
     * @return bool[] userid => true
     */
    protected function users_with_activity(): array {
        global $DB;
        $sessionwhere = 'kupuhouid = ? AND sessiontype <> ?';
        $ids = $DB->get_fieldset_select(
            'kupuhou_session',
            'DISTINCT userid',
            $sessionwhere,
            [$this->kupuhou->id, engine::TYPE_PREVIEW]
        );
        $playwhere = 'kupuhouid = ? AND sessionid = 0';
        $summaryids = $DB->get_fieldset_select('kupuhou_playback', 'DISTINCT userid', $playwhere, [$this->kupuhou->id]);
        $ids = array_merge($ids, $summaryids);
        return array_fill_keys(array_map('intval', $ids), true);
    }

    /**
     * Moodle completion of the eligible learners, read from core's completion records (never written here).
     *
     * @return array ['enabled' => bool, 'users' => [userid => ['state' => COMPLETION_*, 'time' => int,
     *      'override' => bool]]]
     */
    public function get_completion(): array {
        global $CFG, $DB;
        if ($this->completion !== null) {
            return $this->completion;
        }
        require_once($CFG->libdir . '/completionlib.php');
        $info = new \completion_info($this->course);
        $enabled = $info->is_enabled($this->cm) != COMPLETION_TRACKING_NONE;
        $users = [];
        $rows = [];
        if ($enabled) {
            [$lsql, $params] = $this->filter->get_learner_sql($this->context);
            $params['rcmid'] = $this->cm->id;
            $rows = $DB->get_records_sql(
                "SELECT cmc.userid, cmc.completionstate, cmc.overrideby, cmc.timemodified
                   FROM {course_modules_completion} cmc
                  WHERE cmc.coursemoduleid = :rcmid AND cmc.userid IN ($lsql)",
                $params
            );
        }
        $active = $enabled ? $this->users_with_activity() : [];
        foreach ($this->get_learners() as $userid => $user) {
            if (!$enabled) {
                $users[$userid] = ['state' => self::COMPLETION_DISABLED, 'time' => 0, 'override' => false];
                continue;
            }
            $row = $rows[$userid] ?? null;
            $complete = $row && in_array((int) $row->completionstate, [COMPLETION_COMPLETE, COMPLETION_COMPLETE_PASS], true);
            if ($complete) {
                $users[$userid] = ['state' => self::COMPLETION_COMPLETE, 'time' => (int) $row->timemodified,
                    'override' => !empty($row->overrideby)];
            } else {
                $users[$userid] = ['state' => isset($active[$userid]) ? self::COMPLETION_INPROGRESS
                    : self::COMPLETION_NOTSTARTED, 'time' => 0, 'override' => $row && !empty($row->overrideby)];
            }
        }
        $this->completion = ['enabled' => $enabled, 'users' => $users];
        return $this->completion;
    }

    /**
     * Learners who participated in the dates: at least one submitted answer or one playback start that was not
     * autoplay (primary, secondary or summary). Loading a page alone is not participation.
     *
     * @return bool[] userid => true
     */
    public function get_participants(): array {
        $participants = [];
        foreach ($this->get_responses() as $response) {
            if ($this->filter->in_range((int) $response->timecreated)) {
                $participants[(int) $response->userid] = true;
            }
        }
        foreach ($this->get_playbacks() as $playback) {
            if (!$playback->autoplay && $this->filter->in_range((int) $playback->timecreated)) {
                $participants[(int) $playback->userid] = true;
            }
        }
        return $participants;
    }

    /**
     * Playback counts by context.
     *
     * @param callable|null $match extra condition on a playback row
     * @return array ['primary', 'primaryauto', 'secondary', 'summary']
     */
    protected function playback_counts(?callable $match = null): array {
        $counts = ['primary' => 0, 'primaryauto' => 0, 'secondary' => 0, 'summary' => 0];
        foreach ($this->get_playbacks() as $playback) {
            if (!$this->playback_in_scope($playback) || ($match && !$match($playback))) {
                continue;
            }
            switch ((int) $playback->playcontext) {
                case engine::PLAY_PRIMARY:
                    $counts['primary']++;
                    if ($playback->autoplay) {
                        $counts['primaryauto']++;
                    }
                    break;
                case engine::PLAY_SECONDARY:
                    $counts['secondary']++;
                    break;
                case engine::PLAY_SUMMARY:
                    $counts['summary']++;
                    break;
            }
        }
        return $counts;
    }

    // Views.

    /**
     * The activity overview (7a).
     *
     * @return array
     */
    public function overview(): array {
        $learners = $this->get_learners();
        $eligible = count($learners);
        $participants = $this->get_participants();
        $participating = count($participants);

        $completion = $this->get_completion();
        $states = [self::COMPLETION_NOTSTARTED => 0, self::COMPLETION_INPROGRESS => 0, self::COMPLETION_COMPLETE => 0];
        $overridden = 0;
        foreach ($completion['users'] as $state) {
            if ($state['state'] === self::COMPLETION_DISABLED) {
                continue;
            }
            $states[$state['state']]++;
            if ($state['state'] === self::COMPLETION_COMPLETE && $state['override']) {
                $overridden++;
            }
        }

        $sessions = ['fullstarted' => 0, 'fullfinished' => 0, 'fullabandoned' => 0, 'fullactive' => 0,
            'revisionstarted' => 0, 'revisionfinished' => 0];
        $finishedbyparticipants = 0;
        foreach ($this->get_sessions() as $session) {
            if (!$this->filter->in_range((int) $session->timecreated)) {
                continue;
            }
            $status = (int) $session->status;
            if ((int) $session->sessiontype === engine::TYPE_FULL) {
                $sessions['fullstarted']++;
                if ($status === engine::STATUS_FINISHED) {
                    $sessions['fullfinished']++;
                    if (isset($participants[(int) $session->userid])) {
                        $finishedbyparticipants++;
                    }
                } else if ($status === engine::STATUS_ABANDONED) {
                    $sessions['fullabandoned']++;
                } else {
                    $sessions['fullactive']++;
                }
            } else if ((int) $session->sessiontype === engine::TYPE_REVISION) {
                $sessions['revisionstarted']++;
                if ($status === engine::STATUS_FINISHED) {
                    $sessions['revisionfinished']++;
                }
            }
        }

        $answers = 0;
        $correct = 0;
        foreach ($this->get_responses() as $response) {
            if ($this->response_in_scope($response)) {
                $answers++;
                $correct += (int) $response->iscorrect;
            }
        }

        return [
            'eligible' => $eligible,
            'participating' => $participating,
            'participationrate' => self::rate($participating, $eligible),
            'completionenabled' => $completion['enabled'],
            'completion' => $states,
            'completionoverridden' => $overridden,
            'sessions' => $sessions,
            'avgfinished' => self::rate($finishedbyparticipants, $participating),
            'answers' => $answers,
            'correct' => $correct,
            'incorrect' => $answers - $correct,
            'initial' => self::summarise_pairs($this->initial_pairs()),
            'trend' => $this->session_trend(),
            'playback' => $this->playback_counts(),
        ];
    }

    /**
     * The card report (7b): one row per card and version.
     *
     * @return array[] rows
     */
    public function cards(): array {
        $cards = $this->get_cards();
        $bykey = [];
        foreach ($cards as $card) {
            $bykey[$card->versionid . '/' . $card->stableid] = (int) $card->id;
        }
        $blank = ['exposed' => [], 'answered' => [], 'correct' => 0, 'incorrect' => 0, 'matchedpairs' => 0,
            'attemptstomatch' => 0, 'nosuccess' => 0, 'skipped' => 0, 'unmatched' => 0, 'revisionlearners' => [],
            'revisionpres' => 0, 'revisioncleared' => 0, 'initial' => []];
        $stats = [];
        foreach ($cards as $card) {
            $stats[(int) $card->id] = $blank;
        }
        $pres = $this->get_pres();
        foreach ($pres as $row) {
            $cardid = (int) $row->cardid;
            $session = $this->session((int) $row->sessionid);
            if (!isset($stats[$cardid]) || !$session) {
                continue;
            }
            $type = (int) $session->sessiontype;
            $revisioninrange = $type === engine::TYPE_REVISION && $row->attempts > 0
                && $this->filter->in_range((int) $session->timecreated);
            if ($revisioninrange) {
                $stats[$cardid]['revisionlearners'][(int) $session->userid] = true;
                $stats[$cardid]['revisionpres']++;
                if ($row->matched && (int) $row->incorrect === 0) {
                    $stats[$cardid]['revisioncleared']++;
                }
            }
            $counted = $this->filter->scope_includes($type) && $row->firstseen
                && $this->filter->in_range((int) $row->firstseen);
            if (!$counted) {
                continue;
            }
            $stats[$cardid]['exposed'][(int) $session->userid] = true;
            if ($row->matched) {
                $stats[$cardid]['matchedpairs']++;
                $stats[$cardid]['attemptstomatch'] += (int) $row->attemptstomatch;
            } else {
                $stats[$cardid]['unmatched']++;
                if ($row->attempts > 0) {
                    $stats[$cardid]['nosuccess']++;
                }
            }
            if ($row->skipped && (int) $row->attempts === 0) {
                $stats[$cardid]['skipped']++;
            }
        }
        foreach ($this->get_responses() as $response) {
            $row = $pres[(int) $response->presid] ?? null;
            if (!$row || !isset($stats[(int) $row->cardid]) || !$this->response_in_scope($response)) {
                continue;
            }
            $cardid = (int) $row->cardid;
            $stats[$cardid]['answered'][(int) $response->userid] = true;
            if ($response->iscorrect) {
                $stats[$cardid]['correct']++;
            } else {
                $stats[$cardid]['incorrect']++;
            }
        }
        foreach ($this->initial_pairs() as $pair) {
            $cardid = $bykey[$pair->versionid . '/' . $pair->stableid] ?? 0;
            if ($cardid) {
                $stats[$cardid]['initial'][] = $pair;
            }
        }
        $plays = [];
        foreach ($this->get_playbacks() as $playback) {
            if (!$this->playback_in_scope($playback) || !isset($stats[(int) $playback->cardid])) {
                continue;
            }
            $cardid = (int) $playback->cardid;
            $plays[$cardid] = $plays[$cardid] ?? [engine::PLAY_PRIMARY => 0, engine::PLAY_SECONDARY => 0,
                engine::PLAY_SUMMARY => 0];
            $plays[$cardid][(int) $playback->playcontext]++;
        }

        $rows = [];
        foreach ($cards as $card) {
            $cardid = (int) $card->id;
            $stat = $stats[$cardid];
            $submissions = $stat['correct'] + $stat['incorrect'];
            $initial = self::summarise_pairs($stat['initial']);
            $rows[] = [
                'cardid' => $cardid,
                'stableid' => (int) $card->stableid,
                'cardkey' => (string) $card->cardkey,
                'word' => (string) $card->word,
                'alttext' => (string) $card->alttext,
                'versionid' => (int) $card->versionid,
                'versionnum' => (int) $card->versionnum,
                'exposed' => count($stat['exposed']),
                'answered' => count($stat['answered']),
                'initialright' => $initial['right'],
                'initialanswered' => $initial['answered'],
                'initialrate' => $initial['rate'],
                'correct' => $stat['correct'],
                'incorrect' => $stat['incorrect'],
                'submissions' => $submissions,
                'correctrate' => self::rate($stat['correct'], $submissions),
                'incorrectrate' => self::rate($stat['incorrect'], $submissions),
                'matchedpairs' => $stat['matchedpairs'],
                'avgattempts' => self::rate($stat['attemptstomatch'], $stat['matchedpairs']),
                'nosuccess' => $stat['nosuccess'],
                'skipped' => $stat['skipped'],
                'unmatched' => $stat['unmatched'],
                'playprimary' => $plays[$cardid][engine::PLAY_PRIMARY] ?? 0,
                'playsecondary' => $plays[$cardid][engine::PLAY_SECONDARY] ?? 0,
                'playsummary' => $plays[$cardid][engine::PLAY_SUMMARY] ?? 0,
                'revisionlearners' => count($stat['revisionlearners']),
                'revisionpres' => $stat['revisionpres'],
                'revisioncleared' => $stat['revisioncleared'],
                'revisionrate' => self::rate($stat['revisioncleared'], $stat['revisionpres']),
            ];
        }
        return $rows;
    }

    /**
     * The key that identifies an option across sessions and versions: the authored option's stable id, the source
     * card of a generated distractor, or the correct recording of an automatic card.
     *
     * @param stdClass $choice choice row
     * @return string
     */
    public static function option_key(stdClass $choice): string {
        $kind = (int) $choice->kind;
        if ($kind === engine::KIND_OPTION) {
            return 'o' . (int) $choice->optionstableid;
        }
        if ($kind === engine::KIND_DISTRACTOR) {
            return 'd' . (int) $choice->sourcestableid;
        }
        return 'c' . $kind;
    }

    /**
     * The card drill-down: answer distribution per option, with exposure as the denominator.
     *
     * @param int $cardid card row id (must be in a version in scope)
     * @return array ['card' => stdClass, 'options' => array[], 'submissions' => int, 'firstresponses' => int,
     *      'ratherthan' => array[], 'trend' => array[], 'playback' => array]
     */
    public function card_detail(int $cardid): array {
        global $DB;
        $cards = $this->get_cards();
        if (!isset($cards[$cardid])) {
            throw new moodle_exception('report_cardnotfound', 'mod_kupuhou');
        }
        $card = $cards[$cardid];
        [$where, $params] = $this->session_where();
        $params['rcardid'] = $cardid;
        $choices = $DB->get_records_sql(
            "SELECT c.*, p.firstseen, p.attempts AS presattempts, s.sessiontype, s.userid
               FROM {kupuhou_choice} c
               JOIN {kupuhou_pres} p ON p.id = c.presid
               JOIN {kupuhou_session} s ON s.id = c.sessionid
              WHERE $where AND p.cardid = :rcardid
           ORDER BY c.id",
            $params
        );
        $options = [];
        $keyofchoice = [];
        foreach ($choices as $choice) {
            $key = self::option_key($choice);
            $keyofchoice[(int) $choice->id] = $key;
            if (!isset($options[$key])) {
                $options[$key] = [
                    'key' => $key,
                    'kind' => (int) $choice->kind,
                    'optionstableid' => (int) $choice->optionstableid,
                    'sourcestableid' => (int) $choice->sourcestableid,
                    'label' => '',
                    'iscorrect' => (int) $choice->iscorrect,
                    'presented' => 0,
                    'firstexposures' => 0,
                    'firstselections' => 0,
                    'firstlearners' => [],
                    'selections' => 0,
                    'plays' => 0,
                ];
            }
            if ((string) $choice->label !== '') {
                $options[$key]['label'] = (string) $choice->label;
            }
            $counted = $this->filter->scope_includes((int) $choice->sessiontype) && $choice->firstseen
                && $this->filter->in_range((int) $choice->firstseen);
            if (!$counted) {
                continue;
            }
            $options[$key]['presented']++;
            if ($choice->presattempts > 0) {
                $options[$key]['firstexposures']++;
            }
        }
        $pres = $this->get_pres();
        $submissions = 0;
        $firstresponses = 0;
        foreach ($this->get_responses() as $response) {
            $row = $pres[(int) $response->presid] ?? null;
            if (!$row || (int) $row->cardid !== $cardid || !$this->response_in_scope($response)) {
                continue;
            }
            $key = $keyofchoice[(int) $response->choiceid] ?? null;
            if ($key === null) {
                continue;
            }
            $submissions++;
            $options[$key]['selections']++;
            if ((int) $response->attemptno === 1) {
                $firstresponses++;
                $options[$key]['firstselections']++;
                $options[$key]['firstlearners'][(int) $response->userid] = true;
            }
        }
        foreach ($this->get_playbacks() as $playback) {
            if ((int) $playback->playcontext !== engine::PLAY_SECONDARY || !$this->playback_in_scope($playback)) {
                continue;
            }
            $key = $keyofchoice[(int) $playback->choiceid] ?? null;
            if ($key !== null) {
                $options[$key]['plays']++;
            }
        }
        $correctlabel = '';
        foreach ($options as $key => $option) {
            if ($option['label'] === '') {
                $unnamedid = $option['optionstableid'] ?: $option['sourcestableid'];
                $options[$key]['label'] = get_string('report_optionunnamed', 'mod_kupuhou', $unnamedid);
            }
            $options[$key]['firstlearners'] = count($option['firstlearners']);
            $options[$key]['firstrate'] = self::rate($option['firstselections'], $option['firstexposures']);
            $options[$key]['selectionshare'] = self::rate($option['selections'], $submissions);
            if ($option['iscorrect'] && $correctlabel === '') {
                $correctlabel = $options[$key]['label'];
            }
        }
        uasort($options, function ($a, $b) {
            return [$b['iscorrect'], $b['presented'], $a['label']] <=> [$a['iscorrect'], $a['presented'], $b['label']];
        });
        $ratherthan = [];
        foreach ($options as $option) {
            if (!$option['iscorrect'] && $option['firstlearners'] > 0) {
                $ratherthan[] = ['option' => $option['label'], 'correct' => $correctlabel,
                    'learners' => $option['firstlearners'], 'exposures' => $option['firstexposures'],
                    'rate' => $option['firstrate']];
            }
        }
        $playback = $this->playback_counts(fn($pb) => (int) $pb->cardid === $cardid);
        return [
            'card' => $card,
            'options' => array_values($options),
            'submissions' => $submissions,
            'firstresponses' => $firstresponses,
            'ratherthan' => $ratherthan,
            'trend' => $this->session_trend($cardid),
            'playback' => $playback,
            'initial' => self::summarise_pairs(array_filter(
                $this->initial_pairs(),
                fn($pair) => $pair->stableid === (int) $card->stableid && $pair->versionid === (int) $card->versionid
            )),
        ];
    }

    /**
     * The learner roster (7c): every eligible learner, with or without activity.
     *
     * @return array[] rows, in name order
     */
    public function learners(): array {
        $learners = $this->get_learners();
        $completion = $this->get_completion();
        $blank = ['first' => 0, 'last' => 0, 'fullstarted' => 0, 'fullfinished' => 0, 'revisionstarted' => 0,
            'revisionfinished' => 0, 'visited' => [], 'attempted' => [], 'matched' => [], 'correct' => 0, 'incorrect' => 0,
            'initial' => [], 'latest' => null, 'primary' => 0, 'secondary' => 0, 'summary' => 0];
        $stats = array_fill_keys(array_keys($learners), $blank);
        $touch = function (int $userid, int $time) use (&$stats) {
            if (!isset($stats[$userid]) || !$this->filter->in_range($time)) {
                return;
            }
            if (!$stats[$userid]['first'] || $time < $stats[$userid]['first']) {
                $stats[$userid]['first'] = $time;
            }
            $stats[$userid]['last'] = max($stats[$userid]['last'], $time);
        };
        foreach ($this->get_sessions() as $session) {
            $userid = (int) $session->userid;
            if (!isset($stats[$userid]) || !$this->filter->in_range((int) $session->timecreated)) {
                continue;
            }
            $finished = (int) $session->status === engine::STATUS_FINISHED;
            if ((int) $session->sessiontype === engine::TYPE_FULL) {
                $stats[$userid]['fullstarted']++;
                $stats[$userid]['fullfinished'] += $finished ? 1 : 0;
                if ($finished) {
                    $latest = $stats[$userid]['latest'];
                    $newer = !$latest || [(int) $session->timefinished, (int) $session->id]
                        > [(int) $latest->timefinished, (int) $latest->id];
                    if ($newer) {
                        $stats[$userid]['latest'] = $session;
                    }
                }
            } else {
                $stats[$userid]['revisionstarted']++;
                $stats[$userid]['revisionfinished'] += $finished ? 1 : 0;
            }
        }
        $pres = $this->get_pres();
        $latestids = [];
        foreach ($stats as $userid => $stat) {
            if ($stat['latest']) {
                $latestids[(int) $stat['latest']->id] = $userid;
            }
        }
        $latest = [];
        foreach ($pres as $row) {
            $session = $this->session((int) $row->sessionid);
            if (!$session || !isset($stats[(int) $session->userid])) {
                continue;
            }
            $userid = (int) $session->userid;
            if (isset($latestids[(int) $row->sessionid])) {
                $latest[$userid] = $latest[$userid] ?? ['answered' => 0, 'right' => 0, 'cards' => 0];
                $latest[$userid]['cards']++;
                if ((int) $row->firstcorrect >= 0) {
                    $latest[$userid]['answered']++;
                    $latest[$userid]['right'] += (int) $row->firstcorrect;
                }
            }
            if (!$this->filter->scope_includes((int) $session->sessiontype)) {
                continue;
            }
            if ($row->firstseen && $this->filter->in_range((int) $row->firstseen)) {
                $stats[$userid]['visited'][(int) $row->stableid] = true;
            }
            if ($row->matched && $this->filter->in_range((int) $row->matched)) {
                $stats[$userid]['matched'][(int) $row->stableid] = true;
            }
        }
        foreach ($this->get_responses() as $response) {
            $userid = (int) $response->userid;
            $touch($userid, (int) $response->timecreated);
            if (!isset($stats[$userid]) || !$this->response_in_scope($response)) {
                continue;
            }
            $stats[$userid]['attempted'][(int) $response->stableid] = true;
            if ($response->iscorrect) {
                $stats[$userid]['correct']++;
            } else {
                $stats[$userid]['incorrect']++;
            }
        }
        foreach ($this->get_playbacks() as $playback) {
            $userid = (int) $playback->userid;
            $touch($userid, (int) $playback->timecreated);
            if (!isset($stats[$userid]) || !$this->playback_in_scope($playback)) {
                continue;
            }
            $context = [engine::PLAY_PRIMARY => 'primary', engine::PLAY_SECONDARY => 'secondary',
                engine::PLAY_SUMMARY => 'summary'][(int) $playback->playcontext] ?? null;
            if ($context) {
                $stats[$userid][$context]++;
            }
        }
        foreach ($this->initial_pairs() as $pair) {
            if (isset($stats[$pair->userid])) {
                $stats[$pair->userid]['initial'][] = $pair;
            }
        }
        $total = count(array_unique(array_map(fn($card) => (int) $card->stableid, $this->get_cards())));

        $rows = [];
        foreach ($learners as $userid => $user) {
            $stat = $stats[$userid];
            $initial = self::summarise_pairs($stat['initial']);
            $last = $latest[$userid] ?? null;
            $difficult = progress::difficult_words($this->kupuhou, (int) $userid);
            $state = $completion['users'][$userid];
            $rows[] = [
                'userid' => (int) $userid,
                'user' => $user,
                'first' => $stat['first'],
                'last' => $stat['last'],
                'completion' => $state['state'],
                'completiontime' => $state['time'],
                'completionoverride' => $state['override'],
                'fullstarted' => $stat['fullstarted'],
                'fullfinished' => $stat['fullfinished'],
                'revisionstarted' => $stat['revisionstarted'],
                'revisionfinished' => $stat['revisionfinished'],
                'totalcards' => $total,
                'visited' => count($stat['visited']),
                'attempted' => count($stat['attempted']),
                'matched' => count($stat['matched']),
                'initialright' => $initial['right'],
                'initialanswered' => $initial['answered'],
                'initialrate' => $initial['rate'],
                'latestright' => $last ? $last['right'] : null,
                'latestanswered' => $last ? $last['answered'] : null,
                'latestcards' => $last ? $last['cards'] : null,
                'latestrate' => $last ? self::rate($last['right'], $last['answered']) : null,
                'correct' => $stat['correct'],
                'incorrect' => $stat['incorrect'],
                'difficult' => count($difficult['stableids']),
                'playprimary' => $stat['primary'],
                'playsecondary' => $stat['secondary'],
                'playsummary' => $stat['summary'],
            ];
        }
        return $rows;
    }

    /**
     * One learner's history (7c drill-down): every full and revision session in the versions and dates in scope
     * (the session type filter does not hide sessions here), with each card's displayed choices, submissions and
     * playback starts.
     *
     * @param int $userid learner (must be eligible for the viewer)
     * @return array ['user' => stdClass, 'sessions' => array[], 'summaryplays' => int]
     */
    public function learner_detail(int $userid): array {
        global $DB;
        $learners = $this->get_learners();
        if (!isset($learners[$userid])) {
            throw new moodle_exception('report_notlearner', 'mod_kupuhou');
        }
        $sessions = array_filter($this->get_sessions(), fn($s) => (int) $s->userid === $userid
            && $this->filter->in_range((int) $s->timecreated));
        $result = ['user' => $learners[$userid], 'sessions' => [], 'summaryplays' => 0];
        foreach ($this->get_playbacks() as $playback) {
            $summaryplay = (int) $playback->userid === $userid && (int) $playback->playcontext === engine::PLAY_SUMMARY
                && $this->filter->in_range((int) $playback->timecreated);
            if ($summaryplay) {
                $result['summaryplays']++;
            }
        }
        if (!$sessions) {
            return $result;
        }
        $sessionids = array_keys($sessions);
        [$insql, $params] = $DB->get_in_or_equal($sessionids, SQL_PARAMS_NAMED);
        $choices = [];
        $choicerows = $DB->get_records_select('kupuhou_choice', "sessionid $insql", $params, 'presid, displayorder, id');
        foreach ($choicerows as $choice) {
            $choices[(int) $choice->presid][] = $choice;
        }
        $pres = array_filter($this->get_pres(), fn($p) => isset($sessions[(int) $p->sessionid]));
        $cardids = array_unique(array_map(fn($p) => (int) $p->cardid, $pres));
        $cards = $cardids ? $DB->get_records_list('kupuhou_card', 'id', $cardids, '', 'id, stableid, cardkey, word') : [];
        $responses = [];
        foreach ($this->get_responses() as $response) {
            if (isset($sessions[(int) $response->sessionid])) {
                $responses[(int) $response->presid][] = $response;
            }
        }
        $plays = [];
        foreach ($this->get_playbacks() as $playback) {
            if (isset($sessions[(int) $playback->sessionid])) {
                $presid = (int) $playback->presid;
                $plays[$presid] = $plays[$presid] ?? [engine::PLAY_PRIMARY => 0, engine::PLAY_SECONDARY => 0];
                if (isset($plays[$presid][(int) $playback->playcontext])) {
                    $plays[$presid][(int) $playback->playcontext]++;
                }
            }
        }
        $versions = $this->filter->get_versions();
        $letters = content::choice_labels();
        $bysession = [];
        foreach ($pres as $row) {
            $card = $cards[(int) $row->cardid] ?? null;
            $choicesout = [];
            $letterof = [];
            foreach ($choices[(int) $row->id] ?? [] as $index => $choice) {
                $letterof[(int) $choice->id] = $letters[$index] ?? (string) ($index + 1);
                $choicesout[] = [
                    'choiceid' => (int) $choice->id,
                    'letter' => $letterof[(int) $choice->id],
                    'label' => (string) $choice->label,
                    'kind' => (int) $choice->kind,
                    'iscorrect' => (bool) $choice->iscorrect,
                ];
            }
            $submitted = [];
            foreach ($responses[(int) $row->id] ?? [] as $response) {
                $submitted[] = [
                    'letter' => $letterof[(int) $response->choiceid] ?? '?',
                    'iscorrect' => (bool) $response->iscorrect,
                    'attemptno' => (int) $response->attemptno,
                    'time' => (int) $response->timecreated,
                ];
            }
            $bysession[(int) $row->sessionid][] = [
                'presid' => (int) $row->id,
                'number' => (int) $row->position + 1,
                'stableid' => (int) $row->stableid,
                'cardkey' => $card ? (string) $card->cardkey : '',
                'word' => $card ? (string) $card->word : '',
                'choices' => $choicesout,
                'responses' => $submitted,
                'firstcorrect' => (int) $row->firstcorrect,
                'attempts' => (int) $row->attempts,
                'playprimary' => $plays[(int) $row->id][engine::PLAY_PRIMARY] ?? 0,
                'playsecondary' => $plays[(int) $row->id][engine::PLAY_SECONDARY] ?? 0,
                // Skipped means left without any answer; an attempted but unmatched card is not skipped.
                'skipped' => $row->skipped && (int) $row->attempts === 0,
                'firstseen' => (int) $row->firstseen,
                'matched' => (int) $row->matched,
            ];
        }
        foreach ($sessions as $session) {
            $result['sessions'][] = [
                'sessionid' => (int) $session->id,
                'sessiontype' => (int) $session->sessiontype,
                'status' => (int) $session->status,
                'versionnum' => isset($versions[(int) $session->versionid])
                    ? (int) $versions[(int) $session->versionid]->versionnum : 0,
                'textsupport' => (bool) $session->textsupport,
                'timecreated' => (int) $session->timecreated,
                'timefinished' => (int) $session->timefinished,
                'cards' => $bysession[(int) $session->id] ?? [],
            ];
        }
        return $result;
    }

    /**
     * Raw event rows: one per accepted Submit in scope, oldest first, with the choices shown on the card.
     *
     * @return array[] rows (userid, sessionid, sessiontype, versionnum, stableid, cardkey, word, position, shown,
     *      selected, selectedlabel, correctletter, iscorrect, attemptno, time)
     */
    public function events(): array {
        global $DB;
        $responses = array_filter($this->get_responses(), fn($r) => $this->response_in_scope($r));
        if (!$responses) {
            return [];
        }
        [$where, $params] = $this->session_where();
        $choices = [];
        $rs = $DB->get_recordset_sql(
            "SELECT c.id, c.presid, c.displayorder, c.label, c.iscorrect
               FROM {kupuhou_choice} c
               JOIN {kupuhou_session} s ON s.id = c.sessionid
              WHERE $where
           ORDER BY c.presid, c.displayorder, c.id",
            $params
        );
        foreach ($rs as $choice) {
            $choices[(int) $choice->presid][] = $choice;
        }
        $rs->close();
        $pres = $this->get_pres();
        $cards = $DB->get_records('kupuhou_card', ['kupuhouid' => $this->kupuhou->id], '', 'id, stableid, cardkey, word');
        $versions = $this->filter->get_versions();
        $letters = content::choice_labels();
        $rows = [];
        foreach ($responses as $response) {
            $session = $this->session((int) $response->sessionid);
            $row = $pres[(int) $response->presid] ?? null;
            $card = $row ? ($cards[(int) $row->cardid] ?? null) : null;
            $shown = [];
            $selected = '';
            $selectedlabel = '';
            $correctletter = '';
            foreach ($choices[(int) $response->presid] ?? [] as $index => $choice) {
                $letter = $letters[$index] ?? (string) ($index + 1);
                $shown[] = $letter . ': ' . (string) $choice->label;
                if ((int) $choice->id === (int) $response->choiceid) {
                    $selected = $letter;
                    $selectedlabel = (string) $choice->label;
                }
                if ($choice->iscorrect && $correctletter === '') {
                    $correctletter = $letter;
                }
            }
            $rows[] = [
                'userid' => (int) $response->userid,
                'sessionid' => (int) $response->sessionid,
                'sessiontype' => (int) $session->sessiontype,
                'versionnum' => isset($versions[(int) $session->versionid])
                    ? (int) $versions[(int) $session->versionid]->versionnum : 0,
                'stableid' => (int) $response->stableid,
                'cardkey' => $card ? (string) $card->cardkey : '',
                'word' => $card ? (string) $card->word : '',
                'position' => $row ? (int) $row->position + 1 : 0,
                'shown' => implode(' | ', $shown),
                'selected' => $selected,
                'selectedlabel' => $selectedlabel,
                'correctletter' => $correctletter,
                'iscorrect' => (int) $response->iscorrect,
                'attemptno' => (int) $response->attemptno,
                'time' => (int) $response->timecreated,
            ];
        }
        return $rows;
    }
}
