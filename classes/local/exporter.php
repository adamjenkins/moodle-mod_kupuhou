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
use moodle_exception;
use stdClass;
use stored_file;

/**
 * Export of one version's cards as a ZIP with `slides.csv`, an `images/` and an `audio/` folder, in the format
 * {@see importer} reads, so a set of cards round-trips between activities, courses and sites.
 *
 * Every recording or image is written once (by content), and every row that uses it refers to the same path, so
 * reused recordings stay reused after an import. Option slots are contiguous; `correct` is the 1-based number
 * of the correct `audioN` column; `id` is the card's external key (`card<stableid>` when it has none). File
 * names never say which clip is correct. No learner data is exported.
 *
 * Adapted from the exporter of mod_whakaharatau (same author).
 *
 * @package    mod_kupuhou
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class exporter {
    /** @var string Folder of the images inside the ZIP. */
    const IMAGE_DIR = 'images/';
    /** @var string Folder of the recordings inside the ZIP. */
    const AUDIO_DIR = 'audio/';

    /**
     * The ZIP contents: archive path => stored_file, or => [string content] for the manifest.
     *
     * @param context_module $context module context
     * @param stdClass $kupuhou activity record
     * @param int $versionid version to export
     * @return array archive path => stored_file|string[]
     */
    public static function get_archive_files(context_module $context, stdClass $kupuhou, int $versionid): array {
        $cards = content::get_cards($versionid);
        $options = content::get_options_for_version($versionid);
        $bystable = [];
        foreach ($cards as $card) {
            $bystable[(int) $card->stableid] = $card;
        }

        $assets = (object) ['byhash' => [], 'names' => [], 'files' => []];
        $rows = [];
        // Pass 1: card media, so a shared recording is named after the card it belongs to.
        $media = [];
        foreach ($cards as $card) {
            $base = self::base_name(self::card_key($card));
            $media[(int) $card->id] = [
                'base' => $base,
                'image' => self::add_asset(
                    $assets,
                    content::get_file($context, content::AREA_IMAGE, (int) $card->id),
                    self::IMAGE_DIR,
                    $base
                ),
                'primary' => self::add_asset(
                    $assets,
                    content::get_file($context, content::AREA_PRIMARY, (int) $card->id),
                    self::AUDIO_DIR,
                    $base
                ),
                'alt' => self::add_asset(
                    $assets,
                    content::get_file($context, content::AREA_ALT, (int) $card->id),
                    self::AUDIO_DIR,
                    $base . '-alt'
                ),
            ];
        }

        // Pass 2: rows.
        $maxoptions = content::MIN_OPTIONS;
        foreach ($cards as $card) {
            $m = $media[(int) $card->id];
            $row = [
                'id' => self::card_key($card),
                'word' => (string) $card->word,
                'image' => $m['image'],
                'alt' => (string) $card->alttext,
                'decorative' => empty($card->decorative) ? '0' : '1',
                'prompt' => (string) $card->prompt,
                'promptlang' => (string) $card->promptlang,
                'promptaudio' => $m['primary'],
                'audio' => [],
                'transcript' => [],
                'correct' => '',
                'fade' => ($card->fade === null || $card->fade === '') ? '' : (empty($card->fade) ? '0' : '1'),
                'fadewidth' => ($card->fadewidth === null || $card->fadewidth === '') ? '' : (string) (int) $card->fadewidth,
                'primarytranscript' => (string) $card->primarytranscript,
                'translation' => (string) $card->translation,
                'notes' => (string) $card->notes,
                'mode' => self::mode_name((int) $card->cardmode),
                'correctaudio' => $m['alt'],
                'pool' => (string) $card->pool,
                'excludedistractor' => empty($card->excludedistractor) ? '0' : '1',
                'sameas' => implode('; ', array_map(
                    fn($stableid) => self::card_key($bystable[$stableid]),
                    array_filter(content::split_ids($card->equivalents), fn($stableid) => isset($bystable[$stableid]))
                )),
            ];
            // Options of a card that is always automatic are not used: they are left out so the row stays unambiguous.
            if ((int) $card->cardmode !== content::MODE_AUTO) {
                $n = 0;
                foreach ($options[(int) $card->id] ?? [] as $option) {
                    $ref = content::option_file_ref($option, $card, $bystable);
                    $file = $ref ? content::get_file($context, $ref[0], $ref[1]) : null;
                    if (!$file) {
                        // A slot without a recording is left out; the slots stay contiguous.
                        continue;
                    }
                    $n++;
                    $row['audio'][$n] = self::add_asset($assets, $file, self::AUDIO_DIR, $m['base'] . '-' . self::letter($n));
                    $row['transcript'][$n] = (string) $option->transcript;
                    if (!empty($option->iscorrect)) {
                        $row['correct'] = (string) $n;
                    }
                }
                $maxoptions = max($maxoptions, $n);
            }
            $rows[] = $row;
        }

        $header = self::header($maxoptions);
        $lines = [$header];
        foreach ($rows as $row) {
            $line = [];
            foreach ($header as $column) {
                if (preg_match('/^(audio|transcript)(\d+)$/', $column, $match)) {
                    $line[] = $row[$match[1]][(int) $match[2]] ?? '';
                } else {
                    $line[] = $row[$column];
                }
            }
            $lines[] = $line;
        }
        $files = $assets->files;
        $files[importer::MANIFEST] = [self::to_csv($lines)];
        return $files;
    }

    /**
     * The manifest columns, in export order.
     *
     * @param int $maxoptions number of audioN / transcriptN columns
     * @return string[]
     */
    public static function header(int $maxoptions): array {
        $header = ['id', 'word', 'image', 'alt', 'decorative', 'prompt', 'promptlang', 'promptaudio'];
        for ($i = 1; $i <= $maxoptions; $i++) {
            $header[] = 'audio' . $i;
        }
        for ($i = 1; $i <= $maxoptions; $i++) {
            $header[] = 'transcript' . $i;
        }
        return array_merge($header, ['correct', 'fade', 'fadewidth', 'primarytranscript', 'translation', 'notes', 'mode',
            'correctaudio', 'pool', 'excludedistractor', 'sameas']);
    }

    /**
     * Write the export ZIP to a file in this request's temporary directory.
     *
     * The caller has checked mod/kupuhou:exportcards (and mod/kupuhou:managecards for the draft).
     *
     * @param context_module $context module context
     * @param stdClass $kupuhou activity record
     * @param int $versionid version to export
     * @return string full path of the ZIP
     * @throws moodle_exception when the ZIP cannot be written
     */
    public static function export_to_file(context_module $context, stdClass $kupuhou, int $versionid): string {
        $path = make_request_directory() . '/cards.zip';
        $packer = get_file_packer('application/zip');
        if (!$packer->archive_to_pathname(self::get_archive_files($context, $kupuhou, $versionid), $path)) {
            throw new moodle_exception('exportfailed', 'mod_kupuhou');
        }
        return $path;
    }

    /**
     * The download file name for an activity's export.
     *
     * @param stdClass $kupuhou activity record
     * @param context_module $context module context
     * @param bool $draft the draft is exported
     * @return string e.g. "Kai-cards.zip"
     */
    public static function get_filename(stdClass $kupuhou, context_module $context, bool $draft = false): string {
        $name = clean_filename(format_string($kupuhou->name, true, ['context' => $context, 'escape' => false]));
        $name = trim(str_replace(' ', '-', $name), '-');
        return ($name === '' ? 'kupuhou' : $name) . ($draft ? '-draft' : '') . '-cards.zip';
    }

    /**
     * An example manifest (the manual-mode example of the design brief, with shared recordings and macrons, and a
     * fourth card with the same meaning as the second).
     *
     * @return string CSV text (UTF-8 with BOM)
     */
    public static function example_manifest(): string {
        $rows = [
            ['id', 'word', 'image', 'alt', 'promptaudio', 'audio1', 'audio2', 'audio3', 'correct', 'mode', 'sameas'],
            ['001', 'Kāroti', 'images/karoti.png', 'Carrot', 'audio/karoti.mp3', 'audio/karaka.mp3', 'audio/karoti-alt.mp3',
                'audio/kowhai.mp3', '2', 'manual', ''],
            ['002', 'Karaka', 'images/karaka.png', 'Orange', 'audio/karaka.mp3', 'audio/karaka.mp3', 'audio/kowhai.mp3',
                'audio/karoti.mp3', '1', 'manual', '004'],
            ['003', 'Kōwhai', 'images/kowhai.png', 'Kōwhai tree', 'audio/kowhai.mp3', 'audio/karoti.mp3', 'audio/karaka.mp3',
                'audio/kowhai.mp3', '3', 'manual', ''],
            ['004', 'Ārani', 'images/arani.png', 'Orange', 'audio/arani.mp3', 'audio/karoti.mp3', 'audio/arani.mp3',
                'audio/kowhai.mp3', '2', 'manual', '002'],
        ];
        return self::to_csv($rows);
    }

    /**
     * CSV text of rows: UTF-8 with BOM, comma separated, CRLF line ends as spreadsheets expect.
     *
     * A cell starting with = + - or @ (after spaces) gets a leading ' so a spreadsheet shows the text instead of
     * running it as a formula. The importer removes that ' again ({@see importer::unguard_cell()}).
     *
     * @param array[] $rows rows of cells
     * @return string
     */
    public static function to_csv(array $rows): string {
        $handle = fopen('php://temp', 'r+');
        foreach ($rows as $row) {
            $row = array_map(fn($cell) => self::guard_cell((string) $cell), array_values($row));
            fputcsv($handle, $row, ',', '"', '', "\r\n");
        }
        rewind($handle);
        $csv = stream_get_contents($handle);
        fclose($handle);
        return "\xEF\xBB\xBF" . $csv;
    }

    /**
     * Formula-injection guard for one cell.
     *
     * @param string $cell cell
     * @return string
     */
    public static function guard_cell(string $cell): string {
        return preg_match('/^\s*[=+\-@]/', $cell) ? "'" . $cell : $cell;
    }

    /**
     * The external key of a card ("card<stableid>" when it has none).
     *
     * @param stdClass $card card record
     * @return string
     */
    public static function card_key(stdClass $card): string {
        $key = trim((string) $card->cardkey);
        return $key !== '' ? $key : 'card' . (int) $card->stableid;
    }

    /**
     * Manifest mode name of a card mode.
     *
     * @param int $mode content::MODE_*
     * @return string
     */
    private static function mode_name(int $mode): string {
        if ($mode === content::MODE_MANUAL) {
            return 'manual';
        }
        return $mode === content::MODE_AUTO ? 'auto' : '';
    }

    /**
     * Register a file in the archive once (by content) and return its path ('' when there is no file).
     *
     * @param stdClass $assets registry: byhash (contenthash => path), names (lower path => true), files (path => file)
     * @param stored_file|null $file file
     * @param string $dir folder in the archive
     * @param string $base wanted file name without extension
     * @return string archive path
     */
    private static function add_asset(stdClass $assets, ?stored_file $file, string $dir, string $base): string {
        if (!$file) {
            return '';
        }
        $hash = $file->get_contenthash();
        if (isset($assets->byhash[$dir . $hash])) {
            return $assets->byhash[$dir . $hash];
        }
        $ext = strtolower(pathinfo($file->get_filename(), PATHINFO_EXTENSION)) ?: 'bin';
        $path = $dir . $base . '.' . $ext;
        $n = 1;
        while (isset($assets->names[strtolower($path)])) {
            $n++;
            $path = $dir . $base . '-' . $n . '.' . $ext;
        }
        $assets->names[strtolower($path)] = true;
        $assets->byhash[$dir . $hash] = $path;
        $assets->files[$path] = $file;
        return $path;
    }

    /**
     * A safe file name base from a card key.
     *
     * @param string $key card key
     * @return string
     */
    private static function base_name(string $key): string {
        $base = clean_param(str_replace([' ', '/', '\\'], '-', $key), PARAM_FILE);
        $base = trim($base, '.-_');
        return $base === '' ? 'card' : \core_text::substr($base, 0, 60);
    }

    /**
     * Option letter: 1 => a, 2 => b ...
     *
     * @param int $n 1-based option number
     * @return string
     */
    private static function letter(int $n): string {
        return chr(ord('a') + $n - 1);
    }
}
