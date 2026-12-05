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

use PHPUnit\Framework\Attributes\CoversFunction;

/**
 * Tests that students are refused the reports and the exports.
 *
 * The pages gate themselves: report.php requires mod/kupuhou:viewreports (report.php:47), then
 * mod/kupuhou:viewlearnerreports for the learner views (:62) and mod/kupuhou:exportreports for a download (:69);
 * export.php requires mod/kupuhou:exportcards (export.php:42-50). These tests check the same calls for each role,
 * and that the activity's navigation offers the pages only to those who hold them.
 *
 * @package    mod_kupuhou
 * @category   test
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversFunction('kupuhou_extend_settings_navigation')]
final class capability_test extends \advanced_testcase {
    /** @var string[] every capability that report.php and export.php require */
    const GATES = [
        'mod/kupuhou:viewreports',
        'mod/kupuhou:viewlearnerreports',
        'mod/kupuhou:exportreports',
        'mod/kupuhou:exportcards',
    ];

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
     * A course with a published activity and a student, a non-editing teacher and a teacher.
     *
     * @return array [cm, context, student, non-editing teacher, teacher]
     */
    private function setup_course(): array {
        $generator = $this->getDataGenerator();
        /** @var \mod_kupuhou_generator $modgen */
        $modgen = $generator->get_plugin_generator('mod_kupuhou');
        $course = $generator->create_course(['summary' => '']);
        $created = $modgen->create_instance(['course' => $course->id]);
        $kupuhou = content::get_instance((int) $created->id);
        $this->setAdminUser();
        $modgen->create_card($kupuhou, ['word' => 'kurī']);
        $modgen->publish($kupuhou);
        $cm = get_coursemodule_from_id('kupuhou', $created->cmid, 0, false, MUST_EXIST);
        $context = \context_module::instance($cm->id);
        $student = $generator->create_and_enrol($course, 'student');
        $marker = $generator->create_and_enrol($course, 'teacher');
        $teacher = $generator->create_and_enrol($course, 'editingteacher');
        return [$cm, $context, $student, $marker, $teacher];
    }

    /**
     * Whether require_capability() refuses the current user.
     *
     * @param string $capability capability
     * @param \context $context context
     * @return bool
     */
    private function refused(string $capability, \context $context): bool {
        try {
            require_capability($capability, $context);
        } catch (\required_capability_exception $e) {
            return true;
        }
        return false;
    }

    /**
     * A student is refused every report and export gate, and the example manifest gate of export.php; a non-editing
     * teacher sees reports but cannot download them or export cards; a teacher passes every gate.
     *
     * @return void
     */
    public function test_report_and_export_gates(): void {
        $this->resetAfterTest();
        [, $context, $student, $marker, $teacher] = $this->setup_course();

        $this->setUser($student);
        foreach (self::GATES as $capability) {
            $this->assertTrue($this->refused($capability, $context), $capability);
        }
        // The example manifest of export.php is open to exportcards or importcards (export.php:45).
        $this->assertFalse(has_any_capability(['mod/kupuhou:exportcards', 'mod/kupuhou:importcards'], $context));

        $this->setUser($marker);
        $this->assertFalse($this->refused('mod/kupuhou:viewreports', $context));
        $this->assertFalse($this->refused('mod/kupuhou:viewlearnerreports', $context));
        $this->assertTrue($this->refused('mod/kupuhou:exportreports', $context));
        $this->assertTrue($this->refused('mod/kupuhou:exportcards', $context));

        $this->setUser($teacher);
        foreach (self::GATES as $capability) {
            $this->assertFalse($this->refused($capability, $context), $capability);
        }
    }

    /**
     * The activity's settings navigation lists the reports, export, import, card and course appearance pages for a
     * teacher and none of them for a student.
     *
     * @return void
     */
    public function test_navigation_hides_reports_and_export_from_students(): void {
        $this->resetAfterTest();
        [$cm, $context, $student, , $teacher] = $this->setup_course();
        $keys = ['kupuhoumanage', 'kupuhouimport', 'kupuhouexport', 'kupuhoureports', 'kupuhouappearance'];

        $this->setUser($teacher);
        $this->assertSame($keys, $this->navigation_keys($cm, $context));

        $this->setUser($student);
        $this->assertSame([], $this->navigation_keys($cm, $context));
    }

    /**
     * The keys of the nodes kupuhou_extend_settings_navigation() adds for the current user.
     *
     * @param \stdClass $cm course module
     * @param \context_module $context module context
     * @return string[]
     */
    private function navigation_keys(\stdClass $cm, \context_module $context): array {
        $page = new \moodle_page();
        $page->set_cm($cm);
        $page->set_context($context);
        $page->set_url('/mod/kupuhou/view.php', ['id' => $cm->id]);
        $node = \navigation_node::create('kupuhoutest');
        // Not initialised: only the nodes this plugin adds are wanted.
        kupuhou_extend_settings_navigation(new \settings_navigation($page), $node);
        return array_values(array_map('strval', $node->get_children_key_list()));
    }
}
