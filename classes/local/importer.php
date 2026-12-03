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
use moodle_exception;
use stdClass;
use stored_file;

/**
 * Bulk import of cards from a ZIP or many loose images and audio files.
 *
 * The import runs in steps, and nothing is written to the activity before the last:
 *
 * 1. {@see self::stage()} copies the uploaded files (unpacking ZIPs after checking every entry, sanitising
 *    paths, checking the caps and the content types) into a fresh draft area of the current user, the "stage".
 * 2. {@see self::build_plan()} reads the stage and builds a plan: from `slides.csv` when there is one
 *    ({@see self::parse_manifest()}), otherwise by file names ({@see self::group_by_filenames()}). An unusable
 *    manifest is an error of the plan: the import never falls back to file names then. The plan is a pure
 *    function of the stage, so the review page and the confirm request build the same plan.
 * 3. {@see self::apply_choices()} applies the teacher's corrections from the review page, and
 *    {@see self::check()} works out the blocking errors and warnings of every card against the draft (missing
 *    primary recording, no correct option, duplicate ids, an id that matches an existing card ...).
 * 4. {@see self::apply()} writes the included cards into the DRAFT version in one transaction and deletes the
 *    stage. Nothing is published by an import.
 *
 * File-name convention (no manifest): `01.jpg` is a card; `01-prompt.mp3` is its primary recording;
 * `01-a.mp3`, `01-b.mp3` ... are its secondary options in natural order of the part after the image name and a
 * separator (`-`, `_`, space or `.`); the correct clip ends in `-correct` or `_x` before the extension
 * (`01-b-correct.mp3`, `01-b_x.mp3`). Files in sub-folders group only with files in the same folder.
 *
 * Manifest (`slides.csv`, first row = column names, comma, semicolon or tab separated, UTF-8 with or without
 * BOM): see {@see self::KNOWN_COLUMNS}. Paths are relative to the manifest.
 *
 * Adapted from the importer of mod_whakaharatau (same author).
 *
 * @package    mod_kupuhou
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class importer {
    /** @var string File name of the manifest (case-insensitive). */
    const MANIFEST = 'slides.csv';
    /** @var int Default most files one import may stage (after unpacking). */
    const DEFAULT_MAX_FILES = 700;
    /** @var int Default most cards one import may create. */
    const DEFAULT_MAX_CARDS = 200;
    /** @var int Default most megabytes all staged files may take together (after unpacking). */
    const DEFAULT_MAX_MB = 512;
    /** @var int Largest accepted manifest. */
    const MAX_MANIFEST_BYTES = 1048576;
    /** @var int Highest accepted expansion ratio of a ZIP entry larger than {@see self::RATIO_MIN_BYTES}. */
    const MAX_RATIO = 100;
    /** @var int Entries smaller than this are not checked for their expansion ratio. */
    const RATIO_MIN_BYTES = 1048576;
    /** @var string Plan source: built from slides.csv. */
    const SOURCE_MANIFEST = 'manifest';
    /** @var string Plan source: built from file names. */
    const SOURCE_FILENAMES = 'filenames';
    /** @var string Kind of a staged file: image. */
    const KIND_IMAGE = 'image';
    /** @var string Kind of a staged file: audio. */
    const KIND_AUDIO = 'audio';
    /** @var string Kind of a staged file: the manifest. */
    const KIND_MANIFEST = 'manifest';
    /** @var string[] Suffixes (before the extension) that mark the correct clip, lower case. */
    const CORRECT_MARKERS = ['-correct', '_correct', '_x'];
    /** @var string Option label that makes a clip the card's primary recording. */
    const PROMPT_LABEL = 'prompt';
    /** @var string[] Extensions of archives that are never unpacked when found inside a ZIP. */
    const ARCHIVE_EXTENSIONS = ['zip', 'rar', '7z', 'tar', 'gz', 'tgz', 'bz2', 'xz', 'jar', 'mbz', 'cab'];

    /** @var string Card mode in a plan: follow the activity. */
    const MODE_FOLLOW = 'follow';
    /** @var string Card mode in a plan: manual options. */
    const MODE_MANUAL = 'manual';
    /** @var string Card mode in a plan: automatic distractors. */
    const MODE_AUTO = 'auto';
    /** @var string Card mode in a plan: the row asks for automatic mode and has manual options; teacher decides. */
    const MODE_CONFLICT = 'conflict';

    /** @var string What to do with an existing card that has the same id: update it (keeps its stable id). */
    const MATCH_UPDATE = 'update';
    /** @var string What to do with an existing card that has the same id: add the row as a new card. */
    const MATCH_NEW = 'new';
    /** @var string What to do with an existing card that has the same id: skip the row. */
    const MATCH_SKIP = 'skip';

    /** @var string[] Manifest columns this importer understands (audioN and transcriptN are matched by pattern). */
    const KNOWN_COLUMNS = ['id', 'word', 'image', 'alt', 'alttext', 'decorative', 'prompt', 'promptlang', 'promptaudio',
        'correct', 'fade', 'fadewidth', 'primarytranscript', 'translation', 'notes', 'mode', 'correctaudio', 'pool',
        'excludedistractor', 'sameas'];

    /** @var array Card field => manifest column that sets it (used to keep old values when updating a card). */
    const FIELD_COLUMNS = [
        'word' => 'word',
        'alttext' => 'alt',
        'decorative' => 'decorative',
        'prompt' => 'prompt',
        'promptlang' => 'promptlang',
        'fade' => 'fade',
        'fadewidth' => 'fadewidth',
        'primarytranscript' => 'primarytranscript',
        'translation' => 'translation',
        'notes' => 'notes',
        'pool' => 'pool',
        'excludedistractor' => 'excludedistractor',
        'cardmode' => 'mode',
        'correctsource' => 'correctaudio',
    ];

    // Limits.

    /**
     * Most files one import may stage (site setting importmaxfiles).
     *
     * @return int
     */
    public static function max_files(): int {
        $value = (int) get_config('mod_kupuhou', 'importmaxfiles');
        return $value > 0 ? $value : self::DEFAULT_MAX_FILES;
    }

    /**
     * Most cards one import may create (site setting importmaxcards).
     *
     * @return int
     */
    public static function max_cards(): int {
        $value = (int) get_config('mod_kupuhou', 'importmaxcards');
        return $value > 0 ? $value : self::DEFAULT_MAX_CARDS;
    }

    /**
     * Most bytes all staged files may take together after unpacking (site setting importmaxmb).
     *
     * @return int
     */
    public static function max_total_bytes(): int {
        $value = (int) get_config('mod_kupuhou', 'importmaxmb');
        return ($value > 0 ? $value : self::DEFAULT_MAX_MB) * 1048576;
    }

    /**
     * The limits as a lang string argument.
     *
     * @return stdClass files, cards, options, size
     */
    public static function limits(): stdClass {
        return (object) [
            'files' => self::max_files(),
            'cards' => self::max_cards(),
            'options' => content::MAX_OPTIONS,
            'minoptions' => content::MIN_OPTIONS,
            'size' => display_size(self::max_total_bytes()),
        ];
    }

    // Step 1: staging.

    /**
     * Copy the files of an upload draft area into a new stage draft area of the current user.
     *
     * ZIPs are unpacked after every entry was checked: an absolute path, a ".." folder, a link, a control
     * character or a suspicious expansion ratio refuses the whole ZIP. An archive inside a ZIP is refused, not
     * unpacked. Every path is sanitised: no empty, "." or ".." parts, no hidden files, no `__MACOSX` folders.
     * Each file must be an accepted image or audio type by content, or the manifest. The upload area is
     * deleted afterwards.
     *
     * @param int $uploaddraftid draft item id of the import form's file manager
     * @param int $maxbytes largest accepted single file (0 = no limit beyond the caps)
     * @return array ['draftitemid' => stage draft item id, 'rejected' => [['name' => string, 'reason' => lang key]],
     *      'errors' => [lang keys of problems with the whole upload; the caller discards the stage when any]]
     */
    public static function stage(int $uploaddraftid, int $maxbytes = 0): array {
        global $USER;
        $fs = get_file_storage();
        $usercontext = context_user::instance($USER->id);
        $stageid = file_get_unused_draft_itemid();
        $state = (object) [
            'stageid' => $stageid,
            'usercontextid' => $usercontext->id,
            'maxbytes' => $maxbytes,
            'maxfiles' => self::max_files(),
            'maxtotal' => self::max_total_bytes(),
            'count' => 0,
            'bytes' => 0,
            'seen' => [],
            'rejected' => [],
            'errors' => [],
        ];
        $packer = get_file_packer('application/zip');

        $uploads = $fs->get_area_files($usercontext->id, 'user', 'draft', $uploaddraftid, 'filepath, filename', false);
        foreach ($uploads as $upload) {
            if (self::is_zip($upload)) {
                self::stage_zip($upload, $packer, $state);
                continue;
            }
            self::stage_file($upload, ltrim($upload->get_filepath(), '/') . $upload->get_filename(), $state, false);
        }
        $fs->delete_area_files($usercontext->id, 'user', 'draft', $uploaddraftid);
        if (!$state->errors && $state->count === 0) {
            $state->errors[] = 'importstage_nofiles';
        }

        return [
            'draftitemid' => $stageid,
            'rejected' => $state->rejected,
            'errors' => array_values(array_unique($state->errors)),
        ];
    }

    /**
     * Check and unpack one uploaded ZIP into the stage.
     *
     * @param stored_file $zip the uploaded ZIP
     * @param \file_packer $packer zip packer
     * @param stdClass $state staging state (see stage())
     * @return void
     */
    private static function stage_zip(stored_file $zip, \file_packer $packer, stdClass $state): void {
        global $USER;
        $entries = self::inspect_zip($zip);
        if ($entries === null) {
            $state->rejected[] = ['name' => $zip->get_filename(), 'reason' => 'importrej_badzip'];
            return;
        }
        // Check every entry and the claimed sizes before extracting anything (zip slip, links, zip bombs).
        $files = 0;
        $bytes = 0;
        $unsafe = false;
        $toobig = false;
        foreach ($entries as $entry) {
            $shown = clean_param(str_replace('\\', '/', $entry['name']), PARAM_PATH);
            if (self::unsafe_entry_name($entry['name'])) {
                $state->rejected[] = ['name' => $shown, 'reason' => 'importrej_unsafepath'];
                $unsafe = true;
                continue;
            }
            if ($entry['symlink']) {
                $state->rejected[] = ['name' => $shown, 'reason' => 'importrej_symlink'];
                $unsafe = true;
                continue;
            }
            if ($entry['dir']) {
                continue;
            }
            if (
                ($entry['size'] > 0 && $entry['compsize'] <= 0)
                || ($entry['size'] > self::RATIO_MIN_BYTES && $entry['size'] > $entry['compsize'] * self::MAX_RATIO)
            ) {
                $state->rejected[] = ['name' => $shown, 'reason' => 'importrej_zipbomb'];
                $unsafe = true;
                continue;
            }
            $files++;
            $bytes += $entry['size'];
            if ($state->maxbytes > 0 && $entry['size'] > $state->maxbytes) {
                $state->rejected[] = ['name' => $shown, 'reason' => 'importrej_filetoolarge'];
                $toobig = true;
            }
        }
        if ($unsafe) {
            $state->rejected[] = ['name' => $zip->get_filename(), 'reason' => 'importrej_unsafezip'];
            $state->errors[] = 'importstage_unsafezip';
            return;
        }
        if ($toobig) {
            $state->rejected[] = ['name' => $zip->get_filename(), 'reason' => 'importrej_zipbigfile'];
            return;
        }
        if ($state->count + $files > $state->maxfiles) {
            $state->rejected[] = ['name' => $zip->get_filename(), 'reason' => 'importrej_toomanyfiles'];
            $state->errors[] = 'importstage_toomanyfiles';
            return;
        }
        if ($state->bytes + $bytes > $state->maxtotal) {
            $state->rejected[] = ['name' => $zip->get_filename(), 'reason' => 'importrej_toolarge'];
            $state->errors[] = 'importstage_toolarge';
            return;
        }

        $fs = get_file_storage();
        $tempid = file_get_unused_draft_itemid();
        // The packer cleans every entry name (PARAM_PATH) and checks the real against the claimed sizes.
        $result = $zip->extract_to_storage($packer, $state->usercontextid, 'user', 'draft', $tempid, '/', $USER->id);
        if ($result === false) {
            $state->rejected[] = ['name' => $zip->get_filename(), 'reason' => 'importrej_badzip'];
        } else {
            foreach ($result as $name => $status) {
                if ($status !== true) {
                    $state->rejected[] = ['name' => clean_param((string) $name, PARAM_PATH), 'reason' => 'importrej_badzip'];
                }
            }
            $extracted = $fs->get_area_files($state->usercontextid, 'user', 'draft', $tempid, 'filepath, filename', false);
            foreach ($extracted as $file) {
                self::stage_file($file, ltrim($file->get_filepath(), '/') . $file->get_filename(), $state, true);
            }
        }
        $fs->delete_area_files($state->usercontextid, 'user', 'draft', $tempid);
    }

    /**
     * The entries of a ZIP as stored (raw names, sizes, link flag), without extracting anything.
     *
     * @param stored_file $zip the ZIP
     * @return array|null [['name', 'dir', 'size', 'compsize', 'symlink']], or null when it cannot be read
     */
    private static function inspect_zip(stored_file $zip): ?array {
        if (!class_exists('\ZipArchive')) {
            return null;
        }
        $path = make_request_directory() . '/inspect.zip';
        if (!$zip->copy_content_to($path)) {
            return null;
        }
        $archive = new \ZipArchive();
        if ($archive->open($path) !== true) {
            @unlink($path);
            return null;
        }
        $entries = [];
        for ($i = 0; $i < $archive->numFiles; $i++) {
            $stat = $archive->statIndex($i, \ZipArchive::FL_ENC_RAW);
            if ($stat === false) {
                $archive->close();
                @unlink($path);
                return null;
            }
            $name = (string) $stat['name'];
            $opsys = 0;
            $attr = 0;
            $archive->getExternalAttributesIndex($i, $opsys, $attr);
            $filetype = ($attr >> 16) & 0170000;
            $entries[] = [
                'name' => $name,
                'dir' => $name !== '' && substr($name, -1) === '/',
                'size' => (int) $stat['size'],
                'compsize' => (int) $stat['comp_size'],
                'symlink' => $opsys === \ZipArchive::OPSYS_UNIX && $filetype === 0120000,
            ];
        }
        $archive->close();
        @unlink($path);
        return $entries;
    }

    /**
     * Whether a raw ZIP entry name is unsafe: absolute, with a drive letter, a ".." part or control characters.
     *
     * @param string $name raw entry name
     * @return bool
     */
    public static function unsafe_entry_name(string $name): bool {
        if ($name === '' || preg_match('/[\x00-\x1F\x7F]/', $name)) {
            return true;
        }
        $name = str_replace('\\', '/', $name);
        if ($name[0] === '/' || preg_match('~^[A-Za-z]:~', $name)) {
            return true;
        }
        foreach (explode('/', $name) as $part) {
            if (trim($part) === '..') {
                return true;
            }
        }
        return false;
    }

    /**
     * Copy one file into the stage after the path, cap and content checks.
     *
     * @param stored_file $file source file
     * @param string $relpath its path relative to the upload or ZIP root
     * @param stdClass $state staging state (see stage())
     * @param bool $fromzip the file was unpacked from a ZIP (archives in it are refused)
     * @return void
     */
    private static function stage_file(stored_file $file, string $relpath, stdClass $state, bool $fromzip): void {
        $relpath = self::sanitise_path($relpath);
        if ($relpath === null) {
            // Hidden file, system folder or an unusable name: silently ignored.
            return;
        }
        if ($fromzip && (self::is_zip($file) || in_array(self::extension($relpath), self::ARCHIVE_EXTENSIONS, true))) {
            $state->rejected[] = ['name' => $relpath, 'reason' => 'importrej_nested'];
            return;
        }
        if ($state->count >= $state->maxfiles) {
            $state->rejected[] = ['name' => $relpath, 'reason' => 'importrej_toomanyfiles'];
            $state->errors[] = 'importstage_toomanyfiles';
            return;
        }
        $size = (int) $file->get_filesize();
        if ($state->maxbytes > 0 && $size > $state->maxbytes) {
            $state->rejected[] = ['name' => $relpath, 'reason' => 'importrej_filetoolarge'];
            return;
        }
        if ($state->bytes + $size > $state->maxtotal) {
            $state->rejected[] = ['name' => $relpath, 'reason' => 'importrej_toolarge'];
            $state->errors[] = 'importstage_toolarge';
            return;
        }
        $kind = self::classify($file, $relpath);
        if ($kind === null) {
            $state->rejected[] = ['name' => $relpath, 'reason' => 'importrej_notmedia'];
            return;
        }
        if ($kind === self::KIND_MANIFEST && $size > self::MAX_MANIFEST_BYTES) {
            $state->rejected[] = ['name' => $relpath, 'reason' => 'importrej_manifesttoolarge'];
            $state->errors[] = 'importstage_manifesttoolarge';
            return;
        }
        $key = \core_text::strtolower($relpath);
        if (isset($state->seen[$key])) {
            $state->rejected[] = ['name' => $relpath, 'reason' => 'importrej_duplicate'];
            $state->errors[] = 'importstage_duplicatepaths';
            return;
        }
        $state->seen[$key] = true;

        $slash = strrpos($relpath, '/');
        $filepath = $slash === false ? '/' : '/' . substr($relpath, 0, $slash) . '/';
        $filename = $slash === false ? $relpath : substr($relpath, $slash + 1);
        get_file_storage()->create_file_from_storedfile([
            'contextid' => $state->usercontextid,
            'component' => 'user',
            'filearea' => 'draft',
            'itemid' => $state->stageid,
            'filepath' => $filepath,
            'filename' => $filename,
        ], $file);
        $state->count++;
        $state->bytes += $size;
    }

    /**
     * Sanitise a relative path from an upload or ZIP.
     *
     * @param string $path raw relative path
     * @return string|null clean "dir/sub/name.ext", or null when the file must be ignored
     */
    public static function sanitise_path(string $path): ?string {
        $path = str_replace('\\', '/', $path);
        $parts = [];
        foreach (explode('/', $path) as $part) {
            $part = trim($part);
            if ($part === '' || $part === '.' || $part === '..') {
                continue;
            }
            if ($part[0] === '.' || strcasecmp($part, '__MACOSX') === 0) {
                return null;
            }
            $clean = clean_param($part, PARAM_FILE);
            if ($clean === '' || $clean === '.' || $clean === '..') {
                return null;
            }
            $parts[] = $clean;
        }
        if (!$parts || in_array(\core_text::strtolower(end($parts)), ['thumbs.db', 'desktop.ini'], true)) {
            return null;
        }
        return implode('/', $parts);
    }

    /**
     * Whether a file is a ZIP (by content).
     *
     * @param stored_file $file file
     * @return bool
     */
    private static function is_zip(stored_file $file): bool {
        $head = content::read_head($file);
        return strncmp($head, "PK\x03\x04", 4) === 0 || strncmp($head, "PK\x05\x06", 4) === 0;
    }

    /**
     * The kind of a staged file, by content (and by name for the manifest).
     *
     * @param stored_file $file file
     * @param string $relpath sanitised relative path
     * @return string|null KIND_* constant, or null when the file is not accepted
     */
    public static function classify(stored_file $file, string $relpath): ?string {
        if (strcasecmp(basename($relpath), self::MANIFEST) === 0) {
            return self::KIND_MANIFEST;
        }
        $ext = content::sniff_media_type(content::read_head($file));
        if (content::type_allowed(content::AREA_IMAGE, $ext)) {
            return self::KIND_IMAGE;
        }
        if (content::type_allowed(content::AREA_PRIMARY, $ext)) {
            return self::KIND_AUDIO;
        }
        return null;
    }

    /**
     * Delete a stage draft area of the current user.
     *
     * @param int $stageid stage draft item id
     * @return void
     */
    public static function discard_stage(int $stageid): void {
        global $USER;
        if ($stageid <= 0) {
            return;
        }
        get_file_storage()->delete_area_files(context_user::instance($USER->id)->id, 'user', 'draft', $stageid);
    }

    // Step 2: the plan.

    /**
     * The staged files of the current user, by relative path.
     *
     * @param int $stageid stage draft item id
     * @return stored_file[] relpath => file, in natural path order
     */
    public static function get_staged_files(int $stageid): array {
        global $USER;
        if ($stageid <= 0) {
            return [];
        }
        $usercontext = context_user::instance($USER->id);
        $files = [];
        $area = get_file_storage()->get_area_files($usercontext->id, 'user', 'draft', $stageid, 'filepath, filename', false);
        foreach ($area as $file) {
            $files[ltrim($file->get_filepath(), '/') . $file->get_filename()] = $file;
        }
        uksort($files, 'strnatcasecmp');
        return $files;
    }

    /**
     * Count the staged files by kind.
     *
     * @param stored_file[] $files relpath => file
     * @return array ['files' => int, 'images' => int, 'audio' => int, 'manifests' => int]
     */
    public static function count_kinds(array $files): array {
        $counts = ['files' => count($files), 'images' => 0, 'audio' => 0, 'manifests' => 0];
        foreach ($files as $relpath => $file) {
            $kind = self::classify($file, (string) $relpath);
            if ($kind === self::KIND_IMAGE) {
                $counts['images']++;
            } else if ($kind === self::KIND_AUDIO) {
                $counts['audio']++;
            } else if ($kind === self::KIND_MANIFEST) {
                $counts['manifests']++;
            }
        }
        return $counts;
    }

    /**
     * Build the import plan from the stage.
     *
     * @param int $stageid stage draft item id
     * @return array plan (see parse_manifest())
     */
    public static function build_plan(int $stageid): array {
        $paths = [];
        $manifests = [];
        foreach (self::get_staged_files($stageid) as $relpath => $file) {
            $relpath = (string) $relpath;
            $kind = self::classify($file, $relpath);
            if ($kind === self::KIND_MANIFEST) {
                $manifests[$relpath] = $file;
                continue;
            }
            if ($kind !== null) {
                $paths[$relpath] = $kind;
            }
        }
        if (!$manifests) {
            return self::group_by_filenames($paths);
        }
        // The shallowest manifest wins; two at the same depth are ambiguous.
        $depth = min(array_map(fn($p) => substr_count((string) $p, '/'), array_keys($manifests)));
        $shallowest = array_filter($manifests, fn($p) => substr_count((string) $p, '/') === $depth, ARRAY_FILTER_USE_KEY);
        if (count($shallowest) > 1) {
            $plan = self::empty_plan(self::SOURCE_MANIFEST);
            $plan['errors'][] = ['key' => 'importerr_manymanifests', 'a' => implode(', ', array_keys($shallowest))];
            $plan['unmatched'] = array_keys($paths);
            return $plan;
        }
        $relpath = (string) array_key_first($shallowest);
        $dir = strpos($relpath, '/') === false ? '' : substr($relpath, 0, strrpos($relpath, '/') + 1);
        return self::parse_manifest($shallowest[$relpath]->get_content(), $paths, $dir);
    }

    /**
     * Build a plan from a slides.csv manifest.
     *
     * A plan is ['source' => SOURCE_*, 'columns' => [manifest column names], 'cards' => [card...],
     * 'unmatched' => [relpath...], 'errors' => [['key' => lang key, 'a' => mixed]] (blocking problems of the whole
     * file), 'warnings' => [['key', 'a']]]. Each card is an array, see {@see self::empty_card()}; its
     * 'parseerrors' block the card, its 'parsewarnings' do not. {@see self::check()} adds the rest.
     *
     * @param string $csv manifest content
     * @param array $paths relpath => KIND_IMAGE|KIND_AUDIO of the other staged files
     * @param string $basedir folder of the manifest ("" or "dir/"), which paths in it are relative to
     * @return array plan
     */
    public static function parse_manifest(string $csv, array $paths, string $basedir = ''): array {
        $plan = self::empty_plan(self::SOURCE_MANIFEST);
        $plan['unmatched'] = array_keys($paths);
        $read = self::read_csv($csv);
        if ($read['notutf8']) {
            $plan['warnings'][] = ['key' => 'importwarn_notutf8', 'a' => null];
        }
        if ($read['error'] !== null) {
            $plan['errors'][] = $read['error'];
            return $plan;
        }
        // Undo the exporter's formula guard: a cell written as '=... (or '+, '-, '@) is read as =....
        $rows = array_map(
            fn($row) => array_map(fn($cell) => self::unguard_cell((string) $cell), $row),
            $read['rows']
        );
        if (!$rows) {
            $plan['errors'][] = ['key' => 'importerr_emptymanifest', 'a' => null];
            return $plan;
        }
        $header = array_map(fn($h) => \core_text::strtolower(trim((string) $h)), array_shift($rows));
        $col = [];
        $unknown = [];
        foreach ($header as $index => $name) {
            if ($name === '') {
                continue;
            }
            if ($name === 'alttext') {
                $name = 'alt';
            }
            if (isset($col[$name])) {
                $plan['errors'][] = ['key' => 'importerr_csvduplicatecolumn', 'a' => $name];
                continue;
            }
            $col[$name] = $index;
            if (!in_array($name, self::KNOWN_COLUMNS, true) && !preg_match('/^(audio|transcript)\d+$/', $name)) {
                $unknown[] = $name;
            }
        }
        if ($plan['errors']) {
            return $plan;
        }
        $plan['columns'] = array_keys($col);
        if ($unknown) {
            $plan['warnings'][] = ['key' => 'importwarn_unknowncolumns', 'a' => implode(', ', $unknown)];
        }
        if (!isset($col['image'])) {
            $plan['errors'][] = ['key' => 'importerr_noimagecolumn', 'a' => null];
            return $plan;
        }
        $audiocols = [];
        foreach ($col as $name => $index) {
            if (preg_match('/^audio(\d+)$/', $name, $m) && (int) $m[1] > 0) {
                $audiocols[(int) $m[1]] = $index;
            }
        }
        ksort($audiocols);

        $used = [];
        $rownumber = 1;
        foreach ($rows as $row) {
            $rownumber++;
            // More values than column names (empty trailing cells, as some spreadsheets write, are fine).
            if (trim(implode('', array_slice($row, count($header)))) !== '') {
                $plan['errors'][] = ['key' => 'importerr_csvcolumns', 'a' => $rownumber];
                continue;
            }
            if (implode('', array_map('trim', $row)) === '') {
                // Blank row.
                continue;
            }
            $get = fn(string $name): string => isset($col[$name]) ? trim((string) ($row[$col[$name]] ?? '')) : '';
            $card = self::empty_card();
            $card['row'] = $rownumber;
            $card['cardkey'] = self::clean_key($get('id'));
            $card['word'] = $get('word');
            $card['alttext'] = $get('alt');
            $card['decorative'] = self::truthy($get('decorative')) ? 1 : 0;
            $card['prompt'] = $get('prompt');
            $card['promptlang'] = $get('promptlang');
            $card['primarytranscript'] = $get('primarytranscript');
            $card['translation'] = $get('translation');
            $card['notes'] = $get('notes');
            $card['pool'] = $get('pool');
            $card['excludedistractor'] = self::truthy($get('excludedistractor')) ? 1 : 0;
            $card['sameas'] = self::split_keys($get('sameas'));
            if ($get('fade') !== '') {
                $card['fade'] = self::truthy($get('fade')) ? 1 : 0;
            }
            $fadewidth = rtrim($get('fadewidth'), '% ');
            if (is_numeric($fadewidth)) {
                $card['fadewidth'] = content::clamp_fade($fadewidth);
            } else if ($fadewidth !== '') {
                $card['parsewarnings'][] = ['key' => 'importwarn_badfadewidth', 'a' => $fadewidth];
            }

            $resolve = function (string $ref, string $kind) use (&$card, &$used, $basedir, $paths): ?string {
                [$found, $error] = self::resolve($ref, $basedir, $paths, $kind);
                if ($found === null) {
                    $card['parseerrors'][] = ['key' => $error, 'a' => $ref];
                    return null;
                }
                $used[$found] = true;
                return $found;
            };

            if (($ref = $get('image')) !== '') {
                $card['image'] = $resolve($ref, self::KIND_IMAGE);
            }
            if (($ref = $get('promptaudio')) !== '') {
                $card['promptaudio'] = $resolve($ref, self::KIND_AUDIO);
            }
            if (($ref = $get('correctaudio')) !== '') {
                $card['correctaudio'] = $resolve($ref, self::KIND_AUDIO);
            }

            // Mode.
            $mode = \core_text::strtolower($get('mode'));
            if (in_array($mode, ['', 'blank', 'follow', 'default'], true)) {
                $card['mode'] = self::MODE_FOLLOW;
            } else if ($mode === 'manual') {
                $card['mode'] = self::MODE_MANUAL;
            } else if (in_array($mode, ['auto', 'automatic'], true)) {
                $card['mode'] = self::MODE_AUTO;
            } else {
                $card['mode'] = self::MODE_FOLLOW;
                $card['parseerrors'][] = ['key' => 'importerr_badmode', 'a' => $get('mode')];
            }

            // Secondary options: populated audio columns in column order, kept contiguous.
            $correctcell = $get('correct');
            $correctcol = null;
            if ($correctcell !== '') {
                if (preg_match('/^\d+$/', $correctcell) && (int) $correctcell > 0) {
                    $correctcol = (int) $correctcell;
                } else {
                    $card['parseerrors'][] = ['key' => 'importerr_badcorrect', 'a' => $correctcell];
                }
            }
            $previous = 0;
            $gap = false;
            $hasmanual = false;
            foreach ($audiocols as $n => $index) {
                $ref = trim((string) ($row[$index] ?? ''));
                if ($ref === '') {
                    continue;
                }
                $hasmanual = true;
                if ($n !== $previous + 1) {
                    $gap = true;
                }
                $previous = $n;
                if ($n > content::MAX_OPTIONS || count($card['options']) >= content::MAX_OPTIONS) {
                    $card['parseerrors'][] = ['key' => 'importerr_toomanyoptions', 'a' => content::MAX_OPTIONS];
                    continue;
                }
                $found = $resolve($ref, self::KIND_AUDIO);
                if ($found === null) {
                    continue;
                }
                if ($n === $correctcol) {
                    $card['correct'] = count($card['options']);
                }
                $card['options'][] = ['audio' => $found, 'transcript' => $get('transcript' . $n)];
            }
            if ($gap) {
                $card['parsewarnings'][] = ['key' => 'importwarn_gap', 'a' => null];
            }
            if ($correctcol !== null && $card['correct'] === null) {
                $card['parseerrors'][] = ['key' => 'importerr_badcorrect', 'a' => $correctcell];
            }
            if ($card['mode'] === self::MODE_AUTO && ($hasmanual || $correctcell !== '')) {
                $card['mode'] = self::MODE_CONFLICT;
            }
            $card['origmode'] = $card['mode'];
            $plan['cards'][] = $card;
        }
        if (count($plan['cards']) > self::max_cards()) {
            $plan['errors'][] = ['key' => 'importerr_toomanycards', 'a' => self::max_cards()];
        }
        $plan['unmatched'] = array_values(array_diff(array_keys($paths), array_keys($used)));
        return $plan;
    }

    /**
     * Build a plan by grouping files by name (see the class comment for the convention).
     *
     * @param array $paths relpath => KIND_IMAGE|KIND_AUDIO
     * @return array plan (see parse_manifest())
     */
    public static function group_by_filenames(array $paths): array {
        $plan = self::empty_plan(self::SOURCE_FILENAMES);
        $images = [];
        $ambiguous = [];
        $audio = [];
        foreach ($paths as $relpath => $kind) {
            $relpath = (string) $relpath;
            $stem = self::stem($relpath);
            $key = \core_text::strtolower($stem);
            if ($kind === self::KIND_IMAGE) {
                if (isset($images[$key])) {
                    // Two images with the same name in different formats: it is not clear which one to use.
                    $ambiguous[$key][] = $relpath;
                    continue;
                }
                $images[$key] = $relpath;
            } else if ($kind === self::KIND_AUDIO) {
                $audio[$relpath] = $stem;
            }
        }
        uksort($images, 'strnatcasecmp');
        // Longest image stem first, so "01-2" wins over "01" for "01-2-a.mp3".
        // Keys such as "1" become integers in PHP arrays: compare them as strings.
        $bylength = array_map('strval', array_keys($images));
        usort($bylength, fn($a, $b) => \core_text::strlen($b) <=> \core_text::strlen($a));

        $groups = [];
        foreach ($audio as $relpath => $stem) {
            $correct = false;
            $lower = \core_text::strtolower($stem);
            foreach (self::CORRECT_MARKERS as $marker) {
                $len = \core_text::strlen($marker);
                if (\core_text::strlen($lower) > $len && \core_text::substr($lower, -$len) === $marker) {
                    $correct = true;
                    $lower = \core_text::substr($lower, 0, -$len);
                    break;
                }
            }
            $owner = null;
            $label = '';
            foreach ($bylength as $imagestem) {
                if ($lower === $imagestem) {
                    $owner = $imagestem;
                    break;
                }
                $len = \core_text::strlen($imagestem);
                if (
                    \core_text::substr($lower, 0, $len) === $imagestem
                        && in_array(\core_text::substr($lower, $len, 1), ['-', '_', ' ', '.'], true)
                ) {
                    $owner = $imagestem;
                    $label = trim(\core_text::substr($lower, $len + 1));
                    break;
                }
            }
            if ($owner === null) {
                $plan['unmatched'][] = $relpath;
                continue;
            }
            $groups[$owner][] = ['audio' => $relpath, 'label' => $label, 'correct' => $correct];
        }

        foreach ($images as $imagestem => $imagepath) {
            $imagestem = (string) $imagestem;
            if (empty($groups[$imagestem])) {
                $plan['unmatched'][] = $imagepath;
                foreach ($ambiguous[$imagestem] ?? [] as $other) {
                    $plan['unmatched'][] = $other;
                }
                continue;
            }
            $card = self::empty_card();
            $card['image'] = $imagepath;
            $card['mode'] = self::MODE_FOLLOW;
            $card['origmode'] = self::MODE_FOLLOW;
            if (isset($ambiguous[$imagestem])) {
                $card['parseerrors'][] = ['key' => 'importerr_ambiguousimage',
                    'a' => implode(', ', array_merge([$imagepath], $ambiguous[$imagestem]))];
            }
            $clips = $groups[$imagestem];
            usort($clips, fn($a, $b) => strnatcasecmp($a['label'], $b['label']) ?: strnatcasecmp($a['audio'], $b['audio']));
            $marked = 0;
            foreach ($clips as $clip) {
                if ($clip['label'] === self::PROMPT_LABEL && !$clip['correct']) {
                    if ($card['promptaudio'] !== null) {
                        $card['parseerrors'][] = ['key' => 'importerr_manyprompts',
                            'a' => $card['promptaudio'] . ', ' . $clip['audio']];
                        continue;
                    }
                    $card['promptaudio'] = $clip['audio'];
                    continue;
                }
                if (count($card['options']) >= content::MAX_OPTIONS) {
                    $card['parseerrors'][] = ['key' => 'importerr_toomanyoptions', 'a' => content::MAX_OPTIONS];
                    $plan['unmatched'][] = $clip['audio'];
                    continue;
                }
                if ($clip['correct']) {
                    $marked++;
                    $card['correct'] = count($card['options']);
                }
                $card['options'][] = ['audio' => $clip['audio'], 'transcript' => ''];
            }
            $card['markers'] = $marked;
            if ($marked > 1) {
                $card['correct'] = null;
            }
            $plan['cards'][] = $card;
        }
        if (count($plan['cards']) > self::max_cards()) {
            $plan['errors'][] = ['key' => 'importerr_toomanycards', 'a' => self::max_cards()];
        }
        $plan['unmatched'] = array_values(array_unique($plan['unmatched']));
        sort($plan['unmatched'], SORT_NATURAL | SORT_FLAG_CASE);
        return $plan;
    }

    /**
     * A fingerprint of the plan's files and keys, so a confirm request can tell that the stage is what was reviewed.
     *
     * @param array $plan plan
     * @return string sha1
     */
    public static function plan_hash(array $plan): string {
        $refs = [];
        foreach ($plan['cards'] as $card) {
            $refs[] = [$card['cardkey'], $card['image'], $card['promptaudio'], $card['correctaudio'],
                array_column($card['options'], 'audio'), $card['origmode']];
        }
        return sha1(json_encode([$plan['source'], $refs, array_column($plan['errors'], 'key')]));
    }

    /**
     * Apply the teacher's review choices to a plan.
     *
     * Excluded cards stay in the plan (with 'include' false) so the review page can show them again.
     *
     * @param array $plan plan
     * @param array $choices card index => ['include' => bool, 'word' => string, 'alttext' => string,
     *      'decorative' => bool, 'correct' => int (option index, -1 = not set), 'primaryfromcorrect' => bool,
     *      'mode' => MODE_FOLLOW|MODE_MANUAL|MODE_AUTO, 'matchaction' => MATCH_*]; missing keys keep the plan's values
     * @return array the plan with the choices applied
     */
    public static function apply_choices(array $plan, array $choices): array {
        foreach ($plan['cards'] as $index => $card) {
            $choice = $choices[$index] ?? [];
            if (array_key_exists('include', $choice)) {
                $card['include'] = !empty($choice['include']);
            }
            foreach (['word', 'alttext'] as $field) {
                if (array_key_exists($field, $choice)) {
                    $value = trim((string) $choice[$field]);
                    if ($value !== $card[$field]) {
                        $card[$field] = $value;
                        $card['edited'][$field] = true;
                    }
                }
            }
            if (array_key_exists('decorative', $choice)) {
                $value = empty($choice['decorative']) ? 0 : 1;
                if ($value !== $card['decorative']) {
                    $card['decorative'] = $value;
                    $card['edited']['decorative'] = true;
                }
            }
            if (array_key_exists('correct', $choice)) {
                $correct = (int) $choice['correct'];
                $card['correct'] = ($correct >= 0 && $correct < count($card['options'])) ? $correct : null;
            }
            if (array_key_exists('primaryfromcorrect', $choice)) {
                $card['primaryfromcorrect'] = !empty($choice['primaryfromcorrect']);
            }
            $mode = (string) ($choice['mode'] ?? '');
            if (in_array($mode, [self::MODE_FOLLOW, self::MODE_MANUAL, self::MODE_AUTO], true)) {
                if ($mode !== $card['mode']) {
                    $card['edited']['cardmode'] = true;
                }
                $card['mode'] = $mode;
            }
            $action = (string) ($choice['matchaction'] ?? '');
            if (in_array($action, [self::MATCH_UPDATE, self::MATCH_NEW, self::MATCH_SKIP], true)) {
                $card['matchaction'] = $action;
            }
            $plan['cards'][$index] = $card;
        }
        return $plan;
    }

    /**
     * Work out the blocking errors and warnings of every card against the activity's draft, and the impact.
     *
     * Sets on each card: 'errors', 'warnings' (lists of ['key', 'a']), 'match' (null or the existing card with the
     * same id: ['id', 'stableid', 'word', 'sortorder']), 'active' (it will be written). Sets 'impact' on the plan:
     * ['add', 'update', 'delete', 'skip', 'existing'].
     *
     * @param array $plan plan (after apply_choices())
     * @param context_module $context module context
     * @param stdClass $kupuhou activity record
     * @param bool $replace replace mode (every existing card that is not updated is deleted)
     * @param stored_file[] $files staged files, relpath => file
     * @return array the plan
     */
    public static function check(array $plan, context_module $context, stdClass $kupuhou, bool $replace, array $files): array {
        $existing = self::existing_cards($context, $kupuhou);
        $bykey = [];
        $byduplicate = [];
        foreach ($existing as $card) {
            if ($card->cardkey !== null && $card->cardkey !== '' && !isset($bykey[$card->cardkey])) {
                $bykey[(string) $card->cardkey] = $card;
            }
            $image = content::get_file($context, content::AREA_IMAGE, (int) $card->id);
            if ($image && trim((string) $card->word) !== '') {
                $byduplicate[\core_text::strtolower(trim((string) $card->word)) . '|' . $image->get_contenthash()] = $card;
            }
        }
        // Ids used more than once by the cards that will be written.
        $keycount = [];
        foreach ($plan['cards'] as $card) {
            if ($card['include'] && $card['cardkey'] !== '') {
                $keycount[$card['cardkey']] = ($keycount[$card['cardkey']] ?? 0) + 1;
            }
        }

        $autoallowed = content::auto_allowed();
        // Ids a "sameas" cell may name: the cards of this import and, when appending, the existing cards.
        $knownkeys = array_fill_keys(array_keys($keycount), true);
        if (!$replace) {
            $knownkeys += array_fill_keys(array_map('strval', array_keys($bykey)), true);
        }
        $impact = ['add' => 0, 'update' => 0, 'delete' => 0, 'skip' => 0, 'existing' => count($existing)];
        foreach ($plan['cards'] as $index => $card) {
            $errors = $card['parseerrors'];
            $warnings = $card['parsewarnings'];
            $card['match'] = null;
            $old = $card['cardkey'] !== '' ? ($bykey[$card['cardkey']] ?? null) : null;
            if ($old) {
                $card['match'] = ['id' => (int) $old->id, 'stableid' => (int) $old->stableid, 'word' => (string) $old->word,
                    'sortorder' => (int) $old->sortorder];
                if ($replace) {
                    $card['matchaction'] = self::MATCH_UPDATE;
                } else if ($card['matchaction'] === null) {
                    $errors[] = ['key' => 'importerr_matchunresolved', 'a' => $card['cardkey']];
                }
            } else {
                $card['matchaction'] = null;
            }

            $auto = self::is_auto($card, $kupuhou);
            if (
                $card['image'] === null && !self::has_error($errors, ['importerr_missingfile', 'importerr_badpath',
                    'importerr_ambiguouspath', 'importerr_wrongkind'])
            ) {
                $errors[] = ['key' => 'importerr_noimage', 'a' => null];
            }
            if ($card['mode'] === self::MODE_AUTO && !$autoallowed && !self::keeps_auto($card, $old)) {
                // The site no longer allows automatic distractors: only a card that already uses them keeps them.
                $errors[] = ['key' => 'importerr_autonotallowed', 'a' => null];
            }
            if ($card['mode'] === self::MODE_CONFLICT) {
                $errors[] = ['key' => 'importerr_modeconflict', 'a' => null];
            } else if (!$auto) {
                $count = count($card['options']);
                if ($count < content::MIN_OPTIONS) {
                    $errors[] = ['key' => 'importerr_toofewoptions', 'a' => content::MIN_OPTIONS];
                }
                if ($card['correct'] === null && $count > 0) {
                    $errors[] = ['key' => $card['markers'] > 1 ? 'importerr_manycorrect' : 'importerr_nocorrect', 'a' => null];
                }
            } else if ($card['options']) {
                $warnings[] = ['key' => 'importwarn_optionsignored', 'a' => null];
            }
            if ($card['promptaudio'] === null) {
                if (empty($card['primaryfromcorrect'])) {
                    $errors[] = ['key' => 'importerr_noprimary', 'a' => null];
                } else if (self::primary_path($card, $auto) === null) {
                    $errors[] = ['key' => 'importerr_primaryfromcorrectnone', 'a' => null];
                }
            }
            if ($card['cardkey'] !== '' && ($keycount[$card['cardkey']] ?? 0) > 1) {
                $errors[] = ['key' => 'importerr_duplicateid', 'a' => $card['cardkey']];
            }
            foreach ($card['sameas'] as $ref) {
                if ($ref !== $card['cardkey'] && !isset($knownkeys[$ref])) {
                    $warnings[] = ['key' => 'importwarn_sameasunknown', 'a' => $ref];
                }
            }
            if (!$card['decorative'] && $card['alttext'] === '') {
                $warnings[] = ['key' => 'importwarn_noalt', 'a' => null];
            }
            if ($card['image'] !== null && isset($files[$card['image']]) && $card['word'] !== '') {
                $dupkey = \core_text::strtolower($card['word']) . '|' . $files[$card['image']]->get_contenthash();
                $dup = $byduplicate[$dupkey] ?? null;
                $updatesit = $dup && $card['match'] && (int) $dup->id === $card['match']['id']
                    && $card['matchaction'] === self::MATCH_UPDATE;
                if ($dup && !$updatesit && !$replace) {
                    $warnings[] = ['key' => 'importwarn_possibleduplicate', 'a' => (string) $dup->word];
                }
            }

            $card['errors'] = $errors;
            $card['warnings'] = $warnings;
            $card['active'] = $card['include'] && $card['matchaction'] !== self::MATCH_SKIP;
            if ($card['include'] && $card['matchaction'] === self::MATCH_SKIP) {
                $impact['skip']++;
            } else if ($card['active'] && $card['matchaction'] === self::MATCH_UPDATE) {
                $impact['update']++;
            } else if ($card['active']) {
                $impact['add']++;
            }
            $plan['cards'][$index] = $card;
        }
        $impact['delete'] = $replace ? $impact['existing'] - $impact['update'] : 0;
        $plan['impact'] = $impact;
        return $plan;
    }

    /**
     * Whether a planned card updates an existing card that already uses automatic distractors.
     *
     * @param array $card plan card (its 'matchaction' set)
     * @param stdClass|null $old the existing card with the same id
     * @return bool
     */
    public static function keeps_auto(array $card, ?stdClass $old): bool {
        return $old !== null && $card['matchaction'] === self::MATCH_UPDATE && (int) $old->cardmode === content::MODE_AUTO;
    }

    /**
     * Whether the plan (after check()) may not be confirmed.
     *
     * @param array $plan checked plan
     * @return bool
     */
    public static function has_blocking(array $plan): bool {
        if ($plan['errors']) {
            return true;
        }
        $active = 0;
        foreach ($plan['cards'] as $card) {
            if (empty($card['active'])) {
                continue;
            }
            $active++;
            if (!empty($card['errors'])) {
                return true;
            }
        }
        return $active === 0;
    }

    /**
     * Number of cards that will be written (after check()).
     *
     * @param array $plan checked plan
     * @return int
     */
    public static function count_active(array $plan): int {
        return count(array_filter($plan['cards'], fn($card) => !empty($card['active'])));
    }

    // Step 3: writing.

    /**
     * Write the planned cards into the activity's draft version and delete the stage.
     *
     * Everything happens in one transaction. Cards that an import updates are written as new rows that take
     * over the old card's stable id, place and anything the manifest does not set; the old rows, and in replace
     * mode every other existing draft card, are deleted only after every new file is saved. Nothing is
     * published. The caller has checked mod/kupuhou:importcards and the session key.
     *
     * @param context_module $context module context
     * @param stdClass $kupuhou activity record
     * @param int $stageid stage draft item id of the current user
     * @param array $plan plan after apply_choices()
     * @param bool $replace true deletes every existing draft card that is not updated; false appends
     * @return array ['added' => int, 'updated' => int, 'deleted' => int]
     * @throws moodle_exception importerr_blocked when a card still has a blocking error
     */
    public static function apply(context_module $context, stdClass $kupuhou, int $stageid, array $plan, bool $replace): array {
        global $DB;
        $files = self::get_staged_files($stageid);
        // The draft is created (as a copy of the published version) before the transaction.
        $draft = content::get_draft_version($context, $kupuhou);
        $plan = self::check($plan, $context, $kupuhou, $replace, $files);
        if (self::has_blocking($plan)) {
            throw new moodle_exception('importerr_blocked', 'mod_kupuhou');
        }
        $existing = content::get_cards((int) $draft->id);
        $columns = array_flip($plan['columns']);
        $result = ['added' => 0, 'updated' => 0, 'deleted' => 0];

        $transaction = $DB->start_delegated_transaction();
        try {
            $next = $existing ? max(array_map(fn($c) => (int) $c->sortorder, $existing)) + 1 : 0;
            $position = 0;
            $olddelete = [];
            $written = [];
            $primarybypath = [];

            // Pass 1: cards and their own media.
            foreach ($plan['cards'] as $index => $card) {
                if (empty($card['active'])) {
                    continue;
                }
                $auto = self::is_auto($card, $kupuhou);
                $old = ($card['match'] && $card['matchaction'] === self::MATCH_UPDATE) ? ($existing[$card['match']['id']] ?? null)
                    : null;
                $data = self::card_data($card, $auto, $old, $columns);
                if ($replace) {
                    $data->sortorder = $position++;
                } else {
                    $data->sortorder = $old ? (int) $old->sortorder : $next++;
                }
                if (!$old && $card['matchaction'] === self::MATCH_NEW) {
                    // The id belongs to the existing card: the new one gets none.
                    $data->cardkey = '';
                }
                $cardid = content::create_card($kupuhou, (int) $draft->id, $data);
                $stableid = $cardid;
                if ($old) {
                    $stableid = (int) $old->stableid;
                    $DB->set_field('kupuhou_card', 'stableid', $stableid, ['id' => $cardid]);
                    $olddelete[] = (int) $old->id;
                    $result['updated']++;
                } else {
                    $result['added']++;
                }
                content::save_file_from_stored_file($context, content::AREA_IMAGE, $cardid, $files[$card['image']]);
                $primary = self::primary_path($card, $auto);
                content::save_file_from_stored_file($context, content::AREA_PRIMARY, $cardid, $files[$primary]);
                $alt = ($card['correctaudio'] !== null && $card['correctaudio'] !== $primary) ? $card['correctaudio'] : null;
                if ($alt !== null) {
                    content::save_file_from_stored_file($context, content::AREA_ALT, $cardid, $files[$alt]);
                } else if ($old && !isset($columns['correctaudio'])) {
                    content::copy_area_item($context, content::AREA_ALT, (int) $old->id, $cardid);
                }
                if (!isset($primarybypath[$primary])) {
                    $primarybypath[$primary] = $stableid;
                }
                $written[$index] = ['id' => $cardid, 'stableid' => $stableid, 'primary' => $primary, 'alt' => $alt,
                    'auto' => $auto, 'oldid' => $old ? (int) $old->id : 0];
            }

            // Pass 2: options of manual cards, reusing recordings that are already stored.
            foreach ($written as $index => $info) {
                $card = $plan['cards'][$index];
                if ($info['auto']) {
                    continue;
                }
                // An updated card keeps its options' stable ids, slot by slot.
                $oldoptions = $info['oldid'] ? array_values(content::get_options($info['oldid'])) : [];
                foreach ($card['options'] as $o => $option) {
                    $path = $option['audio'];
                    $record = (object) [
                        'iscorrect' => $o === $card['correct'] ? 1 : 0,
                        'transcript' => $option['transcript'],
                        'sortorder' => $o,
                        'source' => content::SOURCE_OWN,
                        'sourcestableid' => 0,
                    ];
                    if ($path === $info['primary']) {
                        $record->source = content::SOURCE_PRIMARY;
                    } else if ($info['alt'] !== null && $path === $info['alt']) {
                        $record->source = content::SOURCE_ALT;
                    } else if (isset($primarybypath[$path]) && $primarybypath[$path] !== $info['stableid']) {
                        $record->source = content::SOURCE_CARD;
                        $record->sourcestableid = $primarybypath[$path];
                    }
                    $optionid = content::create_option((int) $info['id'], $record);
                    if (isset($oldoptions[$o])) {
                        $DB->set_field('kupuhou_option', 'stableid', (int) $oldoptions[$o]->stableid, ['id' => $optionid]);
                    }
                    if ($record->source === content::SOURCE_OWN) {
                        content::save_file_from_stored_file($context, content::AREA_OPTION, $optionid, $files[$path]);
                    }
                }
            }

            // Pass 3: "Same meaning as", from the sameas column (without it, an updated card keeps its links).
            if (isset($columns['sameas'])) {
                $stablebykey = [];
                if (!$replace) {
                    foreach ($existing as $old) {
                        if (trim((string) $old->cardkey) !== '' && !in_array((int) $old->id, $olddelete, true)) {
                            $stablebykey[(string) $old->cardkey] ??= (int) $old->stableid;
                        }
                    }
                }
                foreach ($written as $index => $info) {
                    $card = $plan['cards'][$index];
                    if ($card['cardkey'] !== '' && $card['matchaction'] !== self::MATCH_NEW) {
                        $stablebykey[$card['cardkey']] = $info['stableid'];
                    }
                }
                foreach ($written as $index => $info) {
                    $ids = [];
                    foreach ($plan['cards'][$index]['sameas'] as $ref) {
                        if (isset($stablebykey[$ref]) && $stablebykey[$ref] !== $info['stableid']) {
                            $ids[] = $stablebykey[$ref];
                        }
                    }
                    content::update_card($info['id'], (object) ['equivalents' => $ids]);
                }
            }

            // Last: delete what is replaced, now that every new file is saved.
            if ($replace) {
                $olddelete = array_map('intval', array_keys($existing));
            }
            if ($olddelete) {
                content::delete_cards($context, $olddelete);
            }
            $result['deleted'] = $replace ? count($olddelete) - $result['updated'] : 0;
            content::reorder_cards((int) $draft->id, []);
            $transaction->allow_commit();
        } catch (\Throwable $e) {
            $transaction->rollback($e);
        }

        self::discard_stage($stageid);
        \mod_kupuhou\event\cards_imported::create([
            'objectid' => $kupuhou->id,
            'context' => $context,
            'other' => ['count' => $result['added'] + $result['updated'], 'replace' => $replace ? 1 : 0],
        ])->trigger();
        return $result;
    }

    /**
     * The card fields to write for a planned card.
     *
     * @param array $card plan card
     * @param bool $auto the card uses automatic distractors
     * @param stdClass|null $old the existing card it updates (its values are kept for columns the manifest lacks)
     * @param array $columns column name => index of the manifest's columns
     * @return stdClass
     */
    private static function card_data(array $card, bool $auto, ?stdClass $old, array $columns): stdClass {
        $modes = [self::MODE_FOLLOW => content::MODE_FOLLOW, self::MODE_MANUAL => content::MODE_MANUAL,
            self::MODE_AUTO => content::MODE_AUTO];
        if ($card['correctaudio'] !== null && $card['correctaudio'] !== self::primary_path($card, $auto)) {
            $correctsource = content::CORRECT_ALT;
        } else {
            $correctsource = $card['mode'] === self::MODE_AUTO ? content::CORRECT_PRIMARY : null;
        }
        $data = (object) [
            'cardkey' => $card['cardkey'],
            'word' => $card['word'],
            'alttext' => $card['alttext'],
            'decorative' => $card['decorative'],
            'prompt' => $card['prompt'],
            'promptlang' => $card['promptlang'],
            'fade' => $card['fade'],
            'fadewidth' => $card['fadewidth'],
            'primarytranscript' => $card['primarytranscript'],
            'translation' => $card['translation'],
            'notes' => $card['notes'],
            'pool' => $card['pool'],
            'excludedistractor' => $card['excludedistractor'],
            'cardmode' => $modes[$card['mode']] ?? content::MODE_FOLLOW,
            'correctsource' => $correctsource,
        ];
        if ($old) {
            foreach (self::FIELD_COLUMNS as $field => $column) {
                if (!isset($columns[$column]) && empty($card['edited'][$field])) {
                    $data->$field = $old->$field;
                }
            }
            $data->equivalents = $old->equivalents;
        }
        return $data;
    }

    // Helpers.

    /**
     * The cards an import is compared with: the draft's, or the published version's when there is no draft yet
     * (the draft will be a copy of it).
     *
     * @param context_module $context module context
     * @param stdClass $kupuhou activity record
     * @return stdClass[] id => card
     */
    public static function existing_cards(context_module $context, stdClass $kupuhou): array {
        $draft = content::get_draft_version($context, $kupuhou, false);
        if ($draft) {
            return content::get_cards((int) $draft->id);
        }
        $current = content::get_current_version($kupuhou);
        return $current ? content::get_cards((int) $current->id) : [];
    }

    /**
     * Whether a planned card uses automatic distractors.
     *
     * @param array $card plan card
     * @param stdClass $kupuhou activity record
     * @return bool
     */
    public static function is_auto(array $card, stdClass $kupuhou): bool {
        if ($card['mode'] === self::MODE_AUTO) {
            return true;
        }
        if ($card['mode'] === self::MODE_FOLLOW) {
            return (int) $kupuhou->distractormode === content::DISTRACTORS_AUTO;
        }
        return false;
    }

    /**
     * The staged path of a planned card's primary recording: its own, or the correct recording when the teacher
     * chose to reuse it.
     *
     * @param array $card plan card
     * @param bool $auto the card uses automatic distractors
     * @return string|null
     */
    public static function primary_path(array $card, bool $auto): ?string {
        if ($card['promptaudio'] !== null) {
            return $card['promptaudio'];
        }
        if (empty($card['primaryfromcorrect'])) {
            return null;
        }
        if ($auto) {
            return $card['correctaudio'];
        }
        if ($card['correct'] !== null && isset($card['options'][$card['correct']])) {
            return $card['options'][$card['correct']]['audio'];
        }
        return null;
    }

    /**
     * Whether a problem list holds one of the given keys.
     *
     * @param array $problems [['key', 'a']]
     * @param string[] $keys lang keys
     * @return bool
     */
    private static function has_error(array $problems, array $keys): bool {
        return (bool) array_intersect(array_column($problems, 'key'), $keys);
    }

    /**
     * An empty plan.
     *
     * @param string $source SOURCE_*
     * @return array
     */
    private static function empty_plan(string $source): array {
        return ['source' => $source, 'columns' => [], 'cards' => [], 'unmatched' => [], 'errors' => [], 'warnings' => [],
            'impact' => ['add' => 0, 'update' => 0, 'delete' => 0, 'skip' => 0, 'existing' => 0]];
    }

    /**
     * A plan card with no content.
     *
     * @return array
     */
    private static function empty_card(): array {
        return [
            'row' => 0,
            'cardkey' => '',
            'word' => '',
            'image' => null,
            'alttext' => '',
            'decorative' => 0,
            'prompt' => '',
            'promptlang' => '',
            'promptaudio' => null,
            'correctaudio' => null,
            'primarytranscript' => '',
            'translation' => '',
            'notes' => '',
            'pool' => '',
            'excludedistractor' => 0,
            'sameas' => [],
            'fade' => null,
            'fadewidth' => null,
            'mode' => self::MODE_FOLLOW,
            'origmode' => self::MODE_FOLLOW,
            'options' => [],
            'correct' => null,
            'markers' => 0,
            'include' => true,
            'primaryfromcorrect' => false,
            'matchaction' => null,
            'match' => null,
            'edited' => [],
            'parseerrors' => [],
            'parsewarnings' => [],
            'errors' => [],
            'warnings' => [],
            'active' => false,
        ];
    }

    /**
     * Clean an external card key as the card table stores it.
     *
     * @param string $value raw cell
     * @return string
     */
    private static function clean_key(string $value): string {
        $value = trim(clean_param($value, PARAM_TEXT));
        return \core_text::substr($value, 0, 100);
    }

    /**
     * The card ids of a "sameas" cell: separated by ; (or , or |), cleaned, without blanks and repeats.
     *
     * @param string $value raw cell
     * @return string[]
     */
    public static function split_keys(string $value): array {
        $keys = array_map(fn($key) => self::clean_key($key), preg_split('/[;,|]/', $value));
        return array_values(array_unique(array_filter($keys, fn($key) => $key !== '')));
    }

    /**
     * Find the staged file a manifest cell names: exact path, then case-insensitive, then a unique base name.
     *
     * Absolute paths, ".." parts and URLs are refused: paths are relative to the manifest.
     *
     * @param string $ref the cell value
     * @param string $basedir folder of the manifest ("" or "dir/")
     * @param array $paths relpath => kind
     * @param string $kind required KIND_* of the file
     * @return array [relpath|null, error lang key|null]
     */
    private static function resolve(string $ref, string $basedir, array $paths, string $kind): array {
        $normal = str_replace('\\', '/', trim($ref));
        if (
            preg_match('~^[a-z][a-z0-9+.\-]*:~i', $normal)
            || $normal === '' || $normal[0] === '/'
            || in_array('..', array_map('trim', explode('/', $normal)), true)
        ) {
            return [null, 'importerr_badpath'];
        }
        $clean = self::sanitise_path($normal);
        if ($clean === null) {
            return [null, 'importerr_badpath'];
        }
        $candidates = [$basedir . $clean, $clean];
        foreach ($candidates as $candidate) {
            if (isset($paths[$candidate])) {
                return $paths[$candidate] === $kind ? [$candidate, null] : [null, 'importerr_wrongkind'];
            }
        }
        $lowercandidates = array_map(fn($c) => \core_text::strtolower($c), $candidates);
        $byname = [];
        foreach ($paths as $relpath => $filekind) {
            $relpath = (string) $relpath;
            if (in_array(\core_text::strtolower($relpath), $lowercandidates, true)) {
                return $filekind === $kind ? [$relpath, null] : [null, 'importerr_wrongkind'];
            }
            if ($filekind === $kind && strcasecmp(basename($relpath), basename($clean)) === 0) {
                $byname[] = $relpath;
            }
        }
        if (count($byname) === 1) {
            return [$byname[0], null];
        }
        return [null, $byname ? 'importerr_ambiguouspath' : 'importerr_missingfile'];
    }

    /**
     * Parse CSV text into rows: UTF-8 (BOM removed; other text is read as Windows-1252 with a warning),
     * separator detected from the first line (comma, semicolon or tab).
     *
     * @param string $csv raw content
     * @return array ['rows' => array[], 'error' => ['key', 'a']|null, 'notutf8' => bool]
     */
    public static function read_csv(string $csv): array {
        $result = ['rows' => [], 'error' => null, 'notutf8' => false];
        if (strncmp($csv, "\xEF\xBB\xBF", 3) === 0) {
            $csv = substr($csv, 3);
        }
        if (!mb_check_encoding($csv, 'UTF-8')) {
            $csv = \core_text::convert($csv, 'windows-1252', 'utf-8');
            $result['notutf8'] = true;
        }
        if (trim($csv) === '') {
            return $result;
        }
        // Quotes always come in pairs in well-formed CSV ("" inside a quoted value is two).
        if (substr_count($csv, '"') % 2 !== 0) {
            $result['error'] = ['key' => 'importerr_csvquotes', 'a' => null];
            return $result;
        }
        $firstline = strtok($csv, "\r\n");
        $separator = ',';
        $best = substr_count((string) $firstline, ',');
        foreach ([';', "\t"] as $candidate) {
            if (substr_count((string) $firstline, $candidate) > $best) {
                $best = substr_count((string) $firstline, $candidate);
                $separator = $candidate;
            }
        }
        $handle = fopen('php://temp', 'r+');
        fwrite($handle, $csv);
        rewind($handle);
        while (($row = fgetcsv($handle, 0, $separator, '"', '')) !== false) {
            if ($row === [null]) {
                continue;
            }
            $result['rows'][] = array_map(fn($cell) => (string) $cell, $row);
        }
        fclose($handle);
        return $result;
    }

    /**
     * Undo the exporter's formula guard on one cell.
     *
     * @param string $cell cell
     * @return string
     */
    public static function unguard_cell(string $cell): string {
        return (string) preg_replace("/^(\\s*)'(?=\\s*[=+\\-@])/", '$1', $cell);
    }

    /**
     * Whether a manifest cell means "yes".
     *
     * @param string $value cell
     * @return bool
     */
    private static function truthy(string $value): bool {
        return in_array(\core_text::strtolower(trim($value)), ['1', 'y', 'yes', 'true', 'x', 'ae', 'āe'], true);
    }

    /**
     * A relative path without its extension.
     *
     * @param string $relpath relative path
     * @return string
     */
    private static function stem(string $relpath): string {
        $dot = strrpos($relpath, '.');
        $slash = strrpos($relpath, '/');
        if ($dot === false || ($slash !== false && $dot < $slash)) {
            return $relpath;
        }
        return substr($relpath, 0, $dot);
    }

    /**
     * Lower-case extension of a path ('' when none).
     *
     * @param string $relpath relative path
     * @return string
     */
    private static function extension(string $relpath): string {
        $stem = self::stem($relpath);
        return $stem === $relpath ? '' : \core_text::strtolower(substr($relpath, strlen($stem) + 1));
    }
}
