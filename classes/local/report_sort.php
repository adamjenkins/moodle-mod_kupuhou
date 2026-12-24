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

use moodle_url;

/**
 * Sort order of a report table, shared by the page and the CSV download: rows are ordered by their raw values
 * (rates, counts and times), never by the text shown ("75% (3 of 4)").
 *
 * @package    mod_kupuhou
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class report_sort {
    /** @var callable[] column key (as in the report_col_ strings) => function giving a row's value, null or '' for none */
    protected $columns;
    /** @var string column sorted by, '' = the order the rows come in */
    protected $key;
    /** @var bool descending */
    protected $desc;

    /**
     * Constructor.
     *
     * @param callable[] $columns column key => function giving a row's raw value
     * @param string $key column to sort by; an unknown one means the default order
     * @param bool $desc descending
     */
    protected function __construct(array $columns, string $key, bool $desc) {
        $this->columns = $columns;
        $this->key = isset($columns[$key]) ? $key : '';
        $this->desc = $this->key !== '' && $desc;
    }

    /**
     * Order of the card report.
     *
     * @param string $key column key
     * @param bool $desc descending
     * @return self
     */
    public static function cards(string $key = '', bool $desc = false): self {
        return new self([
            'word' => fn($row) => $row['word'],
            'version' => fn($row) => $row['versionnum'],
            'exposed' => fn($row) => $row['exposed'],
            'initialrate' => fn($row) => $row['initialrate'],
            'correctrate' => fn($row) => $row['correctrate'],
            'incorrectrate' => fn($row) => $row['incorrectrate'],
            'avgattempts' => fn($row) => $row['avgattempts'],
            'skipped' => fn($row) => $row['skipped'],
            'unmatched' => fn($row) => $row['unmatched'],
            'playback' => fn($row) => $row['playprimary'] + $row['playsecondary'] + $row['playsummary'],
            'revision' => fn($row) => $row['revisionrate'],
        ], $key, $desc);
    }

    /**
     * Order of the options of one card.
     *
     * @param string $key column key
     * @param bool $desc descending
     * @return self
     */
    public static function options(string $key = '', bool $desc = false): self {
        return new self([
            'option' => fn($row) => $row['label'],
            'presented' => fn($row) => $row['presented'],
            'firstrate' => fn($row) => $row['firstrate'],
            'selectionshare' => fn($row) => $row['selectionshare'],
            'plays' => fn($row) => $row['plays'],
        ], $key, $desc);
    }

    /**
     * Order of the learner roster. A cell with several figures sorts by the one named first in its heading, except the
     * cards column (cards matched) and the submissions and playback columns (their totals).
     *
     * @param string $key column key
     * @param bool $desc descending
     * @return self
     */
    public static function learners(string $key = '', bool $desc = false): self {
        return new self([
            'learner' => fn($row) => fullname($row['user']),
            'interaction' => fn($row) => $row['first'] ?: null,
            'completion' => fn($row) => report_export::completion_label($row['completion']),
            'fullsessions' => fn($row) => $row['fullfinished'],
            'revisionsessions' => fn($row) => $row['revisionfinished'],
            'cards' => fn($row) => $row['matched'],
            'initialrate' => fn($row) => $row['initialrate'],
            'latestrate' => fn($row) => $row['latestrate'],
            'submitted' => fn($row) => $row['correct'] + $row['incorrect'],
            'difficult' => fn($row) => $row['difficult'],
            'playback' => fn($row) => $row['playprimary'] + $row['playsecondary'] + $row['playsummary'],
        ], $key, $desc);
    }

    /**
     * URL parameters that keep this order.
     *
     * @return array empty for the default order
     */
    public function get_params(): array {
        return $this->key === '' ? [] : ['tsort' => $this->key, 'tdir' => $this->desc ? 'desc' : 'asc'];
    }

    /**
     * Rows in this order. Rows with nothing to sort by come last in both directions; equal rows keep their order.
     *
     * @param array[] $rows rows of the report
     * @return array[]
     */
    public function apply(array $rows): array {
        if ($this->key === '') {
            return $rows;
        }
        $rows = array_values($rows);
        $values = array_map($this->columns[$this->key], $rows);
        $empty = array_filter($values, fn($value) => $value === null || $value === '');
        $values = array_diff_key($values, $empty);
        if (array_filter($values, 'is_string')) {
            $values = self::text_ranks($values);
        }
        $sign = $this->desc ? -1 : 1;
        uasort($values, fn($a, $b) => $sign * ($a <=> $b));
        return array_map(fn($index) => $rows[$index], array_merge(array_keys($values), array_keys($empty)));
    }

    /**
     * Texts replaced by their place in the current language's alphabetical order, the same for equal texts.
     *
     * @param string[] $texts texts
     * @return int[] with the same keys
     */
    protected static function text_ranks(array $texts): array {
        \core_collator::asort($texts, \core_collator::SORT_NATURAL);
        $ranks = [];
        $rank = 0;
        $previous = null;
        foreach ($texts as $index => $text) {
            $rank += $text === $previous ? 0 : 1;
            $ranks[$index] = $rank;
            $previous = $text;
        }
        ksort($ranks);
        return $ranks;
    }

    /**
     * Headings for mod_kupuhou/report_table: a sort link for every column of this order, plain text for others.
     *
     * @param string[] $keys column keys shown, in order
     * @param moodle_url|null $url page URL with the filters, without sort and page; null for no sort links
     * @return array[]
     */
    public function headers(array $keys, ?moodle_url $url): array {
        $headers = [];
        foreach ($keys as $key) {
            $active = $key === $this->key;
            $sortable = $url !== null && isset($this->columns[$key]);
            $params = ['tsort' => $key, 'tdir' => $active && !$this->desc ? 'desc' : 'asc'];
            $headers[] = [
                'label' => get_string('report_col_' . $key, 'mod_kupuhou'),
                'sortable' => $sortable,
                'sorturl' => $sortable ? (new moodle_url($url, $params))->out(false) : '',
                'ariasort' => $active ? ($this->desc ? 'descending' : 'ascending') : 'none',
                'ascending' => $active && !$this->desc,
                'descending' => $active && $this->desc,
            ];
        }
        return $headers;
    }
}
