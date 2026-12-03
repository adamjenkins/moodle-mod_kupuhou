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
 * Tests of the formula guards of the report CSV writer and the card exporter.
 *
 * @package    mod_kupuhou
 * @category   test
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[CoversClass(csv_writer::class)]
#[CoversClass(exporter::class)]
final class csv_writer_test extends \basic_testcase {
    /**
     * A formula after leading spaces, tabs, carriage returns or line feeds is neutralised by both guards, and text
     * that only contains such characters later on is left alone.
     *
     * @return void
     */
    public function test_formula_after_leading_whitespace(): void {
        $cases = [' =SUM(A1)', "  +1", "\t-2", "\r@A1", "\n=HYPERLINK(\"x\")", " \r\n\t=1+1"];
        foreach ($cases as $cell) {
            $this->assertSame("'" . $cell, csv_writer::guard($cell), json_encode($cell));
            $this->assertSame("'" . $cell, exporter::guard_cell($cell), json_encode($cell));
        }
        $this->assertSame('kia ora = hello', csv_writer::guard('kia ora = hello'));
        $this->assertSame(' kāroti', csv_writer::guard(' kāroti'));
        $this->assertSame('a - b', exporter::guard_cell('a - b'));
    }
}
