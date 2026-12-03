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

use PHPUnit\Framework\Attributes\CoversClass;

/**
 * Tests of the session engine: sessions, choices, answers, navigation, finishing, previews and revision.
 *
 * @package    mod_kupuhou
 * @category   test
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(engine::class)]
#[CoversClass(progress::class)]
final class engine_test extends \advanced_testcase {
    /** @var \stdClass activity */
    private $kupuhou;
    /** @var \context_module context */
    private $context;
    /** @var \stdClass learner */
    private $student;
    /** @var \stdClass teacher */
    private $teacher;

    /**
     * The generator for this module.
     *
     * @return \mod_kupuhou_generator
     */
    private function modgen(): \mod_kupuhou_generator {
        return $this->getDataGenerator()->get_plugin_generator('mod_kupuhou');
    }

    /**
     * An activity with published cards, a student and a teacher.
     *
     * @param int $cards number of cards
     * @param array $settings activity settings
     * @return void
     */
    private function setup_activity(int $cards = 3, array $settings = []): void {
        $course = $this->getDataGenerator()->create_course(['summary' => '', 'enablecompletion' => 1]);
        $kupuhou = $this->modgen()->create_instance(['course' => $course->id] + $settings);
        $this->context = \context_module::instance($kupuhou->cmid);
        $kupuhou = content::get_instance((int) $kupuhou->id);
        for ($i = 1; $i <= $cards; $i++) {
            $this->modgen()->create_card($kupuhou, ['word' => 'kupu' . $i, 'correct' => $i % 3]);
        }
        $this->modgen()->publish($kupuhou);
        $this->kupuhou = content::get_instance((int) $kupuhou->id);
        $this->student = $this->getDataGenerator()->create_and_enrol($course, 'student');
        $this->teacher = $this->getDataGenerator()->create_and_enrol($course, 'editingteacher');
    }

    /**
     * Ids of the correct and a wrong choice of a presentation.
     *
     * @param int $presid presentation id
     * @return array [correct choice id, wrong choice id]
     */
    private function choices_of(int $presid): array {
        global $DB;
        $choices = $DB->get_records('kupuhou_choice', ['presid' => $presid], 'displayorder');
        $correct = array_values(array_filter($choices, fn($c) => (int) $c->iscorrect === 1));
        $wrong = array_values(array_filter($choices, fn($c) => (int) $c->iscorrect === 0));
        $this->assertCount(1, $correct, 'Exactly one correct choice per card.');
        return [(int) $correct[0]->id, (int) $wrong[0]->id];
    }

    /**
     * A session has one presentation per card and exactly one correct choice per presentation.
     *
     * @return void
     */
    public function test_start_session(): void {
        $this->resetAfterTest();
        $this->setup_activity(4);
        $this->setUser($this->student);
        $this->assertTrue(engine::is_learner($this->context));
        $session = engine::start_session($this->kupuhou, $this->context, (int) $this->student->id, engine::TYPE_FULL);
        $presentations = engine::get_presentations((int) $session->id);
        $this->assertCount(4, $presentations);
        foreach ($presentations as $pres) {
            $this->choices_of((int) $pres->id);
        }
        // A repeated Start before anything happened (a double click) reuses the session.
        $repeat = engine::start_session($this->kupuhou, $this->context, (int) $this->student->id, engine::TYPE_FULL);
        $this->assertSame((int) $session->id, (int) $repeat->id);
        $this->assertSame(engine::STATUS_ACTIVE, (int) engine::get_session((int) $session->id)->status);
        // Once the learner has answered, starting again abandons the old session.
        $first = array_values($presentations)[0];
        [$right] = $this->choices_of((int) $first->id);
        engine::submit($session, $this->kupuhou, $this->context, (int) $first->id, $right, 'start1');
        $second = engine::start_session($this->kupuhou, $this->context, (int) $this->student->id, engine::TYPE_FULL);
        $this->assertNotSame((int) $session->id, (int) $second->id);
        $this->assertSame(engine::STATUS_ABANDONED, (int) engine::get_session((int) $session->id)->status);
        $this->assertSame((int) $second->id, (int) engine::get_active_session(
            $this->kupuhou,
            (int) $this->student->id,
            engine::TYPE_FULL
        )->id);
    }

    /**
     * The state sent to the browser never contains correctness or words when written words are off.
     *
     * @return void
     */
    public function test_state_keeps_answers_secret(): void {
        $this->resetAfterTest();
        $this->setup_activity(3);
        $this->setUser($this->student);
        $session = engine::start_session($this->kupuhou, $this->context, (int) $this->student->id, engine::TYPE_FULL);
        $state = engine::export_state($session, $this->kupuhou, $this->context);
        $json = json_encode($state);
        $this->assertStringNotContainsString('iscorrect', $json);
        $this->assertStringNotContainsString('kupu1', $json);
        $this->assertStringNotContainsString('Option ', $json);
        foreach ($state['cards'] as $card) {
            foreach ($card['choices'] as $choice) {
                $this->assertSame('', $choice['label']);
                $this->assertStringContainsString('/choice/', $choice['audiourl']);
            }
        }
    }

    /**
     * Text support shows words and labels in that session only.
     *
     * @return void
     */
    public function test_text_support(): void {
        $this->resetAfterTest();
        $this->setup_activity(2);
        $this->setUser($this->student);
        $session = engine::start_session(
            $this->kupuhou,
            $this->context,
            (int) $this->student->id,
            engine::TYPE_FULL,
            true
        );
        $state = engine::export_state($session, $this->kupuhou, $this->context);
        $this->assertTrue($state['textsupport']);
        $this->assertNotSame('', $state['cards'][0]['word']);
        $this->assertTrue($state['cards'][0]['choices'][0]['haslabel']);
    }

    /**
     * Answers: wrong then right, idempotent retries, require-correct navigation, finishing unlocks the summary.
     *
     * @return void
     */
    public function test_answer_navigate_finish(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setup_activity(2, ['completionmode' => progress::RULE_ALLMATCHED, 'completion' => 2]);
        $this->setUser($this->student);
        $userid = (int) $this->student->id;
        $session = engine::start_session($this->kupuhou, $this->context, $userid, engine::TYPE_FULL);
        $pres = array_values(engine::get_presentations((int) $session->id));
        [$right, $wrong] = $this->choices_of((int) $pres[0]->id);

        try {
            engine::go_to($session, 1);
            $this->fail('Moved on without a match.');
        } catch (\moodle_exception $e) {
            $this->assertSame('errormustmatch', $e->errorcode);
        }
        [$aheadright] = $this->choices_of((int) $pres[1]->id);
        try {
            engine::submit($session, $this->kupuhou, $this->context, (int) $pres[1]->id, $aheadright, 'ahead1');
            $this->fail('Answered a card not yet shown.');
        } catch (\moodle_exception $e) {
            $this->assertSame('errorposition', $e->errorcode);
        }
        $this->assertSame(0, $DB->count_records('kupuhou_response', ['sessionid' => $session->id]));
        try {
            engine::record_playback(
                $this->kupuhou,
                $this->context,
                $userid,
                engine::PLAY_PRIMARY,
                (int) $session->id,
                (int) $pres[1]->id,
                0,
                0,
                false,
                'aheadplay1'
            );
            $this->fail('Recorded a play of a card not yet shown.');
        } catch (\moodle_exception $e) {
            $this->assertSame('errorposition', $e->errorcode);
        }

        $result = engine::submit($session, $this->kupuhou, $this->context, (int) $pres[0]->id, $wrong, 'key1');
        $this->assertFalse($result['correct']);
        $again = engine::submit($session, $this->kupuhou, $this->context, (int) $pres[0]->id, $wrong, 'key1');
        $this->assertTrue($again['duplicate']);
        $this->assertSame(1, $DB->count_records('kupuhou_response', ['sessionid' => $session->id]));

        $result = engine::submit($session, $this->kupuhou, $this->context, (int) $pres[0]->id, $right, 'key2');
        $this->assertTrue($result['correct']);
        $this->assertSame(2, $result['attempts']);
        $p0 = $DB->get_record('kupuhou_pres', ['id' => $pres[0]->id]);
        $this->assertSame(0, (int) $p0->firstcorrect);
        $this->assertSame(2, (int) $p0->attemptstomatch);

        $session = engine::go_to($session, 1);
        [$right1] = $this->choices_of((int) $pres[1]->id);
        $this->assertFalse(progress::summary_unlocked($this->kupuhou, $userid));
        engine::submit($session, $this->kupuhou, $this->context, (int) $pres[1]->id, $right1, 'key3');
        $this->assertTrue(progress::rule_met($this->kupuhou, $userid));
        engine::finish($session, $this->kupuhou, $this->context);
        $this->assertTrue(progress::summary_unlocked($this->kupuhou, $userid));
        $this->assertSame(engine::STATUS_FINISHED, (int) engine::get_session((int) $session->id)->status);
        try {
            engine::record_playback(
                $this->kupuhou,
                $this->context,
                $userid,
                engine::PLAY_PRIMARY,
                (int) $session->id,
                (int) $pres[0]->id,
                0,
                0,
                false,
                'closedplay1'
            );
            $this->fail('Recorded a play in a finished session.');
        } catch (\moodle_exception $e) {
            $this->assertSame('errorsessionclosed', $e->errorcode);
        }
        $this->assertSame(0, $DB->count_records('kupuhou_playback', ['sessionid' => $session->id]));
    }

    /**
     * A staff preview records no learner data and is not a learner session.
     *
     * @return void
     */
    public function test_preview_records_nothing(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setup_activity(1);
        $this->setUser($this->teacher);
        $this->assertFalse(engine::is_learner($this->context));
        $this->assertTrue(engine::can_preview($this->context));
        $userid = (int) $this->teacher->id;
        $session = engine::start_session($this->kupuhou, $this->context, $userid, engine::TYPE_PREVIEW);
        $pres = array_values(engine::get_presentations((int) $session->id));
        [$right] = $this->choices_of((int) $pres[0]->id);
        engine::submit($session, $this->kupuhou, $this->context, (int) $pres[0]->id, $right, 'p1');
        engine::finish($session, $this->kupuhou, $this->context);
        $this->assertFalse($DB->record_exists('kupuhou_progress', ['userid' => $userid]));
        $this->assertFalse(progress::summary_unlocked($this->kupuhou, $userid));
    }

    /**
     * Revision offers the words that were not right first time in the first full session.
     *
     * @return void
     */
    public function test_revision_of_difficult_words(): void {
        $this->resetAfterTest();
        $this->setup_activity(3);
        $this->setUser($this->student);
        $userid = (int) $this->student->id;
        $difficult = progress::difficult_words($this->kupuhou, $userid);
        $this->assertNull($difficult['baseline']);

        $session = engine::start_session($this->kupuhou, $this->context, $userid, engine::TYPE_FULL);
        $pres = array_values(engine::get_presentations((int) $session->id));
        foreach ($pres as $index => $p) {
            [$right, $wrong] = $this->choices_of((int) $p->id);
            if ($index === 1) {
                engine::submit($session, $this->kupuhou, $this->context, (int) $p->id, $wrong, 'w' . $index);
            }
            engine::submit($session, $this->kupuhou, $this->context, (int) $p->id, $right, 'r' . $index);
            if ($index < 2) {
                $session = engine::go_to($session, $index + 1);
            }
        }
        engine::finish($session, $this->kupuhou, $this->context);

        $difficult = progress::difficult_words($this->kupuhou, $userid);
        $this->assertSame([(int) $pres[1]->stableid], array_values($difficult['stableids']));
        $revision = engine::start_session($this->kupuhou, $this->context, $userid, engine::TYPE_REVISION);
        $this->assertSame(1, (int) $revision->cardcount);
    }

    /**
     * Playback is deduplicated by its key, and not recorded for previews.
     *
     * @return void
     */
    public function test_record_playback(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setup_activity(1);
        $this->setUser($this->student);
        $userid = (int) $this->student->id;
        $session = engine::start_session($this->kupuhou, $this->context, $userid, engine::TYPE_FULL);
        $pres = array_values(engine::get_presentations((int) $session->id));
        $this->assertTrue(engine::record_playback(
            $this->kupuhou,
            $this->context,
            $userid,
            engine::PLAY_PRIMARY,
            (int) $session->id,
            (int) $pres[0]->id,
            0,
            0,
            true,
            'play1'
        ));
        $this->assertFalse(engine::record_playback(
            $this->kupuhou,
            $this->context,
            $userid,
            engine::PLAY_PRIMARY,
            (int) $session->id,
            (int) $pres[0]->id,
            0,
            0,
            true,
            'play1'
        ));
        $this->assertSame(1, $DB->count_records('kupuhou_playback', ['userid' => $userid]));
    }

    /**
     * Staff who can manage the cards never practise as learners, even when they hold the practise capability.
     *
     * @return void
     */
    public function test_staff_are_not_learners(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setup_activity(2);
        $teacherrole = $DB->get_field('role', 'id', ['shortname' => 'editingteacher']);
        assign_capability('mod/kupuhou:practise', CAP_ALLOW, $teacherrole, $this->context->id);
        $this->setUser($this->teacher);
        $this->assertTrue(has_capability('mod/kupuhou:practise', $this->context));
        $this->assertFalse(engine::is_learner($this->context));
        $this->assertTrue(engine::can_preview($this->context));
        $this->setAdminUser();
        $this->assertFalse(engine::is_learner($this->context));
        $this->setUser($this->student);
        $this->assertTrue(engine::is_learner($this->context));
    }

    /**
     * Content settings changed after publishing wait for the next publish: sessions keep the published ones,
     * the draft shows a change, and publishing runs the usual checks.
     *
     * @return void
     */
    public function test_content_settings_apply_through_publish(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setup_activity(3, ['numoptions' => 3]);
        $this->assertFalse(content::settings_pending($this->kupuhou));
        // Switch to automatic distractors with six options: three cards cannot supply five distractors.
        $DB->update_record('kupuhou', (object) [
            'id' => $this->kupuhou->id,
            'distractormode' => content::DISTRACTORS_AUTO,
            'numoptions' => 6,
        ]);
        $kupuhou = content::get_instance((int) $this->kupuhou->id);
        $this->assertTrue(content::settings_pending($kupuhou));
        $this->assertTrue(content::draft_has_changes($this->context, $kupuhou));

        $session = engine::start_session($kupuhou, $this->context, (int) $this->student->id, engine::TYPE_FULL);
        $settings = engine::session_settings($session);
        $this->assertSame(content::DISTRACTORS_MANUAL, (int) $settings->distractormode);
        $this->assertSame(3, (int) $settings->numoptions);
        foreach (engine::get_presentations((int) $session->id) as $pres) {
            $this->assertSame(3, $DB->count_records('kupuhou_choice', ['presid' => $pres->id]));
            $this->choices_of((int) $pres->id);
        }

        $draft = content::get_draft_version($this->context, $kupuhou);
        $problems = content::version_problems($this->context, $kupuhou, (int) $draft->id);
        $this->assertNotEmpty($problems['cards']);
        try {
            content::publish($this->context, $kupuhou);
            $this->fail('Publishing settings the cards cannot satisfy must be refused.');
        } catch (\moodle_exception $e) {
            $this->assertSame('errorcannotpublish', $e->errorcode);
        }
        $stillpublished = (int) content::get_instance((int) $kupuhou->id)->currentversionid;
        $this->assertSame((int) $this->kupuhou->currentversionid, $stillpublished);
    }

    /**
     * An automatic-mode activity: sessions get the configured number of choices, the correct one being the card's
     * own recording; switching to manual later does not empty the published sessions' choices.
     *
     * @return void
     */
    public function test_automatic_mode_session(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setup_activity(4, ['distractormode' => content::DISTRACTORS_AUTO, 'numoptions' => 3]);
        $session = engine::start_session($this->kupuhou, $this->context, (int) $this->student->id, engine::TYPE_FULL);
        $presentations = engine::get_presentations((int) $session->id);
        $this->assertCount(4, $presentations);
        foreach ($presentations as $pres) {
            $choices = $DB->get_records('kupuhou_choice', ['presid' => $pres->id]);
            $this->assertCount(3, $choices);
            $correct = array_values(array_filter($choices, fn($c) => (int) $c->iscorrect === 1));
            $this->assertCount(1, $correct);
            $this->assertSame(engine::KIND_PRIMARY, (int) $correct[0]->kind);
            $this->assertSame((int) $pres->stableid, (int) $correct[0]->sourcestableid);
            foreach ($choices as $choice) {
                if (!(int) $choice->iscorrect) {
                    $this->assertSame(engine::KIND_DISTRACTOR, (int) $choice->kind);
                    $this->assertNotSame((int) $pres->stableid, (int) $choice->sourcestableid);
                }
            }
        }
        $firstid = (int) array_values($presentations)[0]->id;
        [$right] = $this->choices_of($firstid);
        $result = engine::submit($session, $this->kupuhou, $this->context, $firstid, $right, 'a1');
        $this->assertTrue((bool) $result['correct']);

        // Automatic to manual: the cards have no authored options, so the published version keeps automatic.
        $DB->set_field('kupuhou', 'distractormode', content::DISTRACTORS_MANUAL, ['id' => $this->kupuhou->id]);
        $kupuhou = content::get_instance((int) $this->kupuhou->id);
        $other = $this->getDataGenerator()->create_and_enrol(get_course($kupuhou->course), 'student');
        $session = engine::start_session($kupuhou, $this->context, (int) $other->id, engine::TYPE_FULL);
        foreach (engine::get_presentations((int) $session->id) as $pres) {
            $this->assertSame(3, $DB->count_records('kupuhou_choice', ['presid' => $pres->id]));
        }
    }

    /**
     * make_choices() refuses to build fewer choices than required instead of presenting fewer.
     *
     * @return void
     */
    public function test_make_choices_refuses_too_few(): void {
        $this->resetAfterTest();
        $this->setup_activity(3, ['distractormode' => content::DISTRACTORS_AUTO, 'numoptions' => 3]);
        $cards = content::get_cards((int) $this->kupuhou->currentversionid);
        $bystable = [];
        foreach ($cards as $card) {
            $bystable[(int) $card->stableid] = $card;
        }
        $card = reset($cards);
        $settings = (object) ['distractormode' => content::DISTRACTORS_AUTO, 'numoptions' => 6, 'correctsource' => 0,
            'shuffleoptions' => 1];
        $this->expectException(\moodle_exception::class);
        $this->expectExceptionMessage(get_string('errornotenoughchoices', 'mod_kupuhou', 6));
        engine::make_choices($this->context, $card, [], $cards, $bystable, $settings);
    }

    /**
     * With resuming off, an unfinished session from an earlier login is closed; during its own login it continues.
     *
     * @return void
     */
    public function test_resume_not_allowed(): void {
        $this->resetAfterTest();
        $this->setup_activity(2, ['allowresume' => 0]);
        $session = engine::start_session($this->kupuhou, $this->context, (int) $this->student->id, engine::TYPE_FULL);
        $created = (int) $session->timecreated;
        $this->assertFalse(engine::close_if_resume_not_allowed($session, $this->kupuhou, $created));
        $this->assertSame(engine::STATUS_ACTIVE, (int) engine::get_session((int) $session->id)->status);
        $this->assertTrue(engine::close_if_resume_not_allowed($session, $this->kupuhou, $created + 10));
        $this->assertSame(engine::STATUS_ABANDONED, (int) engine::get_session((int) $session->id)->status);

        $this->kupuhou->allowresume = 1;
        $session = engine::start_session($this->kupuhou, $this->context, (int) $this->student->id, engine::TYPE_FULL);
        $this->assertFalse(engine::close_if_resume_not_allowed($session, $this->kupuhou, (int) $session->timecreated + 10));
    }
}
