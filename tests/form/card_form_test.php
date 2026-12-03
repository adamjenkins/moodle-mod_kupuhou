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

namespace mod_kupuhou\form;

use mod_kupuhou\local\content;

/**
 * Tests for the card form: the Automatic choice mode follows the site's "Allow automatic distractors" setting.
 *
 * @package    mod_kupuhou
 * @category   test
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[\PHPUnit\Framework\Attributes\CoversClass(card_form::class)]
final class card_form_test extends \advanced_testcase {
    /**
     * Automatic is offered and accepted only when allowed.
     *
     * @return void
     */
    public function test_automatic_mode_follows_allowauto(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        $url = new \moodle_url('/mod/kupuhou/card.php');
        $data = ['cardmode' => content::MODE_AUTO, 'correctslot' => -1, 'fadewidth' => '', 'cardkey' => ''];

        $allowed = new card_form($url, ['cards' => [], 'takenkeys' => [], 'allowauto' => true]);
        $this->assertArrayHasKey(content::MODE_AUTO, $this->mode_options($allowed));
        $this->assertArrayNotHasKey('cardmode', $allowed->validation($data, []));

        $refused = new card_form($url, ['cards' => [], 'takenkeys' => [], 'allowauto' => false]);
        $this->assertArrayNotHasKey(content::MODE_AUTO, $this->mode_options($refused));
        $this->assertArrayHasKey(content::MODE_MANUAL, $this->mode_options($refused));
        $errors = $refused->validation($data, []);
        $this->assertSame(get_string('errorautonotallowed', 'mod_kupuhou'), $errors['cardmode']);
        $this->assertArrayNotHasKey('cardmode', $refused->validation(['cardmode' => content::MODE_MANUAL] + $data, []));

        // Without the custom data the site setting decides.
        set_config('allowauto', 0, 'mod_kupuhou');
        $default = new card_form($url, ['cards' => [], 'takenkeys' => []]);
        $this->assertArrayNotHasKey(content::MODE_AUTO, $this->mode_options($default));
    }

    /**
     * The values of the form's choice-mode menu.
     *
     * @param card_form $form form
     * @return array value => label
     */
    private function mode_options(card_form $form): array {
        $options = [];
        $mform = (new \ReflectionProperty($form, '_form'))->getValue($form);
        foreach ($mform->getElement('cardmode')->_options as $option) {
            $options[(int) $option['attr']['value']] = $option['text'];
        }
        return $options;
    }
}
