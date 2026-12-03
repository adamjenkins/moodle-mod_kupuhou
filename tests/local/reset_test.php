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
use stdClass;

/**
 * Tests of the authorised resets (one learner, every learner) and who may reset whom.
 *
 * @package    mod_kupuhou
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[\PHPUnit\Framework\Attributes\CoversClass(learner_reset::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(progress::class)]
final class reset_test extends \advanced_testcase {
    /** @var stdClass course */
    protected $course;
    /** @var \cm_info course module */
    protected $cm;
    /** @var context_module module context */
    protected $context;
    /** @var stdClass activity record */
    protected $kupuhou;
    /** @var int counter for idempotency keys */
    protected $keycounter = 0;

    /**
     * An activity with two published cards.
     *
     * @param int $groupmode group mode
     * @return void
     */
    protected function setup_activity(int $groupmode = NOGROUPS): void {
        $this->resetAfterTest();
        $generator = $this->getDataGenerator();
        $this->course = $generator->create_course(['summary' => '']);
        /** @var \mod_kupuhou_generator $kgen */
        $kgen = $generator->get_plugin_generator('mod_kupuhou');
        $record = $kgen->create_instance(['course' => $this->course->id, 'shufflecards' => 0, 'shuffleoptions' => 0,
            'requirecorrect' => 0, 'groupmode' => $groupmode]);
        $kgen->create_card($record, ['word' => 'kāroti']);
        $kgen->create_card($record, ['word' => 'karaka']);
        $kgen->publish($record);
        $this->kupuhou = content::get_instance((int) $record->id);
        [$this->course, $this->cm] = get_course_and_cm_from_instance($this->kupuhou->id, 'kupuhou');
        $this->context = context_module::instance($this->cm->id);
    }

    /**
     * Give a learner a session with an answer, a playback start, a summary playback and a progress row.
     *
     * @param stdClass $user learner
     * @return void
     */
    protected function practise(stdClass $user): void {
        global $DB;
        $session = engine::start_session($this->kupuhou, $this->context, (int) $user->id, engine::TYPE_FULL);
        $session = engine::go_to($session, 0);
        $pres = array_values(engine::get_presentations((int) $session->id))[0];
        $choice = $DB->get_record('kupuhou_choice', ['presid' => $pres->id, 'iscorrect' => 1], '*', MUST_EXIST);
        engine::submit(
            $session,
            $this->kupuhou,
            $this->context,
            (int) $pres->id,
            (int) $choice->id,
            'k' . (++$this->keycounter)
        );
        engine::record_playback(
            $this->kupuhou,
            $this->context,
            (int) $user->id,
            engine::PLAY_PRIMARY,
            (int) $session->id,
            (int) $pres->id,
            0,
            0,
            false,
            'p' . (++$this->keycounter)
        );
        $session = engine::go_to($session, 1);
        engine::finish($session, $this->kupuhou, $this->context);
        engine::record_playback(
            $this->kupuhou,
            $this->context,
            (int) $user->id,
            engine::PLAY_SUMMARY,
            0,
            0,
            0,
            (int) $pres->cardid,
            false,
            's' . (++$this->keycounter)
        );
    }

    /**
     * Rows of a learner in each table.
     *
     * @param int $userid learner
     * @return int[] table => count
     */
    protected function counts(int $userid): array {
        global $DB;
        $sessionids = $DB->get_fieldset_select(
            'kupuhou_session',
            'id',
            'kupuhouid = ? AND userid = ?',
            [$this->kupuhou->id, $userid]
        );
        $counts = ['kupuhou_session' => count($sessionids)];
        foreach (['kupuhou_response', 'kupuhou_playback', 'kupuhou_progress', 'kupuhou_learner'] as $table) {
            $counts[$table] = $DB->count_records($table, ['kupuhouid' => $this->kupuhou->id, 'userid' => $userid]);
        }
        $counts['kupuhou_pres'] = 0;
        $counts['kupuhou_choice'] = 0;
        if ($sessionids) {
            [$insql, $params] = $DB->get_in_or_equal($sessionids);
            $counts['kupuhou_pres'] = $DB->count_records_select('kupuhou_pres', "sessionid $insql", $params);
            $counts['kupuhou_choice'] = $DB->count_records_select('kupuhou_choice', "sessionid $insql", $params);
        }
        return $counts;
    }

    /**
     * Resetting one learner deletes that learner's data only, and logs the reset.
     *
     * @return void
     */
    public function test_reset_user_deletes_only_that_learner(): void {
        $this->setup_activity();
        $generator = $this->getDataGenerator();
        $teacher = $generator->create_and_enrol($this->course, 'editingteacher');
        $target = $generator->create_and_enrol($this->course, 'student');
        $other = $generator->create_and_enrol($this->course, 'student');
        $this->practise($target);
        $this->practise($other);
        $otherbefore = $this->counts((int) $other->id);
        foreach ($this->counts((int) $target->id) as $table => $count) {
            $this->assertGreaterThan(0, $count, $table);
        }

        $this->setUser($teacher);
        $this->assertTrue(learner_reset::can_reset_user($this->kupuhou, $this->cm, $this->context, (int) $target->id));
        $sink = $this->redirectEvents();
        progress::reset_user($this->kupuhou, $this->context, (int) $target->id);
        $events = array_values(array_filter(
            $sink->get_events(),
            fn($event) => $event instanceof \mod_kupuhou\event\progress_reset
        ));
        $sink->close();

        foreach ($this->counts((int) $target->id) as $table => $count) {
            $this->assertSame(0, $count, $table);
        }
        $this->assertSame($otherbefore, $this->counts((int) $other->id));
        $this->assertCount(1, $events);
        $this->assertSame((int) $target->id, (int) $events[0]->relateduserid);
    }

    /**
     * The activity-level reset removes every learner's data and logs one event per learner.
     *
     * @return void
     */
    public function test_reset_all(): void {
        $this->setup_activity();
        $generator = $this->getDataGenerator();
        $learners = [$generator->create_and_enrol($this->course, 'student'),
            $generator->create_and_enrol($this->course, 'student')];
        foreach ($learners as $learner) {
            $this->practise($learner);
        }
        $ids = array_map(fn($u) => (int) $u->id, $learners);
        sort($ids);
        $this->assertSame($ids, learner_reset::affected_users($this->kupuhou));

        $sink = $this->redirectEvents();
        $reset = learner_reset::reset_all($this->kupuhou, $this->context, $this->cm);
        $events = array_values(array_filter(
            $sink->get_events(),
            fn($event) => $event instanceof \mod_kupuhou\event\progress_reset
        ));
        $sink->close();

        $this->assertSame($ids, $reset);
        $this->assertCount(2, $events);
        $related = array_map(fn($e) => (int) $e->relateduserid, $events);
        sort($related);
        $this->assertSame($ids, $related);
        foreach ($learners as $learner) {
            foreach ($this->counts((int) $learner->id) as $table => $count) {
                $this->assertSame(0, $count, $table);
            }
        }
        $this->assertSame([], learner_reset::affected_users($this->kupuhou));
    }

    /**
     * In separate groups, staff without accessallgroups may reset only learners of their own groups, and nobody
     * without the reset capability may reset anyone.
     *
     * @return void
     */
    public function test_can_reset_user_respects_groups_and_capability(): void {
        global $DB;
        $this->setup_activity(SEPARATEGROUPS);
        $generator = $this->getDataGenerator();
        $group1 = $generator->create_group(['courseid' => $this->course->id]);
        $group2 = $generator->create_group(['courseid' => $this->course->id]);
        $student1 = $generator->create_and_enrol($this->course, 'student');
        $student2 = $generator->create_and_enrol($this->course, 'student');
        $teacher = $generator->create_and_enrol($this->course, 'editingteacher');
        $generator->create_group_member(['groupid' => $group1->id, 'userid' => $student1->id]);
        $generator->create_group_member(['groupid' => $group2->id, 'userid' => $student2->id]);
        $generator->create_group_member(['groupid' => $group1->id, 'userid' => $teacher->id]);

        $roleid = (int) $DB->get_field('role', 'id', ['shortname' => 'editingteacher']);
        assign_capability('moodle/site:accessallgroups', CAP_PROHIBIT, $roleid, $this->context->id, true);
        accesslib_clear_all_caches_for_unit_testing();
        $this->setUser($teacher);
        $this->assertFalse(has_capability('moodle/site:accessallgroups', $this->context));
        $this->assertTrue(learner_reset::can_reset_user($this->kupuhou, $this->cm, $this->context, (int) $student1->id));
        $this->assertFalse(learner_reset::can_reset_user($this->kupuhou, $this->cm, $this->context, (int) $student2->id));

        // A non-editing teacher has no reset capability by default.
        $noneditor = $generator->create_and_enrol($this->course, 'teacher');
        $generator->create_group_member(['groupid' => $group1->id, 'userid' => $noneditor->id]);
        $this->setUser($noneditor);
        $this->assertFalse(learner_reset::can_reset_user($this->kupuhou, $this->cm, $this->context, (int) $student1->id));
    }

    /**
     * In separate groups, "reset all" by staff without accessallgroups resets only the learners of their groups.
     *
     * @return void
     */
    public function test_reset_all_respects_separate_groups(): void {
        global $DB;
        $this->setup_activity(SEPARATEGROUPS);
        $generator = $this->getDataGenerator();
        $group1 = $generator->create_group(['courseid' => $this->course->id]);
        $group2 = $generator->create_group(['courseid' => $this->course->id]);
        $student1 = $generator->create_and_enrol($this->course, 'student');
        $student2 = $generator->create_and_enrol($this->course, 'student');
        $teacher = $generator->create_and_enrol($this->course, 'editingteacher');
        $generator->create_group_member(['groupid' => $group1->id, 'userid' => $student1->id]);
        $generator->create_group_member(['groupid' => $group2->id, 'userid' => $student2->id]);
        $generator->create_group_member(['groupid' => $group1->id, 'userid' => $teacher->id]);
        $this->practise($student1);
        $this->practise($student2);

        $roleid = (int) $DB->get_field('role', 'id', ['shortname' => 'editingteacher']);
        assign_capability('moodle/site:accessallgroups', CAP_PROHIBIT, $roleid, $this->context->id, true);
        accesslib_clear_all_caches_for_unit_testing();
        $this->setUser($teacher);
        $this->assertSame([(int) $student1->id], learner_reset::resettable_users($this->kupuhou, $this->cm, $this->context));
        $this->assertSame([(int) $student1->id], learner_reset::reset_all($this->kupuhou, $this->context, $this->cm));
        foreach ($this->counts((int) $student1->id) as $table => $count) {
            $this->assertSame(0, $count, $table);
        }
        $kept = array_sum($this->counts((int) $student2->id));
        $this->assertGreaterThan(0, $kept);
    }
}
