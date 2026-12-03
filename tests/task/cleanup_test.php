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

namespace mod_kupuhou\task;

use mod_kupuhou\local\content;
use mod_kupuhou\local\engine;
use PHPUnit\Framework\Attributes\CoversClass;

/**
 * Tests of the daily cleanup task.
 *
 * @package    mod_kupuhou
 * @category   test
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(cleanup::class)]
final class cleanup_test extends \advanced_testcase {
    /**
     * Publish the activity's draft after changing the first card's word (the draft is created when missing).
     *
     * @param \stdClass $kupuhou activity record
     * @param \context_module $context context
     * @param string $word new word of the first card
     * @return \stdClass the published version
     */
    private function publish_change(\stdClass $kupuhou, \context_module $context, string $word): \stdClass {
        /** @var \mod_kupuhou_generator $modgen */
        $modgen = $this->getDataGenerator()->get_plugin_generator('mod_kupuhou');
        $draft = content::get_draft_version($context, $kupuhou);
        $cards = array_values(content::get_cards((int) $draft->id));
        content::update_card((int) $cards[0]->id, (object) ['word' => $word]);
        return $modgen->publish($kupuhou);
    }

    public function test_cleanup(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        $generator = $this->getDataGenerator();
        /** @var \mod_kupuhou_generator $modgen */
        $modgen = $generator->get_plugin_generator('mod_kupuhou');
        $course = $generator->create_course(['summary' => '']);
        $created = $generator->create_module('kupuhou', ['course' => $course->id]);
        $context = \context_module::instance($created->cmid);
        $kupuhou = content::get_instance((int) $created->id);
        $modgen->create_card($kupuhou, ['word' => 'kurī']);
        $modgen->create_card($kupuhou, ['word' => 'ngeru']);
        $v1 = $modgen->publish($kupuhou);
        $kupuhou = content::get_instance((int) $kupuhou->id);

        $student = $generator->create_and_enrol($course, 'student');
        $staffold = $generator->create_user();
        $staffnew = $generator->create_user();
        $twodaysago = time() - 2 * DAYSECS;

        // A learner session on version 1, untouched for two days: learner data is never cleaned up.
        $learnersession = engine::start_session($kupuhou, $context, (int) $student->id, engine::TYPE_FULL);
        $DB->set_field('kupuhou_session', 'timemodified', $twodaysago, ['id' => $learnersession->id]);

        // Version 2, previewed two days ago; then version 3 retires it, but the preview still refers to it.
        $v2 = $this->publish_change($kupuhou, $context, 'kurī 2');
        $kupuhou = content::get_instance((int) $kupuhou->id);
        $oldpreview = engine::start_session($kupuhou, $context, (int) $staffold->id, engine::TYPE_PREVIEW);
        $DB->set_field('kupuhou_session', 'timemodified', $twodaysago, ['id' => $oldpreview->id]);
        $v3 = $this->publish_change($kupuhou, $context, 'kurī 3');
        $kupuhou = content::get_instance((int) $kupuhou->id);
        $this->assertSame(content::STATUS_RETIRED, (int) content::get_version((int) $v1->id)->status);
        $this->assertSame(content::STATUS_RETIRED, (int) content::get_version((int) $v2->id)->status);
        $v2cardids = array_keys(content::get_cards((int) $v2->id));
        $this->assertCount(2, $v2cardids);

        // A preview of the current version made just now.
        $newpreview = engine::start_session($kupuhou, $context, (int) $staffnew->id, engine::TYPE_PREVIEW);

        $this->expectOutputRegex('/deleted 1 old preview session.*deleted 1 unused retired version/s');
        (new cleanup())->execute();

        // The old preview is gone with its presentations and choices; the recent one and the learner's stay.
        $this->assertFalse($DB->record_exists('kupuhou_session', ['id' => $oldpreview->id]));
        $this->assertSame(0, $DB->count_records('kupuhou_pres', ['sessionid' => $oldpreview->id]));
        $this->assertSame(0, $DB->count_records('kupuhou_choice', ['sessionid' => $oldpreview->id]));
        $this->assertTrue($DB->record_exists('kupuhou_session', ['id' => $newpreview->id]));
        $this->assertGreaterThan(0, $DB->count_records('kupuhou_pres', ['sessionid' => $newpreview->id]));
        $this->assertTrue($DB->record_exists('kupuhou_session', ['id' => $learnersession->id]));
        $this->assertGreaterThan(0, $DB->count_records('kupuhou_pres', ['sessionid' => $learnersession->id]));

        // Version 2 (retired, no longer referred to) is gone with its cards and media; version 1 (retired, the
        // learner's session refers to it) and version 3 (published) stay.
        $this->assertFalse(content::get_version((int) $v2->id, IGNORE_MISSING));
        foreach ($v2cardids as $cardid) {
            $this->assertFalse($DB->record_exists('kupuhou_card', ['id' => $cardid]));
            $this->assertNull(content::get_file($context, content::AREA_PRIMARY, (int) $cardid));
        }
        $this->assertNotEmpty(content::get_version((int) $v1->id, IGNORE_MISSING));
        $this->assertCount(2, content::get_cards((int) $v1->id));
        $this->assertSame(content::STATUS_PUBLISHED, (int) content::get_version((int) $v3->id)->status);
        $this->assertCount(2, content::get_cards((int) $v3->id));
    }

    public function test_recent_previews_and_referenced_versions_are_kept(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        $generator = $this->getDataGenerator();
        /** @var \mod_kupuhou_generator $modgen */
        $modgen = $generator->get_plugin_generator('mod_kupuhou');
        $course = $generator->create_course(['summary' => '']);
        $created = $generator->create_module('kupuhou', ['course' => $course->id]);
        $context = \context_module::instance($created->cmid);
        $kupuhou = content::get_instance((int) $created->id);
        $modgen->create_card($kupuhou, ['word' => 'kurī']);
        $modgen->create_card($kupuhou, ['word' => 'ngeru']);
        $v1 = $modgen->publish($kupuhou);
        $kupuhou = content::get_instance((int) $kupuhou->id);

        // Playback on the summary of version 1 refers to it after version 2 retires it.
        $student = $generator->create_and_enrol($course, 'student');
        $card = array_values(content::get_cards((int) $v1->id))[0];
        $this->assertTrue(engine::record_playback(
            $kupuhou,
            $context,
            (int) $student->id,
            engine::PLAY_SUMMARY,
            0,
            0,
            0,
            (int) $card->id,
            false,
            'summary'
        ));
        $this->publish_change($kupuhou, $context, 'kurī 2');
        $kupuhou = content::get_instance((int) $kupuhou->id);
        $preview = engine::start_session($kupuhou, $context, (int) $student->id, engine::TYPE_PREVIEW);
        $DB->set_field('kupuhou_session', 'timemodified', time() - DAYSECS + HOURSECS, ['id' => $preview->id]);

        $task = new cleanup();
        $this->assertSame(0, $task->delete_old_previews(time() - DAYSECS));
        $this->assertSame(0, $task->delete_unused_versions());
        $this->assertTrue($DB->record_exists('kupuhou_session', ['id' => $preview->id]));
        $this->assertSame(content::STATUS_RETIRED, (int) content::get_version((int) $v1->id)->status);
    }
}
