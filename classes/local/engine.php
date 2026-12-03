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

/**
 * Practice sessions: start, resume, presentation order, choices, answers, navigation, finish and playback.
 *
 * Every rule that matters is decided here on the server: which choices a card shows (generated once at the start
 * of a session and stored), whether a choice is correct, whether the learner may move on, and when a session is
 * finished. The browser only sends ids and an idempotency key per action.
 *
 * @package    mod_kupuhou
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class engine {
    /** @var int Session type: full practice. */
    const TYPE_FULL = 0;
    /** @var int Session type: targeted revision of difficult words. */
    const TYPE_REVISION = 1;
    /** @var int Session type: staff preview (never learner data). */
    const TYPE_PREVIEW = 2;

    /** @var int Session status: in progress. */
    const STATUS_ACTIVE = 0;
    /** @var int Session status: finished. */
    const STATUS_FINISHED = 1;
    /** @var int Session status: abandoned (replaced by Start again). */
    const STATUS_ABANDONED = 2;

    /** @var int Choice kind: authored option. */
    const KIND_OPTION = 0;
    /** @var int Choice kind: the primary recording reused as the correct answer. */
    const KIND_PRIMARY = 1;
    /** @var int Choice kind: the alternative recording of the correct answer. */
    const KIND_ALT = 2;
    /** @var int Choice kind: generated distractor (another card's primary recording). */
    const KIND_DISTRACTOR = 3;

    /** @var int Playback context: primary recording on a card. */
    const PLAY_PRIMARY = 1;
    /** @var int Playback context: a secondary choice. */
    const PLAY_SECONDARY = 2;
    /** @var int Playback context: summary grid. */
    const PLAY_SUMMARY = 3;

    /**
     * Whether the user practises as a learner (records learner data) in this context.
     *
     * Anyone who can manage the cards (teachers, managers, site administrators) previews instead, even when they
     * also hold the practise capability, so trying the activity never creates learner data.
     *
     * @param context_module $context module context
     * @param int|null $userid user (default current)
     * @return bool
     */
    public static function is_learner(context_module $context, ?int $userid = null): bool {
        if (!isloggedin() || is_guest($context, $userid)) {
            return false;
        }
        if (has_capability('mod/kupuhou:managecards', $context, $userid)) {
            return false;
        }
        return has_capability('mod/kupuhou:practise', $context, $userid);
    }

    /**
     * Whether the user may preview (staff).
     *
     * @param context_module $context module context
     * @return bool
     */
    public static function can_preview(context_module $context): bool {
        return has_capability('mod/kupuhou:managecards', $context)
            || has_capability('mod/kupuhou:viewreports', $context);
    }

    /**
     * A session record.
     *
     * @param int $sessionid session id
     * @return stdClass
     */
    public static function get_session(int $sessionid): stdClass {
        global $DB;
        return $DB->get_record('kupuhou_session', ['id' => $sessionid], '*', MUST_EXIST);
    }

    /**
     * The learner's unfinished session of a type, if any (newest).
     *
     * @param stdClass $kupuhou activity record
     * @param int $userid user
     * @param int $type TYPE_*
     * @return stdClass|null
     */
    public static function get_active_session(stdClass $kupuhou, int $userid, int $type): ?stdClass {
        global $DB;
        $sessions = $DB->get_records('kupuhou_session', [
            'kupuhouid' => $kupuhou->id,
            'userid' => $userid,
            'sessiontype' => $type,
            'status' => self::STATUS_ACTIVE,
        ], 'id DESC', '*', 0, 1);
        return $sessions ? reset($sessions) : null;
    }

    /**
     * Start a new session.
     *
     * Full practice: an unfinished full session of the same learner is marked abandoned (its history stays).
     * Revision: built from the difficult words; refused when there are none. Preview: the staff member's earlier
     * previews of the activity are deleted, since previews are not learner data.
     *
     * @param stdClass $kupuhou activity record
     * @param context_module $context module context
     * @param int $userid user
     * @param int $type TYPE_*
     * @param bool $textsupport written-word practice alternative
     * @param int|null $versionid version to practise (preview of the draft); default the published version
     * @return stdClass the session
     */
    public static function start_session(
        stdClass $kupuhou,
        context_module $context,
        int $userid,
        int $type,
        bool $textsupport = false,
        ?int $versionid = null
    ): stdClass {
        global $DB;
        if ($versionid === null) {
            $version = content::get_current_version($kupuhou);
            if (!$version) {
                throw new moodle_exception('errornocontent', 'mod_kupuhou');
            }
            $versionid = (int) $version->id;
        } else {
            $version = content::get_version($versionid);
        }
        // A published version keeps the content settings it was published with; the draft follows the activity.
        $versionsettings = content::version_settings($kupuhou, $version);
        $cards = content::get_cards($versionid);
        $basesessionid = 0;
        if ($type === self::TYPE_REVISION) {
            if (empty($kupuhou->enablerevision)) {
                throw new moodle_exception('errorrevisiondisabled', 'mod_kupuhou');
            }
            $difficult = progress::difficult_words($kupuhou, $userid);
            if (!$difficult['stableids']) {
                throw new moodle_exception('errornodifficult', 'mod_kupuhou');
            }
            $basesessionid = (int) $difficult['baseline']->id;
            $cards = array_filter($cards, fn($c) => in_array((int) $c->stableid, $difficult['stableids'], true));
        }
        if (!$cards) {
            throw new moodle_exception('errornocontent', 'mod_kupuhou');
        }
        if (!empty($textsupport) && empty($kupuhou->textsupport)) {
            $textsupport = false;
        }

        $lock = content::lock('session_' . $kupuhou->id . '_' . $userid);
        try {
            $transaction = $DB->start_delegated_transaction();
            if ($type === self::TYPE_PREVIEW) {
                self::delete_previews($kupuhou, $userid);
            } else {
                // A repeated Start (double click, resent form) reuses the session it has just created.
                $unused = self::unused_active_session($kupuhou, $userid, $type, $versionid, (bool) $textsupport);
                if ($unused) {
                    $transaction->allow_commit();
                    return self::get_session((int) $unused->id);
                }
                $DB->set_field_select(
                    'kupuhou_session',
                    'status',
                    self::STATUS_ABANDONED,
                    'kupuhouid = ? AND userid = ? AND sessiontype = ? AND status = ?',
                    [$kupuhou->id, $userid, $type, self::STATUS_ACTIVE]
                );
            }
            $now = time();
            $settings = self::behaviour_settings($versionsettings);
            $session = (object) [
                'kupuhouid' => $kupuhou->id,
                'userid' => $userid,
                'versionid' => $versionid,
                'sessiontype' => $type,
                'status' => self::STATUS_ACTIVE,
                'position' => 0,
                'cardcount' => count($cards),
                'settings' => json_encode($settings),
                'textsupport' => $textsupport ? 1 : 0,
                'basesessionid' => $basesessionid,
                'timecreated' => $now,
                'timemodified' => $now,
                'timefinished' => 0,
            ];
            $session->id = $DB->insert_record('kupuhou_session', $session);
            self::build_presentations($session, $versionsettings, $context, $cards, $versionid);
            $transaction->allow_commit();
        } finally {
            $lock->release();
        }
        if ($type !== self::TYPE_PREVIEW) {
            \mod_kupuhou\event\session_started::create([
                'objectid' => $session->id,
                'context' => $context,
                'relateduserid' => $userid,
                'other' => ['sessiontype' => $type],
            ])->trigger();
        }
        return self::get_session((int) $session->id);
    }

    /**
     * The learner's active session of a type that nothing has happened in yet (no answer, no playback, still on
     * the first card), when it practises the same version with the same text support.
     *
     * @param stdClass $kupuhou activity record
     * @param int $userid user
     * @param int $type TYPE_*
     * @param int $versionid version
     * @param bool $textsupport written-word practice alternative
     * @return stdClass|null the session
     */
    private static function unused_active_session(
        stdClass $kupuhou,
        int $userid,
        int $type,
        int $versionid,
        bool $textsupport
    ): ?stdClass {
        global $DB;
        $params = [
            'kupuhouid' => $kupuhou->id,
            'userid' => $userid,
            'sessiontype' => $type,
            'status' => self::STATUS_ACTIVE,
            'versionid' => $versionid,
            'textsupport' => $textsupport ? 1 : 0,
            'position' => 0,
        ];
        foreach ($DB->get_records('kupuhou_session', $params, 'id DESC') as $session) {
            $used = $DB->record_exists('kupuhou_response', ['sessionid' => $session->id])
                || $DB->record_exists('kupuhou_playback', ['sessionid' => $session->id]);
            if (!$used) {
                return $session;
            }
        }
        return null;
    }

    /**
     * Close a learner's unfinished session from an earlier visit when the activity does not allow resuming.
     *
     * A visit is a Moodle login: the session can be continued (page reloads included) during the login it was
     * started in, never after logging in again.
     *
     * @param stdClass $session session record
     * @param stdClass $kupuhou activity record
     * @param int $logintime the user's current login time ($USER->currentlogin)
     * @return bool true when the session was closed
     */
    public static function close_if_resume_not_allowed(stdClass $session, stdClass $kupuhou, int $logintime): bool {
        global $DB;
        if (!empty($kupuhou->allowresume) || (int) $session->sessiontype === self::TYPE_PREVIEW) {
            return false;
        }
        if ((int) $session->status !== self::STATUS_ACTIVE || (int) $session->timecreated >= $logintime) {
            return false;
        }
        $DB->update_record('kupuhou_session', (object) [
            'id' => $session->id,
            'status' => self::STATUS_ABANDONED,
            'timemodified' => time(),
        ]);
        return true;
    }

    /**
     * The behaviour settings a session keeps for its whole life.
     *
     * @param stdClass $kupuhou activity record
     * @return array
     */
    public static function behaviour_settings(stdClass $kupuhou): array {
        $settings = [];
        foreach (
            ['shufflecards', 'shuffleoptions', 'autoplay', 'numoptions', 'distractormode', 'correctsource',
                'requirecorrect', 'autoadvance', 'showwordcards', 'showwordsummary', 'fade', 'fadewidth'] as $field
        ) {
            $settings[$field] = (int) $kupuhou->$field;
        }
        return $settings;
    }

    /**
     * The settings snapshot of a session.
     *
     * @param stdClass $session session record
     * @return stdClass
     */
    public static function session_settings(stdClass $session): stdClass {
        $settings = json_decode((string) $session->settings, true) ?: [];
        $defaults = ['shufflecards' => 1, 'shuffleoptions' => 1, 'autoplay' => 1, 'numoptions' => 3,
            'distractormode' => 0, 'correctsource' => 0, 'requirecorrect' => 1, 'autoadvance' => 0,
            'showwordcards' => 0, 'showwordsummary' => 0, 'fade' => 0, 'fadewidth' => 15];
        return (object) array_merge($defaults, $settings);
    }

    /**
     * Create the presentation rows and choice rows of a new session.
     *
     * @param stdClass $session session record
     * @param stdClass $kupuhou activity record
     * @param context_module $context module context
     * @param stdClass[] $cards the cards to present (authored order)
     * @param int $versionid version of the cards
     * @return void
     */
    private static function build_presentations(
        stdClass $session,
        stdClass $kupuhou,
        context_module $context,
        array $cards,
        int $versionid
    ): void {
        global $DB;
        $settings = self::session_settings($session);
        $cards = array_values($cards);
        if ($settings->shufflecards) {
            shuffle($cards);
        }
        $allcards = content::get_cards($versionid);
        $bystable = [];
        foreach ($allcards as $card) {
            $bystable[(int) $card->stableid] = $card;
        }
        $options = content::get_options_for_version($versionid);
        $now = time();
        foreach ($cards as $position => $card) {
            $pres = (object) [
                'sessionid' => $session->id,
                'cardid' => $card->id,
                'stableid' => $card->stableid,
                'position' => $position,
                'firstseen' => 0,
                'attempts' => 0,
                'incorrect' => 0,
                'firstcorrect' => -1,
                'attemptstomatch' => 0,
                'matched' => 0,
                'skipped' => 0,
                'timemodified' => $now,
            ];
            $pres->id = $DB->insert_record('kupuhou_pres', $pres);
            $choices = self::make_choices($context, $card, $options[(int) $card->id] ?? [], $allcards, $bystable, $settings);
            foreach ($choices as $order => $choice) {
                $choice->presid = $pres->id;
                $choice->sessionid = $session->id;
                $choice->displayorder = $order;
                $DB->insert_record('kupuhou_choice', $choice);
            }
        }
    }

    /**
     * The choices of one card for a new session, in display order.
     *
     * @param context_module $context module context
     * @param stdClass $card card
     * @param stdClass[] $options authored options of the card
     * @param stdClass[] $allcards every card of the version
     * @param stdClass[] $bystable stableid => card
     * @param stdClass $settings session settings
     * @return stdClass[] choice rows without presid/sessionid/displayorder
     */
    public static function make_choices(
        context_module $context,
        stdClass $card,
        array $options,
        array $allcards,
        array $bystable,
        stdClass $settings
    ): array {
        $choices = [];
        if (content::is_auto($card, $settings)) {
            $alt = content::auto_correct_source($card, $settings) === content::CORRECT_ALT;
            $choices[] = (object) [
                'kind' => $alt ? self::KIND_ALT : self::KIND_PRIMARY,
                'optionid' => 0,
                'optionstableid' => 0,
                'sourcestableid' => (int) $card->stableid,
                'filearea' => $alt ? content::AREA_ALT : content::AREA_PRIMARY,
                'fileitemid' => (int) $card->id,
                'label' => self::label_for($card->word),
                'iscorrect' => 1,
            ];
            $candidates = array_values(content::distractor_candidates($context, $card, $allcards, $settings));
            shuffle($candidates);
            $need = max(content::MIN_OPTIONS, min(content::MAX_OPTIONS, (int) $settings->numoptions)) - 1;
            foreach (array_slice($candidates, 0, $need) as $other) {
                $choices[] = (object) [
                    'kind' => self::KIND_DISTRACTOR,
                    'optionid' => 0,
                    'optionstableid' => 0,
                    'sourcestableid' => (int) $other->stableid,
                    'filearea' => content::AREA_PRIMARY,
                    'fileitemid' => (int) $other->id,
                    'label' => self::label_for($other->word),
                    'iscorrect' => 0,
                ];
            }
            if (count($choices) < $need + 1) {
                // Fewer distractors than the published settings require: refuse rather than present fewer options.
                throw new moodle_exception('errornotenoughchoices', 'mod_kupuhou', '', $need + 1);
            }
            // Generated options never keep the correct one first: always shuffle them.
            shuffle($choices);
            return $choices;
        }
        foreach ($options as $option) {
            $ref = content::option_file_ref($option, $card, $bystable);
            if ($ref === null) {
                continue;
            }
            $sourcestable = content::option_source_stableid($option, $card);
            $label = trim((string) $option->transcript);
            if ($label === '' && $sourcestable && isset($bystable[$sourcestable])) {
                $label = (string) $bystable[$sourcestable]->word;
            }
            $choices[] = (object) [
                'kind' => self::KIND_OPTION,
                'optionid' => (int) $option->id,
                'optionstableid' => (int) $option->stableid,
                'sourcestableid' => $sourcestable,
                'filearea' => $ref[0],
                'fileitemid' => $ref[1],
                'label' => self::label_for($label),
                'iscorrect' => empty($option->iscorrect) ? 0 : 1,
            ];
        }
        $correct = count(array_filter($choices, fn($c) => !empty($c->iscorrect)));
        if (count($choices) < content::MIN_OPTIONS || $correct !== 1) {
            throw new moodle_exception('errornotenoughchoices', 'mod_kupuhou', '', content::MIN_OPTIONS);
        }
        if (!empty($settings->shuffleoptions)) {
            shuffle($choices);
        }
        return $choices;
    }

    /**
     * A label value that fits the column.
     *
     * @param string|null $text text
     * @return string|null
     */
    private static function label_for(?string $text): ?string {
        $text = trim((string) $text);
        return $text === '' ? null : \core_text::substr($text, 0, 255);
    }

    /**
     * Delete the staff member's previews of an activity.
     *
     * @param stdClass $kupuhou activity record
     * @param int $userid user
     * @return void
     */
    public static function delete_previews(stdClass $kupuhou, int $userid): void {
        global $DB;
        $ids = $DB->get_fieldset_select(
            'kupuhou_session',
            'id',
            'kupuhouid = ? AND userid = ? AND sessiontype = ?',
            [$kupuhou->id, $userid, self::TYPE_PREVIEW]
        );
        self::delete_sessions($ids);
    }

    /**
     * Delete sessions with everything recorded in them.
     *
     * @param int[] $sessionids session ids
     * @return void
     */
    public static function delete_sessions(array $sessionids): void {
        global $DB;
        if (!$sessionids) {
            return;
        }
        foreach (array_chunk(array_map('intval', $sessionids), 500) as $chunk) {
            [$insql, $params] = $DB->get_in_or_equal($chunk);
            $DB->delete_records_select('kupuhou_response', "sessionid $insql", $params);
            $DB->delete_records_select('kupuhou_playback', "sessionid $insql", $params);
            $DB->delete_records_select('kupuhou_choice', "sessionid $insql", $params);
            $DB->delete_records_select('kupuhou_pres', "sessionid $insql", $params);
            $DB->delete_records_select('kupuhou_session', "id $insql", $params);
        }
    }

    /**
     * Check that a session belongs to the user and activity and may be changed.
     *
     * @param stdClass $session session record
     * @param stdClass $kupuhou activity record
     * @param int $userid user
     * @param bool $mustbeactive refuse a finished or abandoned session
     * @return void
     * @throws moodle_exception
     */
    public static function require_own_session(
        stdClass $session,
        stdClass $kupuhou,
        int $userid,
        bool $mustbeactive = true
    ): void {
        if ((int) $session->kupuhouid !== (int) $kupuhou->id || (int) $session->userid !== $userid) {
            throw new moodle_exception('errorsession', 'mod_kupuhou');
        }
        if ($mustbeactive && (int) $session->status !== self::STATUS_ACTIVE) {
            throw new moodle_exception('errorsessionclosed', 'mod_kupuhou');
        }
    }

    /**
     * Presentations of a session in position order.
     *
     * @param int $sessionid session id
     * @return stdClass[] id => pres
     */
    public static function get_presentations(int $sessionid): array {
        global $DB;
        return $DB->get_records('kupuhou_pres', ['sessionid' => $sessionid], 'position');
    }

    /**
     * The state of a session for the player (what the browser may know).
     *
     * Correctness is never included, except for a card the learner has already matched (the matched choice is
     * then shown as selected and correct).
     *
     * @param stdClass $session session record
     * @param stdClass $kupuhou activity record
     * @param context_module $context module context
     * @return array
     */
    public static function export_state(stdClass $session, stdClass $kupuhou, context_module $context): array {
        global $DB;
        $settings = self::session_settings($session);
        $showwords = !empty($settings->showwordcards) || !empty($session->textsupport);
        $textsupport = !empty($session->textsupport);
        $presentations = self::get_presentations((int) $session->id);
        $choices = [];
        foreach ($DB->get_records('kupuhou_choice', ['sessionid' => $session->id], 'presid, displayorder') as $choice) {
            $choices[(int) $choice->presid][] = $choice;
        }
        $cardids = array_map(fn($p) => (int) $p->cardid, $presentations);
        $cards = $cardids ? $DB->get_records_list('kupuhou_card', 'id', $cardids) : [];
        $lastresponses = self::last_responses((int) $session->id);
        $letters = range('A', 'Z');
        $cardsout = [];
        foreach ($presentations as $pres) {
            $card = $cards[$pres->cardid] ?? null;
            if (!$card) {
                continue;
            }
            $fade = $card->fade === null ? (int) $settings->fade : (int) $card->fade;
            $fadewidth = $card->fadewidth === null ? (int) $settings->fadewidth : (int) $card->fadewidth;
            $imageurl = content::get_file_url($context, content::AREA_IMAGE, (int) $card->id);
            $primaryurl = content::get_file_url($context, content::AREA_PRIMARY, (int) $card->id);
            $choicesout = [];
            $matchedchoice = 0;
            $last = $lastresponses[(int) $pres->id] ?? null;
            foreach ($choices[(int) $pres->id] ?? [] as $index => $choice) {
                $label = $showwords ? (string) $choice->label : '';
                $choicesout[] = [
                    'choiceid' => (int) $choice->id,
                    'letter' => $letters[$index],
                    'label' => $label,
                    'haslabel' => $label !== '',
                    'audiourl' => self::choice_url($context, (int) $choice->id)->out(false),
                ];
            }
            if ($pres->matched && $last && $last->iscorrect) {
                $matchedchoice = (int) $last->choiceid;
            }
            $cardsout[] = [
                'presid' => (int) $pres->id,
                'position' => (int) $pres->position,
                'number' => (int) $pres->position + 1,
                'imageurl' => $imageurl ? $imageurl->out(false) : '',
                'alttext' => !empty($card->decorative) ? '' : (string) $card->alttext,
                'decorative' => !empty($card->decorative),
                'primaryurl' => $primaryurl ? $primaryurl->out(false) : '',
                'fade' => (bool) $fade,
                'fadewidth' => $fadewidth,
                'word' => $textsupport ? (string) $card->word : '',
                'transcript' => $textsupport ? (string) $card->primarytranscript : '',
                'translation' => $textsupport ? (string) $card->translation : '',
                'choices' => $choicesout,
                'seen' => (bool) $pres->firstseen,
                'attempts' => (int) $pres->attempts,
                'matched' => (bool) $pres->matched,
                'matchedchoiceid' => $matchedchoice,
                'skipped' => (bool) $pres->skipped,
                'lastincorrect' => $last && !$last->iscorrect && !$pres->matched,
                'lastchoiceid' => $last ? (int) $last->choiceid : 0,
            ];
        }
        $matchedcount = count(array_filter($presentations, fn($p) => (bool) $p->matched));
        $visited = count(array_filter($presentations, fn($p) => (bool) $p->firstseen));
        return [
            'sessionid' => (int) $session->id,
            'sessiontype' => (int) $session->sessiontype,
            'status' => (int) $session->status,
            'position' => (int) $session->position,
            'count' => count($cardsout),
            'matchedcount' => $matchedcount,
            'visitedcount' => $visited,
            'requirecorrect' => (bool) $settings->requirecorrect,
            'autoadvance' => (bool) $settings->autoadvance,
            'autoplay' => (bool) $settings->autoplay,
            'textsupport' => $textsupport,
            'cards' => $cardsout,
        ];
    }

    /**
     * The URL a choice's recording is served at. It names the choice, not the recording, so two choices that use
     * the same recording (or the primary recording) cannot be told apart by URL.
     *
     * @param context_module $context module context
     * @param int $choiceid choice id
     * @return moodle_url
     */
    public static function choice_url(context_module $context, int $choiceid): moodle_url {
        return moodle_url::make_pluginfile_url($context->id, content::COMPONENT, 'choice', $choiceid, '/', 'audio');
    }

    /**
     * The newest response per presentation of a session.
     *
     * @param int $sessionid session id
     * @return stdClass[] presid => response
     */
    private static function last_responses(int $sessionid): array {
        global $DB;
        $last = [];
        foreach ($DB->get_records('kupuhou_response', ['sessionid' => $sessionid], 'id') as $response) {
            $last[(int) $response->presid] = $response;
        }
        return $last;
    }

    /**
     * Record that a presentation was displayed (exposure), and move the session's position there.
     *
     * Moving forward past an unmatched card needs that the session does not require a correct match; leaving such a
     * card forward marks it skipped. Moving backward is always allowed.
     *
     * @param stdClass $session session record
     * @param int $position target position
     * @return stdClass the updated session
     * @throws moodle_exception errormustmatch when the move is not allowed
     */
    public static function go_to(stdClass $session, int $position): stdClass {
        global $DB;
        $settings = self::session_settings($session);
        $presentations = array_values(self::get_presentations((int) $session->id));
        $count = count($presentations);
        if ($position < 0 || $position >= $count) {
            throw new moodle_exception('errorposition', 'mod_kupuhou');
        }
        $current = (int) $session->position;
        $now = time();
        if ($position > $current) {
            // Every card between the current one and the target is left forward.
            for ($i = $current; $i < $position; $i++) {
                $pres = $presentations[$i];
                if ($pres->matched) {
                    continue;
                }
                if (!empty($settings->requirecorrect)) {
                    throw new moodle_exception('errormustmatch', 'mod_kupuhou');
                }
                if (!$pres->skipped && $pres->firstseen) {
                    $DB->update_record('kupuhou_pres', (object) ['id' => $pres->id, 'skipped' => 1, 'timemodified' => $now]);
                }
            }
        }
        $target = $presentations[$position];
        if (!$target->firstseen) {
            $DB->update_record('kupuhou_pres', (object) ['id' => $target->id, 'firstseen' => $now, 'timemodified' => $now]);
        }
        $DB->update_record('kupuhou_session', (object) ['id' => $session->id, 'position' => $position, 'timemodified' => $now]);
        $session->position = $position;
        $session->timemodified = $now;
        return $session;
    }

    /**
     * Record one deliberate Submit.
     *
     * The same idempotency key returns the stored result without recording anything again, so a double click, a
     * network retry or a refresh cannot double count. A new deliberate retry carries a new key.
     *
     * @param stdClass $session session record (active, owned by the user)
     * @param stdClass $kupuhou activity record
     * @param context_module $context module context
     * @param int $presid presentation id
     * @param int $choiceid choice id
     * @param string $clientkey idempotency key
     * @return array ['correct' => bool, 'matched' => bool, 'attempts' => int, 'duplicate' => bool]
     */
    public static function submit(
        stdClass $session,
        stdClass $kupuhou,
        context_module $context,
        int $presid,
        int $choiceid,
        string $clientkey
    ): array {
        global $DB;
        $clientkey = self::clean_key($clientkey);
        $lock = content::lock('session_' . $kupuhou->id . '_' . $session->userid);
        try {
            $existing = $DB->get_record('kupuhou_response', ['sessionid' => $session->id, 'clientkey' => $clientkey]);
            if ($existing) {
                $pres = $DB->get_record('kupuhou_pres', ['id' => $existing->presid], '*', MUST_EXIST);
                return ['correct' => (bool) $existing->iscorrect, 'matched' => (bool) $pres->matched,
                    'attempts' => (int) $pres->attempts, 'duplicate' => true];
            }
            $pres = $DB->get_record('kupuhou_pres', ['id' => $presid, 'sessionid' => $session->id]);
            if (!$pres) {
                throw new moodle_exception('errorsession', 'mod_kupuhou');
            }
            // Only a card already shown can be answered: the current one or one before it.
            $position = (int) $DB->get_field('kupuhou_session', 'position', ['id' => $session->id], MUST_EXIST);
            if ((int) $pres->position > $position) {
                throw new moodle_exception('errorposition', 'mod_kupuhou');
            }
            $choice = $DB->get_record('kupuhou_choice', ['id' => $choiceid, 'presid' => $pres->id]);
            if (!$choice) {
                throw new moodle_exception('errorchoice', 'mod_kupuhou');
            }
            $now = time();
            $correct = !empty($choice->iscorrect);
            $attemptno = (int) $pres->attempts + 1;
            $transaction = $DB->start_delegated_transaction();
            $DB->insert_record('kupuhou_response', (object) [
                'kupuhouid' => $kupuhou->id,
                'userid' => $session->userid,
                'sessionid' => $session->id,
                'presid' => $pres->id,
                'choiceid' => $choice->id,
                'stableid' => $pres->stableid,
                'iscorrect' => $correct ? 1 : 0,
                'attemptno' => $attemptno,
                'clientkey' => $clientkey,
                'timecreated' => $now,
            ]);
            $update = (object) ['id' => $pres->id, 'attempts' => $attemptno, 'timemodified' => $now];
            if ($pres->firstcorrect < 0) {
                $update->firstcorrect = $correct ? 1 : 0;
            }
            if (!$pres->firstseen) {
                $update->firstseen = $now;
            }
            if ($correct) {
                if (!$pres->matched) {
                    $update->matched = $now;
                    $update->attemptstomatch = $attemptno;
                }
            } else {
                $update->incorrect = (int) $pres->incorrect + 1;
            }
            $DB->update_record('kupuhou_pres', $update);
            $DB->set_field('kupuhou_session', 'timemodified', $now, ['id' => $session->id]);
            $transaction->allow_commit();
        } finally {
            $lock->release();
        }
        $matched = $correct || (bool) $pres->matched;
        if ((int) $session->sessiontype !== self::TYPE_PREVIEW) {
            progress::record_card_activity($kupuhou, (int) $session->userid, (int) $pres->cardid, $correct, true);
            progress::update_completion($kupuhou, $context, (int) $session->userid);
        }
        return ['correct' => $correct, 'matched' => $matched, 'attempts' => $attemptno, 'duplicate' => false];
    }

    /**
     * Finish a session (the final Next).
     *
     * @param stdClass $session session record (active, owned by the user)
     * @param stdClass $kupuhou activity record
     * @param context_module $context module context
     * @return stdClass the finished session
     * @throws moodle_exception errormustmatch when a correct match is required and a card is unmatched
     */
    public static function finish(stdClass $session, stdClass $kupuhou, context_module $context): stdClass {
        global $DB;
        $settings = self::session_settings($session);
        $presentations = array_values(self::get_presentations((int) $session->id));
        if ((int) $session->position !== count($presentations) - 1) {
            throw new moodle_exception('errorposition', 'mod_kupuhou');
        }
        $now = time();
        foreach ($presentations as $pres) {
            if ($pres->matched) {
                continue;
            }
            if (!empty($settings->requirecorrect)) {
                throw new moodle_exception('errormustmatch', 'mod_kupuhou');
            }
            if (!$pres->skipped) {
                $DB->update_record('kupuhou_pres', (object) ['id' => $pres->id, 'skipped' => 1, 'timemodified' => $now]);
            }
        }
        $DB->update_record('kupuhou_session', (object) [
            'id' => $session->id,
            'status' => self::STATUS_FINISHED,
            'timefinished' => $now,
            'timemodified' => $now,
        ]);
        $session->status = self::STATUS_FINISHED;
        $session->timefinished = $now;
        if ((int) $session->sessiontype !== self::TYPE_PREVIEW) {
            if ((int) $session->sessiontype === self::TYPE_FULL) {
                progress::unlock_summary($kupuhou, (int) $session->userid);
            }
            \mod_kupuhou\event\session_finished::create([
                'objectid' => $session->id,
                'context' => $context,
                'relateduserid' => $session->userid,
                'other' => ['sessiontype' => (int) $session->sessiontype],
            ])->trigger();
            progress::update_completion($kupuhou, $context, (int) $session->userid);
        }
        return $session;
    }

    /**
     * Record one playback start reported by the browser.
     *
     * @param stdClass $kupuhou activity record
     * @param context_module $context module context
     * @param int $userid user
     * @param int $playcontext PLAY_*
     * @param int $sessionid session (0 for the summary)
     * @param int $presid presentation (session playback)
     * @param int $choiceid choice (secondary playback)
     * @param int $cardid card (summary playback)
     * @param bool $autoplay started by autoplay
     * @param string $clientkey deduplication key
     * @return bool recorded (false for a duplicate or a preview)
     */
    public static function record_playback(
        stdClass $kupuhou,
        context_module $context,
        int $userid,
        int $playcontext,
        int $sessionid,
        int $presid,
        int $choiceid,
        int $cardid,
        bool $autoplay,
        string $clientkey
    ): bool {
        global $DB;
        $clientkey = self::clean_key($clientkey);
        $record = (object) [
            'kupuhouid' => $kupuhou->id,
            'userid' => $userid,
            'sessionid' => 0,
            'presid' => 0,
            'choiceid' => 0,
            'cardid' => 0,
            'stableid' => 0,
            'versionid' => 0,
            'playcontext' => $playcontext,
            'autoplay' => $autoplay ? 1 : 0,
            'clientkey' => $clientkey,
            'timecreated' => time(),
        ];
        if ($playcontext === self::PLAY_SUMMARY) {
            $version = content::get_current_version($kupuhou);
            $card = $version ? $DB->get_record('kupuhou_card', ['id' => $cardid, 'versionid' => $version->id]) : null;
            if (!$card) {
                throw new moodle_exception('errorcard', 'mod_kupuhou');
            }
            $record->cardid = $card->id;
            $record->stableid = $card->stableid;
            $record->versionid = $version->id;
            $record->autoplay = 0;
        } else {
            $session = self::get_session($sessionid);
            // Plays count only in the learner's open session, on a card already shown (the player ignores refusals).
            self::require_own_session($session, $kupuhou, $userid, true);
            if ((int) $session->sessiontype === self::TYPE_PREVIEW) {
                return false;
            }
            $pres = $DB->get_record('kupuhou_pres', ['id' => $presid, 'sessionid' => $session->id], '*', MUST_EXIST);
            if ((int) $pres->position > (int) $session->position) {
                throw new moodle_exception('errorposition', 'mod_kupuhou');
            }
            $record->sessionid = $session->id;
            $record->presid = $pres->id;
            $record->cardid = $pres->cardid;
            $record->stableid = $pres->stableid;
            $record->versionid = $session->versionid;
            if ($playcontext === self::PLAY_SECONDARY) {
                $choice = $DB->get_record('kupuhou_choice', ['id' => $choiceid, 'presid' => $pres->id], '*', MUST_EXIST);
                $record->choiceid = $choice->id;
                $record->autoplay = 0;
            } else {
                $record->playcontext = self::PLAY_PRIMARY;
            }
        }
        if (
            $DB->record_exists('kupuhou_playback', ['kupuhouid' => $kupuhou->id, 'userid' => $userid,
                'clientkey' => $clientkey])
        ) {
            return false;
        }
        try {
            $DB->insert_record('kupuhou_playback', $record);
        } catch (\dml_write_exception $e) {
            // A concurrent duplicate hit the unique index.
            return false;
        }
        if ($record->playcontext !== self::PLAY_SUMMARY && !$record->autoplay) {
            progress::record_card_activity($kupuhou, $userid, (int) $record->cardid, false, false);
            progress::update_completion($kupuhou, $context, $userid);
        }
        return true;
    }

    /**
     * A clean idempotency key.
     *
     * @param string $key raw key
     * @return string
     * @throws moodle_exception when empty
     */
    private static function clean_key(string $key): string {
        $key = substr(clean_param($key, PARAM_ALPHANUMEXT), 0, 64);
        if ($key === '') {
            throw new moodle_exception('errorclientkey', 'mod_kupuhou');
        }
        return $key;
    }
}
