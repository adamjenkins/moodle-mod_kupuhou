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
 * Upgrade steps of mod_kupuhou.
 *
 * @package    mod_kupuhou
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

/**
 * Upgrade the plugin.
 *
 * @param int $oldversion the version being upgraded from
 * @return bool
 */
function xmldb_kupuhou_upgrade($oldversion) {
    global $DB;
    $dbman = $DB->get_manager();

    if ($oldversion < 2026120500) {
        // New activities open the next card by themselves after a correct answer. Existing activities keep theirs.
        $table = new xmldb_table('kupuhou');
        $field = new xmldb_field('autoadvance', XMLDB_TYPE_INTEGER, '1', null, XMLDB_NOTNULL, null, '1', 'requirecorrect');
        $dbman->change_field_default($table, $field);

        // A course's own look for its activities.
        $table = new xmldb_table('kupuhou_appearance');
        $table->add_field('id', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, XMLDB_SEQUENCE, null);
        $table->add_field('courseid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, null);
        $table->add_field('colours', XMLDB_TYPE_TEXT, null, null, null, null, null);
        $table->add_field('timemodified', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
        $table->add_key('primary', XMLDB_KEY_PRIMARY, ['id']);
        $table->add_key('courseid', XMLDB_KEY_FOREIGN_UNIQUE, ['courseid'], 'course', ['id']);
        if (!$dbman->table_exists($table)) {
            $dbman->create_table($table);
        }

        // The site default for new activities becomes Yes too (No was the old default).
        if ((string) get_config('mod_kupuhou', 'autoadvance') === '0') {
            set_config('autoadvance', 1, 'mod_kupuhou');
        }

        upgrade_mod_savepoint(true, 2026120500, 'kupuhou');
    }

    return true;
}
