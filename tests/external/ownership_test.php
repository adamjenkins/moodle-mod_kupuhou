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

namespace mod_kupuhou\external;

use mod_kupuhou\local\content;
use mod_kupuhou\local\engine;
use PHPUnit\Framework\Attributes\CoversClass;

/**
 * Tests that a second learner cannot act on another learner's session through the player's external functions.
 *
 * @package    mod_kupuhou
 * @category   test
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(session_api::class)]
#[CoversClass(submit_answer::class)]
#[CoversClass(go_to_card::class)]
#[CoversClass(finish_session::class)]
#[CoversClass(record_playback::class)]
final class ownership_test extends \core_external\tests\externallib_testcase {
    /**
     * An activity with two published cards, two students of the course and an active session of the first.
     *
     * @return array [cm id, owner, other student, session, first presentation, a choice of it]
     */
    private function setup_session(): array {
        global $DB;
        $generator = $this->getDataGenerator()->get_plugin_generator('mod_kupuhou');
        $course = $this->getDataGenerator()->create_course(['summary' => '']);
        $kupuhou = $generator->create_instance(['course' => $course->id]);
        $cmid = (int) $kupuhou->cmid;
        $kupuhou = content::get_instance((int) $kupuhou->id);
        $generator->create_card($kupuhou, ['word' => 'ngeru']);
        $generator->create_card($kupuhou, ['word' => 'manu']);
        $generator->publish($kupuhou);
        $kupuhou = content::get_instance((int) $kupuhou->id);
        $owner = $this->getDataGenerator()->create_and_enrol($course, 'student');
        $other = $this->getDataGenerator()->create_and_enrol($course, 'student');
        $session = engine::start_session(
            $kupuhou,
            \context_module::instance($cmid),
            (int) $owner->id,
            engine::TYPE_FULL
        );
        $pres = array_values(engine::get_presentations((int) $session->id))[0];
        $choice = $DB->get_record('kupuhou_choice', ['presid' => $pres->id, 'iscorrect' => 1], '*', MUST_EXIST);
        return [$cmid, $owner, $other, $session, $pres, $choice];
    }

    /**
     * Assert that a call is refused with the "not your session" error.
     *
     * @param callable $call the external function call
     * @param string $name what is called, for the failure message
     * @return void
     */
    private function assert_refused(callable $call, string $name): void {
        try {
            $call();
        } catch (\moodle_exception $e) {
            $this->assertSame('errorsession', $e->errorcode, $name);
            return;
        }
        $this->fail($name . ' accepted a call on another learner\'s session');
    }

    /**
     * A second student is refused by submit_answer, go_to_card, finish_session and record_playback (card and choice
     * recording) on the first student's session, and the session is left exactly as it was.
     *
     * @return void
     */
    public function test_second_user_is_refused(): void {
        global $DB;
        $this->resetAfterTest();
        [$cmid, $owner, $other, $session, $pres, $choice] = $this->setup_session();
        $sessionid = (int) $session->id;
        $presid = (int) $pres->id;
        $before = $DB->get_record('kupuhou_session', ['id' => $sessionid]);

        $this->setUser($other);
        $this->assert_refused(
            fn() => submit_answer::execute($sessionid, $presid, (int) $choice->id, 'stolen1'),
            'submit_answer'
        );
        $this->assert_refused(fn() => go_to_card::execute($sessionid, 1), 'go_to_card');
        $this->assert_refused(fn() => finish_session::execute($sessionid), 'finish_session');
        $this->assert_refused(
            fn() => record_playback::execute($cmid, engine::PLAY_PRIMARY, $sessionid, $presid, 0, 0, false, 'stolen2'),
            'record_playback primary'
        );
        $this->assert_refused(
            fn() => record_playback::execute(
                $cmid,
                engine::PLAY_SECONDARY,
                $sessionid,
                $presid,
                (int) $choice->id,
                0,
                false,
                'stolen3'
            ),
            'record_playback secondary'
        );

        // Nothing was recorded and the session did not move.
        $this->assertSame(0, $DB->count_records('kupuhou_response', ['sessionid' => $sessionid]));
        $this->assertSame(0, $DB->count_records('kupuhou_playback', ['sessionid' => $sessionid]));
        $this->assertSame(0, $DB->count_records('kupuhou_playback', ['userid' => $other->id]));
        $after = $DB->get_record('kupuhou_session', ['id' => $sessionid]);
        $this->assertSame((int) $before->status, (int) $after->status);
        $this->assertSame(engine::STATUS_ACTIVE, (int) $after->status);
        $this->assertSame((int) $before->position, (int) $after->position);
        $this->assertSame(0, (int) $after->timefinished);
        $this->assertSame(0, (int) $DB->get_field('kupuhou_pres', 'attempts', ['id' => $presid]));

        // The owner can still do each of these: the refusals were about ownership, not the calls.
        $this->setUser($owner);
        $result = record_playback::execute($cmid, engine::PLAY_PRIMARY, $sessionid, $presid, 0, 0, false, 'own1');
        $this->assertTrue($result['recorded']);
        $result = submit_answer::execute($sessionid, $presid, (int) $choice->id, 'own2');
        $this->assertTrue($result['correct']);
        $state = go_to_card::execute($sessionid, 1);
        $this->assertSame(1, $state['position']);
        $second = array_values(engine::get_presentations($sessionid))[1];
        $right = $DB->get_record('kupuhou_choice', ['presid' => $second->id, 'iscorrect' => 1], '*', MUST_EXIST);
        submit_answer::execute($sessionid, (int) $second->id, (int) $right->id, 'own3');
        $done = finish_session::execute($sessionid);
        $this->assertStringContainsString('/mod/kupuhou/', $done['redirect']);
    }
}
