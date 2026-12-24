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

use context;
use context_course;
use context_system;
use moodle_url;
use stored_file;

/**
 * The look of the learner screens: colours, a background image and icons.
 *
 * Each value is taken from the course's own appearance, else from the site's appearance settings, else the plugin's
 * built-in look. Colours are stored as #rrggbb. Images are raster images (PNG, JPEG, GIF, WebP) in file areas named
 * "appearance_<key>", item 0: in the system context for the site, in the course context for a course. A file that is
 * not really one of those image types is ignored, so the next level is used.
 *
 * @package    mod_kupuhou
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class appearance {
    /** @var string[] colour key => the CSS custom property it sets. */
    const COLOURS = [
        'background' => '--kupuhou-page-bg',
        'primary' => '--kupuhou-primary',
        'secondary' => '--kupuhou-secondary',
        'buttontext' => '--kupuhou-button-text',
        'cardbackground' => '--kupuhou-surface',
        'cardborder' => '--kupuhou-line',
        'progress' => '--kupuhou-progress',
        'selected' => '--kupuhou-selected',
        'correct' => '--kupuhou-correct',
        'incorrect' => '--kupuhou-incorrect',
    ];

    /** @var string[] The built-in colours (styles.css); '' = none. */
    const BUILTIN = [
        'background' => '',
        'primary' => '#1f7a5a',
        'secondary' => '#1f7a5a',
        'buttontext' => '#ffffff',
        'cardbackground' => '#ffffff',
        'cardborder' => '#dfe5e8',
        'progress' => '#19a476',
        'selected' => '#1f7a5a',
        'correct' => '#1f7a5a',
        'incorrect' => '#8a4b00',
    ];

    /** @var string[] Colours that follow the primary colour unless they are set. */
    const FOLLOW_PRIMARY = ['secondary', 'selected', 'correct'];

    /** @var string[] Image keys: the background and the icons. */
    const IMAGES = ['backgroundimage', 'iconplay', 'iconsubmit', 'iconprevious', 'iconnext', 'iconexit', 'iconcorrect',
        'iconincorrect'];

    /** @var string[] File types accepted for an appearance image. */
    const ACCEPTED_TYPES = ['.png', '.jpg', '.jpeg', '.gif', '.webp'];

    /** @var string The text colour of the learner screens (styles.css), for the contrast checks. */
    const INK = '#12374a';

    /** @var string Source of a value: the course. */
    const SOURCE_COURSE = 'course';
    /** @var string Source of a value: the site settings. */
    const SOURCE_SITE = 'site';
    /** @var string Source of a value: the plugin's built-in look. */
    const SOURCE_BUILTIN = 'builtin';

    /**
     * The file area of an image key.
     *
     * @param string $key image key
     * @return string
     */
    public static function filearea(string $key): string {
        return 'appearance_' . $key;
    }

    /**
     * The image key of a file area, or null when the area is not an appearance area.
     *
     * @param string $filearea file area
     * @return string|null
     */
    public static function image_key(string $filearea): ?string {
        if (strpos($filearea, 'appearance_') !== 0) {
            return null;
        }
        $key = substr($filearea, strlen('appearance_'));
        return in_array($key, self::IMAGES, true) ? $key : null;
    }

    /**
     * A colour as #rrggbb in lower case, or null when the text is not a hex colour (#rgb or #rrggbb).
     *
     * @param string|null $value text
     * @return string|null
     */
    public static function clean_colour(?string $value): ?string {
        $value = strtolower(trim((string) $value));
        if (preg_match('/^#([0-9a-f])([0-9a-f])([0-9a-f])$/', $value, $m)) {
            return '#' . $m[1] . $m[1] . $m[2] . $m[2] . $m[3] . $m[3];
        }
        return preg_match('/^#[0-9a-f]{6}$/', $value) ? $value : null;
    }

    /**
     * The site's appearance colours: key => #rrggbb, only those an administrator set.
     *
     * @return string[]
     */
    public static function site_colours(): array {
        $colours = [];
        foreach (array_keys(self::COLOURS) as $key) {
            $colour = self::clean_colour((string) get_config('mod_kupuhou', 'appearance_' . $key));
            if ($colour !== null) {
                $colours[$key] = $colour;
            }
        }
        return $colours;
    }

    /**
     * A course's own colours: key => #rrggbb, only those the course overrides.
     *
     * @param int $courseid course id
     * @return string[]
     */
    public static function course_colours(int $courseid): array {
        global $DB;
        $stored = $DB->get_field('kupuhou_appearance', 'colours', ['courseid' => $courseid]);
        $decoded = $stored ? json_decode((string) $stored, true) : [];
        $colours = [];
        foreach (array_keys(self::COLOURS) as $key) {
            $colour = self::clean_colour(isset($decoded[$key]) && is_string($decoded[$key]) ? $decoded[$key] : '');
            if ($colour !== null) {
                $colours[$key] = $colour;
            }
        }
        return $colours;
    }

    /**
     * Whether a course has set anything of its own: a colour or an image.
     *
     * @param int $courseid course id
     * @return bool
     */
    public static function course_has_own(int $courseid): bool {
        if (self::course_colours($courseid)) {
            return true;
        }
        $context = context_course::instance($courseid);
        foreach (self::IMAGES as $key) {
            if (!get_file_storage()->is_area_empty($context->id, 'mod_kupuhou', self::filearea($key), 0)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Save a course's own colours; an empty or invalid value means "inherit".
     *
     * @param int $courseid course id
     * @param array $colours key => text
     * @return void
     */
    public static function save_course_colours(int $courseid, array $colours): void {
        global $DB;
        $clean = [];
        foreach (array_keys(self::COLOURS) as $key) {
            $colour = self::clean_colour(isset($colours[$key]) ? (string) $colours[$key] : '');
            if ($colour !== null) {
                $clean[$key] = $colour;
            }
        }
        $record = $DB->get_record('kupuhou_appearance', ['courseid' => $courseid]);
        $json = json_encode((object) $clean);
        if ($record) {
            $DB->update_record('kupuhou_appearance', (object) ['id' => $record->id, 'colours' => $json,
                'timemodified' => time()]);
        } else {
            $DB->insert_record('kupuhou_appearance', (object) ['courseid' => $courseid, 'colours' => $json,
                'timemodified' => time()]);
        }
    }

    /**
     * Remove everything a course set, so it uses the site's appearance again.
     *
     * @param int $courseid course id
     * @return void
     */
    public static function reset_course(int $courseid): void {
        global $DB;
        $DB->delete_records('kupuhou_appearance', ['courseid' => $courseid]);
        $context = context_course::instance($courseid, IGNORE_MISSING);
        if ($context) {
            $fs = get_file_storage();
            foreach (self::IMAGES as $key) {
                $fs->delete_area_files($context->id, 'mod_kupuhou', self::filearea($key));
            }
        }
    }

    /**
     * Delete a course's row when the course is deleted (its files go with its context).
     *
     * @param \core\event\course_deleted $event the event
     * @return void
     */
    public static function course_deleted(\core\event\course_deleted $event): void {
        global $DB;
        $DB->delete_records('kupuhou_appearance', ['courseid' => $event->objectid]);
    }

    /**
     * The image of a key stored in a context, when it is really an accepted image.
     *
     * @param context $context system or course context
     * @param string $key image key
     * @return stored_file|null
     */
    public static function find_image(context $context, string $key): ?stored_file {
        $files = get_file_storage()->get_area_files(
            $context->id,
            'mod_kupuhou',
            self::filearea($key),
            0,
            'sortorder DESC, id ASC',
            false
        );
        foreach ($files as $file) {
            return self::is_image($file) ? $file : null;
        }
        return null;
    }

    /**
     * Whether a stored file is an accepted image: by its name and by its content.
     *
     * @param stored_file $file file
     * @return bool
     */
    public static function is_image(stored_file $file): bool {
        $ext = strtolower(pathinfo($file->get_filename(), PATHINFO_EXTENSION));
        $ext = $ext === 'jpeg' ? 'jpg' : $ext;
        if (!in_array($ext, content::IMAGE_TYPES, true)) {
            return false;
        }
        return in_array(content::sniff_media_type(content::read_head($file)), content::IMAGE_TYPES, true);
    }

    /**
     * The URL an appearance image is served at. The item id in the URL is the file's time, so a replaced image gets
     * a new URL; the server ignores it.
     *
     * @param stored_file $file file
     * @return moodle_url
     */
    public static function image_url(stored_file $file): moodle_url {
        return moodle_url::make_pluginfile_url(
            $file->get_contextid(),
            'mod_kupuhou',
            $file->get_filearea(),
            (int) $file->get_timemodified(),
            '/',
            $file->get_filename()
        );
    }

    /**
     * The appearance in force for a course, with where each value comes from.
     *
     * @param int $courseid course id (0 or the site course for the site's appearance alone)
     * @return array ['colours' => key => ['value' => string, 'source' => string],
     *      'images' => key => ['url' => moodle_url|null, 'source' => string]]
     */
    public static function effective(int $courseid): array {
        $course = [];
        $coursecontext = null;
        if ($courseid && $courseid != SITEID) {
            $course = self::course_colours($courseid);
            $coursecontext = context_course::instance($courseid, IGNORE_MISSING);
        }
        $site = self::site_colours();
        $result = ['colours' => [], 'images' => []];
        foreach (self::BUILTIN as $key => $builtin) {
            if (isset($course[$key])) {
                $result['colours'][$key] = ['value' => $course[$key], 'source' => self::SOURCE_COURSE];
            } else if (isset($site[$key])) {
                $result['colours'][$key] = ['value' => $site[$key], 'source' => self::SOURCE_SITE];
            } else {
                $result['colours'][$key] = ['value' => $builtin, 'source' => self::SOURCE_BUILTIN];
            }
        }
        // Unless they are set, these follow the primary colour (styles.css does the same).
        foreach (self::FOLLOW_PRIMARY as $key) {
            if ($result['colours'][$key]['source'] === self::SOURCE_BUILTIN) {
                $result['colours'][$key]['value'] = $result['colours']['primary']['value'];
            }
        }
        $systemcontext = context_system::instance();
        foreach (self::IMAGES as $key) {
            $file = $coursecontext ? self::find_image($coursecontext, $key) : null;
            $source = self::SOURCE_COURSE;
            if (!$file) {
                $file = self::find_image($systemcontext, $key);
                $source = self::SOURCE_SITE;
            }
            $result['images'][$key] = $file
                ? ['url' => self::image_url($file), 'source' => $source]
                : ['url' => null, 'source' => self::SOURCE_BUILTIN];
        }
        return $result;
    }

    /**
     * What the learner templates need: an inline style of CSS custom properties and the custom icon URLs.
     *
     * Only values that differ from the built-in look are written, so a site with no appearance settings renders
     * exactly as before.
     *
     * @param int $courseid course id
     * @return array ['appearancestyle' => string, 'hasbackground' => bool, 'icons' => key => url string or '']
     */
    public static function template_context(int $courseid): array {
        $effective = self::effective($courseid);
        $style = [];
        foreach ($effective['colours'] as $key => $colour) {
            if ($colour['source'] !== self::SOURCE_BUILTIN) {
                $style[] = self::COLOURS[$key] . ': ' . $colour['value'] . ';';
            }
        }
        $background = $effective['images']['backgroundimage']['url'];
        if ($background) {
            // Characters that could end the CSS string or the declaration are percent-encoded.
            $url = strtr($background->out(false), ['"' => '%22', "'" => '%27', '(' => '%28', ')' => '%29',
                '\\' => '%5C', ';' => '%3B', ' ' => '%20', "\n" => '', "\r" => '']);
            $style[] = '--kupuhou-page-image: url("' . $url . '");';
        }
        $icons = [];
        foreach (self::IMAGES as $key) {
            if (strpos($key, 'icon') === 0) {
                $url = $effective['images'][$key]['url'];
                $icons[substr($key, 4)] = $url ? $url->out(false) : '';
            }
        }
        return [
            'appearancestyle' => implode(' ', $style),
            'hasbackground' => $background !== null || $effective['colours']['background']['source'] !== self::SOURCE_BUILTIN,
            'iconset' => self::iconset($icons),
        ];
    }

    /**
     * The context of every icon the learner screens use, for the mod_kupuhou/icon template.
     *
     * @param array $icons name => custom image URL or '' (play, submit, previous, next, exit, correct, incorrect)
     * @return array name => ['url' => string, name => true, every other name => false]
     */
    public static function iconset(array $icons): array {
        $names = ['play', 'submit', 'previous', 'next', 'finish', 'exit', 'correct', 'incorrect', 'preview', 'revision',
            'start', 'replay', 'home'];
        // Every name is set, so a key of the same name in an outer template context is never picked up.
        $none = array_fill_keys($names, false);
        $set = [];
        foreach ($names as $name) {
            $set[$name] = ['url' => (string) ($icons[$name] ?? ''), $name => true] + $none;
        }
        return $set;
    }

    /**
     * The colour pairs of an appearance whose contrast is below WCAG AA for text (4.5:1).
     *
     * @param array $colours key => #rrggbb (the effective values)
     * @return array of ['pair' => string key of the warning, 'ratio' => float]
     */
    public static function contrast_warnings(array $colours): array {
        $pairs = [
            'buttontext' => ['buttontext', 'primary'],
            'secondary' => ['secondary', 'cardbackground'],
            'cardtext' => [null, 'cardbackground'],
            'correct' => ['correct', 'cardbackground'],
            'incorrect' => ['incorrect', 'cardbackground'],
        ];
        $warnings = [];
        foreach ($pairs as $name => [$fore, $back]) {
            $foreground = $fore === null ? self::INK : ($colours[$fore] ?? '');
            $background = $colours[$back] ?? '';
            if ($foreground === '' || $background === '') {
                continue;
            }
            $ratio = self::contrast($foreground, $background);
            if ($ratio < 4.5) {
                $warnings[] = ['pair' => $name, 'ratio' => round($ratio, 1)];
            }
        }
        return $warnings;
    }

    /**
     * The WCAG contrast ratio of two #rrggbb colours.
     *
     * @param string $first colour
     * @param string $second colour
     * @return float from 1 to 21
     */
    public static function contrast(string $first, string $second): float {
        $l1 = self::luminance($first);
        $l2 = self::luminance($second);
        return (max($l1, $l2) + 0.05) / (min($l1, $l2) + 0.05);
    }

    /**
     * The WCAG relative luminance of a #rrggbb colour.
     *
     * @param string $colour colour
     * @return float
     */
    private static function luminance(string $colour): float {
        $colour = self::clean_colour($colour) ?? '#000000';
        $channels = [];
        foreach ([1, 3, 5] as $offset) {
            $value = hexdec(substr($colour, $offset, 2)) / 255;
            $channels[] = $value <= 0.03928 ? $value / 12.92 : (($value + 0.055) / 1.055) ** 2.4;
        }
        return 0.2126 * $channels[0] + 0.7152 * $channels[1] + 0.0722 * $channels[2];
    }
}
