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

namespace mod_kupuhou\privacy;

use core_privacy\local\metadata\collection;
use core_privacy\local\request\approved_contextlist;
use core_privacy\local\request\approved_userlist;
use core_privacy\local\request\transform;
use core_privacy\local\request\userlist;
use core_privacy\local\request\writer;
use mod_kupuhou\local\content;
use mod_kupuhou\local\engine;
use PHPUnit\Framework\Attributes\CoversClass;

/**
 * Tests of the privacy provider: metadata, contexts, users, export and the three delete paths.
 *
 * @package    mod_kupuhou
 * @category   test
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(provider::class)]
final class provider_test extends \core_privacy\tests\provider_testcase {
    /** @var string[] tables with a userid and kupuhouid column */
    const TABLES = ['kupuhou_session', 'kupuhou_response', 'kupuhou_playback', 'kupuhou_progress', 'kupuhou_learner'];

    /** @var \stdClass course */
    private $course;
    /** @var \stdClass first activity */
    private $one;
    /** @var \stdClass second activity */
    private $two;
    /** @var \stdClass student who practised in both activities */
    private $alice;
    /** @var \stdClass student who practised in the first activity */
    private $bob;
    /** @var \stdClass student with no data */
    private $carol;
    /** @var \stdClass student who only played a recording on the summary of the first activity */
    private $dave;
    /** @var \stdClass teacher who published the first activity's content (the admin published the second's) */
    private $erin;

    /**
     * Two published activities of two cards each. Alice practises both, Bob the first; Dave only plays a recording
     * on the first activity's summary; Carol does nothing. Erin, a teacher, published the first activity's content;
     * the admin published the second's.
     *
     * @return void
     */
    private function setup_data(): void {
        $generator = $this->getDataGenerator();
        /** @var \mod_kupuhou_generator $modgen */
        $modgen = $generator->get_plugin_generator('mod_kupuhou');
        $this->course = $generator->create_course(['summary' => '']);
        $this->erin = $generator->create_and_enrol($this->course, 'editingteacher');
        $this->setAdminUser();
        foreach (['one', 'two'] as $name) {
            $created = $generator->create_module('kupuhou', ['course' => $this->course->id]);
            $kupuhou = content::get_instance((int) $created->id);
            $modgen->create_card($kupuhou, ['word' => 'kurī', 'transcripts' => ['kurī', 'ngeru', 'manu']]);
            $modgen->create_card($kupuhou, ['word' => 'ngeru', 'transcripts' => ['ngeru', 'kurī', 'manu']]);
            if ($name === 'one') {
                $this->setUser($this->erin);
            }
            $modgen->publish($kupuhou);
            $this->setAdminUser();
            $this->$name = content::get_instance((int) $created->id);
            $this->$name->cmid = $created->cmid;
        }
        $this->alice = $generator->create_and_enrol($this->course, 'student');
        $this->bob = $generator->create_and_enrol($this->course, 'student');
        $this->carol = $generator->create_and_enrol($this->course, 'student');
        $this->dave = $generator->create_and_enrol($this->course, 'student');

        $this->practise($this->one, (int) $this->alice->id);
        $this->practise($this->two, (int) $this->alice->id);
        $this->practise($this->one, (int) $this->bob->id);
        $cards = content::get_cards((int) $this->one->currentversionid);
        $card = reset($cards);
        engine::record_playback(
            $this->one,
            $this->context_of($this->one),
            (int) $this->dave->id,
            engine::PLAY_SUMMARY,
            0,
            0,
            0,
            (int) $card->id,
            false,
            'summaryplay'
        );
    }

    /**
     * Context of an activity.
     *
     * @param \stdClass $kupuhou activity (with cmid)
     * @return \context_module
     */
    private function context_of(\stdClass $kupuhou): \context_module {
        return \context_module::instance($kupuhou->cmid);
    }

    /**
     * A finished full session: the first card answered wrong then right, the second right; one primary playback.
     *
     * @param \stdClass $kupuhou activity
     * @param int $userid user
     * @return void
     */
    private function practise(\stdClass $kupuhou, int $userid): void {
        global $DB;
        $context = $this->context_of($kupuhou);
        $session = engine::start_session($kupuhou, $context, $userid, engine::TYPE_FULL);
        foreach (array_values(engine::get_presentations((int) $session->id)) as $position => $pres) {
            if ($position > 0) {
                $session = engine::go_to($session, $position);
            }
            $choices = $DB->get_records('kupuhou_choice', ['presid' => $pres->id], 'displayorder');
            if ($position === 0) {
                engine::record_playback(
                    $kupuhou,
                    $context,
                    $userid,
                    engine::PLAY_PRIMARY,
                    (int) $session->id,
                    (int) $pres->id,
                    0,
                    0,
                    false,
                    'play' . $pres->id
                );
                $wrong = array_values(array_filter($choices, fn($c) => !$c->iscorrect))[0];
                engine::submit($session, $kupuhou, $context, (int) $pres->id, (int) $wrong->id, 'wrong' . $pres->id);
            }
            $right = array_values(array_filter($choices, fn($c) => (bool) $c->iscorrect))[0];
            engine::submit($session, $kupuhou, $context, (int) $pres->id, (int) $right->id, 'right' . $pres->id);
        }
        engine::finish($session, $kupuhou, $context);
    }

    /**
     * Rows a user has in an activity, per table.
     *
     * @param \stdClass $kupuhou activity
     * @param \stdClass $user user
     * @return int[] table => count
     */
    private function count_rows(\stdClass $kupuhou, \stdClass $user): array {
        global $DB;
        $counts = [];
        foreach (self::TABLES as $table) {
            $counts[$table] = $DB->count_records($table, ['kupuhouid' => $kupuhou->id, 'userid' => $user->id]);
        }
        $counts['kupuhou_pres'] = $DB->count_records_sql(
            'SELECT COUNT(p.id) FROM {kupuhou_pres} p
            JOIN {kupuhou_session} s ON s.id = p.sessionid WHERE s.kupuhouid = ? AND s.userid = ?',
            [$kupuhou->id, $user->id]
        );
        $counts['kupuhou_choice'] = $DB->count_records_sql(
            'SELECT COUNT(c.id) FROM {kupuhou_choice} c
            JOIN {kupuhou_session} s ON s.id = c.sessionid WHERE s.kupuhouid = ? AND s.userid = ?',
            [$kupuhou->id, $user->id]
        );
        return $counts;
    }

    /**
     * Assert that a user has no rows left in an activity.
     *
     * @param \stdClass $kupuhou activity
     * @param \stdClass $user user
     * @return void
     */
    private function assert_no_rows(\stdClass $kupuhou, \stdClass $user): void {
        foreach ($this->count_rows($kupuhou, $user) as $table => $count) {
            $this->assertSame(0, $count, $table);
        }
    }

    /**
     * Assert that a user still has sessions, answers, presentations, choices, progress and a learner row.
     *
     * @param \stdClass $kupuhou activity
     * @param \stdClass $user user
     * @return void
     */
    private function assert_has_rows(\stdClass $kupuhou, \stdClass $user): void {
        foreach ($this->count_rows($kupuhou, $user) as $table => $count) {
            $this->assertGreaterThan(0, $count, $table);
        }
    }

    public function test_get_metadata(): void {
        $collection = provider::get_metadata(new collection('mod_kupuhou'));
        $names = array_map(fn($item) => $item->get_name(), $collection->get_collection());
        foreach (array_merge(self::TABLES, ['kupuhou_pres', 'kupuhou_choice']) as $table) {
            $this->assertContains($table, $names);
        }
        foreach ($collection->get_collection() as $item) {
            $this->assertTrue(
                get_string_manager()->string_exists($item->get_summary(), 'mod_kupuhou'),
                $item->get_summary()
            );
            foreach ($item->get_privacy_fields() as $field) {
                $this->assertTrue(get_string_manager()->string_exists($field, 'mod_kupuhou'), $field);
            }
        }
    }

    public function test_get_contexts_and_users(): void {
        $this->resetAfterTest();
        $this->setup_data();
        $contextone = $this->context_of($this->one);
        $contexttwo = $this->context_of($this->two);

        $ids = array_map('intval', array_values(provider::get_contexts_for_userid((int) $this->alice->id)->get_contextids()));
        sort($ids);
        $expected = [(int) $contextone->id, (int) $contexttwo->id];
        sort($expected);
        $this->assertSame($expected, $ids);
        $this->assertSame(
            [(int) $contextone->id],
            array_map('intval', array_values(provider::get_contexts_for_userid((int) $this->bob->id)->get_contextids()))
        );
        $this->assertSame(
            [(int) $contextone->id],
            array_map('intval', array_values(provider::get_contexts_for_userid((int) $this->dave->id)->get_contextids()))
        );
        $this->assertSame([], array_values(provider::get_contexts_for_userid((int) $this->carol->id)->get_contextids()));
        $this->assertSame(
            [(int) $contextone->id],
            array_map('intval', array_values(provider::get_contexts_for_userid((int) $this->erin->id)->get_contextids()))
        );

        $userlist = new userlist($contextone, 'mod_kupuhou');
        provider::get_users_in_context($userlist);
        $users = array_map('intval', $userlist->get_userids());
        sort($users);
        $expected = [(int) $this->alice->id, (int) $this->bob->id, (int) $this->dave->id, (int) $this->erin->id];
        sort($expected);
        $this->assertSame($expected, $users);

        // Other context levels give nobody.
        $userlist = new userlist(\context_course::instance($this->course->id), 'mod_kupuhou');
        provider::get_users_in_context($userlist);
        $this->assertSame([], $userlist->get_userids());
    }

    public function test_export_user_data(): void {
        $this->resetAfterTest();
        $this->setup_data();
        $contextone = $this->context_of($this->one);
        $contexttwo = $this->context_of($this->two);
        $this->export_context_data_for_user((int) $this->alice->id, $contextone, 'mod_kupuhou');

        $writer = writer::with_context($contextone);
        $this->assertTrue($writer->has_any_data());
        $data = $writer->get_data([get_string('privacy:path:sessions', 'mod_kupuhou')]);
        $this->assertCount(1, $data->sessions);
        $session = $data->sessions[0];
        $this->assertSame(get_string('privacy:sessiontype:full', 'mod_kupuhou'), $session->type);
        $this->assertSame(get_string('privacy:sessionstatus:finished', 'mod_kupuhou'), $session->status);
        $this->assertSame(1, $session->contentversion);
        $this->assertNotNull($session->finished);
        $this->assertCount(2, $session->cards);
        $this->assertSame(['kurī', 'ngeru'], array_column($session->cards, 'word'));
        $first = $session->cards[0];
        $this->assertSame(1, $first->position);
        $this->assertSame(2, $first->attempts);
        $this->assertSame(1, $first->incorrect);
        $this->assertSame(transform::yesno(0), $first->firstanswercorrect);
        $this->assertNotNull($first->matched);
        $this->assertCount(2, $first->answers);
        $this->assertSame(transform::yesno(0), $first->answers[0]->correct);
        $this->assertSame(transform::yesno(1), $first->answers[1]->correct);
        // The correct option of kurī reuses kurī's recording; its written word is the answer the learner chose.
        $this->assertSame('kurī', $first->answers[1]->chosen);
        $this->assertCount(1, $session->cards[1]->answers);

        $playback = $writer->get_data([get_string('privacy:path:playback', 'mod_kupuhou')]);
        $this->assertSame(1, $playback->count);
        $this->assertSame('kurī', $playback->playback[0]->word);
        $this->assertSame(get_string('privacy:playcontext:primary', 'mod_kupuhou'), $playback->playback[0]->where);

        $progress = $writer->get_data([get_string('privacy:path:progress', 'mod_kupuhou')]);
        $this->assertNotNull($progress->summaryunlocked);
        $this->assertCount(2, $progress->cards);
        foreach ($progress->cards as $card) {
            $this->assertNotNull($card->firstmatched);
            $this->assertNotNull($card->firstinteracted);
        }

        // Nothing was exported for the other activity.
        $this->assertFalse(writer::with_context($contexttwo)->has_any_data());
    }

    public function test_export_nothing_for_user_without_data(): void {
        $this->resetAfterTest();
        $this->setup_data();
        $contextone = $this->context_of($this->one);
        $this->export_context_data_for_user((int) $this->carol->id, $contextone, 'mod_kupuhou');
        $this->assertFalse(writer::with_context($contextone)->has_any_data());
    }

    public function test_delete_data_for_all_users_in_context(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setup_data();
        provider::delete_data_for_all_users_in_context($this->context_of($this->one));
        $this->assert_no_rows($this->one, $this->alice);
        $this->assert_no_rows($this->one, $this->bob);
        $this->assertSame(0, $DB->count_records('kupuhou_playback', ['kupuhouid' => $this->one->id]));
        $this->assert_has_rows($this->two, $this->alice);
        // The content stays.
        $this->assertCount(2, content::get_cards((int) $this->one->currentversionid));

        // A course context is ignored.
        provider::delete_data_for_all_users_in_context(\context_course::instance($this->course->id));
        $this->assert_has_rows($this->two, $this->alice);
    }

    public function test_delete_data_for_user(): void {
        $this->resetAfterTest();
        $this->setup_data();
        $contextone = $this->context_of($this->one);
        $contextlist = new approved_contextlist($this->alice, 'mod_kupuhou', [$contextone->id]);
        provider::delete_data_for_user($contextlist);
        $this->assert_no_rows($this->one, $this->alice);
        $this->assert_has_rows($this->two, $this->alice);
        $this->assert_has_rows($this->one, $this->bob);
    }

    public function test_delete_data_for_users(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setup_data();
        $contextone = $this->context_of($this->one);
        $userlist = new approved_userlist($contextone, 'mod_kupuhou', [(int) $this->bob->id, (int) $this->dave->id]);
        provider::delete_data_for_users($userlist);
        $this->assert_no_rows($this->one, $this->bob);
        $this->assertSame(0, $DB->count_records('kupuhou_playback', ['kupuhouid' => $this->one->id,
            'userid' => $this->dave->id]));
        $this->assert_has_rows($this->one, $this->alice);
        $this->assert_has_rows($this->two, $this->alice);
    }

    /**
     * The publisher of a content version: found in the context, exported with the versions they published, and on
     * deletion unlinked from the version (publishedby set to 0) while the content version itself stays.
     *
     * @return void
     */
    public function test_publisher_of_content_versions(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setup_data();
        $contextone = $this->context_of($this->one);
        $contexttwo = $this->context_of($this->two);
        $versionone = (int) $this->one->currentversionid;
        $this->assertSame((int) $this->erin->id, (int) $DB->get_field('kupuhou_version', 'publishedby', ['id' => $versionone]));

        // Export: Erin's versions, under their own path, and nothing else of hers.
        $this->export_context_data_for_user((int) $this->erin->id, $contextone, 'mod_kupuhou');
        $writer = writer::with_context($contextone);
        $this->assertTrue($writer->has_any_data());
        $data = $writer->get_data([get_string('privacy:path:versions', 'mod_kupuhou')]);
        $this->assertCount(1, $data->versions);
        $this->assertSame(1, $data->versions[0]->contentversion);
        $this->assertSame(2, $data->versions[0]->cardcount);
        $this->assertNotNull($data->versions[0]->published);
        $this->assertEmpty($writer->get_data([get_string('privacy:path:sessions', 'mod_kupuhou')]));

        // Delete for one user: the version stays, with no publisher; the admin's version of the other activity keeps its.
        $contextlist = new approved_contextlist($this->erin, 'mod_kupuhou', [$contextone->id]);
        provider::delete_data_for_user($contextlist);
        $this->assertSame(0, (int) $DB->get_field('kupuhou_version', 'publishedby', ['id' => $versionone]));
        $this->assertSame(1, (int) $DB->get_field('kupuhou_version', 'versionnum', ['id' => $versionone]));
        $this->assertCount(2, content::get_cards($versionone));
        $this->assertSame([], array_values(provider::get_contexts_for_userid((int) $this->erin->id)->get_contextids()));
        $versiontwo = (int) $this->two->currentversionid;
        $adminid = (int) get_admin()->id;
        $this->assertSame($adminid, (int) $DB->get_field('kupuhou_version', 'publishedby', ['id' => $versiontwo]));
        $this->assert_has_rows($this->one, $this->alice);

        // Delete for a list of users in the second activity: the admin is unlinked too.
        $userlist = new userlist($contexttwo, 'mod_kupuhou');
        provider::get_users_in_context($userlist);
        $this->assertContains($adminid, array_map('intval', $userlist->get_userids()));
        provider::delete_data_for_users(new approved_userlist($contexttwo, 'mod_kupuhou', [$adminid]));
        $this->assertSame(0, (int) $DB->get_field('kupuhou_version', 'publishedby', ['id' => $versiontwo]));
        $this->assert_has_rows($this->two, $this->alice);

        // Delete for everyone in a context also unlinks the publisher.
        $DB->set_field('kupuhou_version', 'publishedby', $this->erin->id, ['id' => $versionone]);
        provider::delete_data_for_all_users_in_context($contextone);
        $this->assertSame(0, (int) $DB->get_field('kupuhou_version', 'publishedby', ['id' => $versionone]));
        $this->assertCount(2, content::get_cards($versionone));
    }
}
