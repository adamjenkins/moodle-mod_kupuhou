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

namespace mod_kupuhou\form;

defined('MOODLE_INTERNAL') || die();

require_once($CFG->libdir . '/formslib.php');

use mod_kupuhou\local\report_filter;

/**
 * The report filter form. The page turns the submitted values into URL parameters and redirects, so the filters
 * stay in the URL.
 *
 * @package    mod_kupuhou
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class report_filter_form extends \moodleform {
    /**
     * Form definition. Custom data: filter (report_filter).
     *
     * @return void
     */
    protected function definition() {
        $mform = $this->_form;
        /** @var report_filter $filter */
        $filter = $this->_customdata['filter'];
        $mform->addElement('header', 'filterhdr', get_string('report_filter', 'mod_kupuhou'));
        $mform->setExpanded('filterhdr', $filter->is_active());

        if ($filter->get_groupmode() !== NOGROUPS) {
            // Select labels are printed as HTML by formslib.
            $groups = [0 => get_string($filter->sees_all_groups() ? 'report_allgroups' : 'report_mygroups', 'mod_kupuhou')];
            foreach ($filter->get_groups() as $id => $name) {
                $groups[$id] = s($name);
            }
            $mform->addElement('select', 'group', get_string('report_filtergroup', 'mod_kupuhou'), $groups);
        }
        $mform->addElement(
            'select',
            'version',
            get_string('report_filterversion', 'mod_kupuhou'),
            $filter->version_options()
        );
        $mform->addHelpButton('version', 'report_filterversion', 'mod_kupuhou');
        $mform->addElement(
            'select',
            'stype',
            get_string('report_filterscope', 'mod_kupuhou'),
            report_filter::scope_options()
        );
        $mform->addHelpButton('stype', 'report_filterscope', 'mod_kupuhou');
        // Not named like the URL parameters: a date is posted as an array.
        $mform->addElement('date_selector', 'datefrom', get_string('report_from', 'mod_kupuhou'), ['optional' => true]);
        $mform->addElement('date_selector', 'dateto', get_string('report_to', 'mod_kupuhou'), ['optional' => true]);
        $mform->addHelpButton('dateto', 'report_to', 'mod_kupuhou');

        $buttons = [
            $mform->createElement('submit', 'applyfilter', get_string('report_applyfilter', 'mod_kupuhou')),
            $mform->createElement('cancel', 'clearfilter', get_string('report_clearfilter', 'mod_kupuhou')),
        ];
        $mform->addGroup($buttons, 'filterbuttons', '', [' '], false);
    }

    /**
     * Validation: the dates are in order.
     *
     * @param array $data submitted data
     * @param array $files not used
     * @return array errors
     */
    public function validation($data, $files) {
        $errors = parent::validation($data, $files);
        if (!empty($data['datefrom']) && !empty($data['dateto']) && $data['dateto'] < $data['datefrom']) {
            $errors['dateto'] = get_string('report_baddates', 'mod_kupuhou');
        }
        return $errors;
    }

    /**
     * Show the form for a page, or redirect when it was submitted.
     *
     * @param \moodle_url $url page URL without filters
     * @param report_filter $filter filters now set
     * @return self
     */
    public static function handle(\moodle_url $url, report_filter $filter): self {
        $form = new self(new \moodle_url($url, $filter->get_params()), ['filter' => $filter]);
        if ($form->is_cancelled()) {
            redirect($url);
        }
        if ($data = $form->get_data()) {
            $params = [
                'group' => (int) ($data->group ?? 0),
                'version' => (int) $data->version,
                'stype' => (int) $data->stype,
                'from' => (int) $data->datefrom,
                'to' => (int) $data->dateto,
            ];
            // Defaults (current version, full practice, no group, no dates) are all 0 and stay out of the URL.
            $params = array_filter($params, fn($value) => $value !== 0);
            redirect(new \moodle_url($url, $params));
        }
        $form->set_data([
            'group' => $filter->groupid,
            'version' => $filter->version,
            'stype' => $filter->scope,
            'datefrom' => $filter->from,
            'dateto' => $filter->to,
        ]);
        return $form;
    }
}
