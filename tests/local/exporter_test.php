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
use context_user;

/**
 * Tests for the card exporter and the export → import round trip.
 *
 * @package    mod_kupuhou
 * @category   test
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[\PHPUnit\Framework\Attributes\CoversClass(\mod_kupuhou\local\exporter::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\mod_kupuhou\local\importer::class)]
final class exporter_test extends \advanced_testcase {
    /**
     * Export the published cards, import the ZIP into another activity: same cards, same correct options.
     *
     * @return void
     */
    public function test_round_trip(): void {
        $this->resetAfterTest();
        [$source, $sourcecontext, $generator] = $this->setup_activity();
        $generator->create_card($source, ['cardkey' => '001', 'word' => 'Kāroti', 'alttext' => 'Carrot', 'pool' => 'kai',
            'options' => 2, 'correct' => 0, 'transcripts' => ['kāroti', 'karaka']]);
        $generator->create_card($source, ['word' => 'Kōwhai', 'alttext' => 'Kōwhai tree', 'options' => 6, 'correct' => 5,
            'correctsource' => 'own', 'translation' => 'Yellow', 'fade' => 1, 'fadewidth' => 30]);
        $kuri = $generator->create_card($source, ['cardkey' => 'k3', 'word' => 'Kurī', 'decorative' => 1, 'alttext' => '',
            'cardmode' => content::MODE_AUTO, 'altaudio' => true, 'autocorrectsource' => content::CORRECT_ALT,
            'excludedistractor' => 1]);
        // "Same meaning as": the first card names the second (which has no key) and the third.
        $draftcards = array_values(content::get_cards((int) $kuri->versionid));
        content::update_card((int) $draftcards[0]->id, (object) ['equivalents' => [(int) $draftcards[1]->stableid,
            (int) $kuri->stableid]]);
        $version = $generator->publish($source);
        $source = content::get_instance((int) $source->id);

        $files = exporter::get_archive_files($sourcecontext, $source, (int) $version->id);
        $this->assertArrayHasKey(importer::MANIFEST, $files);
        foreach (array_keys($files) as $path) {
            $this->assertStringNotContainsString('correct', $path);
            $this->assertMatchesRegularExpression('~^(images/|audio/|slides\.csv$)~', $path);
        }
        // The shared image is written once.
        $this->assertCount(1, array_filter(array_keys($files), fn($p) => str_starts_with($p, 'images/')));
        $csv = $files[importer::MANIFEST][0];
        $this->assertStringStartsWith("\xEF\xBB\xBF", $csv);
        $this->assertStringContainsString('Kāroti', $csv);

        // Import into a new activity (replace mode, which has nothing to replace).
        [$target, $targetcontext] = $this->setup_activity();
        $zippath = exporter::export_to_file($sourcecontext, $source, (int) $version->id);
        $staged = importer::stage($this->upload('cards.zip', file_get_contents($zippath)));
        $this->assertSame([], $staged['errors']);
        $this->assertSame([], $staged['rejected']);
        $plan = importer::build_plan($staged['draftitemid']);
        $this->assertSame(importer::SOURCE_MANIFEST, $plan['source']);
        $this->assertSame([], $plan['errors']);
        $this->assertSame([], $plan['warnings']);
        $this->assertSame([], $plan['unmatched']);
        $plan = importer::check($plan, $targetcontext, $target, true, importer::get_staged_files($staged['draftitemid']));
        $this->assertFalse(importer::has_blocking($plan));
        importer::apply($targetcontext, $target, $staged['draftitemid'], $plan, true);

        $draft = content::get_draft_version($targetcontext, $target, false);
        $sourcecards = array_values(content::get_cards((int) $version->id));
        $targetcards = array_values(content::get_cards((int) $draft->id));
        $this->assertCount(3, $targetcards);
        $this->assertSame(['001', 'card' . $sourcecards[1]->stableid, 'k3'], array_column($targetcards, 'cardkey'));
        $this->assertStringContainsString('card' . $sourcecards[1]->stableid . '; k3', $csv);
        $expected = [(int) $targetcards[1]->stableid, (int) $targetcards[2]->stableid];
        sort($expected);
        $this->assertSame($expected, content::split_ids($targetcards[0]->equivalents));
        $this->assertSame([], content::split_ids($targetcards[1]->equivalents));
        foreach ($sourcecards as $i => $card) {
            $copy = $targetcards[$i];
            foreach (
                ['word', 'alttext', 'pool', 'translation', 'decorative', 'fade', 'fadewidth', 'cardmode',
                    'excludedistractor', 'correctsource'] as $field
            ) {
                // Empty text and null are the same for an author.
                $this->assertSame((string) $card->$field, (string) $copy->$field, "Card $i: $field");
            }
            foreach ([content::AREA_IMAGE, content::AREA_PRIMARY, content::AREA_ALT] as $area) {
                $a = content::get_file($sourcecontext, $area, (int) $card->id);
                $b = content::get_file($targetcontext, $area, (int) $copy->id);
                $this->assertSame($a ? $a->get_contenthash() : null, $b ? $b->get_contenthash() : null, "Card $i: $area");
            }
            $this->assertSame(
                $this->option_summary($sourcecontext, $card, $sourcecards),
                $this->option_summary($targetcontext, $copy, $targetcards),
                "Card $i: options"
            );
        }
        // The correct option that reused the primary recording still does.
        $first = array_values(content::get_options((int) $targetcards[0]->id));
        $this->assertSame(content::SOURCE_PRIMARY, (int) $first[0]->source);
        $this->assertSame(1, (int) $first[0]->iscorrect);

        $problems = content::version_problems($targetcontext, content::get_instance((int) $target->id), (int) $draft->id);
        $this->assertArrayNotHasKey((int) $targetcards[0]->id, $problems['cards']);
        $this->assertArrayNotHasKey((int) $targetcards[1]->id, $problems['cards']);
    }

    /**
     * Re-importing an activity's own export in replace mode keeps every card's stable id.
     *
     * @return void
     */
    public function test_round_trip_same_activity_keeps_stable_ids(): void {
        $this->resetAfterTest();
        [$kupuhou, $context, $generator] = $this->setup_activity();
        $generator->create_card($kupuhou, ['cardkey' => 'a', 'word' => 'Tahi']);
        $generator->create_card($kupuhou, ['word' => 'Rua']);
        $draft = content::get_draft_version($context, $kupuhou);
        $before = array_values(content::get_cards((int) $draft->id));

        $zippath = exporter::export_to_file($context, $kupuhou, (int) $draft->id);
        $staged = importer::stage($this->upload('cards.zip', file_get_contents($zippath)));
        $plan = importer::check(importer::build_plan($staged['draftitemid']), $context, $kupuhou, true, []);
        // The card without a key was exported as "card<stableid>", which no existing card has: it is added, and the
        // old row of that card is deleted.
        $this->assertSame(1, $plan['impact']['add']);
        $this->assertSame(1, $plan['impact']['update']);
        $this->assertSame(1, $plan['impact']['delete']);
        importer::apply($context, $kupuhou, $staged['draftitemid'], $plan, true);

        $after = array_values(content::get_cards((int) $draft->id));
        $this->assertSame(['Tahi', 'Rua'], array_column($after, 'word'));
        $this->assertSame((int) $before[0]->stableid, (int) $after[0]->stableid);
    }

    /**
     * Cells that a spreadsheet would run as a formula are guarded, and the importer removes the guard.
     *
     * @return void
     */
    public function test_formula_guard(): void {
        $this->resetAfterTest();
        $this->assertSame("'=SUM(A1)", exporter::guard_cell('=SUM(A1)'));
        $this->assertSame("' -1", exporter::guard_cell(' -1'));
        $this->assertSame('Kāroti', exporter::guard_cell('Kāroti'));
        $this->assertSame('=SUM(A1)', importer::unguard_cell("'=SUM(A1)"));
        $this->assertSame("'quoted'", importer::unguard_cell("'quoted'"));

        [$kupuhou, $context, $generator] = $this->setup_activity();
        $generator->create_card($kupuhou, ['cardkey' => 'f', 'word' => '=HYPERLINK("x")', 'alttext' => '@risk']);
        $draft = content::get_draft_version($context, $kupuhou);
        $files = exporter::get_archive_files($context, $kupuhou, (int) $draft->id);
        $csv = $files[importer::MANIFEST][0];
        $this->assertStringContainsString("\"'=HYPERLINK(\"\"x\"\")\"", $csv);
        $paths = [];
        foreach ($files as $path => $file) {
            if ($path !== importer::MANIFEST) {
                $paths[$path] = str_starts_with($path, 'images/') ? importer::KIND_IMAGE : importer::KIND_AUDIO;
            }
        }
        $plan = importer::parse_manifest($csv, $paths);
        $this->assertSame('=HYPERLINK("x")', $plan['cards'][0]['word']);
        $this->assertSame('@risk', $plan['cards'][0]['alttext']);
    }

    /**
     * The example manifest reads as the brief's three cards with reused recordings.
     *
     * @return void
     */
    public function test_example_manifest(): void {
        $this->resetAfterTest();
        $paths = [];
        foreach (['karoti', 'karaka', 'kowhai', 'arani'] as $name) {
            $paths['images/' . $name . '.png'] = importer::KIND_IMAGE;
        }
        foreach (['karoti', 'karoti-alt', 'karaka', 'kowhai', 'arani'] as $name) {
            $paths['audio/' . $name . '.mp3'] = importer::KIND_AUDIO;
        }
        $plan = importer::parse_manifest(exporter::example_manifest(), $paths);
        $this->assertSame([], $plan['errors']);
        $this->assertSame(['Kāroti', 'Karaka', 'Kōwhai', 'Ārani'], array_column($plan['cards'], 'word'));
        $this->assertSame([1, 0, 2, 1], array_column($plan['cards'], 'correct'));
        $this->assertSame(['Carrot', 'Orange', 'Kōwhai tree', 'Orange'], array_column($plan['cards'], 'alttext'));
        $this->assertSame(
            [importer::MODE_MANUAL, importer::MODE_MANUAL, importer::MODE_MANUAL, importer::MODE_MANUAL],
            array_column($plan['cards'], 'mode')
        );
        $this->assertSame([[], ['004'], [], ['002']], array_column($plan['cards'], 'sameas'));
        $this->assertSame([], $plan['unmatched']);
    }

    /**
     * The options of a card as comparable data: content hash of the recording, correct flag, transcript.
     *
     * @param context_module $context module context
     * @param \stdClass $card card
     * @param \stdClass[] $cards cards of the same version
     * @return array
     */
    private function option_summary(context_module $context, \stdClass $card, array $cards): array {
        $bystable = [];
        foreach ($cards as $other) {
            $bystable[(int) $other->stableid] = $other;
        }
        $summary = [];
        foreach (content::get_options((int) $card->id) as $option) {
            $ref = content::option_file_ref($option, $card, $bystable);
            $file = $ref ? content::get_file($context, $ref[0], $ref[1]) : null;
            $summary[] = [$file ? $file->get_contenthash() : null, (int) $option->iscorrect, (string) $option->transcript];
        }
        return $summary;
    }

    /**
     * A course, an editing teacher (the current user) and an activity.
     *
     * @return array [activity record, module context, generator]
     */
    private function setup_activity(): array {
        global $USER;
        $course = $this->getDataGenerator()->create_course(['summary' => '']);
        if (empty($USER->id) || isguestuser()) {
            $teacher = $this->getDataGenerator()->create_and_enrol($course, 'editingteacher');
            $this->setUser($teacher);
        } else {
            $this->getDataGenerator()->enrol_user($USER->id, $course->id, 'editingteacher');
        }
        $kupuhou = $this->getDataGenerator()->create_module('kupuhou', ['course' => $course->id]);
        $generator = $this->getDataGenerator()->get_plugin_generator('mod_kupuhou');
        return [$kupuhou, context_module::instance($kupuhou->cmid), $generator];
    }

    /**
     * Put one file into a new draft area of the current user.
     *
     * @param string $filename file name
     * @param string $content content
     * @return int draft item id
     */
    private function upload(string $filename, string $content): int {
        global $USER;
        $draftid = file_get_unused_draft_itemid();
        get_file_storage()->create_file_from_string(['contextid' => context_user::instance($USER->id)->id,
            'component' => 'user', 'filearea' => 'draft', 'itemid' => $draftid, 'filepath' => '/',
            'filename' => $filename], $content);
        return $draftid;
    }
}
