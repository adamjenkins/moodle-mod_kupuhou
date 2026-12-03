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

use cm_info;
use context_module;
use moodle_url;
use stdClass;

/**
 * The report filters: group, content version, session type and dates. Read from the URL, so a filtered report can
 * be bookmarked, and shown on the page and in every CSV export.
 *
 * Groups: in separate groups mode a viewer without moodle/site:accessallgroups sees only the learners of their own
 * groups, also when "all groups" is chosen; a viewer with no group sees nobody.
 *
 * @package    mod_kupuhou
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class report_filter {
    /** @var int Version filter: the published version. */
    const VERSION_CURRENT = 0;
    /** @var int Version filter: every published or retired version. */
    const VERSION_ALL = -1;

    /** @var int Session types: full practice only (default, used for recognition comparisons). */
    const SCOPE_FULL = 0;
    /** @var int Session types: targeted revision only. */
    const SCOPE_REVISION = 1;
    /** @var int Session types: full practice and targeted revision. */
    const SCOPE_BOTH = 2;

    /** @var int group id, 0 = every group the viewer may see */
    public $groupid = 0;
    /** @var int version filter: VERSION_CURRENT, VERSION_ALL or a version id */
    public $version = self::VERSION_CURRENT;
    /** @var int SCOPE_* */
    public $scope = self::SCOPE_FULL;
    /** @var int first day, as a timestamp, 0 = no limit */
    public $from = 0;
    /** @var int last day (included), as a timestamp, 0 = no limit */
    public $to = 0;

    /** @var int group mode of the activity */
    protected $groupmode = NOGROUPS;
    /** @var array groups the viewer may choose: id => plain-text name */
    protected $groups = [];
    /** @var bool whether the viewer sees every learner when no group is chosen */
    protected $allgroups = true;
    /** @var array versions that can be chosen: id => version record */
    protected $versions = [];
    /** @var int id of the published version, 0 = none */
    protected $currentversionid = 0;

    /**
     * Read the filters of this request.
     *
     * @param stdClass $kupuhou activity record
     * @param cm_info|stdClass $cm course module
     * @param context_module $context module context
     * @return self
     */
    public static function from_request(stdClass $kupuhou, $cm, context_module $context): self {
        return self::create($kupuhou, $cm, $context, [
            'group' => optional_param('group', 0, PARAM_INT),
            'version' => optional_param('version', self::VERSION_CURRENT, PARAM_INT),
            'stype' => optional_param('stype', self::SCOPE_FULL, PARAM_INT),
            'from' => optional_param('from', 0, PARAM_INT),
            'to' => optional_param('to', 0, PARAM_INT),
        ]);
    }

    /**
     * Build the filters from values (URL parameters), keeping only values the viewer may use.
     *
     * @param stdClass $kupuhou activity record
     * @param cm_info|stdClass $cm course module
     * @param context_module $context module context
     * @param array $values group, version, stype, from, to
     * @return self
     */
    public static function create(stdClass $kupuhou, $cm, context_module $context, array $values = []): self {
        global $DB;
        $filter = new self();
        $filter->groupmode = (int) groups_get_activity_groupmode($cm);
        if ($filter->groupmode !== NOGROUPS) {
            foreach (groups_get_activity_allowed_groups($cm) as $group) {
                $filter->groups[(int) $group->id] = format_string($group->name, true, ['context' => $context,
                    'escape' => false]);
            }
            $filter->allgroups = $filter->groupmode !== SEPARATEGROUPS
                || has_capability('moodle/site:accessallgroups', $context);
        }
        $groupid = (int) ($values['group'] ?? 0);
        $filter->groupid = isset($filter->groups[$groupid]) ? $groupid : 0;

        $filter->currentversionid = (int) $kupuhou->currentversionid;
        $filter->versions = $DB->get_records_select(
            'kupuhou_version',
            'kupuhouid = ? AND status <> ?',
            [$kupuhou->id, content::STATUS_DRAFT],
            'versionnum DESC, id DESC'
        );
        $version = (int) ($values['version'] ?? self::VERSION_CURRENT);
        if ($version !== self::VERSION_ALL && !isset($filter->versions[$version])) {
            $version = self::VERSION_CURRENT;
        }
        if ($version === $filter->currentversionid && $version > 0) {
            $version = self::VERSION_CURRENT;
        }
        $filter->version = $version;

        $scope = (int) ($values['stype'] ?? self::SCOPE_FULL);
        $filter->scope = in_array($scope, [self::SCOPE_FULL, self::SCOPE_REVISION, self::SCOPE_BOTH], true) ? $scope
            : self::SCOPE_FULL;
        $filter->from = max(0, (int) ($values['from'] ?? 0));
        $filter->to = max(0, (int) ($values['to'] ?? 0));
        if ($filter->from && $filter->to && $filter->to < $filter->from) {
            $filter->to = 0;
        }
        return $filter;
    }

    /**
     * URL parameters of the filters (defaults left out).
     *
     * @return array
     */
    public function get_params(): array {
        $params = [];
        if ($this->groupid) {
            $params['group'] = $this->groupid;
        }
        if ($this->version !== self::VERSION_CURRENT) {
            $params['version'] = $this->version;
        }
        if ($this->scope !== self::SCOPE_FULL) {
            $params['stype'] = $this->scope;
        }
        if ($this->from) {
            $params['from'] = $this->from;
        }
        if ($this->to) {
            $params['to'] = $this->to;
        }
        return $params;
    }

    /**
     * Whether any filter differs from the defaults.
     *
     * @return bool
     */
    public function is_active(): bool {
        return (bool) $this->get_params();
    }

    /**
     * The group mode of the activity.
     *
     * @return int
     */
    public function get_groupmode(): int {
        return $this->groupmode;
    }

    /**
     * Groups the viewer may choose.
     *
     * @return string[] id => plain-text name
     */
    public function get_groups(): array {
        return $this->groups;
    }

    /**
     * Whether "all groups" means every learner (false in separate groups for a viewer without accessallgroups).
     *
     * @return bool
     */
    public function sees_all_groups(): bool {
        return $this->allgroups;
    }

    /**
     * Versions that can be chosen.
     *
     * @return stdClass[] id => version record
     */
    public function get_versions(): array {
        return $this->versions;
    }

    /**
     * The version ids in scope, or null for every version.
     *
     * @return int[]|null
     */
    public function get_versionids(): ?array {
        if ($this->version === self::VERSION_ALL) {
            return null;
        }
        if ($this->version === self::VERSION_CURRENT) {
            return $this->currentversionid ? [$this->currentversionid] : [];
        }
        return [$this->version];
    }

    /**
     * Whether a session type is in the chosen scope.
     *
     * @param int $sessiontype engine::TYPE_*
     * @return bool
     */
    public function scope_includes(int $sessiontype): bool {
        if ($sessiontype === engine::TYPE_PREVIEW) {
            return false;
        }
        if ($this->scope === self::SCOPE_BOTH) {
            return true;
        }
        return $this->scope === self::SCOPE_REVISION ? $sessiontype === engine::TYPE_REVISION
            : $sessiontype === engine::TYPE_FULL;
    }

    /**
     * Whether a time is inside the dates. Days are the viewer's own.
     *
     * @param int $time timestamp
     * @return bool
     */
    public function in_range(int $time): bool {
        if ($this->from && $time < $this->from) {
            return false;
        }
        if ($this->to) {
            // The last day is included; a day may be 23 or 25 hours long.
            $end = (new \DateTimeImmutable('@' . $this->to))->setTimezone(\core_date::get_user_timezone_object())
                ->modify('+1 day')->getTimestamp();
            return $time < $end;
        }
        return true;
    }

    /**
     * Whether a date range is set.
     *
     * @return bool
     */
    public function has_dates(): bool {
        return $this->from > 0 || $this->to > 0;
    }

    /**
     * SQL returning the ids of the eligible learners: users with an active enrolment and mod/kupuhou:practise, in the
     * chosen group (or the viewer's groups in separate groups mode).
     *
     * @param context_module $context module context
     * @return array [SQL selecting one column of user ids, named params]
     */
    public function get_learner_sql(context_module $context): array {
        if ($this->groupid) {
            $groupids = [$this->groupid];
        } else if ($this->allgroups) {
            $groupids = 0;
        } else if ($this->groups) {
            $groupids = array_keys($this->groups);
        } else {
            return ['SELECT u.id FROM {user} u WHERE 1 = 0', []];
        }
        return get_enrolled_sql($context, 'mod/kupuhou:practise', $groupids, true);
    }

    /**
     * The applied filters as label/value pairs (plain text), for the page and the CSV metadata.
     *
     * @return array[] each ['label' => string, 'value' => string]
     */
    public function describe(): array {
        $items = [];
        if ($this->groupmode !== NOGROUPS) {
            if ($this->groupid) {
                $group = $this->groups[$this->groupid];
            } else {
                $group = get_string($this->allgroups ? 'report_allgroups' : 'report_mygroups', 'mod_kupuhou');
            }
            $items[] = ['label' => get_string('report_filtergroup', 'mod_kupuhou'), 'value' => $group];
        }
        $items[] = ['label' => get_string('report_filterversion', 'mod_kupuhou'), 'value' => $this->version_label()];
        $scopes = self::scope_options();
        $items[] = ['label' => get_string('report_filterscope', 'mod_kupuhou'), 'value' => $scopes[$this->scope]];
        $format = get_string('strftimedate', 'langconfig');
        $items[] = [
            'label' => get_string('report_filterdates', 'mod_kupuhou'),
            'value' => $this->has_dates() ? get_string('report_daterange', 'mod_kupuhou', [
                'from' => $this->from ? userdate($this->from, $format) : get_string('report_nolimit', 'mod_kupuhou'),
                'to' => $this->to ? userdate($this->to, $format) : get_string('report_nolimit', 'mod_kupuhou'),
            ]) : get_string('report_alldates', 'mod_kupuhou'),
        ];
        return $items;
    }

    /**
     * Label of the chosen version.
     *
     * @return string
     */
    public function version_label(): string {
        if ($this->version === self::VERSION_ALL) {
            return get_string('report_allversions', 'mod_kupuhou');
        }
        $id = $this->version === self::VERSION_CURRENT ? $this->currentversionid : $this->version;
        if (!$id || !isset($this->versions[$id])) {
            return get_string('report_noversion', 'mod_kupuhou');
        }
        $key = $id === $this->currentversionid ? 'report_versioncurrent' : 'report_versionnum';
        return get_string($key, 'mod_kupuhou', (int) $this->versions[$id]->versionnum);
    }

    /**
     * Version choices for the form.
     *
     * @return string[] value => plain-text label
     */
    public function version_options(): array {
        $options = [self::VERSION_CURRENT => get_string('report_versioncurrentdefault', 'mod_kupuhou'),
            self::VERSION_ALL => get_string('report_allversions', 'mod_kupuhou')];
        foreach ($this->versions as $version) {
            if ((int) $version->id === $this->currentversionid) {
                continue;
            }
            $options[(int) $version->id] = get_string('report_versionnum', 'mod_kupuhou', (int) $version->versionnum);
        }
        return $options;
    }

    /**
     * Session type choices.
     *
     * @return string[] SCOPE_* => label
     */
    public static function scope_options(): array {
        return [
            self::SCOPE_FULL => get_string('report_scopefull', 'mod_kupuhou'),
            self::SCOPE_REVISION => get_string('report_scoperevision', 'mod_kupuhou'),
            self::SCOPE_BOTH => get_string('report_scopeboth', 'mod_kupuhou'),
        ];
    }

    /**
     * A URL with the filters added.
     *
     * @param moodle_url $url URL
     * @return moodle_url
     */
    public function add_to_url(moodle_url $url): moodle_url {
        return new moodle_url($url, $this->get_params());
    }
}
