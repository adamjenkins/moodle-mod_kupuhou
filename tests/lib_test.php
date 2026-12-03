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

namespace mod_kupuhou;

use mod_kupuhou\local\content;
use mod_kupuhou\local\engine;
use PHPUnit\Framework\Attributes\CoversFunction;

/**
 * Tests of lib.php: supports, delete, course reset and the pluginfile rules for choice recordings.
 *
 * @package    mod_kupuhou
 * @category   test
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversFunction('kupuhou_supports')]
#[CoversFunction('kupuhou_delete_instance')]
#[CoversFunction('kupuhou_reset_userdata')]
#[CoversFunction('kupuhou_clean_settings')]
final class lib_test extends \advanced_testcase {
    /**
     * Load lib.php.
     *
     * @return void
     */
    public static function setUpBeforeClass(): void {
        global $CFG;
        require_once($CFG->dirroot . '/mod/kupuhou/lib.php');
        parent::setUpBeforeClass();
    }

    /**
     * An activity with a published card and a learner session.
     *
     * @return array [course, kupuhou, context]
     */
    private function make_with_session(): array {
        $generator = $this->getDataGenerator()->get_plugin_generator('mod_kupuhou');
        $course = $this->getDataGenerator()->create_course(['summary' => '']);
        $kupuhou = $generator->create_instance(['course' => $course->id]);
        $context = \context_module::instance($kupuhou->cmid);
        $kupuhou = content::get_instance((int) $kupuhou->id);
        $generator->create_card($kupuhou);
        $generator->publish($kupuhou);
        $kupuhou = content::get_instance((int) $kupuhou->id);
        $student = $this->getDataGenerator()->create_and_enrol($course, 'student');
        $this->setUser($student);
        engine::start_session($kupuhou, $context, (int) $student->id, engine::TYPE_FULL);
        return [$course, $kupuhou, $context];
    }

    /**
     * Features.
     *
     * @return void
     */
    public function test_supports(): void {
        $this->assertTrue(kupuhou_supports(FEATURE_COMPLETION_HAS_RULES));
        $this->assertTrue(kupuhou_supports(FEATURE_BACKUP_MOODLE2));
        $this->assertFalse((bool) kupuhou_supports(FEATURE_GRADE_HAS_GRADE));
    }

    /**
     * Deleting the activity removes every row and file.
     *
     * @return void
     */
    public function test_delete_instance(): void {
        global $DB;
        $this->resetAfterTest();
        [, $kupuhou, $context] = $this->make_with_session();
        $this->assertTrue(kupuhou_delete_instance((int) $kupuhou->id));
        foreach (['kupuhou', 'kupuhou_version', 'kupuhou_card', 'kupuhou_session'] as $table) {
            $field = $table === 'kupuhou' ? 'id' : 'kupuhouid';
            $this->assertFalse($DB->record_exists($table, [$field => $kupuhou->id]), $table);
        }
        $this->assertFalse($DB->record_exists('kupuhou_pres', []));
        $this->assertFalse($DB->record_exists('kupuhou_choice', []));
        $this->assertEmpty(get_file_storage()->get_area_files($context->id, 'mod_kupuhou', false, false, '', false));
    }

    /**
     * Course reset removes learner data and keeps the cards.
     *
     * @return void
     */
    public function test_reset_userdata(): void {
        global $DB;
        $this->resetAfterTest();
        [$course, $kupuhou] = $this->make_with_session();
        $status = kupuhou_reset_userdata((object) ['courseid' => $course->id, 'reset_kupuhou_all' => 1]);
        $this->assertCount(1, $status);
        $this->assertFalse($DB->record_exists('kupuhou_session', ['kupuhouid' => $kupuhou->id]));
        $this->assertTrue($DB->record_exists('kupuhou_card', ['kupuhouid' => $kupuhou->id]));
    }

    /**
     * Settings are clamped to valid values.
     *
     * @return void
     */
    public function test_clean_settings(): void {
        $data = (object) ['numoptions' => 99, 'fadewidth' => 400, 'completionmode' => 7];
        $clean = kupuhou_clean_settings($data);
        $this->assertSame(6, $clean->numoptions);
        $this->assertSame(50, $clean->fadewidth);
        $this->assertSame(3, $clean->completionmode);
    }
}
