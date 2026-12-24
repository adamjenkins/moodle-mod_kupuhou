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

use stdClass;

/**
 * The rows of every report CSV: a metadata block (report, activity, export time, filters, denominators), the data
 * with a header row, and a field definitions block.
 *
 * Anonymised exports carry no names, usernames, emails or Moodle ids (user or session): learners are "Learner 1",
 * "Learner 2" ... numbered in a random order for each export, sessions are numbered per learner, times are given
 * as dates only, and the card image descriptions (free text) are left out.
 *
 * @package    mod_kupuhou
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class report_export {
    /** @var report_data report data */
    protected $data;
    /** @var stdClass activity record */
    protected $kupuhou;
    /** @var bool anonymised export */
    protected $anonymised;
    /** @var string[] pseudonyms of this export, userid => "Learner N" */
    protected $pseudonyms = [];
    /** @var string column key the page is sorted by, '' = default order */
    protected $sort;
    /** @var bool descending */
    protected $desc;

    /**
     * Constructor.
     *
     * @param report_data $data report data
     * @param stdClass $kupuhou activity record
     * @param bool $anonymised anonymised export
     * @param string $sort column key to sort cards, options or learners by, as on the page ('' = default order). The
     *      anonymised roster keeps its random order: in name order it would show who is who.
     * @param bool $desc descending
     */
    public function __construct(
        report_data $data,
        stdClass $kupuhou,
        bool $anonymised = false,
        string $sort = '',
        bool $desc = false
    ) {
        $this->data = $data;
        $this->kupuhou = $kupuhou;
        $this->anonymised = $anonymised;
        $this->sort = $sort;
        $this->desc = $desc;
    }

    /**
     * A rate as a whole percentage, or "—" when there is no denominator.
     *
     * @param float|null $rate 0..1
     * @return string
     */
    public static function percent(?float $rate): string {
        return $rate === null ? '—' : round(100 * $rate) . '%';
    }

    /**
     * A number with one decimal, or "—".
     *
     * @param float|null $value value
     * @return string
     */
    public static function decimal(?float $value): string {
        return $value === null ? '—' : format_float($value, 1);
    }

    /**
     * A time: date and time, or the date only in an anonymised export; empty for none.
     *
     * @param int $time timestamp
     * @return string
     */
    protected function time(int $time): string {
        if (!$time) {
            return '';
        }
        return userdate($time, $this->anonymised ? '%Y-%m-%d' : '%Y-%m-%d %H:%M', 99, false);
    }

    /**
     * Pseudonyms for this export: "Learner 1", "Learner 2" ... given in a random order.
     *
     * @param int[] $userids learners
     * @return string[] userid => pseudonym
     */
    public function assign_pseudonyms(array $userids): array {
        $userids = array_values(array_unique(array_map('intval', $userids)));
        shuffle($userids);
        $this->pseudonyms = [];
        foreach ($userids as $index => $userid) {
            $this->pseudonyms[$userid] = get_string('report_pseudonym', 'mod_kupuhou', $index + 1);
        }
        return $this->pseudonyms;
    }

    /**
     * The number in a pseudonym, for sorting.
     *
     * @param int $userid learner
     * @return int
     */
    protected function pseudonym_order(int $userid): int {
        $index = array_search($userid, array_keys($this->pseudonyms), true);
        return $index === false ? PHP_INT_MAX : $index;
    }

    /**
     * Column headers.
     *
     * @param string[] $keys column keys
     * @return string[]
     */
    protected static function headers(array $keys): array {
        return array_map(fn($key) => get_string('report_col_' . $key, 'mod_kupuhou'), $keys);
    }

    /**
     * The metadata block.
     *
     * @param string $title report title
     * @return array[] rows
     */
    protected function metadata(string $title): array {
        $filter = $this->data->get_filter();
        $rows = [
            [get_string('report_meta_report', 'mod_kupuhou'), $title],
            [get_string('report_meta_activity', 'mod_kupuhou'), format_string(
                $this->kupuhou->name,
                true,
                ['context' => $this->data->get_context(), 'escape' => false]
            )],
            [get_string('report_meta_exported', 'mod_kupuhou'), $this->time(time())],
            [get_string('report_meta_anonymised', 'mod_kupuhou'), get_string($this->anonymised ? 'yes' : 'no')],
        ];
        foreach ($filter->describe() as $item) {
            $rows[] = [$item['label'], $item['value']];
        }
        $rows[] = [get_string('report_eligible', 'mod_kupuhou'), count($this->data->get_learners())];
        $rows[] = [get_string('report_meta_scope', 'mod_kupuhou'), get_string('report_scopenote', 'mod_kupuhou')];
        if ($filter->has_dates()) {
            $rows[] = [get_string('report_meta_dates', 'mod_kupuhou'), get_string('report_datesnote', 'mod_kupuhou')];
        }
        $rows[] = [];
        return $rows;
    }

    /**
     * The field definitions block, for the columns that have a definition.
     *
     * @param string[] $keys column keys
     * @return array[] rows
     */
    protected static function definitions(array $keys): array {
        $manager = get_string_manager();
        $rows = [[], [get_string('report_definitions', 'mod_kupuhou')],
            [get_string('report_col_field', 'mod_kupuhou'), get_string('report_col_definition', 'mod_kupuhou')]];
        foreach (array_unique($keys) as $key) {
            if ($manager->string_exists('report_def_' . $key, 'mod_kupuhou')) {
                $rows[] = [get_string('report_col_' . $key, 'mod_kupuhou'), get_string('report_def_' . $key, 'mod_kupuhou')];
            }
        }
        return $rows;
    }

    /**
     * Learner identity cells.
     *
     * @param stdClass $user user record
     * @return array
     */
    protected function identity(stdClass $user): array {
        if ($this->anonymised) {
            return [$this->pseudonyms[(int) $user->id] ?? get_string('report_pseudonym', 'mod_kupuhou', '?')];
        }
        return [(int) $user->id, fullname($user), (string) $user->username, (string) $user->email];
    }

    /**
     * Identity column keys.
     *
     * @return string[]
     */
    protected function identity_keys(): array {
        return $this->anonymised ? ['learner'] : ['userid', 'fullname', 'username', 'email'];
    }

    /**
     * The overview export.
     *
     * @return array[] rows
     */
    public function overview(): array {
        $o = $this->data->overview();
        $keys = ['measure', 'value', 'count', 'outof'];
        $rows = $this->metadata(get_string('report_viewoverview', 'mod_kupuhou'));
        $rows[] = self::headers($keys);
        $add = function (string $measure, $value, $count = '', $outof = '') use (&$rows) {
            $rows[] = [get_string($measure, 'mod_kupuhou'), $value, $count, $outof];
        };
        $add('report_eligible', $o['eligible']);
        $add('report_participating', self::percent($o['participationrate']), $o['participating'], $o['eligible']);
        if ($o['completionenabled']) {
            foreach ($o['completion'] as $state => $count) {
                $add(
                    'report_completion_' . $state,
                    self::percent(report_data::rate($count, $o['eligible'])),
                    $count,
                    $o['eligible']
                );
            }
            $add('report_completionoverridden', $o['completionoverridden']);
        } else {
            $add('report_completion', get_string('report_completion_disabled', 'mod_kupuhou'));
        }
        foreach ($o['sessions'] as $key => $count) {
            $add('report_sessions_' . $key, $count);
        }
        $add('report_avgfinished', self::decimal($o['avgfinished']), $o['sessions']['fullfinished'], $o['participating']);
        $add('report_answers', $o['answers']);
        $add('report_answerscorrect', $o['correct'], $o['correct'], $o['answers']);
        $add('report_answersincorrect', $o['incorrect'], $o['incorrect'], $o['answers']);
        $add('report_initial', self::percent($o['initial']['rate']), $o['initial']['right'], $o['initial']['answered']);
        foreach ($o['trend'] as $point) {
            $rows[] = [get_string('report_trendpoint', 'mod_kupuhou', $point),
                self::percent($point['rate']), $point['right'], $point['answered']];
        }
        $add('report_playprimary', $o['playback']['primary']);
        $add(
            'report_playprimaryauto',
            $o['playback']['primaryauto'],
            $o['playback']['primaryauto'],
            $o['playback']['primary']
        );
        $add('report_playsecondary', $o['playback']['secondary']);
        $add('report_playsummary', $o['playback']['summary']);
        $defs = ['participating', 'completion', 'avgfinished', 'answers', 'initial', 'trend', 'playback'];
        $rows = array_merge($rows, [[], [get_string('report_definitions', 'mod_kupuhou')]]);
        foreach ($defs as $def) {
            $rows[] = [get_string('report_overviewdef_' . $def . '_label', 'mod_kupuhou'),
                get_string('report_overviewdef_' . $def, 'mod_kupuhou')];
        }
        return $rows;
    }

    /**
     * Column keys of the card export.
     *
     * @return string[]
     */
    public function card_keys(): array {
        $keys = ['stableid', 'cardkey', 'word', 'alttext', 'version', 'exposed', 'answered', 'initialright',
            'initialanswered', 'initialrate', 'correct', 'incorrect', 'submissions', 'correctrate', 'incorrectrate',
            'avgattempts', 'matchedpairs', 'nosuccess', 'skipped', 'unmatched', 'playprimary', 'playsecondary',
            'playsummary', 'revisionlearners', 'revisionpres', 'revisioncleared', 'revisionrate'];
        return $this->anonymised ? array_values(array_diff($keys, ['alttext'])) : $keys;
    }

    /**
     * The card report export.
     *
     * @return array[] rows
     */
    public function cards(): array {
        $keys = $this->card_keys();
        $rows = $this->metadata(get_string('report_viewcards', 'mod_kupuhou'));
        $rows[] = self::headers($keys);
        foreach (report_sort::cards($this->sort, $this->desc)->apply($this->data->cards()) as $card) {
            $values = [
                'stableid' => $card['stableid'],
                'cardkey' => $card['cardkey'],
                'word' => $card['word'],
                'alttext' => $card['alttext'],
                'version' => $card['versionnum'],
                'exposed' => $card['exposed'],
                'answered' => $card['answered'],
                'initialright' => $card['initialright'],
                'initialanswered' => $card['initialanswered'],
                'initialrate' => self::percent($card['initialrate']),
                'correct' => $card['correct'],
                'incorrect' => $card['incorrect'],
                'submissions' => $card['submissions'],
                'correctrate' => self::percent($card['correctrate']),
                'incorrectrate' => self::percent($card['incorrectrate']),
                'avgattempts' => self::decimal($card['avgattempts']),
                'matchedpairs' => $card['matchedpairs'],
                'nosuccess' => $card['nosuccess'],
                'skipped' => $card['skipped'],
                'unmatched' => $card['unmatched'],
                'playprimary' => $card['playprimary'],
                'playsecondary' => $card['playsecondary'],
                'playsummary' => $card['playsummary'],
                'revisionlearners' => $card['revisionlearners'],
                'revisionpres' => $card['revisionpres'],
                'revisioncleared' => $card['revisioncleared'],
                'revisionrate' => self::percent($card['revisionrate']),
            ];
            $rows[] = array_map(fn($key) => $values[$key], $keys);
        }
        return array_merge($rows, self::definitions($keys));
    }

    /**
     * Label of a choice kind.
     *
     * @param int $kind engine::KIND_*
     * @return string
     */
    public static function kind_label(int $kind): string {
        $names = [engine::KIND_OPTION => 'option', engine::KIND_PRIMARY => 'primary', engine::KIND_ALT => 'alt',
            engine::KIND_DISTRACTOR => 'distractor'];
        return get_string('report_kind_' . ($names[$kind] ?? 'option'), 'mod_kupuhou');
    }

    /**
     * The card drill-down export.
     *
     * @param int $cardid card row id
     * @return array[] rows
     */
    public function card(int $cardid): array {
        $detail = $this->data->card_detail($cardid);
        $card = $detail['card'];
        $rows = $this->metadata(get_string('report_viewcard', 'mod_kupuhou'));
        $rows[] = [get_string('report_col_word', 'mod_kupuhou'), (string) $card->word];
        $rows[] = [get_string('report_col_stableid', 'mod_kupuhou'), (int) $card->stableid];
        $rows[] = [get_string('report_col_version', 'mod_kupuhou'), (int) $card->versionnum];
        $rows[] = [get_string('report_initial', 'mod_kupuhou'), self::percent($detail['initial']['rate']),
            $detail['initial']['right'], $detail['initial']['answered']];
        $rows[] = [];
        $keys = ['option', 'kind', 'iscorrect', 'presented', 'firstexposures', 'firstselections', 'firstlearners',
            'firstrate', 'selections', 'selectionshare', 'plays'];
        $rows[] = self::headers($keys);
        foreach (report_sort::options($this->sort, $this->desc)->apply($detail['options']) as $option) {
            $rows[] = [
                $option['label'],
                self::kind_label($option['kind']),
                get_string($option['iscorrect'] ? 'yes' : 'no'),
                $option['presented'],
                $option['firstexposures'],
                $option['firstselections'],
                $option['firstlearners'],
                self::percent($option['firstrate']),
                $option['selections'],
                self::percent($option['selectionshare']),
                $option['plays'],
            ];
        }
        $rows[] = [];
        $trendkeys = ['sessionnumber', 'sessions', 'initialright', 'initialanswered', 'rate'];
        $rows[] = self::headers($trendkeys);
        foreach ($detail['trend'] as $point) {
            $rows[] = [$point['number'], $point['sessions'], $point['right'], $point['answered'],
                self::percent($point['rate'])];
        }
        return array_merge($rows, self::definitions(array_merge($keys, $trendkeys)));
    }

    /**
     * Label of a completion state.
     *
     * @param string $state report_data::COMPLETION_*
     * @return string
     */
    public static function completion_label(string $state): string {
        return get_string('report_completion_' . $state, 'mod_kupuhou');
    }

    /**
     * Column keys of the learner roster export.
     *
     * @return string[]
     */
    public function learner_keys(): array {
        return array_merge($this->identity_keys(), ['first', 'last', 'completion', 'completiontime',
            'completionoverride', 'fullstarted', 'fullfinished', 'revisionstarted', 'revisionfinished', 'totalcards',
            'visited', 'attempted', 'matched', 'initialright', 'initialanswered', 'initialrate', 'latestright',
            'latestanswered', 'latestcards', 'latestrate', 'correct', 'incorrect', 'difficult', 'playprimary',
            'playsecondary', 'playsummary']);
    }

    /**
     * The learner roster export.
     *
     * @return array[] rows
     */
    public function learners(): array {
        $rows = $this->data->learners();
        if ($this->anonymised) {
            $this->assign_pseudonyms(array_column($rows, 'userid'));
            usort($rows, fn($a, $b) => $this->pseudonym_order($a['userid']) <=> $this->pseudonym_order($b['userid']));
        } else {
            $rows = report_sort::learners($this->sort, $this->desc)->apply($rows);
        }
        $keys = $this->learner_keys();
        $out = $this->metadata(get_string('report_viewlearners', 'mod_kupuhou'));
        $out[] = self::headers($keys);
        foreach ($rows as $row) {
            $out[] = array_merge($this->identity($row['user']), [
                $this->time($row['first']),
                $this->time($row['last']),
                self::completion_label($row['completion']),
                $this->time($row['completiontime']),
                get_string($row['completionoverride'] ? 'yes' : 'no'),
                $row['fullstarted'],
                $row['fullfinished'],
                $row['revisionstarted'],
                $row['revisionfinished'],
                $row['totalcards'],
                $row['visited'],
                $row['attempted'],
                $row['matched'],
                $row['initialright'],
                $row['initialanswered'],
                self::percent($row['initialrate']),
                $row['latestright'] ?? '—',
                $row['latestanswered'] ?? '—',
                $row['latestcards'] ?? '—',
                self::percent($row['latestrate']),
                $row['correct'],
                $row['incorrect'],
                $row['difficult'],
                $row['playprimary'],
                $row['playsecondary'],
                $row['playsummary'],
            ]);
        }
        return array_merge($out, self::definitions($keys));
    }

    /**
     * Labels of session types and statuses.
     *
     * @param int $type engine::TYPE_*
     * @return string
     */
    public static function session_type_label(int $type): string {
        return get_string($type === engine::TYPE_REVISION ? 'report_typerevision' : 'report_typefull', 'mod_kupuhou');
    }

    /**
     * Label of a session status.
     *
     * @param int $status engine::STATUS_*
     * @return string
     */
    public static function session_status_label(int $status): string {
        $names = [engine::STATUS_ACTIVE => 'active', engine::STATUS_FINISHED => 'finished',
            engine::STATUS_ABANDONED => 'abandoned'];
        return get_string('report_status_' . ($names[$status] ?? 'active'), 'mod_kupuhou');
    }

    /**
     * Result of a first submission.
     *
     * @param int $firstcorrect -1, 0 or 1
     * @return string
     */
    public static function first_result_label(int $firstcorrect): string {
        if ($firstcorrect < 0) {
            return '—';
        }
        return get_string($firstcorrect ? 'report_correct' : 'report_incorrect', 'mod_kupuhou');
    }

    /**
     * One learner's history export: one row per card presented in each session.
     *
     * @param int $userid learner
     * @return array[] rows
     */
    public function learner(int $userid): array {
        $detail = $this->data->learner_detail($userid);
        if ($this->anonymised) {
            $this->assign_pseudonyms([$userid]);
        }
        $out = $this->metadata(get_string('report_viewlearner', 'mod_kupuhou'));
        $keys = array_merge($this->identity_keys(), [$this->anonymised ? 'sessionnumber' : 'session', 'sessiontype',
            'status', 'version', 'started', 'finished', 'cardnumber', 'stableid', 'word', 'shown', 'responses',
            'firstresult', 'attempts', 'playprimary', 'playsecondary', 'skipped', 'firstseen', 'matchedtime']);
        $out[] = self::headers($keys);
        $identity = $this->identity($detail['user']);
        foreach ($detail['sessions'] as $index => $session) {
            foreach ($session['cards'] as $card) {
                $shown = array_map(fn($c) => $c['letter'] . ': ' . $c['label']
                    . ($c['iscorrect'] ? ' (' . get_string('report_correct', 'mod_kupuhou') . ')' : ''), $card['choices']);
                $submitted = array_map(fn($r) => $r['letter'] . ' ' . get_string($r['iscorrect'] ? 'report_correct'
                    : 'report_incorrect', 'mod_kupuhou') . ' ' . $this->time($r['time']), $card['responses']);
                $out[] = array_merge($identity, [
                    $this->anonymised ? $index + 1 : $session['sessionid'],
                    self::session_type_label($session['sessiontype']),
                    self::session_status_label($session['status']),
                    $session['versionnum'],
                    $this->time($session['timecreated']),
                    $this->time($session['timefinished']),
                    $card['number'],
                    $card['stableid'],
                    $card['word'],
                    implode(' | ', $shown),
                    implode(' | ', $submitted),
                    self::first_result_label($card['firstcorrect']),
                    $card['attempts'],
                    $card['playprimary'],
                    $card['playsecondary'],
                    get_string($card['skipped'] ? 'yes' : 'no'),
                    $this->time($card['firstseen']),
                    $this->time($card['matched']),
                ]);
            }
        }
        $out[] = [];
        $out[] = [get_string('report_playsummary', 'mod_kupuhou'), $detail['summaryplays']];
        return array_merge($out, self::definitions($keys));
    }

    /**
     * The raw event export: one row per accepted Submit.
     *
     * @return array[] rows
     */
    public function events(): array {
        $events = $this->data->events();
        $learners = $this->data->get_learners();
        $sessionnumbers = [];
        if ($this->anonymised) {
            $this->assign_pseudonyms(array_keys($learners));
            $sessionids = array_unique(array_column($events, 'sessionid'));
            sort($sessionids);
            $counter = [];
            $owner = array_column($events, 'userid', 'sessionid');
            foreach ($sessionids as $sessionid) {
                $userid = $owner[$sessionid];
                $counter[$userid] = ($counter[$userid] ?? 0) + 1;
                $sessionnumbers[$sessionid] = $counter[$userid];
            }
            usort($events, fn($a, $b) => [$this->pseudonym_order($a['userid']), $a['sessionid'], $a['time']]
                <=> [$this->pseudonym_order($b['userid']), $b['sessionid'], $b['time']]);
        }
        $keys = array_merge($this->identity_keys(), [$this->anonymised ? 'sessionnumber' : 'session', 'sessiontype',
            'version', 'stableid', 'cardkey', 'word', 'cardnumber', 'shown', 'selected', 'selectedlabel', 'correctletter',
            'iscorrect', 'attemptno', 'time']);
        $out = $this->metadata(get_string('report_viewevents', 'mod_kupuhou'));
        $out[] = self::headers($keys);
        foreach ($events as $event) {
            $user = $learners[$event['userid']] ?? (object) ['id' => $event['userid'], 'username' => '', 'email' => ''];
            $out[] = array_merge($this->identity($user), [
                $this->anonymised ? $sessionnumbers[$event['sessionid']] : $event['sessionid'],
                self::session_type_label($event['sessiontype']),
                $event['versionnum'],
                $event['stableid'],
                $event['cardkey'],
                $event['word'],
                $event['position'],
                $event['shown'],
                $event['selected'],
                $event['selectedlabel'],
                $event['correctletter'],
                get_string($event['iscorrect'] ? 'yes' : 'no'),
                $event['attemptno'],
                $this->time($event['time']),
            ]);
        }
        return array_merge($out, self::definitions($keys));
    }
}
