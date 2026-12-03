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
#[CoversFunction('kupuhou_reset_course_form_definition')]
#[CoversFunction('kupuhou_reset_course_form_defaults')]
#[CoversFunction('kupuhou_clean_settings')]
#[CoversFunction('kupuhou_pluginfile')]
#[CoversFunction('kupuhou_pluginfile_target')]
#[CoversFunction('kupuhou_is_media')]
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
        global $DB;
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
        $session = engine::start_session($kupuhou, $context, (int) $student->id, engine::TYPE_FULL);
        // One answer and one playback, so the learner has a row in every user table.
        $pres = array_values(engine::get_presentations((int) $session->id))[0];
        $right = $DB->get_record('kupuhou_choice', ['presid' => $pres->id, 'iscorrect' => 1], '*', MUST_EXIST);
        engine::submit($session, $kupuhou, $context, (int) $pres->id, (int) $right->id, 'lib1');
        engine::record_playback(
            $kupuhou,
            $context,
            (int) $student->id,
            engine::PLAY_PRIMARY,
            (int) $session->id,
            (int) $pres->id,
            0,
            0,
            false,
            'libplay1'
        );
        engine::finish(engine::get_session((int) $session->id), $kupuhou, $context);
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
        $tables = ['kupuhou_version', 'kupuhou_card', 'kupuhou_session', 'kupuhou_response', 'kupuhou_playback',
            'kupuhou_progress', 'kupuhou_learner'];
        foreach ($tables as $table) {
            $this->assertFalse($DB->record_exists($table, ['kupuhouid' => $kupuhou->id]), $table);
        }
        $this->assertFalse($DB->record_exists('kupuhou', ['id' => $kupuhou->id]));
        foreach (['kupuhou_option', 'kupuhou_pres', 'kupuhou_choice'] as $table) {
            $this->assertFalse($DB->record_exists($table, []), $table);
        }
        $this->assertEmpty(get_file_storage()->get_area_files($context->id, 'mod_kupuhou', false, false, '', false));
    }

    /**
     * Course reset removes learner data and keeps the cards.
     *
     * @return void
     */
    public function test_reset_userdata(): void {
        global $CFG, $DB;
        $this->resetAfterTest();
        [$course, $kupuhou] = $this->make_with_session();
        foreach (['kupuhou_response', 'kupuhou_playback', 'kupuhou_progress', 'kupuhou_learner'] as $table) {
            $this->assertTrue($DB->record_exists($table, ['kupuhouid' => $kupuhou->id]), $table);
        }

        // The reset form offers the option, ticked by default.
        $this->assertSame(['reset_kupuhou_all' => 1], kupuhou_reset_course_form_defaults($course));
        require_once($CFG->libdir . '/formslib.php');
        $mform = new \MoodleQuickForm('reset', 'post', '');
        kupuhou_reset_course_form_definition($mform);
        $this->assertTrue($mform->elementExists('reset_kupuhou_all'));

        $status = kupuhou_reset_userdata((object) ['courseid' => $course->id, 'reset_kupuhou_all' => 1]);
        $this->assertCount(1, $status);
        $this->assertFalse($status[0]['error']);
        foreach (['kupuhou_session', 'kupuhou_response', 'kupuhou_playback', 'kupuhou_progress', 'kupuhou_learner'] as $table) {
            $this->assertFalse($DB->record_exists($table, ['kupuhouid' => $kupuhou->id]), $table);
        }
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

        // Any listed language is kept, whether or not its language pack is installed; anything else is dropped.
        $this->assertSame('mi', kupuhou_clean_settings((object) ['contentlang' => 'mi'])->contentlang);
        $this->assertNull(kupuhou_clean_settings((object) ['contentlang' => 'xx_bogus'])->contentlang);
        $this->assertNull(kupuhou_clean_settings((object) ['contentlang' => ''])->contentlang);
    }

    /**
     * Whether kupuhou_pluginfile() would serve exactly this file for the request (checked through
     * kupuhou_pluginfile_target(), which decides what kupuhou_pluginfile() sends after the login and view checks).
     *
     * @param \stored_file $expected the file the request should get
     * @param \stdClass $cm course module
     * @param \context $context context
     * @param string $filearea file area
     * @param array $args item id and file name
     * @return bool true when that file would be served
     */
    private function serves(\stored_file $expected, \stdClass $cm, \context $context, string $filearea, array $args): bool {
        $target = kupuhou_pluginfile_target($cm, $context, $filearea, $args);
        if ($target === null) {
            return false;
        }
        $this->assertSame($expected->get_contenthash(), $target[0]->get_contenthash());
        return true;
    }

    /**
     * A session's choice recording (the virtual 'choice' area, item = choice id) is served to the session's owner
     * only: another student of the course gets nothing, and so does the owner through another activity.
     *
     * @return void
     */
    public function test_pluginfile_choice_owner_only(): void {
        global $DB, $USER;
        $this->resetAfterTest();
        [$course, $kupuhou, $context] = $this->make_with_session();
        $ownerid = (int) $USER->id;
        $cm = get_coursemodule_from_instance('kupuhou', $kupuhou->id, 0, false, MUST_EXIST);
        $session = $DB->get_record('kupuhou_session', ['kupuhouid' => $kupuhou->id, 'userid' => $ownerid], '*', MUST_EXIST);
        $choices = $DB->get_records('kupuhou_choice', ['sessionid' => $session->id], 'id ASC');
        $this->assertNotEmpty($choices);
        $choice = reset($choices);
        $file = content::get_file($context, $choice->filearea, (int) $choice->fileitemid);
        $this->assertNotNull($file);
        $args = [(int) $choice->id, 'audio.mp3'];

        // The owner is served the recording.
        $this->assertTrue($this->serves($file, $cm, $context, 'choice', $args));

        // Another student of the same course is refused, though the same file would be sent.
        $other = $this->getDataGenerator()->create_and_enrol($course, 'student');
        $this->setUser($other);
        $this->assertFalse($this->serves($file, $cm, $context, 'choice', $args));

        // The owner asking through another activity of the course is refused too.
        $this->setUser($ownerid);
        $generator = $this->getDataGenerator()->get_plugin_generator('mod_kupuhou');
        $second = $generator->create_instance(['course' => $course->id]);
        $secondcm = get_coursemodule_from_id('kupuhou', $second->cmid, 0, false, MUST_EXIST);
        $secondcontext = \context_module::instance($second->cmid);
        $this->assertFalse($this->serves($file, $secondcm, $secondcontext, 'choice', $args));

        // A choice that does not exist.
        $missing = [(int) $DB->get_field_sql('SELECT MAX(id) FROM {kupuhou_choice}') + 1, 'audio.mp3'];
        $this->assertFalse(kupuhou_pluginfile($course, $cm, $context, 'choice', $missing, false, ['dontdie' => true]));
    }

    /**
     * The other rules for a learner: only module contexts and the activity's own areas, an item id and a file name,
     * no alternative or option recordings outside a session, no media of draft cards, but published card media.
     *
     * @return void
     */
    public function test_pluginfile_learner_rules(): void {
        global $DB;
        $this->resetAfterTest();
        [$course, $kupuhou, $context] = $this->make_with_session();
        $cm = get_coursemodule_from_instance('kupuhou', $kupuhou->id, 0, false, MUST_EXIST);
        $options = ['dontdie' => true];
        $cards = content::get_cards((int) $kupuhou->currentversionid);
        $card = reset($cards);
        $image = content::get_file($context, content::AREA_IMAGE, (int) $card->id);
        $this->assertNotNull($image);

        // Published card media is served to the learner.
        $args = [(int) $card->id, $image->get_filename()];
        $this->assertTrue($this->serves($image, $cm, $context, content::AREA_IMAGE, $args));

        // Wrong context, unknown area, no file name.
        $coursecontext = \context_course::instance($course->id);
        $this->assertFalse(kupuhou_pluginfile($course, $cm, $coursecontext, content::AREA_IMAGE, $args, false, $options));
        $this->assertFalse(kupuhou_pluginfile($course, $cm, $context, 'intro', $args, false, $options));
        $this->assertFalse(kupuhou_pluginfile($course, $cm, $context, content::AREA_IMAGE, [(int) $card->id], false, $options));

        // Option and alternative recordings are reached only through the learner's own session choices.
        $option = $DB->get_record_select('kupuhou_option', 'cardid = ?', [$card->id], '*', IGNORE_MULTIPLE);
        $this->assertNotEmpty($option);
        $optionargs = [(int) $option->id, 'option.mp3'];
        $this->assertFalse(kupuhou_pluginfile($course, $cm, $context, content::AREA_OPTION, $optionargs, false, $options));
        $altargs = [(int) $card->id, 'alt.mp3'];
        $this->assertFalse(kupuhou_pluginfile($course, $cm, $context, content::AREA_ALT, $altargs, false, $options));

        // A card of the draft is not served to the learner.
        $generator = $this->getDataGenerator()->get_plugin_generator('mod_kupuhou');
        $draftcard = $generator->create_card($kupuhou, ['word' => 'hōiho']);
        $status = (int) $DB->get_field('kupuhou_version', 'status', ['id' => $draftcard->versionid]);
        $this->assertSame(content::STATUS_DRAFT, $status);
        $draftimage = content::get_file($context, content::AREA_IMAGE, (int) $draftcard->id);
        $this->assertNotNull($draftimage);
        $draftargs = [(int) $draftcard->id, $draftimage->get_filename()];
        $this->assertFalse($this->serves($draftimage, $cm, $context, content::AREA_IMAGE, $draftargs));
        $draftaudio = content::get_file($context, content::AREA_PRIMARY, (int) $draftcard->id);
        $this->assertNotNull($draftaudio);
        $draftargs = [(int) $draftcard->id, $draftaudio->get_filename()];
        $this->assertFalse($this->serves($draftaudio, $cm, $context, content::AREA_PRIMARY, $draftargs));
    }

    /**
     * Activity files need course access and the view capability: a user who is not enrolled gets an exception.
     *
     * @return void
     */
    public function test_pluginfile_requires_course_access(): void {
        global $DB;
        $this->resetAfterTest();
        [$course, $kupuhou, $context] = $this->make_with_session();
        $cm = get_coursemodule_from_instance('kupuhou', $kupuhou->id, 0, false, MUST_EXIST);
        $choiceid = (int) $DB->get_field_sql('SELECT MIN(id) FROM {kupuhou_choice}');
        $this->setUser($this->getDataGenerator()->create_user());
        $this->expectException(\moodle_exception::class);
        kupuhou_pluginfile($course, $cm, $context, 'choice', [$choiceid, 'audio.mp3'], false, ['dontdie' => true]);
    }

    /**
     * An enrolled student without mod/kupuhou:view gets a capability exception.
     *
     * @return void
     */
    public function test_pluginfile_requires_view_capability(): void {
        global $DB;
        $this->resetAfterTest();
        [$course, $kupuhou, $context] = $this->make_with_session();
        $cm = get_coursemodule_from_instance('kupuhou', $kupuhou->id, 0, false, MUST_EXIST);
        $choiceid = (int) $DB->get_field_sql('SELECT MIN(id) FROM {kupuhou_choice}');
        $studentrole = $DB->get_field('role', 'id', ['shortname' => 'student'], MUST_EXIST);
        assign_capability('mod/kupuhou:view', CAP_PROHIBIT, $studentrole, $context->id, true);
        accesslib_clear_all_caches_for_unit_testing();
        $this->assertFalse(has_capability('mod/kupuhou:view', $context));
        // Refused by the course login (the activity is not available to the user) or the view capability.
        $this->expectException(\moodle_exception::class);
        kupuhou_pluginfile($course, $cm, $context, 'choice', [$choiceid, 'audio.mp3'], false, ['dontdie' => true]);
    }

    /**
     * A file is served inline only when its name and its content are both a media type of its area: a mascot file
     * named .png that holds HTML is sent as a download.
     *
     * @return void
     */
    public function test_pluginfile_inline_only_media(): void {
        $this->resetAfterTest();
        [, $kupuhou, $context] = $this->make_with_session();
        $cm = get_coursemodule_from_instance('kupuhou', $kupuhou->id, 0, false, MUST_EXIST);
        $cards = content::get_cards((int) $kupuhou->currentversionid);
        $card = reset($cards);
        $image = content::get_file($context, content::AREA_IMAGE, (int) $card->id);
        $target = kupuhou_pluginfile_target($cm, $context, content::AREA_IMAGE, [(int) $card->id, $image->get_filename()]);
        $this->assertFalse($target[2], 'A sniffed image is served inline.');

        $fs = get_file_storage();
        $record = ['contextid' => $context->id, 'component' => 'mod_kupuhou', 'filearea' => content::AREA_MASCOT,
            'itemid' => 0, 'filepath' => '/'];
        $fs->create_file_from_string($record + ['filename' => 'kiwi.png'], '<html><script>alert(1)</script></html>');
        $target = kupuhou_pluginfile_target($cm, $context, content::AREA_MASCOT, [0, 'kiwi.png']);
        $this->assertNotNull($target);
        $this->assertTrue($target[2], 'HTML named .png is forced to download.');

        $fs->create_file_from_string($record + ['filename' => 'kiwi.jpeg'], $image->get_content());
        $target = kupuhou_pluginfile_target($cm, $context, content::AREA_MASCOT, [0, 'kiwi.jpeg']);
        $this->assertFalse($target[2], 'An image named .jpeg is served inline.');

        $fs->create_file_from_string($record + ['filename' => 'kiwi.html'], $image->get_content());
        $target = kupuhou_pluginfile_target($cm, $context, content::AREA_MASCOT, [0, 'kiwi.html']);
        $this->assertTrue($target[2], 'An image named .html is forced to download.');
    }
}
