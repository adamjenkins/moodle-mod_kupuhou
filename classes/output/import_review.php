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

use mod_kupuhou\form\import_form;
use mod_kupuhou\local\content;
use mod_kupuhou\local\importer;
use moodle_url;
use renderer_base;

/**
 * Import step 2: the review of every proposed card (template mod_kupuhou/import_review).
 *
 * Thumbnails and recordings are served from the teacher's own stage draft area (draftfile.php). The form posts
 * back to import.php with step=review: "Check again" applies the corrections and shows this page again,
 * "Import" applies them, checks again on the server and writes the cards into the draft only when no included
 * card has a blocking error. Nothing is written to the activity before that.
 *
 * Adapted from the import review of mod_whakaharatau (same author).
 *
 * @package    mod_kupuhou
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class import_review implements \renderable, \templatable {
    /** @var int course module id */
    protected $cmid;
    /** @var int stage draft item id */
    protected $stageid;
    /** @var string import mode (import_form::MODE_*) */
    protected $mode;
    /** @var array checked import plan (after importer::check()) */
    protected $plan;
    /** @var array files refused while staging: [['name', 'reason']] */
    protected $rejected;
    /** @var \stdClass activity record */
    protected $kupuhou;

    /**
     * Constructor.
     *
     * @param int $cmid course module id
     * @param int $stageid stage draft item id
     * @param string $mode import_form::MODE_APPEND or MODE_REPLACE
     * @param array $plan plan after importer::apply_choices() and importer::check()
     * @param array $rejected refused files from importer::stage()
     * @param \stdClass $kupuhou activity record
     */
    public function __construct(int $cmid, int $stageid, string $mode, array $plan, array $rejected, \stdClass $kupuhou) {
        $this->cmid = $cmid;
        $this->stageid = $stageid;
        $this->mode = $mode;
        $this->plan = $plan;
        $this->rejected = $rejected;
        $this->kupuhou = $kupuhou;
    }

    /**
     * Template context. Text is plain; the template escapes it.
     *
     * @param renderer_base $output renderer
     * @return array
     */
    public function export_for_template(renderer_base $output): array {
        $files = importer::get_staged_files($this->stageid);
        $url = function (?string $relpath) use ($files): string {
            if ($relpath === null || !isset($files[$relpath])) {
                return '';
            }
            $file = $files[$relpath];
            return moodle_url::make_draftfile_url($this->stageid, $file->get_filepath(), $file->get_filename())->out(false);
        };
        $texts = fn(array $problems) => array_map(
            fn($p) => ['text' => get_string($p['key'], 'mod_kupuhou', $p['a'])],
            $problems
        );
        $replace = $this->mode === import_form::MODE_REPLACE;
        $autoallowed = content::auto_allowed();

        $cards = [];
        foreach ($this->plan['cards'] as $index => $card) {
            $number = $index + 1;
            $auto = importer::is_auto($card, $this->kupuhou);
            $options = [];
            foreach ($card['options'] as $o => $option) {
                $name = basename($option['audio']);
                $options[] = [
                    'index' => $o,
                    'cardindex' => $index,
                    'number' => $o + 1,
                    'name' => $name,
                    'audiourl' => $url($option['audio']),
                    'transcript' => $option['transcript'],
                    'checked' => $card['correct'] === $o,
                    'isprimary' => $card['promptaudio'] !== null && $option['audio'] === $card['promptaudio'],
                    'playlabel' => get_string('importplay', 'mod_kupuhou', (object) ['card' => $number, 'name' => $name]),
                ];
            }
            $modeoptions = [];
            if ($card['mode'] === importer::MODE_CONFLICT) {
                $modeoptions[] = ['value' => '', 'label' => get_string('importmode_choose', 'mod_kupuhou'), 'selected' => true];
            }
            $modes = [importer::MODE_FOLLOW, importer::MODE_MANUAL];
            if ($autoallowed || $card['mode'] === importer::MODE_AUTO) {
                $modes[] = importer::MODE_AUTO;
            }
            foreach ($modes as $value) {
                $modeoptions[] = ['value' => $value, 'label' => get_string('importmode_' . $value, 'mod_kupuhou'),
                    'selected' => $card['mode'] === $value];
            }
            $match = null;
            if ($card['match']) {
                $matchoptions = [];
                if ($card['matchaction'] === null) {
                    $matchoptions[] = ['value' => '', 'label' => get_string('importmatch_choose', 'mod_kupuhou'),
                        'selected' => true];
                }
                foreach ([importer::MATCH_UPDATE, importer::MATCH_NEW, importer::MATCH_SKIP] as $value) {
                    $matchoptions[] = ['value' => $value, 'label' => get_string('importmatch_' . $value, 'mod_kupuhou'),
                        'selected' => $card['matchaction'] === $value];
                }
                $match = [
                    'text' => get_string('importmatch', 'mod_kupuhou', (object) ['id' => $card['cardkey'],
                        'word' => $card['match']['word']]),
                    'forced' => $replace,
                    'options' => $matchoptions,
                    'label' => get_string('importmatchfor', 'mod_kupuhou', $number),
                ];
            }
            $primaryname = $card['promptaudio'] !== null ? basename($card['promptaudio']) : '';
            $cards[] = [
                'index' => $index,
                'number' => $number,
                'title' => $card['row'] > 0
                    ? get_string('importcardrow', 'mod_kupuhou', (object) ['number' => $number, 'row' => $card['row']])
                    : get_string('importcardnumber', 'mod_kupuhou', $number),
                'include' => !empty($card['include']),
                'cardkey' => $card['cardkey'],
                'haskey' => $card['cardkey'] !== '',
                'keylabel' => get_string('importkey', 'mod_kupuhou', $card['cardkey']),
                'word' => $card['word'],
                'wordlabel' => get_string('importwordfor', 'mod_kupuhou', $number),
                'alttext' => $card['alttext'],
                'altlabel' => get_string('importalttextfor', 'mod_kupuhou', $number),
                'missingalt' => !$card['decorative'] && $card['alttext'] === '',
                'decorative' => !empty($card['decorative']),
                'hasimage' => $card['image'] !== null,
                'imageurl' => $url($card['image']),
                'imagename' => $card['image'] !== null ? basename($card['image']) : '',
                'prompt' => $card['prompt'],
                'promptlang' => $card['promptlang'],
                'translation' => $card['translation'],
                'pool' => $card['pool'],
                'hasprimary' => $card['promptaudio'] !== null,
                'primaryurl' => $url($card['promptaudio']),
                'primaryname' => $primaryname,
                'primarylabel' => get_string('importplay', 'mod_kupuhou', (object) ['card' => $number,
                    'name' => $primaryname]),
                'needsprimary' => $card['promptaudio'] === null,
                'primaryfromcorrect' => !empty($card['primaryfromcorrect']),
                'hascorrectaudio' => $card['correctaudio'] !== null,
                'correctaudiourl' => $url($card['correctaudio']),
                'correctaudioname' => $card['correctaudio'] !== null ? basename($card['correctaudio']) : '',
                'correctaudiolabel' => get_string('importplay', 'mod_kupuhou', (object) ['card' => $number,
                    'name' => $card['correctaudio'] !== null ? basename($card['correctaudio']) : '']),
                'auto' => $auto,
                'options' => $options,
                'hasoptions' => !empty($options),
                'nocorrect' => $card['correct'] === null,
                'correctlegend' => get_string('importcorrectfor', 'mod_kupuhou', $number),
                'optioncount' => get_string('importoptioncount', 'mod_kupuhou', count($options)),
                'modeoptions' => $modeoptions,
                'modelabel' => get_string('importmodefor', 'mod_kupuhou', $number),
                'hasmatch' => $match !== null,
                'match' => $match,
                'errors' => $texts($card['errors']),
                'haserrors' => !empty($card['errors']),
                'warnings' => $texts($card['warnings']),
                'haswarnings' => !empty($card['warnings']),
            ];
        }

        $impact = $this->plan['impact'];
        $counts = importer::count_kinds($files);
        $blocked = importer::has_blocking($this->plan);
        $active = importer::count_active($this->plan);
        return [
            'cmid' => $this->cmid,
            'actionurl' => (new moodle_url('/mod/kupuhou/import.php'))->out(false),
            'sesskey' => sesskey(),
            'stageid' => $this->stageid,
            'mode' => $this->mode,
            'planhash' => importer::plan_hash($this->plan),
            'source' => get_string($this->plan['source'] === importer::SOURCE_MANIFEST ? 'importsourcemanifest'
                : 'importsourcefilenames', 'mod_kupuhou'),
            'modetext' => $replace ? get_string('importreplacewarning', 'mod_kupuhou', $impact['existing'])
                : get_string('importappendnote', 'mod_kupuhou', $impact['existing']),
            'replace' => $replace && $impact['existing'] > 0,
            'impacttext' => get_string('importimpact', 'mod_kupuhou', (object) $impact),
            'filecounts' => get_string('importfilecounts', 'mod_kupuhou', (object) $counts),
            'hascards' => !empty($cards),
            'cards' => $cards,
            'cardcount' => count($cards),
            'planerrors' => $texts($this->plan['errors']),
            'planwarnings' => $texts($this->plan['warnings']),
            'unmatched' => array_map(fn($name) => ['name' => $name], $this->plan['unmatched']),
            'hasunmatched' => !empty($this->plan['unmatched']),
            'rejected' => array_map(
                fn($r) => ['name' => $r['name'], 'reason' => get_string($r['reason'], 'mod_kupuhou')],
                $this->rejected
            ),
            'hasrejected' => !empty($this->rejected),
            'blocked' => $blocked,
            'confirmlabel' => get_string('importconfirm', 'mod_kupuhou', $active),
        ];
    }
}
