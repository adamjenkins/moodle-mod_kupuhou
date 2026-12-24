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

namespace mod_kupuhou\output;

use context_module;
use mod_kupuhou\local\report_data;
use mod_kupuhou\local\report_export;
use mod_kupuhou\local\report_sort;
use moodle_url;

/**
 * Template contexts and charts of the report pages. Every text value is plain text: the templates escape it.
 *
 * @package    mod_kupuhou
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class report_page {
    /** @var string View: activity overview. */
    const VIEW_OVERVIEW = 'overview';
    /** @var string View: card report. */
    const VIEW_CARDS = 'cards';
    /** @var string View: one card. */
    const VIEW_CARD = 'card';
    /** @var string View: learner roster. */
    const VIEW_LEARNERS = 'learners';
    /** @var string View: one learner. */
    const VIEW_LEARNER = 'learner';
    /** @var string Export only: raw answer events. */
    const VIEW_EVENTS = 'events';
    /** @var int Rows per page of the card and learner tables. */
    const PERPAGE = 50;

    /**
     * A rate with its fraction, e.g. "75% (3 of 4)", or "—" when the denominator is empty.
     *
     * @param int|null $right numerator
     * @param int|null $total denominator
     * @return string
     */
    public static function fraction(?int $right, ?int $total): string {
        if (!$total) {
            return '—';
        }
        return get_string('report_fraction', 'mod_kupuhou', ['percent' => report_export::percent($right / $total),
            'right' => $right, 'total' => $total]);
    }

    /**
     * A date and time, or "—".
     *
     * @param int $time timestamp
     * @return string
     */
    public static function time(int $time): string {
        return $time ? userdate($time, get_string('strftimedatetimeshort', 'langconfig')) : '—';
    }

    /**
     * A card's id note: its stable id, and its card key when it has one.
     *
     * @param int $stableid stable id
     * @param string $cardkey card key, or ''
     * @return string
     */
    protected static function card_idnote(int $stableid, string $cardkey): string {
        if (trim($cardkey) === '') {
            return get_string('report_cardidonly', 'mod_kupuhou', $stableid);
        }
        return get_string('report_cardidnote', 'mod_kupuhou', ['stableid' => $stableid, 'cardkey' => $cardkey]);
    }

    /**
     * A table cell.
     *
     * @param string|int $text plain text
     * @param moodle_url|null $url link
     * @param bool $numeric right-aligned number
     * @param string $note second line, plain text
     * @return array
     */
    public static function cell($text, ?moodle_url $url = null, bool $numeric = false, string $note = ''): array {
        return ['text' => (string) $text, 'url' => $url ? $url->out(false) : '', 'hasurl' => (bool) $url,
            'numeric' => $numeric, 'note' => $note, 'hasnote' => $note !== '', 'lines' => [], 'haslines' => false];
    }

    /**
     * A playback-starts cell: primary, secondary and summary starts, one per line.
     *
     * @param array $row report row with playprimary, playsecondary and playsummary
     * @return array cell
     */
    public static function playback_cell(array $row): array {
        $cell = self::cell(get_string('report_playbacktriple', 'mod_kupuhou', $row), null, true);
        $cell['lines'] = [
            get_string('report_playline_primary', 'mod_kupuhou', $row['playprimary']),
            get_string('report_playline_secondary', 'mod_kupuhou', $row['playsecondary']),
            get_string('report_playline_summary', 'mod_kupuhou', $row['playsummary']),
        ];
        $cell['haslines'] = true;
        return $cell;
    }

    /**
     * Context of the navigation template: view tabs, applied filters, denominators and downloads.
     *
     * @param moodle_url $url page URL with the filters
     * @param string $view current view
     * @param context_module $context module context
     * @param report_data $data report data
     * @param array $extraparams parameters of a drill-down (cardid, userid) and of the sort order, for the downloads
     * @return array
     */
    public static function nav(
        moodle_url $url,
        string $view,
        context_module $context,
        report_data $data,
        array $extraparams = []
    ): array {
        $base = new moodle_url($url);
        $base->remove_params(['cardid', 'userid', 'view']);
        $views = [self::VIEW_OVERVIEW => get_string('report_viewoverview', 'mod_kupuhou'),
            self::VIEW_CARDS => get_string('report_viewcards', 'mod_kupuhou')];
        if (has_capability('mod/kupuhou:viewlearnerreports', $context)) {
            $views[self::VIEW_LEARNERS] = get_string('report_viewlearners', 'mod_kupuhou');
        }
        $active = $view === self::VIEW_CARD ? self::VIEW_CARDS : ($view === self::VIEW_LEARNER ? self::VIEW_LEARNERS : $view);
        $tabs = [];
        foreach ($views as $value => $label) {
            $tabs[] = ['url' => (new moodle_url($base, ['view' => $value]))->out(false), 'label' => $label,
                'active' => $value === $active];
        }
        $filters = $data->get_filter()->describe();
        $filters[] = ['label' => get_string('report_eligible', 'mod_kupuhou'), 'value' => count($data->get_learners())];

        $downloads = [];
        if (has_capability('mod/kupuhou:exportreports', $context)) {
            $here = new moodle_url($base, ['view' => $view] + $extraparams + ['download' => 'csv']);
            $downloads[] = ['url' => $here->out(false), 'label' => get_string('report_downloadcsv', 'mod_kupuhou')];
            $downloads[] = ['url' => (new moodle_url($here, ['anon' => 1]))->out(false),
                'label' => get_string('report_downloadanon', 'mod_kupuhou')];
            if (
                has_capability('mod/kupuhou:viewlearnerreports', $context)
                    && in_array($view, [self::VIEW_OVERVIEW, self::VIEW_LEARNERS], true)
            ) {
                $events = new moodle_url($base, ['view' => self::VIEW_EVENTS, 'download' => 'csv']);
                $downloads[] = ['url' => $events->out(false), 'label' => get_string('report_downloadevents', 'mod_kupuhou')];
                $downloads[] = ['url' => (new moodle_url($events, ['anon' => 1]))->out(false),
                    'label' => get_string('report_downloadeventsanon', 'mod_kupuhou')];
            }
        }
        return [
            'views' => $tabs,
            'filters' => array_map(fn($item) => ['label' => $item['label'], 'value' => (string) $item['value']], $filters),
            'downloads' => $downloads,
            'hasdownloads' => (bool) $downloads,
        ];
    }

    /**
     * A bar chart, or null when there is nothing to draw.
     *
     * @param string $title chart title
     * @param string $serieslabel label of the values
     * @param string[] $labels category labels
     * @param array $values numbers
     * @param bool $horizontal horizontal bars
     * @return \core\chart_bar|null
     */
    public static function bar_chart(
        string $title,
        string $serieslabel,
        array $labels,
        array $values,
        bool $horizontal = false
    ): ?\core\chart_bar {
        if (!$values || !array_sum($values)) {
            return null;
        }
        $chart = new \core\chart_bar();
        $chart->set_title($title);
        $chart->set_horizontal($horizontal);
        $chart->add_series(new \core\chart_series($serieslabel, array_values($values)));
        $chart->set_labels(array_values($labels));
        return $chart;
    }

    /**
     * Context of the overview template and its charts.
     *
     * @param array $o report_data::overview()
     * @return array ['context' => array, 'charts' => \core\chart_bar[]]
     */
    public static function overview(array $o): array {
        $item = fn(string $key, $value, string $note = '') => ['label' => get_string($key, 'mod_kupuhou'),
            'value' => (string) $value, 'note' => $note, 'hasnote' => $note !== ''];
        $sections = [];
        $sections[] = ['title' => get_string('report_sectionparticipation', 'mod_kupuhou'), 'items' => [
            $item('report_eligible', $o['eligible']),
            $item('report_participating', $o['participating'], self::fraction($o['participating'], $o['eligible'])),
        ], 'note' => get_string('report_overviewdef_participating', 'mod_kupuhou')];

        $completion = [];
        if ($o['completionenabled']) {
            foreach ($o['completion'] as $state => $count) {
                $completion[] = $item('report_completion_' . $state, $count, self::fraction($count, $o['eligible']));
            }
            $completion[] = $item('report_completionoverridden', $o['completionoverridden']);
        } else {
            $completion[] = $item('report_completion', get_string('report_completion_disabled', 'mod_kupuhou'));
        }
        $sections[] = ['title' => get_string('report_sectioncompletion', 'mod_kupuhou'), 'items' => $completion,
            'note' => get_string('report_overviewdef_completion', 'mod_kupuhou')];

        $sessionitems = [];
        foreach ($o['sessions'] as $key => $count) {
            $sessionitems[] = $item('report_sessions_' . $key, $count);
        }
        $sessionitems[] = $item(
            'report_avgfinished',
            report_export::decimal($o['avgfinished']),
            $o['participating'] ? get_string('report_avgfinishednote', 'mod_kupuhou', ['finished' =>
            $o['sessions']['fullfinished'],
            'learners' => $o['participating']]) : ''
        );
        $sections[] = ['title' => get_string('report_sectionsessions', 'mod_kupuhou'), 'items' => $sessionitems,
            'note' => get_string('report_overviewdef_avgfinished', 'mod_kupuhou')];

        $sections[] = ['title' => get_string('report_sectionanswers', 'mod_kupuhou'), 'items' => [
            $item('report_answers', $o['answers']),
            $item('report_answerscorrect', $o['correct'], self::fraction($o['correct'], $o['answers'])),
            $item('report_answersincorrect', $o['incorrect'], self::fraction($o['incorrect'], $o['answers'])),
            $item('report_initial', self::fraction($o['initial']['right'], $o['initial']['answered'])),
        ], 'note' => get_string('report_overviewdef_initial', 'mod_kupuhou')];

        $sections[] = ['title' => get_string('report_sectionplayback', 'mod_kupuhou'), 'items' => [
            $item(
                'report_playprimary',
                $o['playback']['primary'],
                get_string('report_autoplaynote', 'mod_kupuhou', $o['playback']['primaryauto'])
            ),
            $item('report_playsecondary', $o['playback']['secondary']),
            $item('report_playsummary', $o['playback']['summary']),
        ], 'note' => get_string('report_overviewdef_playback', 'mod_kupuhou')];

        $trend = self::trend_rows($o['trend']);
        $charts = [];
        if ($o['completionenabled']) {
            $labels = array_map(
                fn($state) => get_string('report_completion_' . $state, 'mod_kupuhou'),
                array_keys($o['completion'])
            );
            $charts[] = self::bar_chart(
                get_string('report_sectioncompletion', 'mod_kupuhou'),
                get_string('report_learnerscount', 'mod_kupuhou'),
                $labels,
                array_values($o['completion'])
            );
        }
        if (count($o['trend']) >= 2) {
            $charts[] = self::bar_chart(
                get_string('report_trendtitle', 'mod_kupuhou'),
                get_string('report_ratepercent', 'mod_kupuhou'),
                array_map(fn($p) => get_string('report_sessionnumber', 'mod_kupuhou', $p['number']), $o['trend']),
                array_map(fn($p) => (int) round(100 * $p['rate']), $o['trend'])
            );
        }
        $charts[] = self::bar_chart(
            get_string('report_sectionplayback', 'mod_kupuhou'),
            get_string('report_playcount', 'mod_kupuhou'),
            [get_string('report_playprimary', 'mod_kupuhou'), get_string('report_playsecondary', 'mod_kupuhou'),
                get_string('report_playsummary', 'mod_kupuhou')],
            [$o['playback']['primary'], $o['playback']['secondary'], $o['playback']['summary']]
        );

        return [
            'context' => [
                'sections' => $sections,
                'trend' => $trend,
                'hastrend' => count($trend) >= 2,
                'trendnote' => get_string(
                    count($trend) >= 2 ? 'report_overviewdef_trend' : 'report_trendnotenough',
                    'mod_kupuhou'
                ),
            ],
            'charts' => array_values(array_filter($charts)),
        ];
    }

    /**
     * Rows of a recognition trend table.
     *
     * @param array[] $trend report_data::session_trend()
     * @return array[]
     */
    public static function trend_rows(array $trend): array {
        return array_map(fn($p) => [
            'label' => get_string('report_sessionnumber', 'mod_kupuhou', $p['number']),
            'sessions' => $p['sessions'],
            'rate' => self::fraction($p['right'], $p['answered']),
        ], $trend);
    }

    /**
     * The page of a table that is shown: the one asked for, or the first when it does not exist.
     *
     * @param int $total number of rows
     * @param int $page page asked for, 0-based
     * @return int
     */
    public static function current_page(int $total, int $page): int {
        return $page > 0 && $page < ceil($total / self::PERPAGE) ? $page : 0;
    }

    /**
     * One page of rows.
     *
     * @param array[] $rows every row, sorted
     * @param int $page page asked for, 0-based
     * @return array[]
     */
    protected static function page_rows(array $rows, int $page): array {
        return array_slice($rows, self::current_page(count($rows), $page) * self::PERPAGE, self::PERPAGE);
    }

    /**
     * Context of the card report table.
     *
     * @param array[] $rows report_data::cards()
     * @param moodle_url $url page URL with the filters
     * @param string $sort column key to sort by, '' = card order
     * @param bool $desc descending
     * @param int $page page shown, 0-based
     * @return array
     */
    public static function cards_table(
        array $rows,
        moodle_url $url,
        string $sort = '',
        bool $desc = false,
        int $page = 0
    ): array {
        $headers = ['word', 'version', 'exposed', 'initialrate', 'correctrate', 'incorrectrate', 'avgattempts', 'skipped',
            'unmatched', 'playback', 'revision'];
        $order = report_sort::cards($sort, $desc);
        $rows = self::page_rows($order->apply($rows), $page);
        $out = [];
        foreach ($rows as $row) {
            $link = new moodle_url($url, ['view' => self::VIEW_CARD, 'cardid' => $row['cardid']]);
            $id = self::card_idnote((int) $row['stableid'], (string) $row['cardkey']);
            $note = $row['alttext'] !== '' ? $id . ' · ' . $row['alttext'] : $id;
            $out[] = ['cells' => [
                self::cell(
                    $row['word'] !== '' ? $row['word'] : get_string('report_unnamedcard', 'mod_kupuhou'),
                    $link,
                    false,
                    $note
                ),
                self::cell($row['versionnum'], null, true),
                self::cell(get_string('report_exposedanswered', 'mod_kupuhou', $row), null, true),
                self::cell(self::fraction($row['initialright'], $row['initialanswered']), null, true),
                self::cell(self::fraction($row['correct'], $row['submissions']), null, true),
                self::cell(self::fraction($row['incorrect'], $row['submissions']), null, true),
                self::cell(
                    report_export::decimal($row['avgattempts']),
                    null,
                    true,
                    get_string('report_attemptsnote', 'mod_kupuhou', $row)
                ),
                self::cell($row['skipped'], null, true),
                self::cell($row['unmatched'], null, true),
                self::playback_cell($row),
                self::cell(
                    self::fraction($row['revisioncleared'], $row['revisionpres']),
                    null,
                    true,
                    get_string('report_revisionnote', 'mod_kupuhou', $row['revisionlearners'])
                ),
            ]];
        }
        return [
            'caption' => get_string('report_viewcards', 'mod_kupuhou'),
            'headers' => $order->headers($headers, $url),
            'rows' => $out,
            'hasrows' => (bool) $out,
            'emptytext' => get_string('report_nocards', 'mod_kupuhou'),
        ];
    }

    /**
     * Context of the card drill-down template, and its chart.
     *
     * @param array $detail report_data::card_detail()
     * @param moodle_url|null $url page URL with the filters, for the sort links of the options table; null for none
     * @param string $sort column key to sort the options by, '' = the correct one first, then the most shown
     * @param bool $desc descending
     * @return array ['context' => array, 'charts' => \core\chart_bar[]]
     */
    public static function card(array $detail, ?moodle_url $url = null, string $sort = '', bool $desc = false): array {
        $card = $detail['card'];
        $order = report_sort::options($sort, $desc);
        $options = [];
        foreach ($order->apply($detail['options']) as $option) {
            $options[] = ['cells' => [
                self::cell($option['label'], null, false, report_export::kind_label($option['kind'])
                    . ($option['iscorrect'] ? ' · ' . get_string('report_correctanswer', 'mod_kupuhou') : '')),
                self::cell($option['presented'], null, true),
                self::cell(
                    self::fraction($option['firstselections'], $option['firstexposures']),
                    null,
                    true,
                    get_string(
                        (int) $option['firstlearners'] === 1 ? 'report_firstlearnersnote_one' : 'report_firstlearnersnote',
                        'mod_kupuhou',
                        $option['firstlearners']
                    )
                ),
                self::cell(self::fraction($option['selections'], $detail['submissions']), null, true),
                self::cell($option['plays'], null, true),
            ]];
        }
        $headers = ['option', 'presented', 'firstrate', 'selectionshare', 'plays'];
        $ratherthan = array_map(fn($r) => ['text' => get_string((int) $r['learners'] === 1 ? 'report_ratherthan_one'
            : 'report_ratherthan', 'mod_kupuhou', [
            'learners' => $r['learners'], 'option' => $r['option'], 'correct' => $r['correct'],
            'rate' => report_export::percent($r['rate']), 'exposures' => $r['exposures']])], $detail['ratherthan']);
        $chart = self::bar_chart(
            get_string('report_distributiontitle', 'mod_kupuhou'),
            get_string('report_ratepercent', 'mod_kupuhou'),
            array_map(fn($o) => $o['label'], $detail['options']),
            array_map(fn($o) => $o['firstrate'] === null ? 0 : (int) round(100 * $o['firstrate']), $detail['options']),
            true
        );
        $trend = self::trend_rows($detail['trend']);
        return [
            'context' => [
                'word' => (string) $card->word,
                'alttext' => (string) $card->alttext,
                'hasalttext' => (string) $card->alttext !== '',
                'idnote' => self::card_idnote((int) $card->stableid, (string) $card->cardkey),
                'version' => get_string('report_versionnum', 'mod_kupuhou', (int) $card->versionnum),
                'initial' => self::fraction($detail['initial']['right'], $detail['initial']['answered']),
                'firstresponses' => $detail['firstresponses'],
                'submissions' => $detail['submissions'],
                'playback' => get_string('report_playbacktriple', 'mod_kupuhou', ['playprimary' =>
                    $detail['playback']['primary'], 'playsecondary' => $detail['playback']['secondary'],
                    'playsummary' => $detail['playback']['summary']]),
                'options' => [
                    'caption' => get_string('report_distribution', 'mod_kupuhou'),
                    'headers' => $order->headers($headers, $url),
                    'rows' => $options,
                    'hasrows' => (bool) $options,
                    'emptytext' => get_string('report_nooptions', 'mod_kupuhou'),
                ],
                'ratherthan' => $ratherthan,
                'hasratherthan' => (bool) $ratherthan,
                'trend' => $trend,
                'hastrend' => (bool) $trend,
            ],
            'charts' => array_values(array_filter([$chart])),
        ];
    }

    /**
     * Context of the learner roster table.
     *
     * @param array[] $rows report_data::learners()
     * @param moodle_url $url page URL with the filters
     * @param bool $canreset whether the viewer may reset learners
     * @param int $cmid course module id
     * @param string $sort column key to sort by, '' = name order
     * @param bool $desc descending
     * @param int $page page shown, 0-based
     * @return array
     */
    public static function learners_table(
        array $rows,
        moodle_url $url,
        bool $canreset,
        int $cmid,
        string $sort = '',
        bool $desc = false,
        int $page = 0
    ): array {
        $headers = ['learner', 'interaction', 'completion', 'fullsessions', 'revisionsessions', 'cards', 'initialrate',
            'latestrate', 'submitted', 'difficult', 'playback'];
        if ($canreset) {
            $headers[] = 'actions';
        }
        $order = report_sort::learners($sort, $desc);
        $rows = self::page_rows($order->apply($rows), $page);
        $out = [];
        foreach ($rows as $row) {
            $link = new moodle_url($url, ['view' => self::VIEW_LEARNER, 'userid' => $row['userid']]);
            $completion = report_export::completion_label($row['completion']);
            $completionnote = $row['completiontime'] ? self::time($row['completiontime']) : '';
            if ($row['completionoverride']) {
                $completionnote = trim($completionnote . ' ' . get_string('report_overridden', 'mod_kupuhou'));
            }
            $latest = $row['latestanswered'] === null ? '—' : self::fraction($row['latestright'], $row['latestanswered']);
            $latestnote = $row['latestanswered'] === null ? '' : get_string(
                'report_coveragenote',
                'mod_kupuhou',
                ['answered' => $row['latestanswered'], 'cards' => $row['latestcards']]
            );
            $cells = [
                self::cell(fullname($row['user']), $link),
                self::cell(self::time($row['first']), null, false, get_string(
                    'report_lastnote',
                    'mod_kupuhou',
                    self::time($row['last'])
                )),
                self::cell($completion, null, false, $completionnote),
                self::cell(get_string('report_finishedofstarted', 'mod_kupuhou', ['finished' => $row['fullfinished'],
                    'started' => $row['fullstarted']]), null, true),
                self::cell(get_string('report_finishedofstarted', 'mod_kupuhou', ['finished' => $row['revisionfinished'],
                    'started' => $row['revisionstarted']]), null, true),
                self::cell(get_string('report_cardsprogress', 'mod_kupuhou', $row), null, true),
                self::cell(self::fraction($row['initialright'], $row['initialanswered']), null, true),
                self::cell($latest, null, true, $latestnote),
                self::cell(get_string('report_correctincorrect', 'mod_kupuhou', $row), null, true),
                self::cell($row['difficult'], null, true),
                self::playback_cell($row),
            ];
            if ($canreset) {
                $cells[] = self::cell(
                    get_string('reset_learner', 'mod_kupuhou'),
                    new moodle_url('/mod/kupuhou/reset.php', ['id' => $cmid, 'userid' => $row['userid']])
                );
            }
            $out[] = ['cells' => $cells];
        }
        return [
            'caption' => get_string('report_viewlearners', 'mod_kupuhou'),
            'headers' => $order->headers($headers, $url),
            'rows' => $out,
            'hasrows' => (bool) $out,
            'emptytext' => get_string('report_nolearners', 'mod_kupuhou'),
        ];
    }

    /**
     * Context of the learner drill-down template.
     *
     * @param array $detail report_data::learner_detail()
     * @param bool $canreset whether the viewer may reset the learner
     * @param int $cmid course module id
     * @return array
     */
    public static function learner(array $detail, bool $canreset, int $cmid): array {
        $sessions = [];
        $number = 0;
        foreach ($detail['sessions'] as $session) {
            $number++;
            $cards = [];
            foreach ($session['cards'] as $card) {
                $cards[] = [
                    'number' => $card['number'],
                    'word' => $card['word'] !== '' ? $card['word'] : get_string('report_unnamedcard', 'mod_kupuhou'),
                    'idnote' => self::card_idnote((int) $card['stableid'], (string) $card['cardkey']),
                    'choices' => array_map(fn($c) => ['letter' => $c['letter'],
                        'label' => $c['label'] !== '' ? $c['label'] : '—', 'iscorrect' => $c['iscorrect']], $card['choices']),
                    'responses' => array_map(fn($r) => ['letter' => $r['letter'], 'iscorrect' => $r['iscorrect'],
                        'result' => get_string($r['iscorrect'] ? 'report_correct' : 'report_incorrect', 'mod_kupuhou'),
                        'time' => self::time($r['time'])], $card['responses']),
                    'hasresponses' => (bool) $card['responses'],
                    'firstresult' => report_export::first_result_label($card['firstcorrect']),
                    'attempts' => $card['attempts'],
                    'playback' => get_string('report_playbackdouble', 'mod_kupuhou', $card),
                    'skipped' => get_string($card['skipped'] ? 'yes' : 'no'),
                    'seen' => self::time($card['firstseen']),
                    'matched' => self::time($card['matched']),
                ];
            }
            $sessions[] = [
                'title' => get_string('report_sessiontitle', 'mod_kupuhou', [
                    'number' => $number,
                    'type' => report_export::session_type_label($session['sessiontype']),
                    'status' => report_export::session_status_label($session['status']),
                ]),
                'details' => get_string('report_sessiondetails', 'mod_kupuhou', [
                    'version' => $session['versionnum'],
                    'started' => self::time($session['timecreated']),
                    'finished' => self::time($session['timefinished']),
                ]),
                'textsupport' => $session['textsupport'],
                'cards' => $cards,
                'hascards' => (bool) $cards,
            ];
        }
        return [
            'fullname' => fullname($detail['user']),
            'sessions' => $sessions,
            'hassessions' => (bool) $sessions,
            'summaryplays' => $detail['summaryplays'],
            'canreset' => $canreset,
            'reseturl' => $canreset ? (new moodle_url('/mod/kupuhou/reset.php', ['id' => $cmid,
                'userid' => $detail['user']->id]))->out(false) : '',
        ];
    }
}
