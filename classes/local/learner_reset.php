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
use stdClass;

/**
 * Authorised resets from the reset page: who may be reset by whom, and the activity-level reset of every learner.
 *
 * Policy: a reset removes history (it does not start a new reporting epoch); Moodle completion is re-evaluated
 * afterwards, and every reset learner gets a progress_reset event.
 *
 * @package    mod_kupuhou
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class learner_reset {
    /**
     * Users with learner data in the activity: sessions other than staff previews, playback, progress or a learner
     * row.
     *
     * @param stdClass $kupuhou activity record
     * @return int[] user ids, ascending
     */
    public static function affected_users(stdClass $kupuhou): array {
        global $DB;
        $ids = $DB->get_fieldset_select(
            'kupuhou_session',
            'DISTINCT userid',
            'kupuhouid = ? AND sessiontype <> ?',
            [$kupuhou->id, engine::TYPE_PREVIEW]
        );
        foreach (['kupuhou_playback', 'kupuhou_progress', 'kupuhou_learner'] as $table) {
            $ids = array_merge($ids, $DB->get_fieldset_select($table, 'DISTINCT userid', 'kupuhouid = ?', [$kupuhou->id]));
        }
        $ids = array_values(array_unique(array_map('intval', $ids)));
        sort($ids);
        return $ids;
    }

    /**
     * Whether the current user may reset this user: a learner they can see in the reports (groups respected), or,
     * when they see every group, any user with data in the activity (e.g. one whose enrolment has ended).
     *
     * @param stdClass $kupuhou activity record
     * @param \cm_info|stdClass $cm course module
     * @param context_module $context module context
     * @param int $userid user to reset
     * @return bool
     */
    public static function can_reset_user(stdClass $kupuhou, $cm, context_module $context, int $userid): bool {
        global $DB;
        if (!has_capability('mod/kupuhou:resetprogress', $context)) {
            return false;
        }
        $filter = report_filter::create($kupuhou, $cm, $context);
        [$lsql, $params] = $filter->get_learner_sql($context);
        $params['ruserid'] = $userid;
        if ($DB->record_exists_sql("SELECT 1 FROM {user} u WHERE u.id = :ruserid AND u.id IN ($lsql)", $params)) {
            return true;
        }
        return $filter->sees_all_groups() && in_array($userid, self::affected_users($kupuhou), true);
    }

    /**
     * Reset every learner of the activity: delete all learner data (staff previews too), re-evaluate Moodle
     * completion, and log one progress_reset event per affected learner.
     *
     * @param stdClass $kupuhou activity record
     * @param context_module $context module context
     * @return int[] ids of the learners whose data was removed
     */
    public static function reset_all(stdClass $kupuhou, context_module $context): array {
        $affected = self::affected_users($kupuhou);
        progress::delete_all_user_data($kupuhou);
        progress::reevaluate_all($kupuhou, $context);
        foreach ($affected as $userid) {
            \mod_kupuhou\event\progress_reset::create([
                'objectid' => $kupuhou->id,
                'context' => $context,
                'relateduserid' => $userid,
                'other' => ['all' => true],
            ])->trigger();
        }
        return $affected;
    }
}
