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
use mod_kupuhou\output\import_review;

/**
 * Tests for the card importer: file names, manifests, blocking errors, unsafe ZIPs, caps and applying.
 *
 * @package    mod_kupuhou
 * @category   test
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[\PHPUnit\Framework\Attributes\CoversClass(\mod_kupuhou\local\importer::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\mod_kupuhou\output\import_review::class)]
final class importer_test extends \advanced_testcase {
    /**
     * File-name grouping: natural order, prompt, -correct and _x markers, unmatched files.
     *
     * @return void
     */
    public function test_group_by_filenames(): void {
        $this->resetAfterTest();
        $plan = importer::group_by_filenames([
            '10.png' => importer::KIND_IMAGE,
            '10-a.mp3' => importer::KIND_AUDIO,
            '10-b_x.mp3' => importer::KIND_AUDIO,
            '02.png' => importer::KIND_IMAGE,
            '02-prompt.mp3' => importer::KIND_AUDIO,
            '02-c.mp3' => importer::KIND_AUDIO,
            '02-a_x.mp3' => importer::KIND_AUDIO,
            '02-b.mp3' => importer::KIND_AUDIO,
            '01.jpg' => importer::KIND_IMAGE,
            '01-c.mp3' => importer::KIND_AUDIO,
            '01-a.mp3' => importer::KIND_AUDIO,
            '01-b-correct.mp3' => importer::KIND_AUDIO,
            '01-prompt.mp3' => importer::KIND_AUDIO,
            '010-a.mp3' => importer::KIND_AUDIO,
            'lonely.jpg' => importer::KIND_IMAGE,
        ]);
        $this->assertSame(importer::SOURCE_FILENAMES, $plan['source']);
        $this->assertSame([], $plan['errors']);
        $this->assertSame(['01.jpg', '02.png', '10.png'], array_column($plan['cards'], 'image'));

        [$first, $second, $third] = $plan['cards'];
        $this->assertSame('01-prompt.mp3', $first['promptaudio']);
        $this->assertSame(['01-a.mp3', '01-b-correct.mp3', '01-c.mp3'], array_column($first['options'], 'audio'));
        $this->assertSame(1, $first['correct']);
        $this->assertSame(importer::MODE_FOLLOW, $first['mode']);

        $this->assertSame('02-prompt.mp3', $second['promptaudio']);
        $this->assertSame(['02-a_x.mp3', '02-b.mp3', '02-c.mp3'], array_column($second['options'], 'audio'));
        $this->assertSame(0, $second['correct']);

        // No prompt clip: the card has no primary recording until the teacher chooses one.
        $this->assertNull($third['promptaudio']);
        $this->assertSame(1, $third['correct']);

        // The clip 010-a does not belong to card 01; an image with no clips is not a card.
        $this->assertSame(['010-a.mp3', 'lonely.jpg'], $plan['unmatched']);
    }

    /**
     * File-name grouping with no marker, two markers, too many clips and an ambiguous image.
     *
     * @return void
     */
    public function test_group_by_filenames_problems(): void {
        $this->resetAfterTest();
        $paths = [
            '01.jpg' => importer::KIND_IMAGE,
            '01-prompt.mp3' => importer::KIND_AUDIO,
            '01-a.mp3' => importer::KIND_AUDIO,
            '01-b.mp3' => importer::KIND_AUDIO,
            '02.jpg' => importer::KIND_IMAGE,
            '02-prompt.mp3' => importer::KIND_AUDIO,
            '02-a_x.mp3' => importer::KIND_AUDIO,
            '02-b-correct.mp3' => importer::KIND_AUDIO,
            '03.jpg' => importer::KIND_IMAGE,
            '03.png' => importer::KIND_IMAGE,
            '03-prompt.mp3' => importer::KIND_AUDIO,
        ];
        foreach (['a', 'b', 'c', 'd', 'e', 'f', 'g'] as $letter) {
            $paths['03-' . $letter . '.mp3'] = importer::KIND_AUDIO;
        }
        $plan = importer::group_by_filenames($paths);
        $this->assertCount(3, $plan['cards']);
        $this->assertNull($plan['cards'][0]['correct']);
        $this->assertSame(0, $plan['cards'][0]['markers']);
        $this->assertNull($plan['cards'][1]['correct']);
        $this->assertSame(2, $plan['cards'][1]['markers']);
        $keys = array_column($plan['cards'][2]['parseerrors'], 'key');
        $this->assertContains('importerr_toomanyoptions', $keys);
        $this->assertContains('importerr_ambiguousimage', $keys);
        $this->assertCount(content::MAX_OPTIONS, $plan['cards'][2]['options']);
        $this->assertContains('03-g.mp3', $plan['unmatched']);

        [$kupuhou, $context] = $this->setup_activity();
        $plan = importer::check($plan, $context, $kupuhou, false, []);
        $this->assertContains('importerr_nocorrect', array_column($plan['cards'][0]['errors'], 'key'));
        $this->assertContains('importerr_manycorrect', array_column($plan['cards'][1]['errors'], 'key'));
        $this->assertTrue(importer::has_blocking($plan));

        // The teacher picks the correct clips and leaves out the third card.
        $plan = importer::apply_choices($plan, [0 => ['correct' => 1], 1 => ['correct' => 0], 2 => ['include' => false]]);
        $plan = importer::check($plan, $context, $kupuhou, false, []);
        $this->assertSame([], $plan['cards'][0]['errors']);
        $this->assertSame([], $plan['cards'][1]['errors']);
        $this->assertFalse(importer::has_blocking($plan));
        $this->assertSame(2, importer::count_active($plan));
    }

    /**
     * Manifest: BOM, macrons, quoted values, relative paths, numeric correct, reused recordings, 2 and 6 options.
     *
     * @return void
     */
    public function test_parse_manifest(): void {
        $this->resetAfterTest();
        $csv = "\xEF\xBB\xBFid,word,image,alt,prompt,promptaudio,audio1,audio2,audio3,audio4,audio5,audio6,"
            . "transcript1,transcript2,correct,pool,translation,fade,fadewidth\r\n"
            . "001,Kāroti,pics/karoti.png,\"Carrot, orange\",\"He aha, tēnei?\",audio/karoti.mp3,audio/karoti.mp3,"
            . "audio/karaka.mp3,,,,,kāroti,karaka,1,kai,Carrot,1,25\r\n"
            . ",,,,,,,,,,,,,,,,,,\r\n"
            . "002,Karaka,pics/karaka.png,Orange,,audio/karaka.mp3,audio/a.mp3,audio/b.mp3,audio/c.mp3,audio/d.mp3,"
            . "audio/e.mp3,audio/karaka.mp3,,,6,,,,\r\n";
        $paths = ['set/pics/karoti.png' => importer::KIND_IMAGE, 'set/pics/karaka.png' => importer::KIND_IMAGE,
            'set/extra.mp3' => importer::KIND_AUDIO];
        foreach (['karoti', 'karaka', 'a', 'b', 'c', 'd', 'e'] as $name) {
            $paths['set/audio/' . $name . '.mp3'] = importer::KIND_AUDIO;
        }
        $plan = importer::parse_manifest($csv, $paths, 'set/');
        $this->assertSame(importer::SOURCE_MANIFEST, $plan['source']);
        $this->assertSame([], $plan['errors']);
        $this->assertSame([], $plan['warnings']);
        $this->assertCount(2, $plan['cards']);

        $first = $plan['cards'][0];
        $this->assertSame('001', $first['cardkey']);
        $this->assertSame('Kāroti', $first['word']);
        $this->assertSame('set/pics/karoti.png', $first['image']);
        $this->assertSame('Carrot, orange', $first['alttext']);
        $this->assertSame('He aha, tēnei?', $first['prompt']);
        $this->assertSame('set/audio/karoti.mp3', $first['promptaudio']);
        $this->assertSame(['set/audio/karoti.mp3', 'set/audio/karaka.mp3'], array_column($first['options'], 'audio'));
        $this->assertSame(['kāroti', 'karaka'], array_column($first['options'], 'transcript'));
        $this->assertSame(0, $first['correct']);
        $this->assertSame('kai', $first['pool']);
        $this->assertSame(1, $first['fade']);
        $this->assertSame(25, $first['fadewidth']);
        $this->assertSame([], $first['parseerrors']);

        $second = $plan['cards'][1];
        $this->assertCount(6, $second['options']);
        $this->assertSame(5, $second['correct']);
        $this->assertSame(['set/extra.mp3'], $plan['unmatched']);
    }

    /**
     * Manifest: an automatic row with an alternative correct recording and a pool, and a row asking for both modes.
     *
     * @return void
     */
    public function test_parse_manifest_auto_rows(): void {
        $this->resetAfterTest();
        $csv = "id,word,image,alt,promptaudio,correctaudio,audio1,audio2,correct,mode,pool,excludedistractor,colour\n"
            . "k1,Kuri,kuri.png,Dog,kuri.mp3,kuri-alt.mp3,,,,auto,kararehe,1,red\n"
            . "k2,Ngeru,ngeru.png,Cat,ngeru.mp3,,kuri.mp3,ngeru.mp3,2,auto,kararehe,,blue\n";
        $paths = ['kuri.png' => importer::KIND_IMAGE, 'ngeru.png' => importer::KIND_IMAGE,
            'kuri.mp3' => importer::KIND_AUDIO, 'kuri-alt.mp3' => importer::KIND_AUDIO, 'ngeru.mp3' => importer::KIND_AUDIO];
        $plan = importer::parse_manifest($csv, $paths);
        $this->assertSame([], $plan['errors']);
        $this->assertSame('importwarn_unknowncolumns', $plan['warnings'][0]['key']);
        $this->assertSame('colour', $plan['warnings'][0]['a']);

        [$auto, $both] = $plan['cards'];
        $this->assertSame(importer::MODE_AUTO, $auto['mode']);
        $this->assertSame('kuri-alt.mp3', $auto['correctaudio']);
        $this->assertSame('kararehe', $auto['pool']);
        $this->assertSame(1, $auto['excludedistractor']);
        $this->assertSame(importer::MODE_CONFLICT, $both['mode']);

        [$kupuhou, $context] = $this->setup_activity();
        $plan = importer::check($plan, $context, $kupuhou, false, []);
        $this->assertSame([], $plan['cards'][0]['errors']);
        $this->assertContains('importerr_modeconflict', array_column($plan['cards'][1]['errors'], 'key'));

        // The teacher keeps the manual options.
        $plan = importer::check(
            importer::apply_choices($plan, [1 => ['mode' => importer::MODE_MANUAL]]),
            $context,
            $kupuhou,
            false,
            []
        );
        $this->assertSame([], $plan['cards'][1]['errors']);
        $this->assertFalse(importer::has_blocking($plan));
    }

    /**
     * With "Allow automatic distractors" off, only a card that already uses them may be imported as automatic.
     *
     * @return void
     */
    public function test_check_auto_not_allowed(): void {
        $this->resetAfterTest();
        [$kupuhou, $context, $generator] = $this->setup_activity();
        $generator->create_card($kupuhou, ['cardkey' => 'k1', 'word' => 'Kuri', 'cardmode' => content::MODE_AUTO]);
        $generator->create_card($kupuhou, ['cardkey' => 'k3', 'word' => 'Ika', 'cardmode' => content::MODE_MANUAL]);
        $csv = "id,word,image,alt,promptaudio,mode\n"
            . "k1,Kuri,i.png,Dog,p1.mp3,auto\n"
            . "k2,Ngeru,i.png,Cat,p2.mp3,auto\n"
            . "k3,Ika,i.png,Fish,x.mp3,auto\n";
        $paths = ['i.png' => importer::KIND_IMAGE, 'p1.mp3' => importer::KIND_AUDIO, 'p2.mp3' => importer::KIND_AUDIO,
            'x.mp3' => importer::KIND_AUDIO];
        $plan = importer::parse_manifest($csv, $paths);
        $plan = importer::apply_choices($plan, [0 => ['matchaction' => importer::MATCH_UPDATE],
            2 => ['matchaction' => importer::MATCH_UPDATE]]);
        $errors = fn(array $plan, int $i) => array_column($plan['cards'][$i]['errors'], 'key');

        $checked = importer::check($plan, $context, $kupuhou, false, []);
        $this->assertSame([[], [], []], [$errors($checked, 0), $errors($checked, 1), $errors($checked, 2)]);

        set_config('allowauto', 0, 'mod_kupuhou');
        $this->assertFalse(content::auto_allowed());
        $checked = importer::check($plan, $context, $kupuhou, false, []);
        // The card that is already automatic keeps it; a new card and a manual card may not become automatic.
        $this->assertSame([], $errors($checked, 0));
        $this->assertSame(['importerr_autonotallowed'], $errors($checked, 1));
        $this->assertSame(['importerr_autonotallowed'], $errors($checked, 2));
        $this->assertTrue(importer::has_blocking($checked));
        // Adding the existing automatic card's id as a new card is not "already automatic" either.
        $checked = importer::check(
            importer::apply_choices($plan, [0 => ['matchaction' => importer::MATCH_NEW]]),
            $context,
            $kupuhou,
            false,
            []
        );
        $this->assertSame(['importerr_autonotallowed'], $errors($checked, 0));
        // Manual or "follow" is accepted.
        $checked = importer::check(
            importer::apply_choices($plan, [1 => ['mode' => importer::MODE_MANUAL], 2 => ['mode' => importer::MODE_FOLLOW]]),
            $context,
            $kupuhou,
            false,
            []
        );
        $this->assertNotContains('importerr_autonotallowed', $errors($checked, 1));
        $this->assertNotContains('importerr_autonotallowed', $errors($checked, 2));
    }

    /**
     * The sameas column links cards of the import and existing cards; unknown ids are warned about and left out.
     *
     * @return void
     */
    public function test_apply_sameas(): void {
        $this->resetAfterTest();
        [$kupuhou, $context, $generator] = $this->setup_activity();
        $old = $generator->create_card($kupuhou, ['cardkey' => 'old', 'word' => 'Karaka']);
        $files = $this->manifest_files($generator, "id,word,image,alt,promptaudio,mode,sameas\n"
            . "a,Ārani,i.png,Orange,p1.mp3,auto,b; old; nowhere\n"
            . "b,Ōrena,i.png,Orange,p2.mp3,auto,a\n"
            . "c,Kōwhai,i.png,Yellow,x.mp3,auto,\n");
        $staged = importer::stage($this->make_upload([], $files));
        $plan = importer::check(importer::build_plan($staged['draftitemid']), $context, $kupuhou, false, []);
        $this->assertSame(['b', 'old', 'nowhere'], $plan['cards'][0]['sameas']);
        $this->assertContains(['key' => 'importwarn_sameasunknown', 'a' => 'nowhere'], $plan['cards'][0]['warnings']);
        $this->assertFalse(importer::has_blocking($plan));
        importer::apply($context, $kupuhou, $staged['draftitemid'], $plan, false);

        $draft = content::get_draft_version($context, $kupuhou, false);
        $cards = [];
        foreach (content::get_cards((int) $draft->id) as $card) {
            $cards[$card->cardkey] = $card;
        }
        $expected = [(int) $cards['b']->stableid, (int) $old->stableid];
        sort($expected);
        $this->assertSame($expected, content::split_ids($cards['a']->equivalents));
        $this->assertSame([(int) $cards['a']->stableid], content::split_ids($cards['b']->equivalents));
        $this->assertSame([], content::split_ids($cards['c']->equivalents));
    }

    /**
     * Without a sameas column, an updated card keeps its "Same meaning as" links.
     *
     * @return void
     */
    public function test_apply_without_sameas_keeps_links(): void {
        $this->resetAfterTest();
        [$kupuhou, $context, $generator] = $this->setup_activity();
        $two = $generator->create_card($kupuhou, ['cardkey' => '002', 'word' => 'Rua']);
        $generator->create_card($kupuhou, ['cardkey' => '001', 'word' => 'Tahi', 'equivalents' => (string) $two->stableid]);
        $files = $this->manifest_files($generator, "id,word,image,alt,promptaudio,audio1,audio2,correct\n"
            . "001,Tahi hou,i.png,One,p1.mp3,p1.mp3,x.mp3,1\n");
        $staged = importer::stage($this->make_upload([], $files));
        $plan = importer::apply_choices(
            importer::build_plan($staged['draftitemid']),
            [0 => ['matchaction' => importer::MATCH_UPDATE]]
        );
        importer::apply($context, $kupuhou, $staged['draftitemid'], $plan, false);
        $draft = content::get_draft_version($context, $kupuhou, false);
        $tahi = array_values(array_filter(content::get_cards((int) $draft->id), fn($c) => $c->cardkey === '001'))[0];
        $this->assertSame('Tahi hou', $tahi->word);
        $this->assertSame([(int) $two->stableid], content::split_ids($tahi->equivalents));
    }

    /**
     * An unusable manifest is an error of the whole plan, never a fallback to file names.
     *
     * @return void
     */
    public function test_parse_manifest_invalid(): void {
        $this->resetAfterTest();
        $paths = ['01.jpg' => importer::KIND_IMAGE, '01-prompt.mp3' => importer::KIND_AUDIO,
            '01-a.mp3' => importer::KIND_AUDIO, '01-b_x.mp3' => importer::KIND_AUDIO];
        $cases = [
            "picture,alt\n01.jpg,Kai\n" => 'importerr_noimagecolumn',
            "image,alt\n01.jpg,\"Kai\n" => 'importerr_csvquotes',
            "image,image\n01.jpg,01.jpg\n" => 'importerr_csvduplicatecolumn',
            "image,alt\n01.jpg,Kai,extra\n" => 'importerr_csvcolumns',
            "\xEF\xBB\xBF" => 'importerr_emptymanifest',
        ];
        foreach ($cases as $csv => $key) {
            $plan = importer::parse_manifest($csv, $paths);
            $this->assertSame(importer::SOURCE_MANIFEST, $plan['source']);
            $this->assertSame([], $plan['cards'], $key);
            $this->assertContains($key, array_column($plan['errors'], 'key'));
            $this->assertTrue(importer::has_blocking($plan));
        }

        // Unsafe or remote paths are refused; a wrong kind and a missing file are reported.
        $csv = "image,promptaudio,audio1,audio2,correct\n"
            . "../01.jpg,/01-prompt.mp3,https://example.com/a.mp3,01.jpg,1\n"
            . "01.jpg,missing.mp3,01-a.mp3,01-b_x.mp3,3\n";
        $plan = importer::parse_manifest($csv, $paths);
        $keys = array_column($plan['cards'][0]['parseerrors'], 'key');
        $this->assertSame(
            ['importerr_badpath', 'importerr_badpath', 'importerr_badpath', 'importerr_wrongkind'],
            array_slice($keys, 0, 4)
        );
        $keys = array_column($plan['cards'][1]['parseerrors'], 'key');
        $this->assertContains('importerr_missingfile', $keys);
        $this->assertContains('importerr_badcorrect', $keys);
    }

    /**
     * Blocking errors: missing primary (resolved with the correct recording), duplicate ids, existing ids.
     *
     * @return void
     */
    public function test_check_blocking_errors(): void {
        $this->resetAfterTest();
        [$kupuhou, $context, $generator] = $this->setup_activity();
        $generator->create_card($kupuhou, ['cardkey' => 'old', 'word' => 'Tawhito']);
        $paths = ['a.png' => importer::KIND_IMAGE, '1.mp3' => importer::KIND_AUDIO, '2.mp3' => importer::KIND_AUDIO];
        $csv = "id,image,alt,audio1,audio2,correct\n"
            . "dup,a.png,A,1.mp3,2.mp3,2\n"
            . "dup,a.png,A,1.mp3,2.mp3,1\n"
            . "old,a.png,A,1.mp3,2.mp3,1\n";
        $plan = importer::check(importer::parse_manifest($csv, $paths), $context, $kupuhou, false, []);
        $errors = fn(int $i) => array_column($plan['cards'][$i]['errors'], 'key');
        $this->assertContains('importerr_noprimary', $errors(0));
        $this->assertContains('importerr_duplicateid', $errors(0));
        $this->assertContains('importerr_duplicateid', $errors(1));
        $this->assertContains('importerr_matchunresolved', $errors(2));
        $this->assertSame('Tawhito', $plan['cards'][2]['match']['word']);

        // Reuse the correct recording as the primary, leave out one duplicate, update the existing card.
        $plan = importer::apply_choices($plan, [
            0 => ['primaryfromcorrect' => 1],
            1 => ['include' => 0],
            2 => ['primaryfromcorrect' => 1, 'matchaction' => importer::MATCH_UPDATE],
        ]);
        $plan = importer::check($plan, $context, $kupuhou, false, []);
        $this->assertSame([], $plan['cards'][0]['errors']);
        $this->assertSame([], $plan['cards'][2]['errors']);
        $this->assertSame('2.mp3', importer::primary_path($plan['cards'][0], false));
        $this->assertFalse(importer::has_blocking($plan));
        $this->assertSame(['add' => 1, 'update' => 1, 'delete' => 0, 'skip' => 0, 'existing' => 1], $plan['impact']);

        // In replace mode an existing id is always updated.
        $plan = importer::check(importer::parse_manifest("id,image\nold,a.png\n", $paths), $context, $kupuhou, true, []);
        $this->assertSame(importer::MATCH_UPDATE, $plan['cards'][0]['matchaction']);
        $this->assertNotContains('importerr_matchunresolved', array_column($plan['cards'][0]['errors'], 'key'));
    }

    /**
     * Path sanitising and raw ZIP entry checks.
     *
     * @return void
     */
    public function test_paths(): void {
        $this->resetAfterTest();
        $this->assertSame('a/b.mp3', importer::sanitise_path('/a//./b.mp3'));
        $this->assertSame('a/b.mp3', importer::sanitise_path('a\\b.mp3'));
        $this->assertSame('kōwhai/kōwhai.png', importer::sanitise_path('kōwhai/kōwhai.png'));
        $this->assertNull(importer::sanitise_path('__MACOSX/01.jpg'));
        $this->assertNull(importer::sanitise_path('set/._01.jpg'));
        $this->assertNull(importer::sanitise_path(''));
        $this->assertTrue(importer::unsafe_entry_name('../evil.png'));
        $this->assertTrue(importer::unsafe_entry_name('set/../../evil.png'));
        $this->assertTrue(importer::unsafe_entry_name('/etc/passwd'));
        $this->assertTrue(importer::unsafe_entry_name('C:\\evil.png'));
        $this->assertTrue(importer::unsafe_entry_name("a\x00.png"));
        $this->assertFalse(importer::unsafe_entry_name('images/karoti.png'));
    }

    /**
     * A ZIP with traversal, an absolute path or a link is refused as a whole; nothing of it is staged.
     *
     * @return void
     */
    public function test_stage_refuses_unsafe_zip(): void {
        $this->resetAfterTest();
        [, , $generator] = $this->setup_activity();
        $png = $generator->image_content();
        $mp3 = $generator->audio_content();
        foreach (['../01.png', '/absolute/01.png', 'set/../../01.png'] as $evil) {
            $zip = $this->make_zip([$evil => $png, '01-prompt.mp3' => $mp3]);
            $staged = importer::stage($this->upload('hostile.zip', $zip));
            $this->assertContains('importstage_unsafezip', $staged['errors'], $evil);
            $this->assertContains('importrej_unsafepath', array_column($staged['rejected'], 'reason'));
            $this->assertSame([], importer::get_staged_files($staged['draftitemid']));
        }

        $zip = $this->make_zip(['01.png' => $png, 'link.mp3' => 'target.mp3'], ['link.mp3']);
        $staged = importer::stage($this->upload('links.zip', $zip));
        $this->assertContains('importstage_unsafezip', $staged['errors']);
        $this->assertContains('importrej_symlink', array_column($staged['rejected'], 'reason'));
        $this->assertSame([], importer::get_staged_files($staged['draftitemid']));
    }

    /**
     * An archive inside a ZIP is refused, not unpacked; the other files are staged.
     *
     * @return void
     */
    public function test_stage_refuses_nested_archive(): void {
        $this->resetAfterTest();
        [, , $generator] = $this->setup_activity();
        $inner = $this->make_zip(['02.png' => $generator->image_content()]);
        $zip = $this->make_zip([
            '01.png' => $generator->image_content(),
            '01-prompt.mp3' => $generator->audio_content(),
            'more/inner.zip' => $inner,
            'renamed.mp3' => $inner,
            'notes.txt' => 'not media',
        ]);
        $staged = importer::stage($this->upload('set.zip', $zip));
        $this->assertSame([], $staged['errors']);
        $reasons = [];
        foreach ($staged['rejected'] as $rejected) {
            $reasons[$rejected['name']] = $rejected['reason'];
        }
        $this->assertSame('importrej_nested', $reasons['more/inner.zip']);
        $this->assertSame('importrej_nested', $reasons['renamed.mp3']);
        $this->assertSame('importrej_notmedia', $reasons['notes.txt']);
        $this->assertSame(['01-prompt.mp3', '01.png'], array_keys(importer::get_staged_files($staged['draftitemid'])));
    }

    /**
     * The file cap of the site settings applies to loose files and to unpacked ZIPs.
     *
     * @return void
     */
    public function test_stage_caps(): void {
        $this->resetAfterTest();
        [, , $generator] = $this->setup_activity();
        set_config('importmaxfiles', 3, 'mod_kupuhou');
        $this->assertSame(3, importer::max_files());

        $files = [];
        foreach (['01.png', '01-prompt.mp3', '01-a.mp3', '01-b_x.mp3'] as $name) {
            $files[$name] = str_ends_with($name, '.png') ? $generator->image_content() : $generator->audio_content();
        }
        $staged = importer::stage($this->make_upload($files));
        $this->assertContains('importstage_toomanyfiles', $staged['errors']);

        $staged = importer::stage($this->make_upload([], $files));
        $this->assertContains('importstage_toomanyfiles', $staged['errors']);
        $this->assertSame([], importer::get_staged_files($staged['draftitemid']));

        set_config('importmaxfiles', 700, 'mod_kupuhou');
        set_config('importmaxmb', 0, 'mod_kupuhou');
        $this->assertSame(importer::DEFAULT_MAX_MB * 1048576, importer::max_total_bytes());
    }

    /**
     * The design brief's example package: shared recordings become reuses, not copies, and only the draft changes.
     *
     * @return void
     */
    public function test_apply_manifest_reuses_recordings(): void {
        global $DB, $PAGE;
        $this->resetAfterTest();
        [$kupuhou, $context, $generator] = $this->setup_activity();
        $files = ['slides.csv' => exporter::example_manifest()];
        foreach (['karoti', 'karaka', 'kowhai', 'arani'] as $name) {
            $files['images/' . $name . '.png'] = $generator->image_content();
        }
        foreach (['karoti', 'karoti-alt', 'karaka', 'kowhai', 'arani'] as $name) {
            $files['audio/' . $name . '.mp3'] = $generator->audio_content($name);
        }
        $staged = importer::stage($this->make_upload([], $files));
        $this->assertSame([], $staged['errors']);
        $this->assertSame([], $staged['rejected']);

        $stagefiles = importer::get_staged_files($staged['draftitemid']);
        $plan = importer::check(importer::build_plan($staged['draftitemid']), $context, $kupuhou, false, $stagefiles);
        $this->assertSame(importer::SOURCE_MANIFEST, $plan['source']);
        $this->assertSame([], $plan['unmatched']);
        $this->assertFalse(importer::has_blocking($plan));
        $this->assertSame(importer::plan_hash($plan), importer::plan_hash(importer::build_plan($staged['draftitemid'])));

        // The review page renders without missing strings.
        $renderer = $PAGE->get_renderer('core');
        $review = new import_review(1, $staged['draftitemid'], 'append', $plan, [], $kupuhou);
        $html = $renderer->render_from_template('mod_kupuhou/import_review', $review->export_for_template($renderer));
        $this->assertStringContainsString('Kāroti', $html);
        $this->assertStringNotContainsString('[[', $html);

        $sink = $this->redirectEvents();
        $result = importer::apply($context, $kupuhou, $staged['draftitemid'], $plan, false);
        $events = array_values(array_filter(
            $sink->get_events(),
            fn($e) => $e instanceof \mod_kupuhou\event\cards_imported
        ));
        $sink->close();
        $this->assertSame(['added' => 4, 'updated' => 0, 'deleted' => 0], $result);
        $this->assertCount(1, $events);
        $this->assertSame(4, $events[0]->other['count']);
        $this->assertSame([], importer::get_staged_files($staged['draftitemid']));

        // Nothing is published.
        $this->assertEmpty($DB->get_field('kupuhou', 'currentversionid', ['id' => $kupuhou->id]));
        $draft = content::get_draft_version($context, $kupuhou, false);
        $cards = array_values(content::get_cards((int) $draft->id));
        $this->assertSame(['Kāroti', 'Karaka', 'Kōwhai', 'Ārani'], array_column($cards, 'word'));
        $this->assertSame(['001', '002', '003', '004'], array_column($cards, 'cardkey'));
        [$karoti, $karaka, $kowhai, $arani] = $cards;
        // Karaka and Ārani have the same meaning.
        $this->assertSame([(int) $arani->stableid], content::split_ids($karaka->equivalents));
        $this->assertSame([(int) $karaka->stableid], content::split_ids($arani->equivalents));

        $sources = function (\stdClass $card): array {
            return array_map(
                fn($o) => [(int) $o->source, (int) $o->sourcestableid, (int) $o->iscorrect],
                array_values(content::get_options((int) $card->id))
            );
        };
        $this->assertSame([
            [content::SOURCE_CARD, (int) $karaka->stableid, 0],
            [content::SOURCE_OWN, 0, 1],
            [content::SOURCE_CARD, (int) $kowhai->stableid, 0],
        ], $sources($karoti));
        $this->assertSame([
            [content::SOURCE_PRIMARY, 0, 1],
            [content::SOURCE_CARD, (int) $kowhai->stableid, 0],
            [content::SOURCE_CARD, (int) $karoti->stableid, 0],
        ], $sources($karaka));
        $this->assertSame(content::SOURCE_PRIMARY, (int) array_values(content::get_options((int) $kowhai->id))[2]->source);

        $problems = content::version_problems($context, content::get_instance((int) $kupuhou->id), (int) $draft->id);
        $this->assertSame([], $problems['cards']);
        $this->assertSame([], $problems['global']);
    }

    /**
     * File names without a prompt clip: the teacher explicitly reuses the correct recording as the primary.
     *
     * @return void
     */
    public function test_apply_primary_from_correct(): void {
        $this->resetAfterTest();
        [$kupuhou, $context, $generator] = $this->setup_activity();
        $correct = $generator->audio_content('correct');
        $staged = importer::stage($this->make_upload([
            '01.png' => $generator->image_content(),
            '01-a.mp3' => $generator->audio_content(),
            '01-b-correct.mp3' => $correct,
        ]));
        $files = importer::get_staged_files($staged['draftitemid']);
        $plan = importer::check(importer::build_plan($staged['draftitemid']), $context, $kupuhou, false, $files);
        $this->assertContains('importerr_noprimary', array_column($plan['cards'][0]['errors'], 'key'));

        $plan = importer::apply_choices($plan, [0 => ['primaryfromcorrect' => 1, 'alttext' => 'Kai', 'word' => 'Kai']]);
        $result = importer::apply($context, $kupuhou, $staged['draftitemid'], $plan, false);
        $this->assertSame(1, $result['added']);

        $draft = content::get_draft_version($context, $kupuhou, false);
        $card = array_values(content::get_cards((int) $draft->id))[0];
        $this->assertSame('Kai', $card->word);
        $this->assertSame(sha1($correct), content::get_file($context, content::AREA_PRIMARY, (int) $card->id)->get_contenthash());
        $options = array_values(content::get_options((int) $card->id));
        $this->assertSame(content::SOURCE_OWN, (int) $options[0]->source);
        $this->assertSame(content::SOURCE_PRIMARY, (int) $options[1]->source);
        $this->assertSame(1, (int) $options[1]->iscorrect);
    }

    /**
     * Append with an existing id: update keeps the stable id; "add as new" makes a new card without the id.
     *
     * @return void
     */
    public function test_apply_append_maps_ids(): void {
        $this->resetAfterTest();
        [$kupuhou, $context, $generator] = $this->setup_activity();
        $one = $generator->create_card($kupuhou, ['cardkey' => '001', 'word' => 'Tahi', 'pool' => 'old', 'notes' => 'Keep']);
        $two = $generator->create_card($kupuhou, ['cardkey' => '002', 'word' => 'Rua']);
        $oldoptions = array_map(fn($o) => (int) $o->stableid, array_values(content::get_options((int) $one->id)));
        $files = $this->manifest_files($generator, "id,word,image,alt,promptaudio,audio1,audio2,correct\n"
            . "001,Tahi hou,i.png,One,p1.mp3,p1.mp3,x.mp3,1\n"
            . "002,Rua hou,i.png,Two,p2.mp3,x.mp3,p2.mp3,2\n");
        $staged = importer::stage($this->make_upload([], $files));
        $plan = importer::check(importer::build_plan($staged['draftitemid']), $context, $kupuhou, false, []);
        $this->assertTrue(importer::has_blocking($plan));

        $plan = importer::apply_choices($plan, [0 => ['matchaction' => importer::MATCH_UPDATE],
            1 => ['matchaction' => importer::MATCH_NEW]]);
        $result = importer::apply($context, $kupuhou, $staged['draftitemid'], $plan, false);
        $this->assertSame(['added' => 1, 'updated' => 1, 'deleted' => 0], $result);

        $draft = content::get_draft_version($context, $kupuhou, false);
        $cards = array_values(content::get_cards((int) $draft->id));
        $this->assertCount(3, $cards);
        $this->assertSame((int) $one->stableid, (int) $cards[0]->stableid);
        $this->assertSame('Tahi hou', $cards[0]->word);
        $this->assertSame('001', $cards[0]->cardkey);
        // Columns the manifest does not have keep the old values.
        $this->assertSame('old', $cards[0]->pool);
        $this->assertSame('Keep', $cards[0]->notes);
        // The updated card's options keep their stable ids slot by slot.
        $newoptions = array_map(fn($o) => (int) $o->stableid, array_values(content::get_options((int) $cards[0]->id)));
        $this->assertCount(2, $newoptions);
        $this->assertSame(array_slice($oldoptions, 0, 2), $newoptions);
        $this->assertSame((int) $two->id, (int) $cards[1]->id);
        $this->assertSame('Rua', $cards[1]->word);
        $this->assertSame('Rua hou', $cards[2]->word);
        $this->assertNull($cards[2]->cardkey);
        $this->assertNotSame((int) $two->stableid, (int) $cards[2]->stableid);
    }

    /**
     * Replace: matched ids update their card (stable id kept), every other draft card is deleted.
     *
     * @return void
     */
    public function test_apply_replace(): void {
        $this->resetAfterTest();
        [$kupuhou, $context, $generator] = $this->setup_activity();
        $one = $generator->create_card($kupuhou, ['cardkey' => '001', 'word' => 'Tahi']);
        $generator->create_card($kupuhou, ['cardkey' => '002', 'word' => 'Rua']);
        $generator->publish($kupuhou);
        $files = $this->manifest_files($generator, "id,word,image,alt,promptaudio,audio1,audio2,correct\n"
            . "003,Toru,i.png,Three,p2.mp3,x.mp3,p2.mp3,2\n"
            . "001,Tahi hou,i.png,One,p1.mp3,p1.mp3,x.mp3,1\n");
        $staged = importer::stage($this->make_upload([], $files));
        $plan = importer::check(importer::build_plan($staged['draftitemid']), $context, $kupuhou, true, []);
        $this->assertFalse(importer::has_blocking($plan));
        $this->assertSame(['add' => 1, 'update' => 1, 'delete' => 1, 'skip' => 0, 'existing' => 2], $plan['impact']);

        $result = importer::apply($context, $kupuhou, $staged['draftitemid'], $plan, true);
        $this->assertSame(['added' => 1, 'updated' => 1, 'deleted' => 1], $result);
        $draft = content::get_draft_version($context, $kupuhou, false);
        $cards = array_values(content::get_cards((int) $draft->id));
        $this->assertSame(['Toru', 'Tahi hou'], array_column($cards, 'word'));
        $this->assertSame((int) $one->stableid, (int) $cards[1]->stableid);
        // The published version is untouched.
        $published = content::get_current_version(content::get_instance((int) $kupuhou->id));
        $this->assertSame(['Tahi', 'Rua'], array_column(array_values(content::get_cards((int) $published->id)), 'word'));
    }

    /**
     * A failure in the middle of writing leaves the draft as it was.
     *
     * @return void
     */
    public function test_apply_failure_leaves_draft_unchanged(): void {
        $this->resetAfterTest();
        $this->preventResetByRollback();
        [$kupuhou, $context, $generator] = $this->setup_activity();
        $generator->create_card($kupuhou, ['cardkey' => '001', 'word' => 'Tahi']);
        $generator->create_card($kupuhou, ['cardkey' => '002', 'word' => 'Rua']);
        $draft = content::get_draft_version($context, $kupuhou);
        $before = content::fingerprint($context, (int) $draft->id);
        $beforeids = array_keys(content::get_cards((int) $draft->id));

        $files = $this->manifest_files($generator, "id,word,image,alt,promptaudio,audio1,audio2,correct\n"
            . "001,Tahi hou,i.png,One,p1.mp3,p1.mp3,x.mp3,1\n"
            . "003,Toru,i.png,Three,p2.mp3,x.mp3,p2.mp3,2\n");
        $staged = importer::stage($this->make_upload([], $files));
        $plan = importer::build_plan($staged['draftitemid']);
        // Sabotage the second card: its first option points at the image, which is refused as a recording.
        $plan['cards'][1]['options'][0]['audio'] = 'i.png';
        try {
            importer::apply($context, $kupuhou, $staged['draftitemid'], $plan, true);
            $this->fail('The import should have failed.');
        } catch (\moodle_exception $e) {
            $this->assertSame('invalidmediafile', $e->errorcode);
        }
        $this->assertSame($beforeids, array_keys(content::get_cards((int) $draft->id)));
        $this->assertSame($before, content::fingerprint($context, (int) $draft->id));
        // The stage is kept so the teacher can try again.
        $this->assertNotEmpty(importer::get_staged_files($staged['draftitemid']));
    }

    /**
     * Applying refuses a plan that still has a blocking error.
     *
     * @return void
     */
    public function test_apply_refuses_blocked_plan(): void {
        $this->resetAfterTest();
        [$kupuhou, $context, $generator] = $this->setup_activity();
        $staged = importer::stage($this->make_upload([
            '01.png' => $generator->image_content(),
            '01-a.mp3' => $generator->audio_content(),
            '01-b_x.mp3' => $generator->audio_content(),
        ]));
        $this->expectException(\moodle_exception::class);
        importer::apply($context, $kupuhou, $staged['draftitemid'], importer::build_plan($staged['draftitemid']), false);
    }

    /**
     * Files of a small manifest import: one image, three recordings and the manifest.
     *
     * @param \mod_kupuhou_generator $generator generator
     * @param string $csv manifest
     * @return array path => content
     */
    private function manifest_files(\mod_kupuhou_generator $generator, string $csv): array {
        return [
            'slides.csv' => $csv,
            'i.png' => $generator->image_content(),
            'p1.mp3' => $generator->audio_content('p1'),
            'p2.mp3' => $generator->audio_content('p2'),
            'x.mp3' => $generator->audio_content('x'),
        ];
    }

    /**
     * A course, an editing teacher (the current user) and an activity.
     *
     * @param array $settings activity settings
     * @return array [activity record, module context, generator]
     */
    private function setup_activity(array $settings = []): array {
        $course = $this->getDataGenerator()->create_course(['summary' => '']);
        $teacher = $this->getDataGenerator()->create_and_enrol($course, 'editingteacher');
        $this->setUser($teacher);
        $kupuhou = $this->getDataGenerator()->create_module('kupuhou', ['course' => $course->id] + $settings);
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
        return $this->make_upload([$filename => $content]);
    }

    /**
     * Put files into a new draft area of the current user, as the import form's file manager would.
     *
     * @param array $loose file name => content of loose files
     * @param array $zipped path => content of files packed into one "set.zip" (none when empty)
     * @return int draft item id
     */
    private function make_upload(array $loose, array $zipped = []): int {
        global $USER;
        $fs = get_file_storage();
        $usercontextid = context_user::instance($USER->id)->id;
        $draftid = file_get_unused_draft_itemid();
        $record = ['contextid' => $usercontextid, 'component' => 'user', 'filearea' => 'draft', 'itemid' => $draftid,
            'filepath' => '/'];
        foreach ($loose as $name => $content) {
            $fs->create_file_from_string($record + ['filename' => $name], $content);
        }
        if ($zipped) {
            get_file_packer('application/zip')->archive_to_storage(
                array_map(fn($c) => [$c], $zipped),
                $usercontextid,
                'user',
                'draft',
                $draftid,
                '/',
                'set.zip'
            );
        }
        return $draftid;
    }

    /**
     * Build a ZIP with the given entries, names written as given (unsanitised).
     *
     * @param array $entries entry name => content
     * @param string[] $links entry names to mark as symbolic links
     * @return string the ZIP's bytes
     */
    private function make_zip(array $entries, array $links = []): string {
        $path = make_request_directory() . '/upload.zip';
        $zip = new \ZipArchive();
        $this->assertTrue($zip->open($path, \ZipArchive::CREATE | \ZipArchive::OVERWRITE));
        foreach ($entries as $name => $content) {
            $zip->addFromString((string) $name, $content);
            if (in_array($name, $links, true)) {
                $zip->setExternalAttributesName((string) $name, \ZipArchive::OPSYS_UNIX, 0120777 << 16);
            }
        }
        $zip->close();
        return file_get_contents($path);
    }
}
