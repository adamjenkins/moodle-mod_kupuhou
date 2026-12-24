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

use PHPUnit\Framework\Attributes\CoversClass;

/**
 * Tests of the content model: drafts, validation, publishing, versions and automatic distractors.
 *
 * @package    mod_kupuhou
 * @category   test
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(content::class)]
#[CoversClass(mp4::class)]
final class content_test extends \advanced_testcase {
    /**
     * The functions of lib.php are not autoloaded.
     *
     * @return void
     */
    public static function setUpBeforeClass(): void {
        global $CFG;
        require_once($CFG->dirroot . '/mod/kupuhou/lib.php');
        parent::setUpBeforeClass();
    }

    /**
     * The generator for this module.
     *
     * @return \mod_kupuhou_generator
     */
    private function modgen(): \mod_kupuhou_generator {
        return $this->getDataGenerator()->get_plugin_generator('mod_kupuhou');
    }

    /**
     * A course and an activity.
     *
     * @param array $settings activity settings
     * @return array [kupuhou, context]
     */
    private function make_activity(array $settings = []): array {
        $course = $this->getDataGenerator()->create_course(['summary' => '']);
        $kupuhou = $this->modgen()->create_instance(['course' => $course->id] + $settings);
        $context = \context_module::instance($kupuhou->cmid);
        return [content::get_instance((int) $kupuhou->id), $context];
    }

    /**
     * A new activity has a draft and nothing published; a card with no media is reported.
     *
     * @return void
     */
    public function test_draft_and_problems(): void {
        $this->resetAfterTest();
        [$kupuhou, $context] = $this->make_activity();
        $this->assertNull(content::get_current_version($kupuhou));
        $draft = content::get_draft_version($context, $kupuhou);
        $problems = content::version_problems($context, $kupuhou, (int) $draft->id);
        $this->assertSame('problem_nocards', $problems['global'][0]['key']);

        $card = $this->modgen()->create_card($kupuhou, ['noimage' => true, 'noprimary' => true, 'alttext' => '']);
        $problems = content::version_problems($context, $kupuhou, (int) $draft->id);
        $keys = array_column($problems['cards'][(int) $card->id], 'key');
        $this->assertContains('problem_noimage', $keys);
        $this->assertContains('problem_noalttext', $keys);
        $this->assertContains('problem_noprimary', $keys);

        try {
            content::publish($context, $kupuhou);
            $this->fail('A draft with problems was published.');
        } catch (\moodle_exception $e) {
            $this->assertSame('errorcannotpublish', $e->errorcode);
        }
    }

    /**
     * Option validation: exactly one correct choice, 2-6 choices.
     *
     * @return void
     */
    public function test_option_problems(): void {
        $this->resetAfterTest();
        [$kupuhou, $context] = $this->make_activity();
        $card = $this->modgen()->create_card($kupuhou, ['options' => 1]);
        $options = content::get_options((int) $card->id);
        $cards = content::get_cards((int) $card->versionid);
        $keys = array_column(content::card_problems($context, $card, $options, $cards, $kupuhou), 'key');
        $this->assertContains('problem_toofewoptions', $keys);

        $card2 = $this->modgen()->create_card($kupuhou, ['options' => 3]);
        foreach (content::get_options((int) $card2->id) as $option) {
            content::update_option((int) $option->id, (object) ['iscorrect' => 1]);
        }
        $keys = array_column(content::card_problems(
            $context,
            $card2,
            content::get_options((int) $card2->id),
            $cards,
            $kupuhou
        ), 'key');
        $this->assertContains('problem_manycorrect', $keys);
    }

    /**
     * Publishing makes a version learners see; editing again works on a new draft and keeps stable ids;
     * a text-only edit keeps the material hash, a recording change does not.
     *
     * @return void
     */
    public function test_publish_and_versions(): void {
        $this->resetAfterTest();
        [$kupuhou, $context] = $this->make_activity();
        $card = $this->modgen()->create_card($kupuhou, ['word' => 'āporo']);
        $this->modgen()->create_card($kupuhou, ['word' => 'kāroti']);
        $v1 = $this->modgen()->publish($kupuhou);
        $kupuhou = content::get_instance((int) $kupuhou->id);
        $this->assertSame(1, (int) $v1->versionnum);
        $this->assertSame(2, (int) $v1->cardcount);
        $this->assertFalse(content::draft_has_changes($context, $kupuhou));

        // Edit the text of a card in a new draft.
        $draft = content::get_draft_version($context, $kupuhou);
        $this->assertNotEquals((int) $v1->id, (int) $draft->id);
        $draftcards = array_values(content::get_cards((int) $draft->id));
        $this->assertSame((int) $card->stableid, (int) $draftcards[0]->stableid);
        content::update_card((int) $draftcards[0]->id, (object) ['word' => 'āporo whero']);
        $changes = content::compare_with_current($context, $kupuhou, (int) $draft->id);
        $this->assertFalse($changes['material']);
        $this->assertTrue(content::draft_has_changes($context, $kupuhou));

        // Replace the target recording: a material change.
        content::save_file_from_string(
            $context,
            content::AREA_PRIMARY,
            (int) $draftcards[0]->id,
            $this->modgen()->audio_content('new')
        );
        $changes = content::compare_with_current($context, $kupuhou, (int) $draft->id);
        $this->assertTrue($changes['material']);
        $this->assertCount(1, $changes['changed']);

        $v2 = content::publish($context, $kupuhou, content::POLICY_KEEP);
        $this->assertSame(2, (int) $v2->versionnum);
        $old = content::get_version((int) $v1->id, IGNORE_MISSING);
        if ($old) {
            $this->assertSame(content::STATUS_RETIRED, (int) $old->status);
        }
        $this->assertSame((int) $v2->id, (int) content::get_instance((int) $kupuhou->id)->currentversionid);
    }

    /**
     * Discarding the draft returns to the published cards.
     *
     * @return void
     */
    public function test_discard_draft(): void {
        $this->resetAfterTest();
        [$kupuhou, $context] = $this->make_activity();
        $this->modgen()->create_card($kupuhou);
        $this->modgen()->publish($kupuhou);
        $kupuhou = content::get_instance((int) $kupuhou->id);
        $this->modgen()->create_card($kupuhou);
        $this->assertTrue(content::draft_has_changes($context, $kupuhou));
        content::discard_draft($context, $kupuhou);
        $this->assertFalse(content::draft_has_changes($context, $kupuhou));
    }

    /**
     * Automatic distractors exclude the card itself, equivalents, excluded cards, other pools and duplicate audio.
     *
     * @return void
     */
    public function test_distractor_candidates(): void {
        $this->resetAfterTest();
        [$kupuhou, $context] = $this->make_activity(['distractormode' => content::DISTRACTORS_AUTO]);
        $a = $this->modgen()->create_card($kupuhou, ['word' => 'a', 'pool' => 'kai']);
        $b = $this->modgen()->create_card($kupuhou, ['word' => 'b', 'pool' => 'kai']);
        $c = $this->modgen()->create_card($kupuhou, ['word' => 'c', 'pool' => 'kai', 'excludedistractor' => 1]);
        $d = $this->modgen()->create_card($kupuhou, ['word' => 'd', 'pool' => 'other']);
        $e = $this->modgen()->create_card($kupuhou, ['word' => 'e', 'pool' => 'kai', 'equivalents' => [(int) $a->stableid]]);
        $f = $this->modgen()->create_card($kupuhou, ['word' => 'f', 'pool' => 'KAI']);
        $cards = content::get_cards((int) $a->versionid);
        $candidates = content::distractor_candidates($context, $cards[$a->id], $cards, $kupuhou);
        $ids = array_map(fn($x) => (int) $x->stableid, $candidates);
        $this->assertContains((int) $b->stableid, $ids);
        $this->assertContains((int) $f->stableid, $ids);
        $this->assertNotContains((int) $a->stableid, $ids);
        $this->assertNotContains((int) $c->stableid, $ids);
        $this->assertNotContains((int) $d->stableid, $ids);
        $this->assertNotContains((int) $e->stableid, $ids, 'Equivalents work in both directions.');
        // A card without a group draws from every card.
        $g = $this->modgen()->create_card($kupuhou, ['word' => 'g']);
        $cards = content::get_cards((int) $a->versionid);
        $ids = array_map(fn($x) => (int) $x->stableid, content::distractor_candidates($context, $cards[$g->id], $cards, $kupuhou));
        $this->assertContains((int) $d->stableid, $ids);
        $this->assertContains((int) $b->stableid, $ids);
    }

    /**
     * Media content is checked by its bytes, not its name.
     *
     * @return void
     */
    public function test_media_sniffing(): void {
        $this->resetAfterTest();
        [$kupuhou, $context] = $this->make_activity();
        $card = $this->modgen()->create_card($kupuhou);
        $this->expectException(\moodle_exception::class);
        content::save_file_from_string($context, content::AREA_PRIMARY, (int) $card->id, '<?php echo 1; ?>');
    }

    /**
     * Duplicating and reordering cards.
     *
     * @return void
     */
    public function test_duplicate_and_move(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        [$kupuhou, $context] = $this->make_activity();
        $a = $this->modgen()->create_card($kupuhou, ['word' => 'tahi']);
        $b = $this->modgen()->create_card($kupuhou, ['word' => 'rua']);
        content::move_card((int) $b->id, -1);
        $words = array_column(array_values(content::get_cards((int) $a->versionid)), 'word');
        $this->assertSame(['rua', 'tahi'], $words);

        $copyid = content::duplicate_card($context, (int) $a->id);
        $copy = content::get_card($copyid);
        $this->assertNotEquals((int) $a->stableid, (int) $copy->stableid);
        $this->assertCount(3, content::get_options($copyid));
        $this->assertNotNull(content::get_file($context, content::AREA_IMAGE, $copyid));
    }

    /**
     * An ISO-BMFF ('ftyp') file is m4a only when its major brand is an audio brand; video and HEIC/HEIF/AVIF image
     * brands are refused.
     *
     * @return void
     */
    public function test_sniff_iso_bmff_brands(): void {
        foreach (['M4A ', 'M4B ', 'M4P ', 'F4A ', 'F4B '] as $brand) {
            $head = "\x00\x00\x00\x20ftyp" . $brand . "\x00\x00\x00\x00isom";
            $this->assertSame('m4a', content::sniff_media_type($head), $brand);
        }
        $refused = ['mp41', 'mp42', 'isom', 'avc1', 'qt  ', 'M4V ', 'heic', 'heix', 'hevc', 'mif1', 'msf1', 'avif'];
        foreach ($refused as $brand) {
            $head = "\x00\x00\x00\x20ftyp" . $brand . "\x00\x00\x00\x00M4A ";
            $this->assertNull(content::sniff_media_type($head), $brand);
        }
        // A file cut short after 'ftyp' is not m4a either.
        $this->assertNull(content::sniff_media_type("\x00\x00\x00\x20ftyp"));
    }

    /**
     * An MP4 box.
     *
     * @param string $type four-character type
     * @param string $content what is in it
     * @return string
     */
    private static function box(string $type, string $content = ''): string {
        return pack('N', strlen($content) + 8) . $type . $content;
    }

    /**
     * A small MP4 file with one track per handler type, its sound data before its tracks as phone recorders write it.
     *
     * @param string $brand major brand
     * @param string[] $handlers handler types: soun, vide
     * @return string
     */
    private static function mp4_file(string $brand, array $handlers): string {
        $tracks = '';
        foreach ($handlers as $handler) {
            $hdlr = self::box('hdlr', str_repeat("\0", 8) . $handler . str_repeat("\0", 13));
            $tracks .= self::box('trak', self::box('tkhd', str_repeat("\0", 84))
                . self::box('mdia', self::box('mdhd', str_repeat("\0", 24)) . $hdlr));
        }
        // The data box gives its length in 64 bits.
        $data = str_repeat('x', 40);
        return self::box('ftyp', $brand . "\0\0\2\0isommp42") . pack('N', 1) . 'mdat' . pack('J', strlen($data) + 16) . $data
            . self::box('moov', self::box('mvhd', str_repeat("\0", 100)) . $tracks);
    }

    /**
     * A sound-only MP4 of a general brand, as some phones record, is saved as a recording.
     *
     * @return void
     */
    public function test_audio_only_mp4_of_a_general_brand_is_accepted(): void {
        $this->resetAfterTest();
        [$kupuhou, $context] = $this->make_activity();
        $card = $this->modgen()->create_card($kupuhou);
        foreach (['isom', 'iso2', 'iso5', 'mp41', 'mp42', '3gp4'] as $brand) {
            $content = self::mp4_file($brand, ['soun']);
            $file = content::save_file_from_string($context, content::AREA_PRIMARY, (int) $card->id, $content);
            $this->assertSame('audio.m4a', $file->get_filename(), $brand);
            // The same content as a stored file: copied, classified by the importer and played in the page.
            $copy = content::save_file_from_stored_file($context, content::AREA_ALT, (int) $card->id, $file);
            $this->assertSame('audio.m4a', $copy->get_filename(), $brand);
            $this->assertSame(importer::KIND_AUDIO, importer::classify($file, 'voice.m4a'), $brand);
            $this->assertTrue(kupuhou_is_media($file, content::AREA_PRIMARY), $brand);
        }
    }

    /**
     * MP4 content that is not a whole, sound-only file.
     *
     * @return array
     */
    public static function refused_mp4_provider(): array {
        $good = self::mp4_file('isom', ['soun']);
        $moov = strpos($good, 'moov') - 4;
        return [
            'video with sound' => [self::mp4_file('isom', ['vide', 'soun'])],
            'sound listed first' => [self::mp4_file('mp42', ['soun', 'vide'])],
            'no track' => [self::mp4_file('isom', [])],
            'cut short' => [substr($good, 0, -10)],
            'a box longer than the file' => [substr_replace($good, pack('N', 0x7FFFFFFF), $moov, 4)],
            'a box shorter than its header' => [substr_replace($good, pack('N', 4), $moov, 4)],
            'too many boxes' => [self::box('ftyp', 'isom') . str_repeat(self::box('free'), 6000) . substr($good, $moov)],
            'photo brand' => [self::mp4_file('heic', ['soun'])],
        ];
    }

    /**
     * Videos, photos and damaged files are refused as recordings.
     *
     * @param string $content file bytes
     * @return void
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('refused_mp4_provider')]
    public function test_other_mp4_content_is_refused(string $content): void {
        $this->assertNull(content::sniff_string($content));
    }

    /**
     * A card's menu label is escaped, because formslib prints option texts as HTML.
     *
     * @return void
     */
    public function test_card_menu_label(): void {
        $card = (object) ['word' => 'Theo &amp; <b>', 'alttext' => ''];
        $this->assertSame('Theo &amp;amp; &lt;b&gt;', content::card_menu_label($card, 1));
        $card = (object) ['word' => '', 'alttext' => 'A "kiwi"'];
        $this->assertSame('A &quot;kiwi&quot;', content::card_menu_label($card, 2));
        $card = (object) ['word' => ' ', 'alttext' => ''];
        $this->assertSame(s(get_string('cardnumber', 'mod_kupuhou', 3)), content::card_menu_label($card, 3));
    }
}
