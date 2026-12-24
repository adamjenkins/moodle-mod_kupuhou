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
use mod_kupuhou\output\report_page;
use stdClass;

/**
 * Tests of the staff report metrics, exports and templates.
 *
 * @package    mod_kupuhou
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[\PHPUnit\Framework\Attributes\CoversClass(report_data::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(report_filter::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(report_export::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(csv_writer::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(report_sort::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\mod_kupuhou\output\report_page::class)]
final class report_data_test extends \advanced_testcase {
    /** @var stdClass course */
    protected $course;
    /** @var \cm_info course module */
    protected $cm;
    /** @var context_module module context */
    protected $context;
    /** @var stdClass activity record */
    protected $kupuhou;
    /** @var stdClass[] cards of the published version, in authored order */
    protected $cards = [];
    /** @var int counter for idempotency keys */
    protected $keycounter = 0;

    /**
     * Create a course, an activity with published cards, and log in as an editing teacher.
     *
     * @param array $instance activity settings
     * @param int $cardcount number of cards
     * @param int $groupmode course module group mode (NOGROUPS etc.)
     * @return stdClass the editing teacher
     */
    protected function setup_activity(array $instance = [], int $cardcount = 2, int $groupmode = NOGROUPS): stdClass {
        $this->resetAfterTest();
        $generator = $this->getDataGenerator();
        $this->course = $generator->create_course(['summary' => '']);
        /** @var \mod_kupuhou_generator $kgen */
        $kgen = $generator->get_plugin_generator('mod_kupuhou');
        $record = $kgen->create_instance(['course' => $this->course->id, 'shufflecards' => 0, 'shuffleoptions' => 0,
            'requirecorrect' => 0, 'groupmode' => $groupmode] + $instance);
        $words = ['kāroti', 'karaka', 'āporo', 'panana'];
        for ($i = 0; $i < $cardcount; $i++) {
            $kgen->create_card($record, ['word' => $words[$i] ?? 'kupu ' . $i]);
        }
        $kgen->publish($record);
        $this->kupuhou = content::get_instance((int) $record->id);
        [$this->course, $this->cm] = get_course_and_cm_from_instance($this->kupuhou->id, 'kupuhou');
        $this->context = context_module::instance($this->cm->id);
        $this->cards = array_values(content::get_cards((int) $this->kupuhou->currentversionid));
        $teacher = $generator->create_and_enrol($this->course, 'editingteacher');
        $this->setUser($teacher);
        return $teacher;
    }

    /**
     * Report data as the current user sees it.
     *
     * @param array $filter filter values (group, version, stype, from, to)
     * @return report_data
     */
    protected function report(array $filter = []): report_data {
        $kupuhou = content::get_instance((int) $this->kupuhou->id);
        return new report_data(
            $kupuhou,
            $this->course,
            $this->cm,
            $this->context,
            report_filter::create($kupuhou, $this->cm, $this->context, $filter)
        );
    }

    /**
     * Start a session.
     *
     * @param int $userid learner
     * @param int $type engine::TYPE_*
     * @return stdClass session
     */
    protected function start(int $userid, int $type = engine::TYPE_FULL): stdClass {
        return engine::start_session($this->kupuhou, $this->context, $userid, $type);
    }

    /**
     * Show the card at a position and submit a correct or incorrect choice on it.
     *
     * @param stdClass $session session
     * @param int $position card position
     * @param bool $correct submit the correct choice (else the first incorrect one)
     * @return stdClass the session
     */
    protected function answer(stdClass $session, int $position, bool $correct): stdClass {
        $session = engine::go_to($session, $position);
        $pres = $this->pres($session, $position);
        engine::submit(
            $session,
            $this->kupuhou,
            $this->context,
            (int) $pres->id,
            (int) $this->choice($pres, $correct)->id,
            'k' . (++$this->keycounter)
        );
        return $session;
    }

    /**
     * The presentation at a position.
     *
     * @param stdClass $session session
     * @param int $position position
     * @return stdClass
     */
    protected function pres(stdClass $session, int $position): stdClass {
        return array_values(engine::get_presentations((int) $session->id))[$position];
    }

    /**
     * A correct or incorrect choice of a presentation.
     *
     * @param stdClass $pres presentation
     * @param bool $correct which
     * @return stdClass
     */
    protected function choice(stdClass $pres, bool $correct): stdClass {
        global $DB;
        foreach ($DB->get_records('kupuhou_choice', ['presid' => $pres->id], 'displayorder') as $choice) {
            if ((bool) $choice->iscorrect === $correct) {
                return $choice;
            }
        }
        $this->fail('No such choice');
    }

    /**
     * Go to the last card and finish.
     *
     * @param stdClass $session session
     * @return stdClass
     */
    protected function finish(stdClass $session): stdClass {
        $session = engine::go_to($session, count($this->cards) - 1);
        return engine::finish($session, $this->kupuhou, $this->context);
    }

    /**
     * Record a playback start.
     *
     * @param stdClass $session session
     * @param int $position card position
     * @param int $playcontext engine::PLAY_PRIMARY or PLAY_SECONDARY
     * @return void
     */
    protected function play(stdClass $session, int $position, int $playcontext): void {
        $pres = $this->pres($session, $position);
        $choiceid = $playcontext === engine::PLAY_SECONDARY ? (int) $this->choice($pres, false)->id : 0;
        engine::record_playback(
            $this->kupuhou,
            $this->context,
            (int) $session->userid,
            $playcontext,
            (int) $session->id,
            (int) $pres->id,
            $choiceid,
            0,
            false,
            'p' . (++$this->keycounter)
        );
    }

    /**
     * The card report row of a card.
     *
     * @param report_data $report report
     * @param int $cardid card id
     * @return array
     */
    protected function card_row(report_data $report, int $cardid): array {
        foreach ($report->cards() as $row) {
            if ($row['cardid'] === $cardid) {
                return $row;
            }
        }
        $this->fail('Card not in the report');
    }

    /**
     * First-submission recognition stays the same after later retries and later sessions.
     *
     * @return void
     */
    public function test_initial_recognition_unchanged_by_retries(): void {
        $this->setup_activity();
        $student = $this->getDataGenerator()->create_and_enrol($this->course, 'student');
        $session = $this->start((int) $student->id);
        $session = $this->answer($session, 0, false);
        $session = $this->answer($session, 0, true);
        $session = $this->answer($session, 1, true);

        $before = $this->report()->overview();
        $this->assertSame(1, $before['initial']['right']);
        $this->assertSame(2, $before['initial']['answered']);
        $this->assertEqualsWithDelta(0.5, $before['initial']['rate'], 0.0001);
        $this->assertSame(3, $before['answers']);

        // Retry the matched card again, finish, and practise a second full session with every answer right.
        $session = $this->answer($session, 0, true);
        $this->finish($session);
        $second = $this->start((int) $student->id);
        $second = $this->answer($second, 0, true);
        $second = $this->answer($second, 1, true);

        $report = $this->report();
        $after = $report->overview();
        $this->assertSame(1, $after['initial']['right']);
        $this->assertSame(2, $after['initial']['answered']);
        $this->assertSame(6, $after['answers']);
        $this->assertCount(2, $after['trend']);
        $this->assertSame(1, $after['trend'][0]['right']);
        $this->assertSame(2, $after['trend'][0]['answered']);
        $this->assertSame(2, $after['trend'][1]['right']);
        $row = $this->card_row($report, (int) $this->cards[0]->id);
        $this->assertSame(0, $row['initialright']);
        $this->assertSame(1, $row['initialanswered']);
        $this->assertSame(3, $row['correct']);
        $this->assertSame(1, $row['incorrect']);
    }

    /**
     * Listening without submitting changes the playback counts and nothing about answers or recognition.
     *
     * @return void
     */
    public function test_listening_changes_playback_only(): void {
        $this->setup_activity();
        $student = $this->getDataGenerator()->create_and_enrol($this->course, 'student');
        $session = $this->start((int) $student->id);
        $session = $this->answer($session, 0, true);
        $before = $this->report();
        $overview = $before->overview();
        $card = $this->card_row($before, (int) $this->cards[1]->id);
        $learner = $before->learners()[0];

        $session = engine::go_to($session, 1);
        $this->play($session, 1, engine::PLAY_PRIMARY);
        $this->play($session, 1, engine::PLAY_PRIMARY);
        $this->play($session, 1, engine::PLAY_SECONDARY);

        $after = $this->report();
        $overviewafter = $after->overview();
        $cardafter = $this->card_row($after, (int) $this->cards[1]->id);
        $learnerafter = $after->learners()[0];
        $this->assertSame($overview['answers'], $overviewafter['answers']);
        $this->assertSame($overview['initial'], $overviewafter['initial']);
        $this->assertSame($overview['trend'], $overviewafter['trend']);
        $this->assertSame($overview['playback']['primary'] + 2, $overviewafter['playback']['primary']);
        $this->assertSame($overview['playback']['secondary'] + 1, $overviewafter['playback']['secondary']);
        $this->assertSame(0, $cardafter['answered']);
        $this->assertSame($card['submissions'], $cardafter['submissions']);
        $this->assertNull($cardafter['initialrate']);
        $this->assertSame(2, $cardafter['playprimary']);
        $this->assertSame(1, $cardafter['playsecondary']);
        $this->assertSame($learner['attempted'], $learnerafter['attempted']);
        $this->assertSame($learner['correct'] + $learner['incorrect'], $learnerafter['correct'] + $learnerafter['incorrect']);
        $this->assertSame(2, $learnerafter['playprimary']);
    }

    /**
     * An automatic distractor's selection rate is relative to how often it was actually shown.
     *
     * @return void
     */
    public function test_distractor_rate_uses_exposure(): void {
        $this->setup_activity(['distractormode' => content::DISTRACTORS_AUTO, 'numoptions' => 2]);
        $generator = $this->getDataGenerator();
        $target = (int) $this->cards[0]->id;
        foreach ([false, true, true] as $correct) {
            $student = $generator->create_and_enrol($this->course, 'student');
            $this->answer($this->start((int) $student->id), 0, $correct);
        }
        // A fourth learner's session holds choices for the first card, but the card is never displayed.
        $student = $generator->create_and_enrol($this->course, 'student');
        engine::go_to($this->start((int) $student->id), 1);

        $detail = $this->report()->card_detail($target);
        $options = [];
        foreach ($detail['options'] as $option) {
            $options[$option['key']] = $option;
        }
        $distractor = $options['d' . (int) $this->cards[1]->stableid];
        $this->assertSame(3, $distractor['presented']);
        $this->assertSame(3, $distractor['firstexposures']);
        $this->assertSame(1, $distractor['firstselections']);
        $this->assertSame(1, $distractor['firstlearners']);
        $this->assertEqualsWithDelta(1 / 3, $distractor['firstrate'], 0.0001);
        $correct = $options['c' . engine::KIND_PRIMARY];
        $this->assertSame(2, $correct['firstselections']);
        $this->assertEqualsWithDelta(2 / 3, $correct['firstrate'], 0.0001);
        $this->assertSame(3, $detail['firstresponses']);
        $this->assertCount(1, $detail['ratherthan']);
    }

    /**
     * Targeted revision does not change full-session statistics, and is counted separately.
     *
     * @return void
     */
    public function test_revision_does_not_change_full_statistics(): void {
        $this->setup_activity();
        $student = $this->getDataGenerator()->create_and_enrol($this->course, 'student');
        $session = $this->start((int) $student->id);
        $session = $this->answer($session, 0, false);
        $session = $this->answer($session, 0, true);
        $session = $this->answer($session, 1, true);
        $this->finish($session);
        $before = $this->report();
        $overview = $before->overview();
        $card = $this->card_row($before, (int) $this->cards[0]->id);

        $revision = $this->start((int) $student->id, engine::TYPE_REVISION);
        $revision = $this->answer($revision, 0, true);
        engine::finish(engine::go_to($revision, 0), $this->kupuhou, $this->context);

        $after = $this->report();
        $overviewafter = $after->overview();
        $cardafter = $this->card_row($after, (int) $this->cards[0]->id);
        $this->assertSame($overview['answers'], $overviewafter['answers']);
        $this->assertSame($overview['initial'], $overviewafter['initial']);
        $this->assertSame($overview['trend'], $overviewafter['trend']);
        $this->assertSame(1, $overviewafter['sessions']['fullstarted']);
        $this->assertSame(1, $overviewafter['sessions']['revisionstarted']);
        $this->assertSame(1, $overviewafter['sessions']['revisionfinished']);
        $this->assertSame($card['correct'], $cardafter['correct']);
        $this->assertSame($card['incorrect'], $cardafter['incorrect']);
        $this->assertSame(1, $cardafter['revisionpres']);
        $this->assertSame(1, $cardafter['revisioncleared']);
        $this->assertSame(1, $cardafter['revisionlearners']);

        $revisiononly = $this->report(['stype' => report_filter::SCOPE_REVISION])->overview();
        $this->assertSame(1, $revisiononly['answers']);
        $this->assertSame($overview['initial'], $revisiononly['initial']);
    }

    /**
     * Staff previews never reach the reports, even when run under a learner's account.
     *
     * @return void
     */
    public function test_preview_excluded(): void {
        $this->setup_activity();
        $student = $this->getDataGenerator()->create_and_enrol($this->course, 'student');
        $preview = $this->start((int) $student->id, engine::TYPE_PREVIEW);
        $this->answer($preview, 0, false);
        $this->answer($preview, 0, true);

        $report = $this->report();
        $overview = $report->overview();
        $this->assertSame(0, $overview['answers']);
        $this->assertSame(0, $overview['sessions']['fullstarted']);
        $this->assertSame(0, $overview['initial']['answered']);
        $this->assertSame(0, $overview['participating']);
        $this->assertSame(0, $this->card_row($report, (int) $this->cards[0]->id)['exposed']);
        $this->assertSame([], $report->events());
    }

    /**
     * A learner with no activity is in the roster with no recognition score.
     *
     * @return void
     */
    public function test_learner_without_activity(): void {
        $this->setup_activity();
        $generator = $this->getDataGenerator();
        $active = $generator->create_and_enrol($this->course, 'student', ['firstname' => 'Aroha', 'lastname' => 'Active']);
        $idle = $generator->create_and_enrol($this->course, 'student', ['firstname' => 'Hemi', 'lastname' => 'Idle']);
        $this->answer($this->start((int) $active->id), 0, true);

        $report = $this->report();
        $rows = [];
        foreach ($report->learners() as $row) {
            $rows[$row['userid']] = $row;
        }
        $this->assertCount(2, $rows);
        $this->assertArrayHasKey((int) $idle->id, $rows);
        $this->assertNull($rows[(int) $idle->id]['initialrate']);
        $this->assertSame(0, $rows[(int) $idle->id]['initialanswered']);
        $this->assertNull($rows[(int) $idle->id]['latestrate']);
        $this->assertSame(0, $rows[(int) $idle->id]['first']);
        $this->assertEqualsWithDelta(1.0, $rows[(int) $active->id]['initialrate'], 0.0001);

        $overview = $report->overview();
        $this->assertSame(2, $overview['eligible']);
        $this->assertSame(1, $overview['participating']);
        // Average finished full sessions counts participants with none finished: 0 of 1, not "—".
        $this->assertEqualsWithDelta(0.0, $overview['avgfinished'], 0.0001);

        $csv = (new report_export($this->report(), $this->kupuhou))->learners();
        $idlerow = null;
        foreach ($csv as $line) {
            if (isset($line[0]) && $line[0] === (int) $idle->id) {
                $idlerow = $line;
            }
        }
        $this->assertNotNull($idlerow);
        $keys = (new report_export($this->report(), $this->kupuhou))->learner_keys();
        $this->assertSame('—', $idlerow[array_search('initialrate', $keys, true)]);
    }

    /**
     * In separate groups, a teacher without accessallgroups sees only the learners of their groups.
     *
     * @return void
     */
    public function test_separate_groups(): void {
        $this->setup_activity([], 2, SEPARATEGROUPS);
        $generator = $this->getDataGenerator();
        $group1 = $generator->create_group(['courseid' => $this->course->id]);
        $group2 = $generator->create_group(['courseid' => $this->course->id]);
        $student1 = $generator->create_and_enrol($this->course, 'student');
        $student2 = $generator->create_and_enrol($this->course, 'student');
        $teacher = $generator->create_and_enrol($this->course, 'teacher');
        $generator->create_group_member(['groupid' => $group1->id, 'userid' => $student1->id]);
        $generator->create_group_member(['groupid' => $group2->id, 'userid' => $student2->id]);
        $generator->create_group_member(['groupid' => $group1->id, 'userid' => $teacher->id]);
        $this->answer($this->start((int) $student1->id), 0, true);
        $this->answer($this->start((int) $student2->id), 0, false);

        // The editing teacher (accessallgroups) sees both.
        $this->assertCount(2, $this->report()->get_learners());

        $this->setUser($teacher);
        $this->assertFalse(has_capability('moodle/site:accessallgroups', $this->context));
        $this->assertTrue(has_capability('mod/kupuhou:viewlearnerreports', $this->context));
        $report = $this->report();
        $this->assertSame([(int) $student1->id], array_map('intval', array_keys($report->get_learners())));
        $overview = $report->overview();
        $this->assertSame(1, $overview['eligible']);
        $this->assertSame(1, $overview['answers']);
        $this->assertSame(1, $overview['correct']);
        // Choosing the other group is not possible: the filter falls back to the teacher's own groups.
        $this->assertSame(
            [(int) $student1->id],
            array_map('intval', array_keys($this->report(['group' => $group2->id])->get_learners()))
        );
        $this->expectException(\moodle_exception::class);
        $report->learner_detail((int) $student2->id);
    }

    /**
     * Anonymised exports carry no names, usernames, emails, user or session ids, and only dates.
     *
     * @return void
     */
    public function test_anonymised_export(): void {
        global $DB;
        $this->setup_activity();
        $generator = $this->getDataGenerator();
        $students = [];
        foreach (['Zelda' => 'Quixote', 'Wiremu' => 'Xanthippe'] as $first => $last) {
            $student = $generator->create_and_enrol($this->course, 'student', ['firstname' => $first, 'lastname' => $last,
                'username' => strtolower($first) . 'uname', 'email' => strtolower($first) . '@example.com']);
            $session = $this->answer($this->start((int) $student->id), 0, false);
            $this->answer($session, 0, true);
            $students[] = $student;
        }
        $export = new report_export($this->report(), $this->kupuhou, true);
        $learners = $export->learners();
        $events = (new report_export($this->report(), $this->kupuhou, true))->events();
        $csv = csv_writer::build($learners) . csv_writer::build($events);
        foreach ($students as $student) {
            foreach (['firstname', 'lastname', 'username', 'email'] as $field) {
                $this->assertStringNotContainsString($student->$field, $csv);
            }
        }
        foreach ($DB->get_fieldset_select('kupuhou_session', 'id', 'kupuhouid = ?', [$this->kupuhou->id]) as $sessionid) {
            $this->assertStringNotContainsString(',' . $sessionid . ',', $csv);
        }
        // Identity columns hold only pseudonyms, and times only dates.
        $pseudonyms = [get_string('report_pseudonym', 'mod_kupuhou', 1), get_string('report_pseudonym', 'mod_kupuhou', 2)];
        $header = null;
        foreach ($events as $index => $line) {
            if (($line[0] ?? null) === get_string('report_col_learner', 'mod_kupuhou')) {
                $header = $index;
                break;
            }
        }
        $this->assertNotNull($header);
        $timecol = count($events[$header]) - 1;
        $datarows = 0;
        for ($i = $header + 1; $i < count($events) && !empty($events[$i]); $i++) {
            $this->assertContains($events[$i][0], $pseudonyms);
            $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}$/', $events[$i][$timecol]);
            foreach ($students as $student) {
                $this->assertNotSame((int) $student->id, $events[$i][0]);
            }
            $datarows++;
        }
        $this->assertSame(4, $datarows);
        $this->assertNotContains(get_string('report_col_userid', 'mod_kupuhou'), $events[$header]);
        $this->assertNotContains(get_string('report_col_email', 'mod_kupuhou'), $events[$header]);

        // The identified export does name them.
        $named = csv_writer::build((new report_export($this->report(), $this->kupuhou, false))->learners());
        $this->assertStringContainsString('zeldauname', $named);
    }

    /**
     * The CSV writer: byte order mark, macrons, quoting and the formula guard.
     *
     * @return void
     */
    public function test_csv_writer(): void {
        $this->assertSame("'=SUM(A1:A2)", csv_writer::guard('=SUM(A1:A2)'));
        $this->assertSame("'+64 21 000", csv_writer::guard('+64 21 000'));
        $this->assertSame("'-cmd", csv_writer::guard('-cmd'));
        $this->assertSame("'@SUM(1)", csv_writer::guard('@SUM(1)'));
        $this->assertSame("'\tx", csv_writer::guard("\tx"));
        $this->assertSame('-5', csv_writer::guard(-5));
        $this->assertSame('kāroti', csv_writer::guard('kāroti'));
        $this->assertSame('', csv_writer::guard(null));

        $csv = csv_writer::build([['kāroti', 'a,b', 'say "kia ora"', '=1+1'], [1, 0.5]]);
        $this->assertStringStartsWith(csv_writer::BOM, $csv);
        $this->assertSame(csv_writer::BOM . "kāroti,\"a,b\",\"say \"\"kia ora\"\"\",'=1+1\r\n1,0.5\r\n", $csv);
    }

    /**
     * A teacher-authored word that looks like a formula is neutralised in the card export.
     *
     * @return void
     */
    public function test_card_export_formula_guard(): void {
        global $DB;
        $this->setup_activity();
        $DB->set_field('kupuhou_card', 'word', '=HYPERLINK("https://example.com")', ['id' => $this->cards[0]->id]);
        $csv = csv_writer::build((new report_export($this->report(), $this->kupuhou))->cards());
        $this->assertStringContainsString('"\'=HYPERLINK(""https://example.com"")"', $csv);
        $this->assertStringNotContainsString(',=HYPERLINK', $csv);
    }

    /**
     * Every report template renders with the contexts the page builds, with no missing strings.
     *
     * @return void
     */
    public function test_templates_render(): void {
        global $PAGE;
        $this->setup_activity();
        $student = $this->getDataGenerator()->create_and_enrol($this->course, 'student');
        $session = $this->start((int) $student->id);
        $session = $this->answer($session, 0, false);
        $session = $this->answer($session, 0, true);
        $this->play($session, 0, engine::PLAY_PRIMARY);
        $this->finish($session);

        $PAGE->set_url('/mod/kupuhou/report.php', ['id' => $this->cm->id]);
        $PAGE->set_context($this->context);
        $renderer = $PAGE->get_renderer('core');
        $report = $this->report();
        $url = new \moodle_url('/mod/kupuhou/report.php', ['id' => $this->cm->id]);
        $html = [];
        $html[] = $renderer->render_from_template(
            'mod_kupuhou/report_nav',
            report_page::nav($url, report_page::VIEW_OVERVIEW, $this->context, $report)
        );
        $overview = report_page::overview($report->overview());
        $html[] = $renderer->render_from_template(
            'mod_kupuhou/report_overview',
            $overview['context'] + ['chartshtml' => '']
        );
        $html[] = $renderer->render_from_template('mod_kupuhou/report_table', report_page::cards_table($report->cards(), $url));
        $card = report_page::card($report->card_detail((int) $this->cards[0]->id));
        $html[] = $renderer->render_from_template('mod_kupuhou/report_card', $card['context'] + ['chartshtml' => '']);
        $html[] = $renderer->render_from_template(
            'mod_kupuhou/report_table',
            report_page::learners_table($report->learners(), $url, true, (int) $this->cm->id)
        );
        $html[] = $renderer->render_from_template(
            'mod_kupuhou/report_learner',
            report_page::learner($report->learner_detail((int) $student->id), true, (int) $this->cm->id)
        );
        $all = implode("\n", $html);
        $this->assertStringNotContainsString('[[', $all);
        $this->assertStringContainsString('kāroti', $all);
        $this->assertStringContainsString(fullname($student), $all);
        // Every CSV builds too, with no missing strings.
        $export = new report_export($report, $this->kupuhou);
        $csv = csv_writer::build(array_merge(
            $export->overview(),
            $export->cards(),
            $export->card((int) $this->cards[0]->id),
            $export->learners(),
            $export->learner((int) $student->id),
            $export->events()
        ));
        $this->assertStringNotContainsString('[[', $csv);
    }

    /**
     * The first cell of each row of a report table: the word or the learner.
     *
     * @param array $table report_page::cards_table() or learners_table()
     * @return string[]
     */
    protected function first_cells(array $table): array {
        return array_map(fn($row) => $row['cells'][0]['text'], $table['rows']);
    }

    /**
     * The card table sorts by the rates themselves, not by their text, with unanswered cards last both ways.
     *
     * @return void
     */
    public function test_cards_table_sorts_by_value(): void {
        $this->setup_activity();
        $base = $this->report()->cards()[0];
        $rows = [];
        foreach (['none' => null, 'half' => 50, 'all' => 100, 'few' => 9] as $word => $right) {
            $rows[] = ['word' => $word, 'initialrate' => $right === null ? null : $right / 100,
                'initialright' => (int) $right, 'initialanswered' => $right === null ? 0 : 100] + $base;
        }
        $url = new \moodle_url('/mod/kupuhou/report.php', ['id' => $this->cm->id]);
        $sorted = fn($sort, $desc) => $this->first_cells(report_page::cards_table($rows, $url, $sort, $desc));
        $this->assertSame(['few', 'half', 'all', 'none'], $sorted('initialrate', false));
        $this->assertSame(['all', 'half', 'few', 'none'], $sorted('initialrate', true));
        $this->assertSame(['all', 'few', 'half', 'none'], $sorted('word', false));
        // Without a known column the cards stay in their own order.
        $this->assertSame(['none', 'half', 'all', 'few'], $sorted('', false));
        $this->assertSame(['none', 'half', 'all', 'few'], $sorted('cardid', true));
    }

    /**
     * The learner table sorts by learner and by first interaction; learners who never started come last both ways.
     *
     * @return void
     */
    public function test_learners_table_sorts_by_value(): void {
        $this->setup_activity();
        $generator = $this->getDataGenerator();
        foreach (['Aroha', 'Hemi', 'Moana'] as $name) {
            $generator->create_and_enrol($this->course, 'student', ['firstname' => $name, 'lastname' => 'Learner']);
        }
        $first = ['Aroha Learner' => 2000, 'Hemi Learner' => 0, 'Moana Learner' => 1000];
        $rows = array_map(
            fn($row) => ['first' => $first[fullname($row['user'])]] + $row,
            $this->report()->learners()
        );
        $url = new \moodle_url('/mod/kupuhou/report.php', ['id' => $this->cm->id]);
        $sorted = fn($sort, $desc) => $this->first_cells(
            report_page::learners_table($rows, $url, true, (int) $this->cm->id, $sort, $desc)
        );
        $this->assertSame(['Moana Learner', 'Aroha Learner', 'Hemi Learner'], $sorted('interaction', false));
        $this->assertSame(['Aroha Learner', 'Moana Learner', 'Hemi Learner'], $sorted('interaction', true));
        $this->assertSame(['Moana Learner', 'Hemi Learner', 'Aroha Learner'], $sorted('learner', true));
    }

    /**
     * Long tables are shown 50 rows at a time, sorted before they are cut.
     *
     * @return void
     */
    public function test_report_tables_are_paged(): void {
        $this->setup_activity();
        $base = $this->report()->cards()[0];
        $rows = [];
        for ($i = 1; $i <= 60; $i++) {
            $rows[] = ['word' => 'w' . $i, 'skipped' => $i] + $base;
        }
        $url = new \moodle_url('/mod/kupuhou/report.php', ['id' => $this->cm->id]);
        $page = fn($number) => $this->first_cells(report_page::cards_table($rows, $url, 'skipped', true, $number));
        $this->assertCount(50, $page(0));
        $this->assertSame('w60', $page(0)[0]);
        $this->assertSame(['w10', 'w9', 'w8', 'w7', 'w6', 'w5', 'w4', 'w3', 'w2', 'w1'], $page(1));
        // A page that does not exist shows the first.
        $this->assertSame('w60', $page(7)[0]);
        $this->assertSame('w60', $page(-1)[0]);
    }

    /**
     * The CSV has the rows in the order of the page.
     *
     * @return void
     */
    public function test_csv_follows_the_sort_order(): void {
        $this->setup_activity();
        $student = $this->getDataGenerator()->create_and_enrol($this->course, 'student');
        $session = $this->start((int) $student->id);
        $session = $this->answer($session, 0, true);
        $this->answer($session, 1, false);
        $words = function (bool $desc): array {
            $export = new report_export($this->report(), $this->kupuhou, false, 'correctrate', $desc);
            $column = array_search('word', $export->card_keys(), true);
            return array_values(array_intersect(array_column($export->cards(), $column), ['kāroti', 'karaka']));
        };
        $this->assertSame(['karaka', 'kāroti'], $words(false));
        $this->assertSame(['kāroti', 'karaka'], $words(true));
    }

    /**
     * Headings are links that sort, the sorted one says so, and the Actions heading is plain text.
     *
     * @return void
     */
    public function test_report_table_headings_are_sort_links(): void {
        global $PAGE;
        $this->setup_activity();
        $this->getDataGenerator()->create_and_enrol($this->course, 'student');
        $url = new \moodle_url('/mod/kupuhou/report.php', ['id' => $this->cm->id, 'view' => 'learners']);
        $PAGE->set_url($url);
        $PAGE->set_context($this->context);
        $table = report_page::learners_table($this->report()->learners(), $url, true, (int) $this->cm->id, 'difficult', false);
        $html = $PAGE->get_renderer('core')->render_from_template('mod_kupuhou/report_table', $table);
        $this->assertSame(1, substr_count($html, 'aria-sort="ascending"'));
        $this->assertSame(10, substr_count($html, 'aria-sort="none"'));
        $this->assertStringContainsString('tsort=difficult&amp;tdir=desc', $html);
        $this->assertStringContainsString('tsort=learner&amp;tdir=asc', $html);
        $this->assertStringNotContainsString('tsort=actions', $html);
    }
}
