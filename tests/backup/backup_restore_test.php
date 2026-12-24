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

namespace mod_kupuhou\backup;

use mod_kupuhou\local\appearance;
use mod_kupuhou\local\content;
use mod_kupuhou\local\engine;

/**
 * Backup and restore round trip, with and without user data.
 *
 * @package    mod_kupuhou
 * @category   test
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[\PHPUnit\Framework\Attributes\CoversNothing]
final class backup_restore_test extends \advanced_testcase {
    /** @var \stdClass source course */
    private $course;
    /** @var \stdClass source activity record */
    private $kupuhou;
    /** @var \context_module source context */
    private $context;
    /** @var \stdClass student */
    private $student;
    /** @var \stdClass the first published version */
    private $v1;
    /** @var \stdClass the second published version */
    private $v2;

    /**
     * Load the backup and restore libraries.
     *
     * @return void
     */
    public static function setUpBeforeClass(): void {
        global $CFG;
        require_once($CFG->dirroot . '/backup/util/includes/backup_includes.php');
        require_once($CFG->dirroot . '/backup/util/includes/restore_includes.php');
        parent::setUpBeforeClass();
    }

    /**
     * A course with an activity of three manual cards: kurī (options reusing its primary recording, own recordings
     * and another card's recording), ngeru (with an alternative recording, equivalent to kurī) and manu (correct
     * option with its own recording); a mascot; version 1 practised by a student (a finished full session,
     * playback, progress), then version 2 published with a changed word; and a staff preview session.
     *
     * @return void
     */
    private function setup_data(): void {
        global $USER;
        $generator = $this->getDataGenerator();
        /** @var \mod_kupuhou_generator $modgen */
        $modgen = $generator->get_plugin_generator('mod_kupuhou');
        $this->course = $generator->create_course(['summary' => '']);
        $created = $generator->create_module('kupuhou', ['course' => $this->course->id, 'name' => 'Kupu hou',
            'numoptions' => 4, 'fadewidth' => 22]);
        $this->context = \context_module::instance($created->cmid);
        $kupuhou = content::get_instance((int) $created->id);

        $kuri = $modgen->create_card($kupuhou, ['word' => 'kurī', 'transcripts' => ['kurī', 'ngeru', 'manu']]);
        $ngeru = $modgen->create_card($kupuhou, ['word' => 'ngeru', 'altaudio' => true, 'pool' => 'kararehe']);
        $manu = $modgen->create_card($kupuhou, ['word' => 'manu', 'correctsource' => 'own', 'correct' => 1]);
        content::create_option((int) $kuri->id, (object) ['iscorrect' => 0, 'source' => content::SOURCE_CARD,
            'sourcestableid' => (int) $manu->stableid, 'transcript' => 'manu', 'sortorder' => 3]);
        content::update_card((int) $ngeru->id, (object) ['equivalents' => (string) $kuri->stableid]);
        content::save_file_from_string($this->context, content::AREA_MASCOT, 0, $modgen->image_content());

        $this->v1 = $modgen->publish($kupuhou);
        $this->kupuhou = content::get_instance((int) $kupuhou->id);

        $this->student = $generator->create_and_enrol($this->course, 'student');
        // Plays are recorded while the session is open, then it is finished.
        $session = $this->practise((int) $this->student->id, false);
        $presentations = array_values(engine::get_presentations((int) $session->id));
        $first = $presentations[0];
        $choice = $this->get_choices((int) $first->id)[0];
        $userid = (int) $this->student->id;
        $sessionid = (int) $session->id;
        $presid = (int) $first->id;
        $k = $this->kupuhou;
        $ctx = $this->context;
        $this->assertTrue(engine::record_playback($k, $ctx, $userid, engine::PLAY_PRIMARY, $sessionid, $presid, 0, 0, false, 'p1'));
        $this->assertTrue(
            engine::record_playback(
                $k,
                $ctx,
                $userid,
                engine::PLAY_SECONDARY,
                $sessionid,
                $presid,
                (int) $choice->id,
                0,
                false,
                'p2'
            )
        );
        engine::finish(engine::get_session($sessionid), $this->kupuhou, $this->context);
        $this->assertTrue(
            engine::record_playback($k, $ctx, $userid, engine::PLAY_SUMMARY, 0, 0, 0, (int) $first->cardid, false, 'p3')
        );

        // Version 2: the draft is a copy of version 1 (same stable ids) with one word changed.
        $draft = content::get_draft_version($this->context, $this->kupuhou);
        $draftcards = array_values(content::get_cards((int) $draft->id));
        content::update_card((int) $draftcards[1]->id, (object) ['word' => 'ngeru nui']);
        $this->v2 = $modgen->publish($this->kupuhou);
        $this->kupuhou = content::get_instance((int) $kupuhou->id);
        $this->assertSame(content::STATUS_RETIRED, (int) content::get_version((int) $this->v1->id)->status);

        // A staff preview: never backed up.
        engine::start_session($this->kupuhou, $this->context, (int) $USER->id, engine::TYPE_PREVIEW);
    }

    /**
     * A full session of a user, finished unless asked not to: the first card answered wrong then right, the others
     * right.
     *
     * @param int $userid user
     * @param bool $finish finish the session
     * @return \stdClass the session
     */
    private function practise(int $userid, bool $finish = true): \stdClass {
        $session = engine::start_session($this->kupuhou, $this->context, $userid, engine::TYPE_FULL);
        $presentations = array_values(engine::get_presentations((int) $session->id));
        foreach ($presentations as $position => $pres) {
            if ($position > 0) {
                $session = engine::go_to($session, $position);
            }
            $choices = $this->get_choices((int) $pres->id);
            if ($position === 0) {
                $wrong = array_values(array_filter($choices, fn($c) => !$c->iscorrect))[0];
                engine::submit($session, $this->kupuhou, $this->context, (int) $pres->id, (int) $wrong->id, 'wrong' . $pres->id);
            }
            $right = array_values(array_filter($choices, fn($c) => (bool) $c->iscorrect))[0];
            engine::submit($session, $this->kupuhou, $this->context, (int) $pres->id, (int) $right->id, 'right' . $pres->id);
        }
        return $finish ? engine::finish($session, $this->kupuhou, $this->context) : $session;
    }

    /**
     * The choices of a presentation in display order.
     *
     * @param int $presid presentation id
     * @return \stdClass[]
     */
    private function get_choices(int $presid): array {
        global $DB;
        return array_values($DB->get_records('kupuhou_choice', ['presid' => $presid], 'displayorder'));
    }

    /**
     * Back up the course and restore it as a new course.
     *
     * @param bool $users include user data
     * @return \stdClass the restored activity record
     */
    private function backup_and_restore(bool $users): \stdClass {
        global $DB, $USER;
        $bc = new \backup_controller(
            \backup::TYPE_1COURSE,
            $this->course->id,
            \backup::FORMAT_MOODLE,
            \backup::INTERACTIVE_NO,
            \backup::MODE_GENERAL,
            $USER->id
        );
        $bc->get_plan()->get_setting('users')->set_value($users);
        $bc->execute_plan();
        $file = $bc->get_results()['backup_destination'];
        $bc->destroy();

        // A general backup is zipped and its temporary directory removed: extract it before restoring.
        $dirname = 'kupuhou_restore_' . (int) $users;
        $path = make_backup_temp_directory($dirname);
        $file->extract_to_pathname(get_file_packer('application/vnd.moodle.backup'), $path);

        $newcourseid = \restore_dbops::create_new_course('Restored', 'restored' . (int) $users, $this->course->category);
        $rc = new \restore_controller(
            $dirname,
            $newcourseid,
            \backup::INTERACTIVE_NO,
            \backup::MODE_GENERAL,
            $USER->id,
            \backup::TARGET_NEW_COURSE
        );
        $rc->get_plan()->get_setting('users')->set_value($users);
        $this->assertTrue($rc->execute_precheck());
        $rc->execute_plan();
        $rc->destroy();
        return $DB->get_record('kupuhou', ['course' => $newcourseid], '*', MUST_EXIST);
    }

    /**
     * A course with one empty activity, and an appearance of its own: a colour and a play icon.
     *
     * @return string content hash of the icon
     */
    private function setup_appearance(): string {
        $generator = $this->getDataGenerator();
        $this->course = $generator->create_course(['summary' => '']);
        $generator->create_module('kupuhou', ['course' => $this->course->id, 'name' => 'Kupu hou']);
        appearance::save_course_colours((int) $this->course->id, ['primary' => '#224488']);
        return $this->store_icon((int) $this->course->id, 'original')->get_contenthash();
    }

    /**
     * Give a course a play icon.
     *
     * @param int $courseid course
     * @param string $tail text after the image that makes its content unique
     * @return \stored_file
     */
    private function store_icon(int $courseid, string $tail): \stored_file {
        $png = $this->getDataGenerator()->get_plugin_generator('mod_kupuhou')->image_content();
        return get_file_storage()->create_file_from_string([
            'contextid' => \context_course::instance($courseid)->id,
            'component' => 'mod_kupuhou',
            'filearea' => appearance::filearea('iconplay'),
            'itemid' => 0,
            'filepath' => '/',
            'filename' => 'play.png',
        ], $png . $tail);
    }

    /**
     * Back up the course, then add its content to an existing course as a given user.
     *
     * @param int $courseid existing course
     * @param int $userid who restores
     * @return void
     */
    private function restore_into(int $courseid, int $userid): void {
        global $USER;
        $bc = new \backup_controller(
            \backup::TYPE_1COURSE,
            $this->course->id,
            \backup::FORMAT_MOODLE,
            \backup::INTERACTIVE_NO,
            \backup::MODE_GENERAL,
            $USER->id
        );
        $bc->get_plan()->get_setting('users')->set_value(false);
        $bc->execute_plan();
        $file = $bc->get_results()['backup_destination'];
        $bc->destroy();
        $dirname = 'kupuhou_restore_into_' . $courseid;
        $file->extract_to_pathname(
            get_file_packer('application/vnd.moodle.backup'),
            make_backup_temp_directory($dirname)
        );
        $rc = new \restore_controller(
            $dirname,
            $courseid,
            \backup::INTERACTIVE_NO,
            \backup::MODE_GENERAL,
            $userid,
            \backup::TARGET_EXISTING_ADDING
        );
        $this->assertTrue($rc->execute_precheck());
        $rc->execute_plan();
        $rc->destroy();
    }

    /**
     * A course's appearance, colours and images, comes back when the course is restored as a new one.
     *
     * @return void
     */
    public function test_course_appearance_is_restored_into_a_new_course(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        $iconhash = $this->setup_appearance();
        $restored = $this->backup_and_restore(false);
        $this->assertSame(['primary' => '#224488'], appearance::course_colours((int) $restored->course));
        $icon = appearance::find_image(\context_course::instance($restored->course), 'iconplay');
        $this->assertNotNull($icon);
        $this->assertSame($iconhash, $icon->get_contenthash());
    }

    /**
     * Restoring into a course that has its own appearance changes neither its colours nor its images.
     *
     * @return void
     */
    public function test_restore_keeps_the_appearance_a_course_has(): void {
        global $DB, $USER;
        $this->resetAfterTest();
        $this->setAdminUser();
        $this->setup_appearance();
        $target = $this->getDataGenerator()->create_course(['summary' => '']);
        $own = $this->store_icon((int) $target->id, 'own')->get_contenthash();
        $this->restore_into((int) $target->id, (int) $USER->id);
        $this->assertTrue($DB->record_exists('kupuhou', ['course' => $target->id]));
        $this->assertSame([], appearance::course_colours((int) $target->id));
        $icon = appearance::find_image(\context_course::instance($target->id), 'iconplay');
        $this->assertSame($own, $icon->get_contenthash());
    }

    /**
     * A teacher who may not change a course's appearance does not change it by restoring either.
     *
     * @return void
     */
    public function test_restore_needs_the_appearance_capability(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        $this->setup_appearance();
        $target = $this->getDataGenerator()->create_course(['summary' => '']);
        $context = \context_course::instance($target->id);
        $teacher = $this->getDataGenerator()->create_and_enrol($target, 'editingteacher');
        $roleid = $DB->get_field('role', 'id', ['shortname' => 'editingteacher'], MUST_EXIST);
        assign_capability('mod/kupuhou:manageappearance', CAP_PROHIBIT, $roleid, $context->id, true);
        accesslib_clear_all_caches_for_unit_testing();
        $this->assertFalse(has_capability('mod/kupuhou:manageappearance', $context, $teacher));
        $this->restore_into((int) $target->id, (int) $teacher->id);
        $this->assertTrue($DB->record_exists('kupuhou', ['course' => $target->id]));
        $this->assertFalse(appearance::course_has_own((int) $target->id));
    }

    /**
     * Context of a restored activity.
     *
     * @param \stdClass $restored activity record
     * @return \context_module
     */
    private function context_of(\stdClass $restored): \context_module {
        $cm = get_coursemodule_from_instance('kupuhou', $restored->id, $restored->course, false, MUST_EXIST);
        return \context_module::instance($cm->id);
    }

    /**
     * Compare the cards and options of a source version with a restored one, files included.
     *
     * @param int $oldversionid source version
     * @param int $newversionid restored version
     * @param \context_module $newcontext restored context
     * @param int[] $stablemap old stable id => new stable id (cards)
     * @return int[] old card id => new card id
     */
    private function assert_cards_match(
        int $oldversionid,
        int $newversionid,
        \context_module $newcontext,
        array $stablemap
    ): array {
        $oldcards = array_values(content::get_cards($oldversionid));
        $newcards = array_values(content::get_cards($newversionid));
        $this->assertCount(count($oldcards), $newcards);
        $map = [];
        foreach ($oldcards as $i => $old) {
            $new = $newcards[$i];
            $map[(int) $old->id] = (int) $new->id;
            foreach (['word', 'alttext', 'sortorder', 'cardmode', 'pool', 'materialhash', 'decorative'] as $field) {
                $this->assertEquals($old->$field, $new->$field, $field);
            }
            $this->assertSame($stablemap[(int) $old->stableid], (int) $new->stableid);
            $this->assertSame(
                array_map(fn($id) => $stablemap[$id], content::split_ids($old->equivalents)),
                content::split_ids($new->equivalents)
            );
            foreach ([content::AREA_IMAGE, content::AREA_PRIMARY, content::AREA_ALT] as $area) {
                $oldfile = content::get_file($this->context, $area, (int) $old->id);
                $newfile = content::get_file($newcontext, $area, (int) $new->id);
                $this->assertSame(
                    $oldfile ? $oldfile->get_contenthash() : null,
                    $newfile ? $newfile->get_contenthash() : null,
                    $area
                );
            }
            $oldoptions = array_values(content::get_options((int) $old->id));
            $newoptions = array_values(content::get_options((int) $new->id));
            $this->assertCount(count($oldoptions), $newoptions);
            foreach ($oldoptions as $j => $oldoption) {
                $newoption = $newoptions[$j];
                foreach (['iscorrect', 'source', 'transcript', 'sortorder'] as $field) {
                    $this->assertEquals($oldoption->$field, $newoption->$field, $field);
                }
                $this->assertSame((int) $newversionid, (int) $newoption->versionid);
                $this->assertSame(
                    $oldoption->sourcestableid ? $stablemap[(int) $oldoption->sourcestableid] : 0,
                    (int) $newoption->sourcestableid
                );
                $oldfile = content::get_file($this->context, content::AREA_OPTION, (int) $oldoption->id);
                $newfile = content::get_file($newcontext, content::AREA_OPTION, (int) $newoption->id);
                $this->assertSame($oldfile ? $oldfile->get_contenthash() : null, $newfile ? $newfile->get_contenthash() : null);
            }
        }
        return $map;
    }

    public function test_restore_without_user_data(): void {
        global $CFG, $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        $this->setup_data();
        $restored = $this->backup_and_restore(false);
        $newcontext = $this->context_of($restored);

        require_once($CFG->dirroot . '/mod/kupuhou/lib.php');
        foreach (array_merge(kupuhou_setting_fields(), ['name', 'intro']) as $field) {
            $this->assertEquals($this->kupuhou->$field, $restored->$field, $field);
        }

        // Only the published version: the retired one existed only for the history, which is not restored.
        $versions = $DB->get_records('kupuhou_version', ['kupuhouid' => $restored->id]);
        $this->assertCount(1, $versions);
        $version = reset($versions);
        $this->assertSame((int) $version->id, (int) $restored->currentversionid);
        $this->assertSame(content::STATUS_PUBLISHED, (int) $version->status);
        $this->assertSame((int) $this->v2->versionnum, (int) $version->versionnum);

        // Version 1 is not restored, so each card's first restored row (its version 2 row) carries its identity.
        $stablemap = [];
        $newcards = array_values(content::get_cards((int) $version->id));
        foreach (array_values(content::get_cards((int) $this->v2->id)) as $i => $old) {
            $stablemap[(int) $old->stableid] = (int) $newcards[$i]->id;
        }
        $this->assert_cards_match((int) $this->v2->id, (int) $version->id, $newcontext, $stablemap);
        foreach ($newcards as $card) {
            $this->assertSame((int) $card->id, (int) $card->stableid);
            foreach (content::get_options((int) $card->id) as $option) {
                $this->assertSame((int) $option->id, (int) $option->stableid);
            }
        }
        // The option that reuses manu's recording names the restored manu; ngeru is still equivalent to kurī.
        $versionoptions = $DB->get_records('kupuhou_option', ['versionid' => $version->id]);
        $sourcecard = array_values(array_filter($versionoptions, fn($o) => (int) $o->source === content::SOURCE_CARD));
        $this->assertCount(1, $sourcecard);
        $this->assertSame((int) $newcards[2]->id, (int) $sourcecard[0]->sourcestableid);
        $this->assertSame([(int) $newcards[0]->id], content::split_ids($newcards[1]->equivalents));
        $this->assertNotNull(content::get_file($newcontext, content::AREA_MASCOT, 0));

        // A new cohort: no history and no completion state.
        $usertables = ['kupuhou_session', 'kupuhou_response', 'kupuhou_playback', 'kupuhou_progress', 'kupuhou_learner'];
        foreach ($usertables as $table) {
            $this->assertSame(0, $DB->count_records($table, ['kupuhouid' => $restored->id]), $table);
        }

        // The restored content is playable: every choice of a new session has its recording.
        $student = $this->getDataGenerator()->create_user();
        $session = engine::start_session($restored, $newcontext, (int) $student->id, engine::TYPE_FULL);
        foreach ($DB->get_records('kupuhou_choice', ['sessionid' => $session->id]) as $choice) {
            $this->assertNotNull(content::get_file($newcontext, $choice->filearea, (int) $choice->fileitemid), $choice->filearea);
        }
    }

    public function test_restore_with_user_data_remaps_ids(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        $this->setup_data();
        $restored = $this->backup_and_restore(true);
        $newcontext = $this->context_of($restored);

        // Both versions; the activity points at the restored version 2.
        $versions = array_values($DB->get_records('kupuhou_version', ['kupuhouid' => $restored->id], 'versionnum'));
        $this->assertCount(2, $versions);
        [$newv1, $newv2] = $versions;
        $this->assertSame(
            [content::STATUS_RETIRED, content::STATUS_PUBLISHED],
            [(int) $newv1->status, (int) $newv2->status]
        );
        $this->assertSame((int) $newv2->id, (int) $restored->currentversionid);

        // Version 1 rows are the first rows of their cards: their new ids are the new stable ids everywhere.
        $stablemap = [];
        $newv1cards = array_values(content::get_cards((int) $newv1->id));
        foreach (array_values(content::get_cards((int) $this->v1->id)) as $i => $old) {
            $stablemap[(int) $old->stableid] = (int) $newv1cards[$i]->id;
        }
        $cardmap = $this->assert_cards_match((int) $this->v1->id, (int) $newv1->id, $newcontext, $stablemap);
        $cardmap += $this->assert_cards_match((int) $this->v2->id, (int) $newv2->id, $newcontext, $stablemap);
        foreach ($newv1cards as $card) {
            $this->assertSame((int) $card->id, (int) $card->stableid);
        }
        // Option identities follow their options across versions too.
        $newoptions = $DB->get_records('kupuhou_option', ['versionid' => $newv2->id]);
        $v1optionids = array_map('intval', array_keys($DB->get_records('kupuhou_option', ['versionid' => $newv1->id])));
        foreach ($newoptions as $option) {
            $this->assertContains((int) $option->stableid, $v1optionids);
        }

        // One session (the preview is not restored), the student's, on version 1.
        $oldsession = $DB->get_record('kupuhou_session', ['kupuhouid' => $this->kupuhou->id,
            'sessiontype' => engine::TYPE_FULL], '*', MUST_EXIST);
        $sessions = $DB->get_records('kupuhou_session', ['kupuhouid' => $restored->id]);
        $this->assertCount(1, $sessions);
        $session = reset($sessions);
        $this->assertSame((int) $this->student->id, (int) $session->userid);
        $this->assertSame((int) $newv1->id, (int) $session->versionid);
        $this->assertSame(engine::STATUS_FINISHED, (int) $session->status);
        $this->assertSame(0, $DB->count_records('kupuhou_session', ['kupuhouid' => $restored->id,
            'sessiontype' => engine::TYPE_PREVIEW]));

        // Presentations and choices point at the restored cards, options and recordings.
        $oldpres = array_values(engine::get_presentations((int) $oldsession->id));
        $newpres = array_values(engine::get_presentations((int) $session->id));
        $this->assertCount(count($oldpres), $newpres);
        $presmap = [];
        $choicemap = [];
        foreach ($oldpres as $i => $old) {
            $new = $newpres[$i];
            $presmap[(int) $old->id] = (int) $new->id;
            $this->assertSame($cardmap[(int) $old->cardid], (int) $new->cardid);
            $this->assertSame($stablemap[(int) $old->stableid], (int) $new->stableid);
            foreach (['attempts', 'incorrect', 'firstcorrect', 'attemptstomatch', 'skipped', 'position'] as $field) {
                $this->assertEquals($old->$field, $new->$field, $field);
            }
            $oldchoices = $this->get_choices((int) $old->id);
            $newchoices = $this->get_choices((int) $new->id);
            $this->assertCount(count($oldchoices), $newchoices);
            foreach ($oldchoices as $j => $oldchoice) {
                $newchoice = $newchoices[$j];
                $choicemap[(int) $oldchoice->id] = (int) $newchoice->id;
                $this->assertSame($oldchoice->filearea, $newchoice->filearea);
                $this->assertSame((int) $oldchoice->iscorrect, (int) $newchoice->iscorrect);
                $this->assertSame($oldchoice->label, $newchoice->label);
                $this->assertSame(
                    $oldchoice->sourcestableid ? $stablemap[(int) $oldchoice->sourcestableid] : 0,
                    (int) $newchoice->sourcestableid
                );
                $oldfile = content::get_file($this->context, $oldchoice->filearea, (int) $oldchoice->fileitemid);
                $newfile = content::get_file($newcontext, $newchoice->filearea, (int) $newchoice->fileitemid);
                $this->assertNotNull($newfile);
                $this->assertSame($oldfile->get_contenthash(), $newfile->get_contenthash());
                if ((int) $oldchoice->optionid) {
                    $option = $DB->get_record('kupuhou_option', ['id' => $newchoice->optionid], '*', MUST_EXIST);
                    $this->assertSame((int) $new->cardid, (int) $option->cardid);
                    $this->assertSame((int) $option->stableid, (int) $newchoice->optionstableid);
                }
            }
        }

        // Responses: the same answers, on the restored presentations and choices.
        $oldresponses = array_values($DB->get_records('kupuhou_response', ['sessionid' => $oldsession->id], 'id'));
        $newresponses = array_values($DB->get_records('kupuhou_response', ['sessionid' => $session->id], 'id'));
        $this->assertCount(count($oldresponses), $newresponses);
        $this->assertCount(count($oldpres) + 1, $newresponses);
        foreach ($oldresponses as $i => $old) {
            $new = $newresponses[$i];
            $this->assertSame((int) $restored->id, (int) $new->kupuhouid);
            $this->assertSame((int) $this->student->id, (int) $new->userid);
            $this->assertSame($presmap[(int) $old->presid], (int) $new->presid);
            $this->assertSame($choicemap[(int) $old->choiceid], (int) $new->choiceid);
            $this->assertSame($stablemap[(int) $old->stableid], (int) $new->stableid);
            $this->assertSame(
                [(int) $old->iscorrect, (int) $old->attemptno, $old->clientkey],
                [(int) $new->iscorrect, (int) $new->attemptno, $new->clientkey]
            );
        }

        // Playback: session playback and summary playback (session 0).
        $playback = $DB->get_records('kupuhou_playback', ['kupuhouid' => $restored->id], 'id');
        $this->assertCount(3, $playback);
        foreach ($playback as $row) {
            $this->assertContains((int) $row->cardid, $cardmap);
            $this->assertSame((int) $newv1->id, (int) $row->versionid);
            $this->assertSame((int) $DB->get_field('kupuhou_card', 'stableid', ['id' => $row->cardid]), (int) $row->stableid);
            if ((int) $row->playcontext === engine::PLAY_SUMMARY) {
                $this->assertSame(0, (int) $row->sessionid);
            } else {
                $this->assertSame((int) $session->id, (int) $row->sessionid);
                $this->assertContains((int) $row->presid, $presmap);
            }
        }

        // Progress (keyed by stable id and the unchanged material hash) and the learner row.
        $oldprogress = $DB->get_records('kupuhou_progress', ['kupuhouid' => $this->kupuhou->id], 'id');
        $newprogress = array_values($DB->get_records('kupuhou_progress', ['kupuhouid' => $restored->id], 'id'));
        $this->assertCount(count($oldprogress), $newprogress);
        foreach (array_values($oldprogress) as $i => $old) {
            $this->assertSame($stablemap[(int) $old->stableid], (int) $newprogress[$i]->stableid);
            $this->assertSame($old->materialhash, $newprogress[$i]->materialhash);
            $this->assertSame((int) $this->student->id, (int) $newprogress[$i]->userid);
        }
        $learner = $DB->get_record('kupuhou_learner', ['kupuhouid' => $restored->id, 'userid' => $this->student->id]);
        $this->assertNotEmpty($learner);
        $this->assertGreaterThan(0, (int) $learner->summaryunlocked);
    }
}
