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

use core_external\external_api;
use mod_kupuhou\local\content;
use mod_kupuhou\local\engine;
use PHPUnit\Framework\Attributes\CoversClass;

/**
 * Tests of the player's external functions: ownership, answer secrecy and the answer flow.
 *
 * @package    mod_kupuhou
 * @category   test
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(session_api::class)]
#[CoversClass(get_state::class)]
#[CoversClass(submit_answer::class)]
#[CoversClass(go_to_card::class)]
#[CoversClass(finish_session::class)]
#[CoversClass(record_playback::class)]
final class player_api_test extends \core_external\tests\externallib_testcase {
    /**
     * An activity with two published cards, two students and a session of the first.
     *
     * @return array [kupuhou, cm id, student, other student, session]
     */
    private function setup_session(): array {
        $generator = $this->getDataGenerator()->get_plugin_generator('mod_kupuhou');
        $course = $this->getDataGenerator()->create_course(['summary' => '']);
        $kupuhou = $generator->create_instance(['course' => $course->id]);
        $cmid = (int) $kupuhou->cmid;
        $kupuhou = content::get_instance((int) $kupuhou->id);
        $generator->create_card($kupuhou, ['word' => 'ngeru', 'transcripts' => ['ngeru', 'kurī', 'hōiho']]);
        $generator->create_card($kupuhou, ['word' => 'manu']);
        $generator->publish($kupuhou);
        $kupuhou = content::get_instance((int) $kupuhou->id);
        $student = $this->getDataGenerator()->create_and_enrol($course, 'student');
        $other = $this->getDataGenerator()->create_and_enrol($course, 'student');
        $session = engine::start_session(
            $kupuhou,
            \context_module::instance($cmid),
            (int) $student->id,
            engine::TYPE_FULL
        );
        return [$kupuhou, $cmid, $student, $other, $session];
    }

    /**
     * The state reveals neither correctness nor words, and only the owner can read it.
     *
     * @return void
     */
    public function test_get_state_secrecy_and_ownership(): void {
        $this->resetAfterTest();
        [, , $student, $other, $session] = $this->setup_session();
        $this->setUser($student);
        $state = external_api::clean_returnvalue(get_state::execute_returns(), get_state::execute((int) $session->id));
        $json = json_encode($state);
        $this->assertStringNotContainsString('iscorrect', $json);
        $this->assertStringNotContainsString('ngeru', $json);
        $this->assertStringNotContainsString('kur', $json);
        $this->assertCount(2, $state['cards']);
        // Choices are labelled with the Māori vowels in the order shown.
        $letters = array_column($state['cards'][0]['choices'], 'letter');
        $this->assertSame(array_slice(['A', 'E', 'I', 'O', 'U', 'Wh'], 0, count($letters)), $letters);

        $this->setUser($other);
        $this->expectException(\moodle_exception::class);
        get_state::execute((int) $session->id);
    }

    /**
     * Submitting through the API: wrong, right, a retried key, then navigation and finishing.
     *
     * @return void
     */
    public function test_submit_navigate_finish(): void {
        global $DB;
        $this->resetAfterTest();
        [, $cmid, $student, , $session] = $this->setup_session();
        $this->setUser($student);
        $pres = array_values(engine::get_presentations((int) $session->id));
        foreach ($pres as $index => $p) {
            $wrong = $DB->get_record('kupuhou_choice', ['presid' => $p->id, 'iscorrect' => 0], '*', IGNORE_MULTIPLE);
            $right = $DB->get_record('kupuhou_choice', ['presid' => $p->id, 'iscorrect' => 1]);
            $result = external_api::clean_returnvalue(
                submit_answer::execute_returns(),
                submit_answer::execute((int) $session->id, (int) $p->id, (int) $wrong->id, 'wrong' . $index)
            );
            $this->assertFalse($result['correct']);
            $result = external_api::clean_returnvalue(
                submit_answer::execute_returns(),
                submit_answer::execute((int) $session->id, (int) $p->id, (int) $right->id, 'right' . $index)
            );
            $this->assertTrue($result['correct']);
            $retry = external_api::clean_returnvalue(
                submit_answer::execute_returns(),
                submit_answer::execute((int) $session->id, (int) $p->id, (int) $right->id, 'right' . $index)
            );
            $this->assertTrue($retry['duplicate']);
            if ($index === 0) {
                $state = external_api::clean_returnvalue(
                    go_to_card::execute_returns(),
                    go_to_card::execute((int) $session->id, 1)
                );
                $this->assertSame(1, $state['position']);
            }
        }
        $this->assertSame(4, $DB->count_records('kupuhou_response', ['sessionid' => $session->id]));
        $done = external_api::clean_returnvalue(
            finish_session::execute_returns(),
            finish_session::execute((int) $session->id)
        );
        $this->assertStringContainsString('/mod/kupuhou/summary.php', $done['redirect']);

        // Summary playback is now allowed.
        $card = $DB->get_record('kupuhou_card', ['id' => $pres[0]->cardid]);
        $result = record_playback::execute($cmid, engine::PLAY_SUMMARY, 0, 0, 0, (int) $card->id, false, 'summary1');
        $this->assertTrue($DB->record_exists('kupuhou_playback', ['userid' => $student->id,
            'playcontext' => engine::PLAY_SUMMARY]));
    }
}
