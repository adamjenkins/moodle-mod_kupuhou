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

namespace mod_kupuhou\task;

use context_module;
use mod_kupuhou\local\content;
use mod_kupuhou\local\engine;

/**
 * Daily cleanup of data that only lives for a while.
 *
 * - Staff preview sessions (never learner data) whose last action is more than a day old are deleted with their
 *   presentations and choices (engine::delete_sessions()).
 * - Retired content versions that no session and no playback record refers to any more are deleted with their
 *   cards, options and media (content::delete_unused_version()). Activities whose course module is missing are
 *   skipped (their data goes with the activity).
 *
 * Bulk-import staging needs no cleanup here: the uploaded package and the preview data live in the user's draft
 * file area, which core deletes when it is more than four days old (file_storage::cron(), run by
 * \core\task\file_trash_cleanup_task).
 *
 * @package    mod_kupuhou
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class cleanup extends \core\task\scheduled_task {
    /** @var int Age (seconds since the last action) after which a staff preview session is deleted. */
    const PREVIEW_LIFETIME = DAYSECS;

    /**
     * Name shown on the scheduled tasks page.
     *
     * @return string
     */
    public function get_name() {
        return get_string('taskcleanup', 'mod_kupuhou');
    }

    /**
     * Run the cleanup.
     *
     * @return void
     */
    public function execute() {
        $previews = $this->delete_old_previews(time() - self::PREVIEW_LIFETIME);
        mtrace('mod_kupuhou: deleted ' . $previews . ' old preview session(s).');
        $versions = $this->delete_unused_versions();
        mtrace('mod_kupuhou: deleted ' . $versions . ' unused retired version(s).');
    }

    /**
     * Delete staff preview sessions whose last action is older than a time.
     *
     * @param int $before last action before this time
     * @return int number of sessions deleted
     */
    public function delete_old_previews(int $before): int {
        global $DB;
        $ids = $DB->get_fieldset_select(
            'kupuhou_session',
            'id',
            'sessiontype = ? AND timemodified < ?',
            [engine::TYPE_PREVIEW, $before]
        );
        engine::delete_sessions($ids);
        return count($ids);
    }

    /**
     * Delete retired versions that no session or playback refers to.
     *
     * @return int number of versions deleted
     */
    public function delete_unused_versions(): int {
        global $DB;
        $sql = "SELECT v.*
                  FROM {kupuhou_version} v
                 WHERE v.status = :retired
                       AND NOT EXISTS (SELECT 1 FROM {kupuhou_session} s WHERE s.versionid = v.id)
                       AND NOT EXISTS (SELECT 1 FROM {kupuhou_playback} p WHERE p.versionid = v.id)
              ORDER BY v.kupuhouid, v.id";
        $versions = $DB->get_records_sql($sql, ['retired' => content::STATUS_RETIRED]);
        $contexts = [];
        $deleted = 0;
        foreach ($versions as $version) {
            $kupuhouid = (int) $version->kupuhouid;
            if (!array_key_exists($kupuhouid, $contexts)) {
                $cm = get_coursemodule_from_instance('kupuhou', $kupuhouid, 0, false, IGNORE_MISSING);
                $contexts[$kupuhouid] = $cm ? context_module::instance($cm->id, IGNORE_MISSING) : null;
            }
            if (!$contexts[$kupuhouid]) {
                continue;
            }
            // Checked again inside, in case a session started on it since the query.
            if (content::delete_unused_version($contexts[$kupuhouid], $version)) {
                $deleted++;
            }
        }
        return $deleted;
    }
}
