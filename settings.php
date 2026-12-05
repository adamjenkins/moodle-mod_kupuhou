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

/**
 * Site settings of mod_kupuhou: defaults for new activities, the default mascot and resource limits, and the
 * appearance of the learner screens on its own page.
 *
 * Defaults are copied into an activity when it is created, so changing one never changes an existing activity.
 *
 * @package    mod_kupuhou
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

use mod_kupuhou\local\appearance;

$ADMIN->add('modsettings', new admin_category(
    'modkupuhoufolder',
    new lang_string('pluginname', 'mod_kupuhou'),
    $module->is_enabled() === false
));
$settings = new admin_settingpage(
    $section,
    new lang_string('settings_general', 'mod_kupuhou'),
    'moodle/site:config',
    $module->is_enabled() === false
);

if ($ADMIN->fulltree) {
    $yesno = [0 => new lang_string('no'), 1 => new lang_string('yes')];

    $settings->add(new admin_setting_heading(
        'mod_kupuhou/defaultsheading',
        new lang_string('settings_defaults', 'mod_kupuhou'),
        new lang_string('settings_defaults_desc', 'mod_kupuhou')
    ));

    foreach (
        [
        'shufflecards' => 1,
        'shuffleoptions' => 1,
        'autoplay' => 1,
        'requirecorrect' => 1,
        'autoadvance' => 1,
        'showwordcards' => 0,
        'showwordsummary' => 0,
        'allowresume' => 1,
        'enablerevision' => 1,
        'showprogress' => 1,
        'textsupport' => 1,
        'fade' => 0,
        ] as $name => $default
    ) {
        $settings->add(new admin_setting_configselect(
            'mod_kupuhou/' . $name,
            new lang_string($name, 'mod_kupuhou'),
            new lang_string($name . '_help', 'mod_kupuhou'),
            $default,
            $yesno
        ));
    }

    $numbers = [];
    for ($i = 2; $i <= 6; $i++) {
        $numbers[$i] = $i;
    }
    $settings->add(new admin_setting_configselect(
        'mod_kupuhou/numoptions',
        new lang_string('numoptions', 'mod_kupuhou'),
        new lang_string('numoptions_help', 'mod_kupuhou'),
        3,
        $numbers
    ));

    $settings->add(new admin_setting_configselect(
        'mod_kupuhou/distractormode',
        new lang_string('distractormode', 'mod_kupuhou'),
        new lang_string('distractormode_help', 'mod_kupuhou'),
        0,
        [
            0 => new lang_string('distractormode_manual', 'mod_kupuhou'),
            1 => new lang_string('distractormode_auto', 'mod_kupuhou'),
        ]
    ));

    $settings->add(new admin_setting_configselect(
        'mod_kupuhou/correctsource',
        new lang_string('correctsource', 'mod_kupuhou'),
        new lang_string('correctsource_help', 'mod_kupuhou'),
        0,
        [
            0 => new lang_string('correctsource_primary', 'mod_kupuhou'),
            1 => new lang_string('correctsource_alt', 'mod_kupuhou'),
        ]
    ));

    $settings->add(new admin_setting_configtext(
        'mod_kupuhou/fadewidth',
        new lang_string('fadewidth', 'mod_kupuhou'),
        new lang_string('fadewidth_help', 'mod_kupuhou'),
        15,
        PARAM_INT
    ));

    $settings->add(new admin_setting_configselect(
        'mod_kupuhou/completionmode',
        new lang_string('completionmode', 'mod_kupuhou'),
        new lang_string('completionmode_desc', 'mod_kupuhou'),
        1,
        [
            0 => new lang_string('completionmode_none', 'mod_kupuhou'),
            1 => new lang_string('completionmode_allmatched', 'mod_kupuhou'),
            2 => new lang_string('completionmode_interacted', 'mod_kupuhou'),
            3 => new lang_string('completionmode_summary', 'mod_kupuhou'),
        ]
    ));

    $settings->add(new admin_setting_heading(
        'mod_kupuhou/featuresheading',
        new lang_string('settings_features', 'mod_kupuhou'),
        ''
    ));

    $settings->add(new admin_setting_configcheckbox(
        'mod_kupuhou/allowauto',
        new lang_string('allowauto', 'mod_kupuhou'),
        new lang_string('allowauto_desc', 'mod_kupuhou'),
        1
    ));

    $settings->add(new admin_setting_configselect(
        'mod_kupuhou/mascotmode',
        new lang_string('mascotmode', 'mod_kupuhou'),
        new lang_string('mascotmode_desc', 'mod_kupuhou'),
        0,
        [
            0 => new lang_string('mascotmode_none', 'mod_kupuhou'),
            1 => new lang_string('mascotmode_site', 'mod_kupuhou'),
            2 => new lang_string('mascotmode_own', 'mod_kupuhou'),
        ]
    ));

    $settings->add(new admin_setting_configstoredfile(
        'mod_kupuhou/defaultmascot',
        new lang_string('defaultmascot', 'mod_kupuhou'),
        new lang_string('defaultmascot_desc', 'mod_kupuhou'),
        'defaultmascot',
        0,
        ['maxfiles' => 1, 'accepted_types' => ['.png', '.jpg', '.jpeg', '.gif', '.webp']]
    ));

    $settings->add(new admin_setting_heading(
        'mod_kupuhou/limitsheading',
        new lang_string('settings_limits', 'mod_kupuhou'),
        new lang_string('settings_limits_desc', 'mod_kupuhou')
    ));

    $settings->add(new admin_setting_configtext(
        'mod_kupuhou/importmaxfiles',
        new lang_string('importmaxfiles', 'mod_kupuhou'),
        new lang_string('importmaxfiles_desc', 'mod_kupuhou'),
        700,
        PARAM_INT
    ));
    $settings->add(new admin_setting_configtext(
        'mod_kupuhou/importmaxcards',
        new lang_string('importmaxcards', 'mod_kupuhou'),
        new lang_string('importmaxcards_desc', 'mod_kupuhou'),
        200,
        PARAM_INT
    ));
    $settings->add(new admin_setting_configtext(
        'mod_kupuhou/importmaxmb',
        new lang_string('importmaxmb', 'mod_kupuhou'),
        new lang_string('importmaxmb_desc', 'mod_kupuhou'),
        512,
        PARAM_INT
    ));
}

$ADMIN->add('modkupuhoufolder', $settings);

$appearancepage = new admin_settingpage(
    'modkupuhouappearance',
    new lang_string('appearance', 'mod_kupuhou'),
    'moodle/site:config',
    $module->is_enabled() === false
);
if ($ADMIN->fulltree) {
    $appearancepage->add(new admin_setting_heading(
        'mod_kupuhou/appearancecoloursheading',
        new lang_string('appearancecolours', 'mod_kupuhou'),
        new lang_string('appearance_desc', 'mod_kupuhou')
    ));
    foreach (array_keys(appearance::COLOURS) as $key) {
        $appearancepage->add(new \mod_kupuhou\admin\setting_hexcolour(
            'mod_kupuhou/appearance_' . $key,
            new lang_string('colour_' . $key, 'mod_kupuhou'),
            new lang_string('colour_' . $key . '_help', 'mod_kupuhou'),
            ''
        ));
    }
    $appearancepage->add(new admin_setting_heading(
        'mod_kupuhou/appearanceimagesheading',
        new lang_string('appearanceimages', 'mod_kupuhou'),
        new lang_string('appearanceimages_desc', 'mod_kupuhou')
    ));
    foreach (appearance::IMAGES as $key) {
        $appearancepage->add(new admin_setting_configstoredfile(
            'mod_kupuhou/appearance_' . $key,
            new lang_string('image_' . $key, 'mod_kupuhou'),
            new lang_string('image_' . $key . '_desc', 'mod_kupuhou'),
            appearance::filearea($key),
            0,
            ['maxfiles' => 1, 'accepted_types' => appearance::ACCEPTED_TYPES]
        ));
    }
}
$ADMIN->add('modkupuhoufolder', $appearancepage);

// The pages are already added.
$settings = null;
