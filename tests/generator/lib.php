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

use mod_kupuhou\local\content;

/**
 * Data generator of mod_kupuhou.
 *
 * @package    mod_kupuhou
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class mod_kupuhou_generator extends testing_module_generator {
    /** @var int Counter that makes every generated recording unique. */
    protected $mediacounter = 0;

    /**
     * Create an activity.
     *
     * @param array|stdClass|null $record fields
     * @param array|null $options options
     * @return stdClass
     */
    public function create_instance($record = null, ?array $options = null) {
        $record = (object) (array) $record;
        $defaults = [
            'shufflecards' => 0,
            'shuffleoptions' => 0,
            'autoplay' => 0,
            'numoptions' => 3,
            'distractormode' => 0,
            'correctsource' => 0,
            'requirecorrect' => 1,
            'autoadvance' => 0,
            'showwordcards' => 0,
            'showwordsummary' => 0,
            'allowresume' => 1,
            'enablerevision' => 1,
            'showprogress' => 1,
            'textsupport' => 1,
            'fade' => 0,
            'fadewidth' => 15,
            'mascotmode' => 0,
            'completionmode' => 0,
        ];
        foreach ($defaults as $name => $value) {
            if (!isset($record->$name)) {
                $record->$name = $value;
            }
        }
        return parent::create_instance($record, (array) $options);
    }

    /**
     * Unique valid MP3 bytes (a tiny MP3 with a unique tail, so recordings never share a content hash).
     *
     * @param string $tag text that makes the content unique
     * @return string
     */
    public function audio_content(string $tag = ''): string {
        global $CFG;
        $this->mediacounter++;
        return file_get_contents($CFG->dirroot . '/mod/kupuhou/tests/fixtures/tiny.mp3')
            . 'KUPU' . $tag . '#' . $this->mediacounter . '#' . random_string(8);
    }

    /**
     * Valid PNG bytes.
     *
     * @return string
     */
    public function image_content(): string {
        global $CFG;
        return file_get_contents($CFG->dirroot . '/mod/kupuhou/tests/fixtures/tiny.png');
    }

    /**
     * Create a playable card in the activity's draft.
     *
     * Record fields: any card field (word, alttext, cardmode, pool, ...), plus
     * 'options' (int, default 3, manual cards only), 'correct' (0-based index, default 0),
     * 'correctsource' for manual cards: 'primary' makes the correct option reuse the primary recording
     * (default), 'own' gives it its own recording; 'altaudio' (bool) adds an alternative recording;
     * 'noimage', 'noprimary' (bool) leave media out.
     *
     * @param stdClass $kupuhou activity record
     * @param array $record card fields and generator options
     * @return stdClass the card
     */
    public function create_card(stdClass $kupuhou, array $record = []): stdClass {
        $cm = get_coursemodule_from_instance('kupuhou', $kupuhou->id, 0, false, MUST_EXIST);
        $context = context_module::instance($cm->id);
        $draft = content::get_draft_version($context, $kupuhou);
        $numoptions = (int) ($record['options'] ?? 3);
        $correct = (int) ($record['correct'] ?? 0);
        $correctmode = $record['correctsource'] ?? 'primary';
        $data = (object) [
            'word' => $record['word'] ?? 'Kupu ' . ($this->mediacounter + 1),
            'alttext' => $record['alttext'] ?? 'Picture',
            'decorative' => $record['decorative'] ?? 0,
        ];
        foreach (
            ['cardkey', 'translation', 'notes', 'primarytranscript', 'cardmode', 'pool', 'excludedistractor',
                'equivalents', 'fade', 'fadewidth', 'promptlang', 'prompt'] as $field
        ) {
            if (array_key_exists($field, $record)) {
                $data->$field = $record[$field];
            }
        }
        if (array_key_exists('autocorrectsource', $record)) {
            $data->correctsource = $record['autocorrectsource'];
        }
        $cardid = content::create_card($kupuhou, (int) $draft->id, $data);
        if (empty($record['noimage'])) {
            content::save_file_from_string($context, content::AREA_IMAGE, $cardid, $this->image_content());
        }
        if (empty($record['noprimary'])) {
            content::save_file_from_string($context, content::AREA_PRIMARY, $cardid, $this->audio_content('primary'));
        }
        if (!empty($record['altaudio'])) {
            content::save_file_from_string($context, content::AREA_ALT, $cardid, $this->audio_content('alt'));
        }
        $card = content::get_card($cardid);
        if (content::is_auto($card, $kupuhou)) {
            return $card;
        }
        for ($i = 0; $i < $numoptions; $i++) {
            $iscorrect = $i === $correct;
            $source = ($iscorrect && $correctmode === 'primary') ? content::SOURCE_PRIMARY : content::SOURCE_OWN;
            $optionid = content::create_option($cardid, (object) [
                'iscorrect' => $iscorrect ? 1 : 0,
                'source' => $source,
                'transcript' => $record['transcripts'][$i] ?? ('Option ' . ($i + 1)),
                'sortorder' => $i,
            ]);
            if ($source === content::SOURCE_OWN) {
                content::save_file_from_string($context, content::AREA_OPTION, $optionid, $this->audio_content('option'));
            }
        }
        return content::get_card($cardid);
    }

    /**
     * Publish the activity's draft.
     *
     * @param stdClass $kupuhou activity record (currentversionid is updated)
     * @param int $policy content::POLICY_*
     * @return stdClass the published version
     */
    public function publish(stdClass $kupuhou, int $policy = content::POLICY_KEEP): stdClass {
        $cm = get_coursemodule_from_instance('kupuhou', $kupuhou->id, 0, false, MUST_EXIST);
        $context = context_module::instance($cm->id);
        $fresh = content::get_instance((int) $kupuhou->id);
        $version = content::publish($context, $fresh, $policy);
        $kupuhou->currentversionid = $version->id;
        return $version;
    }

    /**
     * Behat: create a card from a table row (kupuhouid, word, alttext, options, correct, transcripts as a
     * comma-separated list).
     *
     * @param array $record row
     * @return stdClass the card
     */
    public function create_behat_card(array $record): stdClass {
        $kupuhou = content::get_instance((int) $record['kupuhouid']);
        unset($record['kupuhouid']);
        if (isset($record['transcripts']) && is_string($record['transcripts'])) {
            $record['transcripts'] = array_map('trim', explode(',', $record['transcripts']));
        }
        return $this->create_card($kupuhou, $record);
    }

    /**
     * Behat: publish an activity's draft.
     *
     * @param array $record ['kupuhouid' => id]
     * @return stdClass the version
     */
    public function create_publication(array $record): stdClass {
        return $this->publish(content::get_instance((int) $record['kupuhouid']));
    }
}
