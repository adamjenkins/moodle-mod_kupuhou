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

/**
 * CSV for the report exports: UTF-8 with a byte order mark (so spreadsheets keep macrons), RFC 4180 quoting, and a
 * guard against spreadsheet formula injection (core's CSV writer has none).
 *
 * Building the file (build()) is separate from sending it (send(), which ends the request), so the content can be
 * tested.
 *
 * @package    mod_kupuhou
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class csv_writer {
    /** @var string UTF-8 byte order mark. */
    const BOM = "\xEF\xBB\xBF";

    /**
     * Neutralise a text cell a spreadsheet would run as a formula: a leading = + - @ (also after leading spaces,
     * tabs, carriage returns or line feeds), or a leading tab or carriage return, gets an apostrophe in front.
     * Numbers are left alone.
     *
     * @param mixed $value cell value
     * @return string
     */
    public static function guard($value): string {
        if ($value === null) {
            return '';
        }
        if (is_int($value) || is_float($value)) {
            return (string) $value;
        }
        if (is_bool($value)) {
            return $value ? '1' : '0';
        }
        $text = (string) $value;
        return preg_match('/^[\t\r]|^[ \t\r\n]*[=+\-@]/', $text) ? "'" . $text : $text;
    }

    /**
     * Quote one cell.
     *
     * @param string $text cell text (already guarded)
     * @return string
     */
    protected static function quote(string $text): string {
        if ($text === '' || !preg_match('/[",\r\n]|^\s|\s$/', $text)) {
            return $text;
        }
        return '"' . str_replace('"', '""', $text) . '"';
    }

    /**
     * The CSV text of rows (each a list of cells), with the byte order mark.
     *
     * @param array[] $rows rows of cells
     * @return string
     */
    public static function build(array $rows): string {
        $lines = [];
        foreach ($rows as $row) {
            $cells = [];
            foreach (array_values($row) as $value) {
                $cells[] = self::quote(self::guard($value));
            }
            $lines[] = implode(',', $cells);
        }
        return self::BOM . implode("\r\n", $lines) . "\r\n";
    }

    /**
     * Send CSV text as a download. Ends the request: never call it from a unit test.
     *
     * @param string $filename file name without extension
     * @param string $content CSV text from build()
     * @return void
     */
    public static function send(string $filename, string $content): void {
        global $CFG;
        require_once($CFG->libdir . '/filelib.php');
        \core\session\manager::write_close();
        send_file($content, clean_filename($filename) . '.csv', 0, 0, true, true, 'text/csv; charset=utf-8');
    }
}
