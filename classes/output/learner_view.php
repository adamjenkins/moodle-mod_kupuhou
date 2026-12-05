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

namespace mod_kupuhou\output;

use context_module;
use mod_kupuhou\local\appearance;
use mod_kupuhou\local\content;
use mod_kupuhou\local\engine;
use mod_kupuhou\local\progress;
use moodle_url;
use renderable;
use renderer_base;
use stdClass;
use templatable;

/**
 * The activity page: what the learner (or staff member) can do next.
 *
 * @package    mod_kupuhou
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class learner_view implements renderable, templatable {
    /**
     * Constructor.
     *
     * @param stdClass $kupuhou activity record
     * @param \cm_info|stdClass $cm course module
     * @param context_module $context context
     * @param int $userid current user
     */
    public function __construct(
        /** @var stdClass activity */
        protected stdClass $kupuhou,
        /** @var \cm_info|stdClass course module */
        protected $cm,
        /** @var context_module context */
        protected context_module $context,
        /** @var int user */
        protected int $userid
    ) {
    }

    /**
     * Export for the start template.
     *
     * @param renderer_base $output renderer
     * @return array
     */
    public function export_for_template(renderer_base $output): array {
        $kupuhou = $this->kupuhou;
        $cmid = (int) $this->cm->id;
        $version = content::get_current_version($kupuhou);
        $learner = engine::is_learner($this->context);
        $staff = engine::can_preview($this->context);
        $practiceurl = (new moodle_url('/mod/kupuhou/practice.php'))->out(false);
        $data = [
            'cmid' => $cmid,
            'sesskey' => sesskey(),
            'practiceurl' => $practiceurl,
            'haspublished' => (bool) $version,
            'cardcount' => $version ? (int) $version->cardcount : 0,
            'learner' => $learner,
            'staff' => $staff,
            'textsupportoption' => $learner && !empty($kupuhou->textsupport) && empty($kupuhou->showwordcards),
            'canresume' => false,
            'resumeurl' => '',
            'resumeolderversion' => false,
            'revisionenabled' => !empty($kupuhou->enablerevision),
            'revisionactiveurl' => '',
            'difficultcount' => 0,
            'revisionavailable' => false,
            'revisionnone' => false,
            'revisionnotyet' => false,
            'revisionunfinished' => false,
            'summaryurl' => '',
            'progress' => null,
            'stafflinks' => [],
            // A guest is asked to log in; a logged-in user who is not a learner here, to enrol.
            'guestnotice' => !$learner && !$staff && isguestuser(),
            'notlearnernotice' => !$learner && !$staff && !isguestuser(),
        ];
        $data += appearance::template_context((int) $this->cm->course);
        if ($learner && $version) {
            $active = engine::get_active_session($kupuhou, $this->userid, engine::TYPE_FULL);
            if ($active && !empty($kupuhou->allowresume)) {
                $data['canresume'] = true;
                $data['resumeurl'] = (new moodle_url(
                    '/mod/kupuhou/practice.php',
                    ['id' => $cmid, 'session' => $active->id]
                ))->out(false);
                $data['resumeolderversion'] = (int) $active->versionid !== (int) $version->id;
                $data['resumeposition'] = (int) $active->position + 1;
                $data['resumecount'] = (int) $active->cardcount;
            }
            if (!empty($kupuhou->enablerevision)) {
                $activerevision = engine::get_active_session($kupuhou, $this->userid, engine::TYPE_REVISION);
                if ($activerevision) {
                    $data['revisionactiveurl'] = (new moodle_url(
                        '/mod/kupuhou/practice.php',
                        ['id' => $cmid, 'session' => $activerevision->id]
                    ))->out(false);
                }
                $difficult = progress::difficult_words($kupuhou, $this->userid);
                $data['difficultcount'] = count($difficult['stableids']);
                $data['revisionavailable'] = $data['difficultcount'] > 0;
                $data['revisionnone'] = $difficult['baseline'] && !$data['difficultcount'];
                $data['revisionnotyet'] = !$difficult['baseline'];
                $data['revisionunfinished'] = !$difficult['baseline'] && $difficult['unfinished'];
            }
            if (progress::summary_unlocked($kupuhou, $this->userid)) {
                $data['summaryurl'] = (new moodle_url('/mod/kupuhou/summary.php', ['id' => $cmid]))->out(false);
            }
            if (!empty($kupuhou->showprogress)) {
                $data['progress'] = self::progress_context(progress::learner_summary($kupuhou, $this->userid));
            }
        }
        if ($staff) {
            if ($version) {
                $data['summaryurl'] = (new moodle_url('/mod/kupuhou/summary.php', ['id' => $cmid]))->out(false);
            }
            foreach (
                [
                ['mod/kupuhou:managecards', '/mod/kupuhou/manage.php', 'managecards'],
                ['mod/kupuhou:importcards', '/mod/kupuhou/import.php', 'importcards'],
                ['mod/kupuhou:viewreports', '/mod/kupuhou/report.php', 'reports'],
                ] as [$capability, $path, $string]
            ) {
                if (has_capability($capability, $this->context)) {
                    $data['stafflinks'][] = ['url' => (new moodle_url($path, ['id' => $cmid]))->out(false),
                        'label' => get_string($string, 'mod_kupuhou')];
                }
            }
            $data['hasstafflinks'] = (bool) $data['stafflinks'];
        }
        return $data;
    }

    /**
     * The template context of a learner's progress summary.
     *
     * @param array $summary progress::learner_summary()
     * @return array|null
     */
    public static function progress_context(array $summary): ?array {
        if (!$summary['total']) {
            return null;
        }
        $percent = (int) round(100 * $summary['matched'] / $summary['total']);
        $a = (object) ['total' => $summary['total'], 'matched' => $summary['matched'],
            'torevisit' => $summary['torevisit'], 'practised' => $summary['practised']];
        $trend = [];
        foreach ($summary['trend'] as $point) {
            $trend[] = ['label' => $point['label'], 'rate' => $point['rate'],
                'text' => get_string('trendpoint', 'mod_kupuhou', (object) $point)];
        }
        return [
            'text' => get_string('progresssummary', 'mod_kupuhou', $a),
            'percent' => $percent,
            'meterlabel' => get_string('progressmeter', 'mod_kupuhou', $a),
            'suggest' => $summary['torevisit'] > 0,
            'hastrend' => (bool) $trend,
            'trend' => $trend,
        ];
    }
}
