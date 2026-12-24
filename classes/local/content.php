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
use moodle_url;
use stdClass;
use stored_file;

/**
 * Cards, options, their media and content versions.
 *
 * Content model: every card and option row belongs to one version. An activity has at most one draft version
 * (status 0), at most one published version (status 1, named by kupuhou.currentversionid) and any number of
 * retired versions (status 2) that old sessions and reports still refer to. Staff edit only the draft, which is
 * created as a copy of the published version the first time it is needed. Publishing validates the draft, turns
 * it into the published version and retires the previous one. A card keeps its stableid across versions, an
 * option its stableid too, so reports and completion can follow a card through versions.
 *
 * Media: a card's image (area "image"), primary recording ("primaryaudio") and optional alternative recording of
 * the correct answer ("altaudio") are stored with the card row id as item id; an option's own recording
 * ("optionaudio") with the option row id. Stored names are neutral ("image.png", "audio.mp3") so a file name never
 * reveals an answer.
 *
 * @package    mod_kupuhou
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class content {
    /** @var string Component. */
    const COMPONENT = 'mod_kupuhou';
    /** @var string File area: card image. */
    const AREA_IMAGE = 'image';
    /** @var string File area: card primary (target) recording. */
    const AREA_PRIMARY = 'primaryaudio';
    /** @var string File area: card alternative recording of the correct answer. */
    const AREA_ALT = 'altaudio';
    /** @var string File area: an option's own recording. */
    const AREA_OPTION = 'optionaudio';
    /** @var string File area: the activity's mascot image (item 0). */
    const AREA_MASCOT = 'mascot';

    /** @var int Fewest secondary options on a card. */
    const MIN_OPTIONS = 2;
    /** @var int Most secondary options on a card. */
    const MAX_OPTIONS = 6;
    /** @var string[] Accepted image types (canonical extensions). */
    const IMAGE_TYPES = ['jpg', 'png', 'gif', 'webp'];
    /** @var string[] Accepted audio types (canonical extensions). */
    const AUDIO_TYPES = ['mp3', 'm4a', 'ogg', 'wav'];

    /** @var int Version status: draft. */
    const STATUS_DRAFT = 0;
    /** @var int Version status: published. */
    const STATUS_PUBLISHED = 1;
    /** @var int Version status: retired. */
    const STATUS_RETIRED = 2;

    /** @var int Card mode: follow the activity. */
    const MODE_FOLLOW = 0;
    /** @var int Card mode: manual options. */
    const MODE_MANUAL = 1;
    /** @var int Card mode: automatic distractors. */
    const MODE_AUTO = 2;

    /** @var int Activity distractor mode: manual. */
    const DISTRACTORS_MANUAL = 0;
    /** @var int Activity distractor mode: automatic. */
    const DISTRACTORS_AUTO = 1;

    /** @var int Correct recording: reuse the primary recording. */
    const CORRECT_PRIMARY = 0;
    /** @var int Correct recording: the card's alternative recording. */
    const CORRECT_ALT = 1;

    /** @var int Option source: its own file. */
    const SOURCE_OWN = 0;
    /** @var int Option source: this card's primary recording. */
    const SOURCE_PRIMARY = 1;
    /** @var int Option source: this card's alternative recording. */
    const SOURCE_ALT = 2;
    /** @var int Option source: another card's primary recording. */
    const SOURCE_CARD = 3;

    /** @var int Publication policy: keep existing completion. */
    const POLICY_KEEP = 0;
    /** @var int Publication policy: re-evaluate completion for everyone. */
    const POLICY_REEVALUATE = 1;

    // Versions.

    /**
     * The activity record.
     *
     * @param int $kupuhouid activity id
     * @return stdClass
     */
    public static function get_instance(int $kupuhouid): stdClass {
        global $DB;
        return $DB->get_record('kupuhou', ['id' => $kupuhouid], '*', MUST_EXIST);
    }

    /**
     * A version record.
     *
     * @param int $versionid version id
     * @param int $strictness MUST_EXIST or IGNORE_MISSING
     * @return stdClass|false
     */
    public static function get_version(int $versionid, int $strictness = MUST_EXIST) {
        global $DB;
        return $DB->get_record('kupuhou_version', ['id' => $versionid], '*', $strictness);
    }

    /**
     * The published version of an activity, or null when nothing is published.
     *
     * @param stdClass $kupuhou activity record
     * @return stdClass|null
     */
    public static function get_current_version(stdClass $kupuhou): ?stdClass {
        if (empty($kupuhou->currentversionid)) {
            return null;
        }
        $version = self::get_version((int) $kupuhou->currentversionid, IGNORE_MISSING);
        return $version ?: null;
    }

    /**
     * The draft version, created as a copy of the published version when there is none.
     *
     * @param context_module $context module context
     * @param stdClass $kupuhou activity record
     * @param bool $create create the draft when missing
     * @return stdClass|null draft version (null only when $create is false and there is none)
     */
    public static function get_draft_version(context_module $context, stdClass $kupuhou, bool $create = true): ?stdClass {
        global $DB;
        $drafts = $DB->get_records(
            'kupuhou_version',
            ['kupuhouid' => $kupuhou->id, 'status' => self::STATUS_DRAFT],
            'id DESC'
        );
        if ($drafts) {
            return reset($drafts);
        }
        if (!$create) {
            return null;
        }
        $lock = self::lock('draft_' . $kupuhou->id);
        try {
            $drafts = $DB->get_records(
                'kupuhou_version',
                ['kupuhouid' => $kupuhou->id, 'status' => self::STATUS_DRAFT],
                'id DESC'
            );
            if ($drafts) {
                return reset($drafts);
            }
            $now = time();
            $draft = (object) [
                'kupuhouid' => $kupuhou->id,
                'versionnum' => 0,
                'status' => self::STATUS_DRAFT,
                'settings' => null,
                'cardcount' => 0,
                'materialchange' => 0,
                'completionpolicy' => self::POLICY_KEEP,
                'timecreated' => $now,
                'timepublished' => 0,
                'publishedby' => 0,
            ];
            $draft->id = $DB->insert_record('kupuhou_version', $draft);
            $current = self::get_current_version($kupuhou);
            if ($current) {
                self::copy_version_cards($context, $kupuhou, (int) $current->id, (int) $draft->id);
            }
            return $draft;
        } finally {
            if ($lock) {
                $lock->release();
            }
        }
    }

    /**
     * Copy every card (with options and files) of one version into another, keeping stable ids.
     *
     * @param context_module $context module context
     * @param stdClass $kupuhou activity record
     * @param int $fromversionid source version
     * @param int $toversionid target version
     * @return void
     */
    public static function copy_version_cards(
        context_module $context,
        stdClass $kupuhou,
        int $fromversionid,
        int $toversionid
    ): void {
        foreach (self::get_cards($fromversionid) as $card) {
            self::copy_card($context, $card, $toversionid, true);
        }
    }

    /**
     * Copy one card with its options and media.
     *
     * @param context_module $context module context
     * @param stdClass $card card record
     * @param int $toversionid target version
     * @param bool $keepidentity keep stable ids (version copy) or make a new card (duplicate)
     * @param int|null $sortorder sort order of the copy (null keeps the original's)
     * @return int new card id
     */
    public static function copy_card(
        context_module $context,
        stdClass $card,
        int $toversionid,
        bool $keepidentity,
        ?int $sortorder = null
    ): int {
        global $DB;
        $now = time();
        $copy = clone $card;
        unset($copy->id);
        $copy->versionid = $toversionid;
        $copy->timecreated = $now;
        $copy->timemodified = $now;
        if ($sortorder !== null) {
            $copy->sortorder = $sortorder;
        }
        if (!$keepidentity) {
            $copy->stableid = 0;
            $copy->cardkey = null;
            $copy->materialhash = null;
        }
        $copy->id = $DB->insert_record('kupuhou_card', $copy);
        if (!$keepidentity) {
            $DB->set_field('kupuhou_card', 'stableid', $copy->id, ['id' => $copy->id]);
        }
        foreach ([self::AREA_IMAGE, self::AREA_PRIMARY, self::AREA_ALT] as $area) {
            self::copy_area_item($context, $area, (int) $card->id, (int) $copy->id);
        }
        foreach (self::get_options((int) $card->id) as $option) {
            $newoption = clone $option;
            unset($newoption->id);
            $newoption->cardid = $copy->id;
            $newoption->versionid = $toversionid;
            $newoption->timecreated = $now;
            $newoption->timemodified = $now;
            if (!$keepidentity) {
                $newoption->stableid = 0;
            }
            $newoption->id = $DB->insert_record('kupuhou_option', $newoption);
            if (!$keepidentity) {
                $DB->set_field('kupuhou_option', 'stableid', $newoption->id, ['id' => $newoption->id]);
            }
            self::copy_area_item($context, self::AREA_OPTION, (int) $option->id, (int) $newoption->id);
        }
        return (int) $copy->id;
    }

    /**
     * Throw the draft away (the published version stays as it is).
     *
     * @param context_module $context module context
     * @param stdClass $kupuhou activity record
     * @return void
     */
    public static function discard_draft(context_module $context, stdClass $kupuhou): void {
        $draft = self::get_draft_version($context, $kupuhou, false);
        if ($draft) {
            self::delete_version($context, $draft);
        }
    }

    /**
     * Delete a version with its cards, options and media. The caller makes sure no session refers to it.
     *
     * @param context_module $context module context
     * @param stdClass $version version record
     * @return void
     */
    public static function delete_version(context_module $context, stdClass $version): void {
        global $DB;
        $cardids = array_keys($DB->get_records('kupuhou_card', ['versionid' => $version->id], '', 'id'));
        if ($cardids) {
            self::delete_cards($context, array_map('intval', $cardids));
        }
        $DB->delete_records('kupuhou_version', ['id' => $version->id]);
    }

    /**
     * Whether the draft differs from the published version.
     *
     * @param context_module $context module context
     * @param stdClass $kupuhou activity record
     * @return bool
     */
    public static function draft_has_changes(context_module $context, stdClass $kupuhou): bool {
        $draft = self::get_draft_version($context, $kupuhou, false);
        if (!$draft) {
            // Without a draft, only a content setting changed since publishing needs a publish.
            return self::settings_pending($kupuhou);
        }
        $current = self::get_current_version($kupuhou);
        if (!$current) {
            return count(self::get_cards((int) $draft->id)) > 0;
        }
        if (self::settings_pending($kupuhou)) {
            return true;
        }
        return self::fingerprint($context, (int) $draft->id) !== self::fingerprint($context, (int) $current->id);
    }

    /**
     * A hash of everything authored in a version (texts, order, media, options).
     *
     * @param context_module $context module context
     * @param int $versionid version id
     * @return string sha1
     */
    public static function fingerprint(context_module $context, int $versionid): string {
        $data = [];
        $skip = ['id', 'versionid', 'kupuhouid', 'timecreated', 'timemodified', 'materialhash', 'sortorder'];
        foreach (self::get_cards($versionid) as $card) {
            $row = [];
            foreach ((array) $card as $name => $value) {
                if (!in_array($name, $skip, true)) {
                    $row[$name] = $value;
                }
            }
            foreach ([self::AREA_IMAGE, self::AREA_PRIMARY, self::AREA_ALT] as $area) {
                $file = self::get_file($context, $area, (int) $card->id);
                $row[$area] = $file ? $file->get_contenthash() : '';
            }
            $options = [];
            foreach (self::get_options((int) $card->id) as $option) {
                $file = self::get_file($context, self::AREA_OPTION, (int) $option->id);
                $options[] = [$option->stableid, $option->iscorrect, $option->source, $option->sourcestableid,
                    $option->transcript, $file ? $file->get_contenthash() : ''];
            }
            $row['options'] = $options;
            $data[] = $row;
        }
        return sha1(json_encode($data));
    }

    // Cards.

    /**
     * Cards of a version in authored order.
     *
     * @param int $versionid version id
     * @return stdClass[] id => card
     */
    public static function get_cards(int $versionid): array {
        global $DB;
        return $DB->get_records('kupuhou_card', ['versionid' => $versionid], 'sortorder, id');
    }

    /**
     * One card.
     *
     * @param int $cardid card id
     * @param int $strictness MUST_EXIST or IGNORE_MISSING
     * @return stdClass|false
     */
    public static function get_card(int $cardid, int $strictness = MUST_EXIST) {
        global $DB;
        return $DB->get_record('kupuhou_card', ['id' => $cardid], '*', $strictness);
    }

    /**
     * Create a card in a version (normally the draft).
     *
     * @param stdClass $kupuhou activity record
     * @param int $versionid version id
     * @param stdClass $data card fields (word, alttext ...)
     * @return int card id
     */
    public static function create_card(stdClass $kupuhou, int $versionid, stdClass $data): int {
        global $DB;
        $now = time();
        $card = self::clean_card_fields($data);
        $card->kupuhouid = $kupuhou->id;
        $card->versionid = $versionid;
        $card->stableid = 0;
        $card->sortorder = isset($data->sortorder) ? (int) $data->sortorder : self::next_card_sortorder($versionid);
        $card->timecreated = $now;
        $card->timemodified = $now;
        $card->id = $DB->insert_record('kupuhou_card', $card);
        $DB->set_field('kupuhou_card', 'stableid', $card->id, ['id' => $card->id]);
        return (int) $card->id;
    }

    /**
     * Update the fields of a card.
     *
     * @param int $cardid card id
     * @param stdClass $data card fields to change
     * @return void
     */
    public static function update_card(int $cardid, stdClass $data): void {
        global $DB;
        $card = self::clean_card_fields($data);
        $card->id = $cardid;
        $card->timemodified = time();
        $DB->update_record('kupuhou_card', $card);
    }

    /**
     * Keep only known card fields, cleaned.
     *
     * @param stdClass $data raw data
     * @return stdClass
     */
    private static function clean_card_fields(stdClass $data): stdClass {
        $card = new stdClass();
        foreach (['word', 'cardkey', 'pool'] as $field) {
            if (property_exists($data, $field)) {
                $value = trim(clean_param((string) $data->$field, PARAM_TEXT));
                $card->$field = $value === '' ? null : \core_text::substr($value, 0, $field === 'word' ? 255 : 100);
            }
        }
        foreach (['translation', 'notes', 'alttext', 'primarytranscript', 'prompt'] as $field) {
            if (property_exists($data, $field)) {
                $card->$field = trim(clean_param((string) $data->$field, PARAM_TEXT));
            }
        }
        if (property_exists($data, 'promptlang')) {
            $lang = clean_param((string) $data->promptlang, PARAM_LANG) ?: clean_param(
                (string) $data->promptlang,
                PARAM_ALPHANUMEXT
            );
            $card->promptlang = $lang === '' ? null : \core_text::substr($lang, 0, 30);
        }
        foreach (['decorative', 'excludedistractor'] as $field) {
            if (property_exists($data, $field)) {
                $card->$field = empty($data->$field) ? 0 : 1;
            }
        }
        if (property_exists($data, 'fade')) {
            $card->fade = ($data->fade === null || $data->fade === '') ? null : (empty($data->fade) ? 0 : 1);
        }
        if (property_exists($data, 'fadewidth')) {
            $card->fadewidth = ($data->fadewidth === null || $data->fadewidth === '') ? null
                : self::clamp_fade($data->fadewidth);
        }
        if (property_exists($data, 'cardmode')) {
            $mode = (int) $data->cardmode;
            $card->cardmode = in_array($mode, [self::MODE_FOLLOW, self::MODE_MANUAL, self::MODE_AUTO], true) ? $mode
                : self::MODE_FOLLOW;
        }
        if (property_exists($data, 'correctsource')) {
            $card->correctsource = ($data->correctsource === null || $data->correctsource === '') ? null
                : ((int) $data->correctsource === self::CORRECT_ALT ? self::CORRECT_ALT : self::CORRECT_PRIMARY);
        }
        if (property_exists($data, 'equivalents')) {
            $ids = is_array($data->equivalents) ? $data->equivalents : explode(',', (string) $data->equivalents);
            $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));
            sort($ids);
            $card->equivalents = $ids ? implode(',', $ids) : null;
        }
        return $card;
    }

    /**
     * Clamp a fade width to 0-50.
     *
     * @param mixed $value raw value
     * @return int
     */
    public static function clamp_fade($value): int {
        return max(0, min(50, (int) round((float) $value)));
    }

    /**
     * Delete one card with its options and media.
     *
     * @param context_module $context module context
     * @param int $cardid card id
     * @return void
     */
    public static function delete_card(context_module $context, int $cardid): void {
        self::delete_cards($context, [$cardid]);
    }

    /**
     * Delete cards with their options and media.
     *
     * @param context_module $context module context
     * @param int[] $cardids card ids
     * @return void
     */
    public static function delete_cards(context_module $context, array $cardids): void {
        global $DB;
        if (!$cardids) {
            return;
        }
        $fs = get_file_storage();
        foreach ($cardids as $cardid) {
            foreach (self::get_options((int) $cardid) as $option) {
                $fs->delete_area_files($context->id, self::COMPONENT, self::AREA_OPTION, $option->id);
            }
            foreach ([self::AREA_IMAGE, self::AREA_PRIMARY, self::AREA_ALT] as $area) {
                $fs->delete_area_files($context->id, self::COMPONENT, $area, $cardid);
            }
        }
        [$insql, $params] = $DB->get_in_or_equal($cardids);
        $DB->delete_records_select('kupuhou_option', "cardid $insql", $params);
        $DB->delete_records_select('kupuhou_card', "id $insql", $params);
    }

    /**
     * Duplicate a card (a new card, not a new version of it) right after the original.
     *
     * @param context_module $context module context
     * @param int $cardid card id
     * @return int id of the copy
     */
    public static function duplicate_card(context_module $context, int $cardid): int {
        global $DB;
        $card = self::get_card($cardid);
        $ids = array_map('intval', array_keys(self::get_cards((int) $card->versionid)));
        $newid = self::copy_card($context, $card, (int) $card->versionid, false);
        // Put the copy right after the original.
        $order = [];
        foreach ($ids as $id) {
            $order[] = $id;
            if ($id === $cardid) {
                $order[] = $newid;
            }
        }
        self::reorder_cards((int) $card->versionid, $order);
        if ($card->word !== null && $card->word !== '') {
            $DB->set_field(
                'kupuhou_card',
                'word',
                \core_text::substr(get_string('copyof', 'mod_kupuhou', $card->word), 0, 255),
                ['id' => $newid]
            );
        }
        return $newid;
    }

    /**
     * Put the cards of a version in the given order (ids not listed keep their relative order at the end).
     *
     * @param int $versionid version id
     * @param int[] $cardids card ids in the wanted order
     * @return void
     */
    public static function reorder_cards(int $versionid, array $cardids): void {
        global $DB;
        $cards = self::get_cards($versionid);
        $order = [];
        foreach ($cardids as $id) {
            if (isset($cards[$id]) && !in_array((int) $id, $order, true)) {
                $order[] = (int) $id;
            }
        }
        foreach (array_keys($cards) as $id) {
            if (!in_array((int) $id, $order, true)) {
                $order[] = (int) $id;
            }
        }
        foreach ($order as $index => $id) {
            if ((int) $cards[$id]->sortorder !== $index) {
                $DB->set_field('kupuhou_card', 'sortorder', $index, ['id' => $id]);
            }
        }
    }

    /**
     * Move a card one place up or down.
     *
     * @param int $cardid card id
     * @param int $direction -1 up, 1 down
     * @return void
     */
    public static function move_card(int $cardid, int $direction): void {
        $card = self::get_card($cardid);
        $ids = array_map('intval', array_keys(self::get_cards((int) $card->versionid)));
        $pos = array_search($cardid, $ids, true);
        $target = $pos + ($direction < 0 ? -1 : 1);
        if ($pos === false || $target < 0 || $target >= count($ids)) {
            return;
        }
        [$ids[$pos], $ids[$target]] = [$ids[$target], $ids[$pos]];
        self::reorder_cards((int) $card->versionid, $ids);
    }

    /**
     * Next sort order in a version.
     *
     * @param int $versionid version id
     * @return int
     */
    private static function next_card_sortorder(int $versionid): int {
        global $DB;
        $max = $DB->get_field_sql('SELECT MAX(sortorder) FROM {kupuhou_card} WHERE versionid = ?', [$versionid]);
        return $max === null || $max === false ? 0 : (int) $max + 1;
    }

    // Options.

    /**
     * Options of a card in authored order.
     *
     * @param int $cardid card id
     * @return stdClass[] id => option
     */
    public static function get_options(int $cardid): array {
        global $DB;
        return $DB->get_records('kupuhou_option', ['cardid' => $cardid], 'sortorder, id');
    }

    /**
     * Options of every card of a version, grouped by card id.
     *
     * @param int $versionid version id
     * @return array cardid => [optionid => option]
     */
    public static function get_options_for_version(int $versionid): array {
        global $DB;
        $grouped = [];
        foreach ($DB->get_records('kupuhou_option', ['versionid' => $versionid], 'cardid, sortorder, id') as $option) {
            $grouped[(int) $option->cardid][(int) $option->id] = $option;
        }
        return $grouped;
    }

    /**
     * Create an option on a card.
     *
     * @param int $cardid card id
     * @param stdClass $data iscorrect, source, sourcestableid, transcript, sortorder
     * @return int option id
     */
    public static function create_option(int $cardid, stdClass $data): int {
        global $DB;
        $card = self::get_card($cardid);
        $now = time();
        $option = (object) [
            'cardid' => $cardid,
            'versionid' => $card->versionid,
            'stableid' => 0,
            'sortorder' => isset($data->sortorder) ? (int) $data->sortorder : count(self::get_options($cardid)),
            'iscorrect' => empty($data->iscorrect) ? 0 : 1,
            'source' => self::clean_source($data->source ?? self::SOURCE_OWN),
            'sourcestableid' => (int) ($data->sourcestableid ?? 0),
            'transcript' => trim(clean_param((string) ($data->transcript ?? ''), PARAM_TEXT)),
            'timecreated' => $now,
            'timemodified' => $now,
        ];
        $option->id = $DB->insert_record('kupuhou_option', $option);
        $DB->set_field('kupuhou_option', 'stableid', $option->id, ['id' => $option->id]);
        return (int) $option->id;
    }

    /**
     * Update an option.
     *
     * @param int $optionid option id
     * @param stdClass $data fields to change
     * @return void
     */
    public static function update_option(int $optionid, stdClass $data): void {
        global $DB;
        $option = (object) ['id' => $optionid, 'timemodified' => time()];
        if (property_exists($data, 'iscorrect')) {
            $option->iscorrect = empty($data->iscorrect) ? 0 : 1;
        }
        if (property_exists($data, 'source')) {
            $option->source = self::clean_source($data->source);
        }
        if (property_exists($data, 'sourcestableid')) {
            $option->sourcestableid = (int) $data->sourcestableid;
        }
        if (property_exists($data, 'transcript')) {
            $option->transcript = trim(clean_param((string) $data->transcript, PARAM_TEXT));
        }
        if (property_exists($data, 'sortorder')) {
            $option->sortorder = (int) $data->sortorder;
        }
        $DB->update_record('kupuhou_option', $option);
    }

    /**
     * Delete an option and its recording.
     *
     * @param context_module $context module context
     * @param int $optionid option id
     * @return void
     */
    public static function delete_option(context_module $context, int $optionid): void {
        global $DB;
        get_file_storage()->delete_area_files($context->id, self::COMPONENT, self::AREA_OPTION, $optionid);
        $DB->delete_records('kupuhou_option', ['id' => $optionid]);
    }

    /**
     * A valid option source.
     *
     * @param mixed $source raw value
     * @return int
     */
    private static function clean_source($source): int {
        $source = (int) $source;
        return in_array($source, [self::SOURCE_OWN, self::SOURCE_PRIMARY, self::SOURCE_ALT, self::SOURCE_CARD], true)
            ? $source : self::SOURCE_OWN;
    }

    // Effective settings.

    /**
     * Whether a card uses automatic distractors.
     *
     * @param stdClass $card card record
     * @param stdClass $settings activity record or settings snapshot (distractormode)
     * @return bool
     */
    public static function is_auto(stdClass $card, stdClass $settings): bool {
        if ((int) $card->cardmode === self::MODE_MANUAL) {
            return false;
        }
        if ((int) $card->cardmode === self::MODE_AUTO) {
            return true;
        }
        return (int) ($settings->distractormode ?? 0) === self::DISTRACTORS_AUTO;
    }

    /**
     * The recording an automatic card uses as its correct answer.
     *
     * @param stdClass $card card record
     * @param stdClass $settings activity record or snapshot (correctsource)
     * @return int CORRECT_PRIMARY or CORRECT_ALT
     */
    public static function auto_correct_source(stdClass $card, stdClass $settings): int {
        if ($card->correctsource !== null && $card->correctsource !== '') {
            return (int) $card->correctsource === self::CORRECT_ALT ? self::CORRECT_ALT : self::CORRECT_PRIMARY;
        }
        return (int) ($settings->correctsource ?? 0) === self::CORRECT_ALT ? self::CORRECT_ALT : self::CORRECT_PRIMARY;
    }

    /**
     * Where the recording of a manual option is stored.
     *
     * @param stdClass $option option record
     * @param stdClass $card its card
     * @param array $cardsbystable stableid => card of the same version (for SOURCE_CARD)
     * @return array|null [filearea, itemid], or null when the source does not exist
     */
    public static function option_file_ref(stdClass $option, stdClass $card, array $cardsbystable): ?array {
        switch ((int) $option->source) {
            case self::SOURCE_PRIMARY:
                return [self::AREA_PRIMARY, (int) $card->id];
            case self::SOURCE_ALT:
                return [self::AREA_ALT, (int) $card->id];
            case self::SOURCE_CARD:
                $source = $cardsbystable[(int) $option->sourcestableid] ?? null;
                return $source ? [self::AREA_PRIMARY, (int) $source->id] : null;
            default:
                return [self::AREA_OPTION, (int) $option->id];
        }
    }

    /**
     * The stable id of the vocabulary card a manual option's recording belongs to (0 = unknown).
     *
     * @param stdClass $option option record
     * @param stdClass $card its card
     * @return int
     */
    public static function option_source_stableid(stdClass $option, stdClass $card): int {
        if (in_array((int) $option->source, [self::SOURCE_PRIMARY, self::SOURCE_ALT], true)) {
            return (int) $card->stableid;
        }
        return (int) $option->sourcestableid;
    }

    /**
     * Cards that may serve as automatic distractors for a card.
     *
     * Excluded: the card itself, cards marked as equivalent (either way), cards excluded from the pool, cards
     * outside the card's pool (when it has one), and cards whose primary recording is the same audio as the
     * target's primary or correct recording. Duplicate recordings are kept once.
     *
     * @param context_module $context module context
     * @param stdClass $card the target card
     * @param stdClass[] $cards every card of the same version
     * @param stdClass $settings activity record or snapshot
     * @return stdClass[] eligible cards, keyed by stableid
     */
    public static function distractor_candidates(
        context_module $context,
        stdClass $card,
        array $cards,
        stdClass $settings
    ): array {
        $hash = function (string $area, int $itemid) use ($context): string {
            $file = self::get_file($context, $area, $itemid);
            return $file ? $file->get_contenthash() : '';
        };
        $targethashes = array_filter([
            $hash(self::AREA_PRIMARY, (int) $card->id),
            self::auto_correct_source($card, $settings) === self::CORRECT_ALT ? $hash(self::AREA_ALT, (int) $card->id) : '',
        ]);
        $equivalents = self::split_ids($card->equivalents);
        $pool = trim((string) $card->pool);
        $eligible = [];
        $seen = $targethashes;
        foreach ($cards as $other) {
            if ((int) $other->stableid === (int) $card->stableid || !empty($other->excludedistractor)) {
                continue;
            }
            if (
                in_array((int) $other->stableid, $equivalents, true)
                    || in_array((int) $card->stableid, self::split_ids($other->equivalents), true)
            ) {
                continue;
            }
            if ($pool !== '' && \core_text::strtolower(trim((string) $other->pool)) !== \core_text::strtolower($pool)) {
                continue;
            }
            $otherhash = $hash(self::AREA_PRIMARY, (int) $other->id);
            if ($otherhash === '' || in_array($otherhash, $seen, true)) {
                continue;
            }
            $seen[] = $otherhash;
            $eligible[(int) $other->stableid] = $other;
        }
        return $eligible;
    }

    /**
     * Parse a comma-separated id list.
     *
     * @param string|null $value list
     * @return int[]
     */
    public static function split_ids(?string $value): array {
        if ($value === null || trim($value) === '') {
            return [];
        }
        return array_values(array_filter(array_map('intval', explode(',', $value))));
    }

    // Validation and publication.

    /**
     * Problems that stop a card from being published, as lang string keys (component mod_kupuhou).
     *
     * @param context_module $context module context
     * @param stdClass $card card record
     * @param stdClass[] $options its options
     * @param stdClass[] $cards every card of the same version
     * @param stdClass $settings activity record
     * @return array[] [['key' => lang key, 'a' => mixed]]
     */
    public static function card_problems(
        context_module $context,
        stdClass $card,
        array $options,
        array $cards,
        stdClass $settings
    ): array {
        $problems = [];
        $has = fn(string $area, int $itemid): bool => self::get_file($context, $area, $itemid) !== null;
        if (!$has(self::AREA_IMAGE, (int) $card->id)) {
            $problems[] = ['key' => 'problem_noimage', 'a' => null];
        }
        if (empty($card->decorative) && trim((string) $card->alttext) === '') {
            $problems[] = ['key' => 'problem_noalttext', 'a' => null];
        }
        if (!$has(self::AREA_PRIMARY, (int) $card->id)) {
            $problems[] = ['key' => 'problem_noprimary', 'a' => null];
        }
        if (self::is_auto($card, $settings)) {
            if (self::auto_correct_source($card, $settings) === self::CORRECT_ALT && !$has(self::AREA_ALT, (int) $card->id)) {
                $problems[] = ['key' => 'problem_noalt', 'a' => null];
            }
            $need = max(self::MIN_OPTIONS, min(self::MAX_OPTIONS, (int) $settings->numoptions)) - 1;
            $count = count(self::distractor_candidates($context, $card, $cards, $settings));
            if ($count < $need) {
                $problems[] = ['key' => 'problem_pooltoosmall', 'a' => (object) ['need' => $need, 'have' => $count]];
            }
            return $problems;
        }
        $count = count($options);
        if ($count < self::MIN_OPTIONS) {
            $problems[] = ['key' => 'problem_toofewoptions', 'a' => self::MIN_OPTIONS];
        } else if ($count > self::MAX_OPTIONS) {
            $problems[] = ['key' => 'problem_toomanyoptions', 'a' => self::MAX_OPTIONS];
        }
        $correct = count(array_filter($options, fn($o) => !empty($o->iscorrect)));
        if ($correct === 0) {
            $problems[] = ['key' => 'problem_nocorrect', 'a' => null];
        } else if ($correct > 1) {
            $problems[] = ['key' => 'problem_manycorrect', 'a' => null];
        }
        $bystable = [];
        foreach ($cards as $other) {
            $bystable[(int) $other->stableid] = $other;
        }
        foreach (array_values($options) as $index => $option) {
            $ref = self::option_file_ref($option, $card, $bystable);
            if ($ref === null || !$has($ref[0], $ref[1])) {
                $problems[] = ['key' => 'problem_optionnoaudio', 'a' => $index + 1];
            }
        }
        return $problems;
    }

    /**
     * Problems of every card of a version.
     *
     * @param context_module $context module context
     * @param stdClass $kupuhou activity record
     * @param int $versionid version id
     * @return array ['cards' => [cardid => problems], 'global' => problems]
     */
    public static function version_problems(context_module $context, stdClass $kupuhou, int $versionid): array {
        $cards = self::get_cards($versionid);
        $options = self::get_options_for_version($versionid);
        $result = ['cards' => [], 'global' => []];
        if (!$cards) {
            $result['global'][] = ['key' => 'problem_nocards', 'a' => null];
        }
        foreach ($cards as $card) {
            $problems = self::card_problems($context, $card, $options[(int) $card->id] ?? [], $cards, $kupuhou);
            if ($problems) {
                $result['cards'][(int) $card->id] = $problems;
            }
        }
        return $result;
    }

    /**
     * The material hash of a card: what completion credit depends on (target recording, correct recording,
     * the authored option recordings and which is correct, and the matching mode). Texts and the image are not
     * part of it, so fixing a typo or an image keeps learners' matches.
     *
     * @param context_module $context module context
     * @param stdClass $card card record
     * @param stdClass[] $options its options
     * @param stdClass[] $cards every card of the version
     * @param stdClass $settings activity record
     * @return string sha1
     */
    public static function material_hash(
        context_module $context,
        stdClass $card,
        array $options,
        array $cards,
        stdClass $settings
    ): string {
        $hash = function (?array $ref) use ($context): string {
            if ($ref === null) {
                return '';
            }
            $file = self::get_file($context, $ref[0], $ref[1]);
            return $file ? $file->get_contenthash() : '';
        };
        $parts = ['primary' => $hash([self::AREA_PRIMARY, (int) $card->id])];
        if (self::is_auto($card, $settings)) {
            $parts['mode'] = 'auto';
            $parts['correct'] = self::auto_correct_source($card, $settings) === self::CORRECT_ALT
                ? $hash([self::AREA_ALT, (int) $card->id]) : $parts['primary'];
        } else {
            $bystable = [];
            foreach ($cards as $other) {
                $bystable[(int) $other->stableid] = $other;
            }
            $parts['mode'] = 'manual';
            $opts = [];
            foreach ($options as $option) {
                $opts[] = [$hash(self::option_file_ref($option, $card, $bystable)), (int) $option->iscorrect];
            }
            usort($opts, fn($a, $b) => strcmp($a[0] . $a[1], $b[0] . $b[1]));
            $parts['options'] = $opts;
        }
        return sha1(json_encode($parts));
    }

    /**
     * Compare the draft with the published version, card by card.
     *
     * @param context_module $context module context
     * @param stdClass $kupuhou activity record
     * @param int $draftid draft version id
     * @return array ['added' => [card], 'removed' => [card], 'changed' => [card] (material), 'edited' => [card]
     *      (not material), 'material' => bool]
     */
    public static function compare_with_current(context_module $context, stdClass $kupuhou, int $draftid): array {
        $result = ['added' => [], 'removed' => [], 'changed' => [], 'edited' => [], 'material' => false];
        $draftcards = self::get_cards($draftid);
        $draftoptions = self::get_options_for_version($draftid);
        $current = self::get_current_version($kupuhou);
        $old = [];
        if ($current) {
            foreach (self::get_cards((int) $current->id) as $card) {
                $old[(int) $card->stableid] = $card;
            }
        }
        $seen = [];
        foreach ($draftcards as $card) {
            $stable = (int) $card->stableid;
            $seen[$stable] = true;
            if (!isset($old[$stable])) {
                $result['added'][] = $card;
                continue;
            }
            $newhash = self::material_hash($context, $card, $draftoptions[(int) $card->id] ?? [], $draftcards, $kupuhou);
            if ($newhash !== (string) $old[$stable]->materialhash) {
                $result['changed'][] = $card;
            }
        }
        foreach ($old as $stable => $card) {
            if (!isset($seen[$stable])) {
                $result['removed'][] = $card;
            }
        }
        $result['material'] = $current !== null
            && ($result['added'] || $result['removed'] || $result['changed']);
        return $result;
    }

    /**
     * Publish the draft.
     *
     * @param context_module $context module context
     * @param stdClass $kupuhou activity record
     * @param int $policy POLICY_KEEP or POLICY_REEVALUATE
     * @return stdClass the new published version
     * @throws moodle_exception when the draft has problems or there is no draft
     */
    public static function publish(context_module $context, stdClass $kupuhou, int $policy = self::POLICY_KEEP): stdClass {
        global $DB, $USER;
        $lock = self::lock('draft_' . $kupuhou->id);
        try {
            $draft = self::get_draft_version($context, $kupuhou, false);
            if (!$draft) {
                throw new moodle_exception('errornodraft', 'mod_kupuhou');
            }
            $problems = self::version_problems($context, $kupuhou, (int) $draft->id);
            if ($problems['cards'] || $problems['global']) {
                throw new moodle_exception('errorcannotpublish', 'mod_kupuhou');
            }
            $comparison = self::compare_with_current($context, $kupuhou, (int) $draft->id);
            $cards = self::get_cards((int) $draft->id);
            $options = self::get_options_for_version((int) $draft->id);

            $transaction = $DB->start_delegated_transaction();
            foreach ($cards as $card) {
                $hash = self::material_hash($context, $card, $options[(int) $card->id] ?? [], $cards, $kupuhou);
                $DB->set_field('kupuhou_card', 'materialhash', $hash, ['id' => $card->id]);
            }
            $now = time();
            $max = (int) $DB->get_field_sql(
                'SELECT MAX(versionnum) FROM {kupuhou_version} WHERE kupuhouid = ?',
                [$kupuhou->id]
            );
            $current = self::get_current_version($kupuhou);
            if ($current) {
                $DB->set_field('kupuhou_version', 'status', self::STATUS_RETIRED, ['id' => $current->id]);
            }
            $draft->versionnum = $max + 1;
            $draft->status = self::STATUS_PUBLISHED;
            $draft->settings = json_encode(self::settings_snapshot($kupuhou));
            $draft->cardcount = count($cards);
            $draft->materialchange = $comparison['material'] ? 1 : 0;
            $draft->completionpolicy = $policy === self::POLICY_REEVALUATE ? self::POLICY_REEVALUATE : self::POLICY_KEEP;
            $draft->timepublished = $now;
            $draft->publishedby = $USER->id;
            $DB->update_record('kupuhou_version', $draft);
            $DB->set_field('kupuhou', 'currentversionid', $draft->id, ['id' => $kupuhou->id]);
            $kupuhou->currentversionid = $draft->id;
            $transaction->allow_commit();
        } finally {
            if ($lock) {
                $lock->release();
            }
        }

        if ($current) {
            self::delete_unused_version($context, $current);
        }
        \mod_kupuhou\event\content_published::create([
            'objectid' => $draft->id,
            'context' => $context,
            'other' => ['versionnum' => (int) $draft->versionnum, 'cardcount' => (int) $draft->cardcount,
                'materialchange' => (int) $draft->materialchange, 'policy' => (int) $draft->completionpolicy],
        ])->trigger();
        if ($draft->completionpolicy === self::POLICY_REEVALUATE) {
            progress::reevaluate_all($kupuhou, $context);
        }
        return $draft;
    }

    /**
     * Delete a retired version when no session refers to it any more.
     *
     * @param context_module $context module context
     * @param stdClass $version version record
     * @return bool deleted
     */
    public static function delete_unused_version(context_module $context, stdClass $version): bool {
        global $DB;
        if ((int) $version->status !== self::STATUS_RETIRED) {
            return false;
        }
        if (
            $DB->record_exists('kupuhou_session', ['versionid' => $version->id])
                || $DB->record_exists('kupuhou_playback', ['versionid' => $version->id])
        ) {
            return false;
        }
        self::delete_version($context, $version);
        return true;
    }

    /**
     * A card's label for a form menu (the word, else the alt text, else its number), escaped: formslib prints
     * option texts as HTML.
     *
     * @param stdClass $card card
     * @param int $number the card's number in its version, from 1
     * @return string HTML-safe label
     */
    public static function card_menu_label(stdClass $card, int $number): string {
        if (trim((string) $card->word) !== '') {
            $label = $card->word;
        } else if (trim((string) $card->alttext) !== '') {
            $label = $card->alttext;
        } else {
            $label = get_string('cardnumber', 'mod_kupuhou', $number);
        }
        return s(shorten_text($label, 60));
    }

    /**
     * A card of the given draft, or an exception.
     *
     * @param int $cardid card id
     * @param stdClass $draft draft version
     * @return stdClass
     * @throws moodle_exception when the card is not in the draft
     */
    public static function get_draft_card(int $cardid, stdClass $draft): stdClass {
        $card = self::get_card($cardid);
        if ((int) $card->versionid !== (int) $draft->id) {
            throw new moodle_exception('invalidrecord', 'error');
        }
        return $card;
    }

    /** @var string[] Activity settings that define what a version's cards present: they apply through publishing. */
    const CONTENT_SETTINGS = ['numoptions', 'distractormode', 'correctsource'];

    /**
     * The activity record as a published version is interpreted: content-defining settings come from the
     * snapshot taken when the version was published, so a later settings change waits for the next publish.
     *
     * @param stdClass $kupuhou activity record
     * @param stdClass $version version record
     * @return stdClass a copy of the activity record
     */
    public static function version_settings(stdClass $kupuhou, stdClass $version): stdClass {
        $settings = clone $kupuhou;
        if ((int) $version->status === self::STATUS_DRAFT) {
            return $settings;
        }
        $snapshot = json_decode((string) ($version->settings ?? ''), true) ?: [];
        foreach (self::CONTENT_SETTINGS as $field) {
            if (array_key_exists($field, $snapshot)) {
                $settings->$field = (int) $snapshot[$field];
            }
        }
        return $settings;
    }

    /**
     * Whether a content-defining setting changed since the published version (it applies when the draft is published).
     *
     * @param stdClass $kupuhou activity record
     * @return bool
     */
    public static function settings_pending(stdClass $kupuhou): bool {
        $current = self::get_current_version($kupuhou);
        if (!$current) {
            return false;
        }
        $published = self::version_settings($kupuhou, $current);
        foreach (self::CONTENT_SETTINGS as $field) {
            if ((int) $published->$field !== (int) $kupuhou->$field) {
                return true;
            }
        }
        return false;
    }

    /**
     * The activity settings that interpret a version's content.
     *
     * @param stdClass $kupuhou activity record
     * @return array
     */
    public static function settings_snapshot(stdClass $kupuhou): array {
        $snapshot = [];
        foreach (
            ['numoptions', 'distractormode', 'correctsource', 'completionmode', 'requirecorrect', 'enablerevision',
                'showwordcards', 'showwordsummary'] as $field
        ) {
            $snapshot[$field] = (int) $kupuhou->$field;
        }
        return $snapshot;
    }

    // Media.

    /**
     * Kind of a file area.
     *
     * @param string $filearea area
     * @return string 'image' or 'audio'
     */
    public static function area_kind(string $filearea): string {
        return in_array($filearea, [self::AREA_IMAGE, self::AREA_MASCOT], true) ? 'image' : 'audio';
    }

    /**
     * The labels of the choices in the order they are shown: the language string "choicelabels" (A, E, I, O, U, Wh,
     * the Māori vowels and then Wh), split at commas. When it names fewer labels than there are choices, numbers
     * label the rest.
     *
     * @return string[] index 0 = the first choice
     */
    public static function choice_labels(): array {
        $labels = array_values(array_filter(
            array_map('trim', explode(',', get_string('choicelabels', 'mod_kupuhou'))),
            fn($label) => $label !== ''
        ));
        for ($i = count($labels); $i < self::MAX_OPTIONS; $i++) {
            $labels[] = (string) ($i + 1);
        }
        return $labels;
    }

    /**
     * Whether the site lets teachers choose automatic distractors (the "Allow automatic distractors" setting; on
     * when it was never saved). Cards and activities that already use them keep them when it is off.
     *
     * @return bool
     */
    public static function auto_allowed(): bool {
        $value = get_config('mod_kupuhou', 'allowauto');
        return $value === false || !empty($value);
    }

    /**
     * File manager options for an area.
     *
     * @param string $filearea area
     * @param int $maxbytes largest file (0 = site limit)
     * @return array
     */
    public static function filemanager_options(string $filearea, int $maxbytes = 0): array {
        $types = self::area_kind($filearea) === 'image'
            ? ['.jpg', '.jpeg', '.png', '.gif', '.webp']
            : ['.mp3', '.m4a', '.ogg', '.oga', '.wav'];
        return [
            'subdirs' => 0,
            'maxfiles' => 1,
            'maxbytes' => $maxbytes,
            'accepted_types' => $types,
            'return_types' => FILE_INTERNAL,
        ];
    }

    /**
     * Canonical extension of media content, from its first bytes.
     *
     * @param string $head the first 16 bytes or more
     * @return string|null jpg, png, gif, webp, wav, ogg, mp3, m4a or null
     */
    public static function sniff_media_type(string $head): ?string {
        if (strncmp($head, "\xFF\xD8\xFF", 3) === 0) {
            return 'jpg';
        }
        if (strncmp($head, "\x89PNG\r\n\x1A\n", 8) === 0) {
            return 'png';
        }
        if (strncmp($head, 'GIF87a', 6) === 0 || strncmp($head, 'GIF89a', 6) === 0) {
            return 'gif';
        }
        if (strncmp($head, 'RIFF', 4) === 0 && substr($head, 8, 4) === 'WEBP') {
            return 'webp';
        }
        if (strncmp($head, 'RIFF', 4) === 0 && substr($head, 8, 4) === 'WAVE') {
            return 'wav';
        }
        if (strncmp($head, 'OggS', 4) === 0) {
            return 'ogg';
        }
        if (strncmp($head, 'ID3', 3) === 0) {
            return 'mp3';
        }
        if (strlen($head) >= 2 && ord($head[0]) === 0xFF && (ord($head[1]) & 0xE0) === 0xE0) {
            return 'mp3';
        }
        // ISO-BMFF: only the audio major brands are m4a here; video (avc1, qt) and image (heic, heif, avif, mif1, msf1)
        // brands are refused. The general brands (isom, iso2, mp41, mp42) need the tracks: sniff_handle().
        if (mp4::has_brand($head, mp4::AUDIO_BRANDS)) {
            return 'm4a';
        }
        return null;
    }

    /**
     * Canonical extension of an open file's content. The first bytes decide, except for an MP4 file of a general brand,
     * which is m4a when it holds sound and no picture.
     *
     * @param resource $handle seekable stream at its start; the caller closes it
     * @param int $size length of the file in bytes
     * @return string|null as sniff_media_type()
     */
    public static function sniff_handle($handle, int $size): ?string {
        $head = (string) fread($handle, 16);
        return self::sniff_media_type($head) ?? (mp4::is_audio_only($handle, $size) ? 'm4a' : null);
    }

    /**
     * Canonical extension of a stored file's content.
     *
     * @param stored_file $file file
     * @return string|null as sniff_media_type()
     */
    public static function sniff_stored_file(stored_file $file): ?string {
        $handle = $file->get_content_file_handle();
        if (!$handle) {
            return null;
        }
        $type = self::sniff_handle($handle, (int) $file->get_filesize());
        fclose($handle);
        return $type;
    }

    /**
     * Canonical extension of content held in memory.
     *
     * @param string $content file bytes
     * @return string|null as sniff_media_type()
     */
    public static function sniff_string(string $content): ?string {
        $handle = fopen('php://temp', 'w+b');
        fwrite($handle, $content);
        rewind($handle);
        $type = self::sniff_handle($handle, strlen($content));
        fclose($handle);
        return $type;
    }

    /**
     * Whether a sniffed type is accepted in an area.
     *
     * @param string $filearea area
     * @param string|null $ext sniffed extension
     * @return bool
     */
    public static function type_allowed(string $filearea, ?string $ext): bool {
        if ($ext === null) {
            return false;
        }
        return in_array($ext, self::area_kind($filearea) === 'image' ? self::IMAGE_TYPES : self::AUDIO_TYPES, true);
    }

    /**
     * Neutral stored name for an area.
     *
     * @param string $filearea area
     * @param string $ext canonical extension
     * @return string
     */
    public static function stored_filename(string $filearea, string $ext): string {
        return (self::area_kind($filearea) === 'image' ? 'image' : 'audio') . '.' . $ext;
    }

    /**
     * The first bytes of a stored file.
     *
     * @param stored_file $file file
     * @return string
     */
    public static function read_head(stored_file $file): string {
        $handle = $file->get_content_file_handle();
        if (!$handle) {
            return '';
        }
        $head = (string) fread($handle, 16);
        fclose($handle);
        return $head;
    }

    /**
     * Store a stored file (e.g. from an import stage) as the single file of an area item.
     *
     * @param context_module $context module context
     * @param string $filearea area
     * @param int $itemid card or option id
     * @param stored_file $source file to copy
     * @return stored_file
     * @throws moodle_exception invalidmediafile when the content is not accepted in the area
     */
    public static function save_file_from_stored_file(
        context_module $context,
        string $filearea,
        int $itemid,
        stored_file $source
    ): stored_file {
        $ext = self::sniff_stored_file($source);
        if (!self::type_allowed($filearea, $ext)) {
            // Plain text: the one caller, card.php, escapes the message where it shows it.
            throw new moodle_exception('invalidmediafile', 'mod_kupuhou', '', $source->get_filename());
        }
        $fs = get_file_storage();
        $fs->delete_area_files($context->id, self::COMPONENT, $filearea, $itemid);
        return $fs->create_file_from_storedfile([
            'contextid' => $context->id,
            'component' => self::COMPONENT,
            'filearea' => $filearea,
            'itemid' => $itemid,
            'filepath' => '/',
            'filename' => self::stored_filename($filearea, $ext),
        ], $source);
    }

    /**
     * Store raw bytes as the single file of an area item.
     *
     * @param context_module $context module context
     * @param string $filearea area
     * @param int $itemid card or option id
     * @param string $content file bytes
     * @return stored_file
     * @throws moodle_exception invalidmediafile when the content is not accepted in the area
     */
    public static function save_file_from_string(
        context_module $context,
        string $filearea,
        int $itemid,
        string $content
    ): stored_file {
        $ext = self::sniff_string($content);
        if (!self::type_allowed($filearea, $ext)) {
            throw new moodle_exception('invalidmediafile', 'mod_kupuhou', '', $filearea . '/' . $itemid);
        }
        $fs = get_file_storage();
        $fs->delete_area_files($context->id, self::COMPONENT, $filearea, $itemid);
        return $fs->create_file_from_string([
            'contextid' => $context->id,
            'component' => self::COMPONENT,
            'filearea' => $filearea,
            'itemid' => $itemid,
            'filepath' => '/',
            'filename' => self::stored_filename($filearea, $ext),
        ], $content);
    }

    /**
     * Save the file the user put into a form's file manager (draft area). An empty draft area removes the file.
     *
     * Only one file at the root of the draft area is accepted, and only when its content is an accepted type.
     *
     * @param context_module $context module context
     * @param string $filearea area
     * @param int $itemid card or option id
     * @param int $draftitemid draft item id of the file manager
     * @return bool true when a file is now stored, false when the area is empty
     * @throws moodle_exception invalidmediafile when the content is not accepted
     */
    public static function save_file_from_draft(
        context_module $context,
        string $filearea,
        int $itemid,
        int $draftitemid
    ): bool {
        global $USER;
        $fs = get_file_storage();
        $usercontext = \context_user::instance($USER->id);
        $files = $fs->get_area_files($usercontext->id, 'user', 'draft', $draftitemid, 'filepath, filename', false);
        $files = array_values(array_filter($files, fn($f) => $f->get_filepath() === '/'));
        if (!$files) {
            $fs->delete_area_files($context->id, self::COMPONENT, $filearea, $itemid);
            return false;
        }
        $existing = self::get_file($context, $filearea, $itemid);
        if ($existing && $existing->get_contenthash() === $files[0]->get_contenthash()) {
            return true;
        }
        self::save_file_from_stored_file($context, $filearea, $itemid, $files[0]);
        return true;
    }

    /**
     * Prepare a draft area holding the current file of an area item (for a form's file manager).
     *
     * @param context_module|null $context module context (null for a new item)
     * @param string $filearea area
     * @param int $itemid card or option id (0 for a new item)
     * @return int draft item id
     */
    public static function prepare_draft(?context_module $context, string $filearea, int $itemid): int {
        $draftitemid = 0;
        file_prepare_draft_area(
            $draftitemid,
            $context ? $context->id : null,
            self::COMPONENT,
            $filearea,
            $itemid ?: null,
            self::filemanager_options($filearea)
        );
        return (int) $draftitemid;
    }

    /**
     * The file of an area item.
     *
     * @param context_module $context module context
     * @param string $filearea area
     * @param int $itemid card or option id
     * @return stored_file|null
     */
    public static function get_file(context_module $context, string $filearea, int $itemid): ?stored_file {
        $files = get_file_storage()->get_area_files($context->id, self::COMPONENT, $filearea, $itemid, 'id', false);
        return $files ? reset($files) : null;
    }

    /**
     * Pluginfile URL of an area item's file.
     *
     * @param context_module $context module context
     * @param string $filearea area
     * @param int $itemid card or option id
     * @return moodle_url|null
     */
    public static function get_file_url(context_module $context, string $filearea, int $itemid): ?moodle_url {
        $file = self::get_file($context, $filearea, $itemid);
        if (!$file) {
            return null;
        }
        return moodle_url::make_pluginfile_url(
            $context->id,
            self::COMPONENT,
            $filearea,
            $itemid,
            '/',
            $file->get_filename()
        );
    }

    /**
     * Copy the file of one area item to another item of the same area.
     *
     * @param context_module $context module context
     * @param string $filearea area
     * @param int $fromitemid source item
     * @param int $toitemid target item
     * @return void
     */
    public static function copy_area_item(context_module $context, string $filearea, int $fromitemid, int $toitemid): void {
        $fs = get_file_storage();
        foreach ($fs->get_area_files($context->id, self::COMPONENT, $filearea, $fromitemid, 'id', false) as $file) {
            $fs->create_file_from_storedfile(['itemid' => $toitemid], $file);
        }
    }

    /**
     * The mascot image URL for an activity, or null when it shows none.
     *
     * @param context_module $context module context
     * @param stdClass $kupuhou activity record
     * @return moodle_url|null
     */
    public static function mascot_url(context_module $context, stdClass $kupuhou): ?moodle_url {
        if ((int) $kupuhou->mascotmode === 2) {
            return self::get_file_url($context, self::AREA_MASCOT, 0);
        }
        if ((int) $kupuhou->mascotmode === 1) {
            $path = get_config('mod_kupuhou', 'defaultmascot');
            if ($path) {
                return moodle_url::make_pluginfile_url(
                    \context_system::instance()->id,
                    self::COMPONENT,
                    'defaultmascot',
                    0,
                    '/',
                    ltrim($path, '/')
                );
            }
        }
        return null;
    }

    /**
     * Take a lock, or null when locking is not available.
     *
     * @param string $resource resource name
     * @return \core\lock\lock|null
     */
    public static function lock(string $resource): ?\core\lock\lock {
        $factory = \core\lock\lock_config::get_lock_factory('mod_kupuhou');
        $lock = $factory->get_lock($resource, 10);
        if (!$lock) {
            throw new moodle_exception('errorbusy', 'mod_kupuhou');
        }
        return $lock;
    }
}
