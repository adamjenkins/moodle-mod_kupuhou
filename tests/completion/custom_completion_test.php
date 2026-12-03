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

namespace mod_kupuhou\completion;

use mod_kupuhou\local\content;
use mod_kupuhou\local\engine;
use mod_kupuhou\local\progress;
use PHPUnit\Framework\Attributes\CoversClass;

/**
 * Tests of the custom completion rules and how they survive content versions.
 *
 * @package    mod_kupuhou
 * @category   test
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(custom_completion::class)]
#[CoversClass(progress::class)]
final class custom_completion_test extends \advanced_testcase {
    /**
     * The generator for this module.
     *
     * @return \mod_kupuhou_generator
     */
    private function modgen(): \mod_kupuhou_generator {
        return $this->getDataGenerator()->get_plugin_generator('mod_kupuhou');
    }

    /**
     * Answer every card of a session, the given ones wrongly only.
     *
     * @param \stdClass $kupuhou activity
     * @param \context_module $context context
     * @param int $userid learner
     * @param bool $correct answer correctly
     * @param bool $finish finish the session
     * @return void
     */
    private function play(\stdClass $kupuhou, \context_module $context, int $userid, bool $correct, bool $finish): void {
        global $DB;
        $session = engine::start_session($kupuhou, $context, $userid, engine::TYPE_FULL);
        $pres = array_values(engine::get_presentations((int) $session->id));
        foreach ($pres as $index => $p) {
            $choice = $DB->get_record(
                'kupuhou_choice',
                ['presid' => $p->id, 'iscorrect' => $correct ? 1 : 0],
                '*',
                IGNORE_MULTIPLE
            );
            engine::submit($session, $kupuhou, $context, (int) $p->id, (int) $choice->id, 'k' . $p->id);
            if ($index < count($pres) - 1) {
                $session = engine::go_to($session, $index + 1);
            }
        }
        if ($finish) {
            engine::finish($session, $kupuhou, $context);
        }
    }

    /**
     * An activity with two published cards and an enrolled student.
     *
     * @param int $rule progress::RULE_*
     * @return array [kupuhou, context, cm, student]
     */
    private function setup_rule(int $rule): array {
        $course = $this->getDataGenerator()->create_course(['summary' => '', 'enablecompletion' => 1]);
        $kupuhou = $this->modgen()->create_instance(['course' => $course->id, 'completion' => COMPLETION_TRACKING_AUTOMATIC,
            'completionmode' => $rule, 'requirecorrect' => 0]);
        $context = \context_module::instance($kupuhou->cmid);
        $kupuhou = content::get_instance((int) $kupuhou->id);
        $this->modgen()->create_card($kupuhou, ['word' => 'tahi']);
        $this->modgen()->create_card($kupuhou, ['word' => 'rua']);
        $this->modgen()->publish($kupuhou);
        $kupuhou = content::get_instance((int) $kupuhou->id);
        $student = $this->getDataGenerator()->create_and_enrol($course, 'student');
        $cm = get_fast_modinfo($course)->get_cm($kupuhou->cmid ?? get_coursemodule_from_instance(
            'kupuhou',
            $kupuhou->id
        )->id);
        return [$kupuhou, $context, $cm, $student];
    }

    /**
     * Rule "match every card".
     *
     * @return void
     */
    public function test_all_matched(): void {
        $this->resetAfterTest();
        [$kupuhou, $context, $cm, $student] = $this->setup_rule(progress::RULE_ALLMATCHED);
        $this->setUser($student);
        $completion = new custom_completion($cm, (int) $student->id);
        $this->assertSame(COMPLETION_INCOMPLETE, $completion->get_state('completionmode'));
        $this->play($kupuhou, $context, (int) $student->id, false, false);
        $this->assertSame(COMPLETION_INCOMPLETE, $completion->get_state('completionmode'));
        $this->play($kupuhou, $context, (int) $student->id, true, false);
        $this->assertSame(COMPLETION_COMPLETE, $completion->get_state('completionmode'));
        $this->assertSame(['completionmode'], custom_completion::get_defined_custom_rules());
    }

    /**
     * Rule "answer every card" is met by wrong answers; rule "finish a session" only by finishing.
     *
     * @return void
     */
    public function test_interacted_and_summary(): void {
        $this->resetAfterTest();
        [$kupuhou, $context, $cm, $student] = $this->setup_rule(progress::RULE_INTERACTED);
        $this->setUser($student);
        $this->play($kupuhou, $context, (int) $student->id, false, false);
        $this->assertTrue(progress::completion_state($kupuhou, (int) $student->id));

        [$kupuhou2, $context2, , $student2] = $this->setup_rule(progress::RULE_SUMMARY);
        $this->setUser($student2);
        $this->play($kupuhou2, $context2, (int) $student2->id, false, false);
        $this->assertFalse(progress::completion_state($kupuhou2, (int) $student2->id));
        $this->play($kupuhou2, $context2, (int) $student2->id, false, true);
        $this->assertTrue(progress::completion_state($kupuhou2, (int) $student2->id));
    }

    /**
     * Rule "answer every card": playing every card's recordings without answering does not count.
     *
     * @return void
     */
    public function test_interacted_needs_answers_not_plays(): void {
        global $DB;
        $this->resetAfterTest();
        [$kupuhou, $context, , $student] = $this->setup_rule(progress::RULE_INTERACTED);
        $this->setUser($student);
        $userid = (int) $student->id;
        $session = engine::start_session($kupuhou, $context, $userid, engine::TYPE_FULL);
        $pres = array_values(engine::get_presentations((int) $session->id));
        foreach ($pres as $index => $p) {
            $choice = $DB->get_record('kupuhou_choice', ['presid' => $p->id], '*', IGNORE_MULTIPLE);
            $this->assertTrue(engine::record_playback(
                $kupuhou,
                $context,
                $userid,
                engine::PLAY_PRIMARY,
                (int) $session->id,
                (int) $p->id,
                0,
                0,
                false,
                'p' . $p->id
            ));
            $this->assertTrue(engine::record_playback(
                $kupuhou,
                $context,
                $userid,
                engine::PLAY_SECONDARY,
                (int) $session->id,
                (int) $p->id,
                (int) $choice->id,
                0,
                false,
                'c' . $p->id
            ));
            if ($index < count($pres) - 1) {
                $session = engine::go_to($session, $index + 1);
            }
        }
        // The plays are kept for the reports, but no card counts as answered.
        $this->assertSame(4, $DB->count_records('kupuhou_playback', ['userid' => $userid]));
        $this->assertSame(0, $DB->count_records_select('kupuhou_progress', 'userid = ? AND firstinteracted > 0', [$userid]));
        $this->assertFalse(progress::completion_state($kupuhou, $userid));

        $this->play($kupuhou, $context, $userid, false, false);
        $this->assertTrue(progress::completion_state($kupuhou, $userid));
    }

    /**
     * After a material change, "keep" leaves completion met; "re-evaluate" asks again.
     *
     * @return void
     */
    public function test_versions_keep_and_reevaluate(): void {
        $this->resetAfterTest();
        [$kupuhou, $context, , $student] = $this->setup_rule(progress::RULE_ALLMATCHED);
        $this->setUser($student);
        $userid = (int) $student->id;
        $this->play($kupuhou, $context, $userid, true, true);
        $this->assertTrue(progress::completion_state($kupuhou, $userid));

        $this->setAdminUser();
        $this->modgen()->create_card($kupuhou, ['word' => 'toru']);
        $this->modgen()->publish($kupuhou, content::POLICY_KEEP);
        $kupuhou = content::get_instance((int) $kupuhou->id);
        $this->assertFalse(progress::rule_met($kupuhou, $userid));
        $this->assertTrue(progress::completion_state($kupuhou, $userid), 'Keep: completion stays met.');

        $this->modgen()->create_card($kupuhou, ['word' => 'whā']);
        $this->modgen()->publish($kupuhou, content::POLICY_REEVALUATE);
        $kupuhou = content::get_instance((int) $kupuhou->id);
        $this->assertFalse(progress::completion_state($kupuhou, $userid), 'Re-evaluate: completion is checked again.');
    }
}
