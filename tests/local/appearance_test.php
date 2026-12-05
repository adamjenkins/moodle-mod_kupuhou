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

use context_course;
use context_system;

/**
 * Tests for the appearance of the learner screens: course over site over built-in, images, reset and contrast.
 *
 * @package    mod_kupuhou
 * @category   test
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[\PHPUnit\Framework\Attributes\CoversClass(appearance::class)]
final class appearance_test extends \advanced_testcase {
    /** @var string A 1 x 1 PNG. */
    const PNG = "\x89PNG\r\n\x1A\n\0\0\0\rIHDR\0\0\0\x01\0\0\0\x01\x08\x06\0\0\0\x1F\x15\xC4\x89\0\0\0\rIDATx\x9Cc\xF8\x0F"
        . "\0\0\x01\x01\x01\0\x18\xDD\x8D\xB0\0\0\0\0IEND\xAEB\x60\x82";

    /**
     * Store an appearance image.
     *
     * @param int $contextid context
     * @param string $key image key
     * @param string $content file content
     * @param string $filename file name
     * @return void
     */
    private function store_image(int $contextid, string $key, string $content = self::PNG, string $filename = 'a.png'): void {
        get_file_storage()->create_file_from_string([
            'contextid' => $contextid,
            'component' => 'mod_kupuhou',
            'filearea' => appearance::filearea($key),
            'itemid' => 0,
            'filepath' => '/',
            'filename' => $filename,
        ], $content);
    }

    /**
     * Colours are accepted only as hex, and come out as #rrggbb.
     *
     * @return void
     */
    public function test_clean_colour(): void {
        $this->assertSame('#aabbcc', appearance::clean_colour('#ABC'));
        $this->assertSame('#1f7a5a', appearance::clean_colour(' #1F7A5A '));
        $this->assertNull(appearance::clean_colour('red'));
        $this->assertNull(appearance::clean_colour('#12345'));
        $this->assertNull(appearance::clean_colour('#123456; background: url(x)'));
        $this->assertNull(appearance::clean_colour(''));
    }

    /**
     * Each colour comes from the course, else the site, else the built-in look; one course never changes another.
     *
     * @return void
     */
    public function test_colour_precedence_and_course_isolation(): void {
        $this->resetAfterTest();
        $one = $this->getDataGenerator()->create_course(['summary' => '']);
        $two = $this->getDataGenerator()->create_course(['summary' => '']);

        $builtin = appearance::effective((int) $one->id)['colours'];
        $this->assertSame(['value' => '#1f7a5a', 'source' => appearance::SOURCE_BUILTIN], $builtin['primary']);
        $this->assertSame('', appearance::template_context((int) $one->id)['appearancestyle']);

        set_config('appearance_primary', '#224488', 'mod_kupuhou');
        set_config('appearance_progress', '#AA0000', 'mod_kupuhou');
        appearance::save_course_colours((int) $one->id, ['primary' => '#ffcc00', 'cardborder' => 'not a colour']);

        $first = appearance::effective((int) $one->id)['colours'];
        $this->assertSame(['value' => '#ffcc00', 'source' => appearance::SOURCE_COURSE], $first['primary']);
        $this->assertSame(['value' => '#aa0000', 'source' => appearance::SOURCE_SITE], $first['progress']);
        $this->assertSame(['value' => '#dfe5e8', 'source' => appearance::SOURCE_BUILTIN], $first['cardborder']);
        // Secondary, selected and correct follow the primary colour in force.
        $this->assertSame('#ffcc00', $first['secondary']['value']);
        $this->assertSame('#ffcc00', $first['correct']['value']);

        $second = appearance::effective((int) $two->id)['colours'];
        $this->assertSame(['value' => '#224488', 'source' => appearance::SOURCE_SITE], $second['primary']);

        $style = appearance::template_context((int) $one->id)['appearancestyle'];
        $this->assertStringContainsString('--kupuhou-primary: #ffcc00;', $style);
        $this->assertStringContainsString('--kupuhou-progress: #aa0000;', $style);
        $this->assertStringNotContainsString('--kupuhou-line', $style);
    }

    /**
     * Images: the course's over the site's; a file that is not really an image is ignored.
     *
     * @return void
     */
    public function test_images_precedence_and_invalid_files(): void {
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course(['summary' => '']);
        $coursecontext = context_course::instance($course->id);
        $systemcontext = context_system::instance();

        $icons = appearance::template_context((int) $course->id)['iconset'];
        $this->assertSame('', $icons['play']['url']);
        $this->assertTrue($icons['play']['play']);
        $this->assertFalse($icons['play']['preview']);

        $this->store_image($systemcontext->id, 'iconplay');
        $this->store_image($systemcontext->id, 'backgroundimage');
        $context = appearance::template_context((int) $course->id);
        $this->assertStringContainsString(
            '/' . $systemcontext->id . '/mod_kupuhou/appearance_iconplay/',
            $context['iconset']['play']['url']
        );
        $this->assertStringContainsString('--kupuhou-page-image: url("', $context['appearancestyle']);
        $this->assertTrue($context['hasbackground']);

        $this->store_image($coursecontext->id, 'iconplay');
        $images = appearance::effective((int) $course->id)['images'];
        $this->assertSame(appearance::SOURCE_COURSE, $images['iconplay']['source']);
        $this->assertStringContainsString('/' . $coursecontext->id . '/', $images['iconplay']['url']->out(false));

        // An HTML file named like an image is not used: the site's icon is.
        $this->store_image($coursecontext->id, 'iconsubmit', '<html><script>alert(1)</script></html>', 'evil.png');
        $this->store_image($systemcontext->id, 'iconsubmit');
        $images = appearance::effective((int) $course->id)['images'];
        $this->assertSame(appearance::SOURCE_SITE, $images['iconsubmit']['source']);
        $this->assertNull(appearance::find_image($coursecontext, 'iconsubmit'));
    }

    /**
     * Resetting a course removes its colours and images; deleting a course removes its row.
     *
     * @return void
     */
    public function test_reset_and_course_deletion(): void {
        global $DB;
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course(['summary' => '']);
        $other = $this->getDataGenerator()->create_course(['summary' => '']);
        $context = context_course::instance($course->id);
        appearance::save_course_colours((int) $course->id, ['primary' => '#000000']);
        appearance::save_course_colours((int) $other->id, ['primary' => '#111111']);
        $this->store_image($context->id, 'iconnext');

        appearance::reset_course((int) $course->id);
        $this->assertSame([], appearance::course_colours((int) $course->id));
        $this->assertNull(appearance::find_image($context, 'iconnext'));
        $this->assertSame(['primary' => '#111111'], appearance::course_colours((int) $other->id));

        delete_course($other, false);
        $this->assertFalse($DB->record_exists('kupuhou_appearance', ['courseid' => $other->id]));
    }

    /**
     * Low-contrast pairs are reported; the built-in look has none.
     *
     * @return void
     */
    public function test_contrast_warnings(): void {
        $this->resetAfterTest();
        $builtin = array_map(fn($colour) => $colour['value'], appearance::effective(0)['colours']);
        $this->assertSame([], appearance::contrast_warnings($builtin));

        $colours = array_merge($builtin, ['primary' => '#ffff00', 'buttontext' => '#ffffff']);
        $pairs = array_column(appearance::contrast_warnings($colours), 'pair');
        $this->assertContains('buttontext', $pairs);
        $this->assertEqualsWithDelta(21.0, appearance::contrast('#000000', '#ffffff'), 0.01);
    }

    /**
     * The site's colour settings take only hex colours or nothing.
     *
     * @return void
     */
    public function test_site_setting_accepts_only_hex(): void {
        $this->resetAfterTest();
        $setting = new \mod_kupuhou\admin\setting_hexcolour('mod_kupuhou/appearance_primary', 'Primary', '', '');
        $this->assertSame('', $setting->write_setting('#0A0'));
        $this->assertSame('#00aa00', get_config('mod_kupuhou', 'appearance_primary'));
        $this->assertNotSame('', $setting->write_setting('red'));
        $this->assertSame('#00aa00', get_config('mod_kupuhou', 'appearance_primary'));
        $this->assertSame('', $setting->write_setting(''));
        $this->assertSame('', get_config('mod_kupuhou', 'appearance_primary'));
    }

    /**
     * The course form builds, and takes only hex colours or nothing.
     *
     * @return void
     */
    public function test_course_form(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        $course = $this->getDataGenerator()->create_course(['summary' => '']);
        $form = new \mod_kupuhou\form\appearance_form(
            new \moodle_url('/mod/kupuhou/appearance.php', ['id' => $course->id]),
            ['inherited' => appearance::BUILTIN, 'courseid' => $course->id]
        );
        $errors = $form->validation(['colour_primary' => 'abc', 'colour_secondary' => '', 'colour_correct' => 'green'], []);
        $this->assertArrayNotHasKey('colour_primary', $errors);
        $this->assertArrayNotHasKey('colour_secondary', $errors);
        $this->assertSame(get_string('errorcolour', 'mod_kupuhou'), $errors['colour_correct']);
    }

    /**
     * Choices are labelled with the Māori vowels and then Wh.
     *
     * @return void
     */
    public function test_choice_labels(): void {
        $this->assertSame(['A', 'E', 'I', 'O', 'U', 'Wh'], content::choice_labels());
    }
}
