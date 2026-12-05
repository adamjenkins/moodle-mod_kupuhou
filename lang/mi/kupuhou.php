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
 * Te reo Māori strings of mod_kupuhou: the learner screens only. Every other string falls back to English.
 *
 * Used when the site has the Māori (mi) language pack and the learner's language, the course's or the activity's
 * forced language is Māori. A draft by the developer, to be checked by a fluent speaker.
 *
 * @package    mod_kupuhou
 * @copyright  2026 Adam Jenkins <adam@wisecat.net>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

$string['cardnumber'] = 'Kāri {$a}';
$string['choicelabels'] = 'A,E,I,O,U,Wh';
$string['counter'] = '{$a->number} o {$a->count}';
$string['exitpractice'] = 'Puta';
$string['feedbackcorrect'] = 'Ka tika!';
$string['feedbackincorrect'] = 'Kāore. Whakamātau anō.';
$string['feedbacknotsaved'] = 'Kāore i tiakina tō whakautu. Tirohia tō hononga, ka tuku anō.';
$string['feedbackplayfailed'] = 'Kāore i taea te whakatangi. Whakamātau anō.';
$string['finish'] = 'Whakaoti';
$string['gotocard'] = 'Haere ki te kāri {$a}';
$string['guestnotice'] = 'Takiuru mai, ka whakauru ki te akoranga hei whakaharatau i ēnei kupu.';
$string['instruction'] = 'Whakarongo ki te kupu, kōwhiria te rekoata ōrite.';
$string['instructionlegend'] = 'Ko tēhea te rekoata ōrite ki te kupu?';
$string['loading'] = 'E uta ana…';
$string['mustmatchhint'] = 'Kōwhiria te rekoata ōrite kia haere tonu ai.';
$string['next'] = 'Whai ake';
$string['nocontentyet'] = 'Kāore anō he kāri i tēnei hohenga.';
$string['nodifficult'] = 'Ka pai! Kāore he kupu uaua hei arotake.';
$string['notlearnernotice'] = 'Mā ngā ākonga o tēnei akoranga anake ēnei kupu e whakaharatau. Pātai atu ki tō kaiako.';
$string['playoption'] = 'Whakarongo ki te {$a}';
$string['playsummary'] = 'Whakarongo: {$a}';
$string['playword'] = 'Whakarongo ki te kupu';
$string['practiseallagain'] = 'Whakaharatau anō i ngā kupu katoa';
$string['practisedifficult'] = 'Whakaharatau i ngā kupu uaua ({$a})';
$string['previewbadge'] = 'Arokite';
$string['previewbanner'] = 'Arokite: kāore he mea e tuhia ki konei.';
$string['previous'] = 'Hoki';
$string['privacynotice'] = 'Ka tuhia ō whakautu, ngā rekoata ka whakarongo koe, me tō ahu whakamua, kia kite ai koe me ō kaiako i tō haere.';
$string['progresslabel'] = 'Ngā kupu kua tika';
$string['progressmeter'] = '{$a->matched} o {$a->total} kua tika';
$string['progresssummary'] = '{$a->total} kupu · {$a->matched} kua tika · {$a->torevisit} hei arotake';
$string['progresstext'] = '{$a->matched} kua tika · {$a->visited} kua kitea · {$a->count} i tēnei wāhanga';
$string['resume'] = 'Haere tonu';
$string['resumeinfo'] = 'I mutu koe i te kāri {$a->position} o {$a->count}.';
$string['resumenotallowed'] = 'Kāore e taea te haere tonu i tēnei hohenga. Tīmata anō.';
$string['resumeolderversion'] = 'Kua rerekē ngā kāri mai i tō tīmatanga. Ka mau tonu tō wāhanga ki ngā kāri tawhito; tīmata anō kia kite i ngā mea hou.';
$string['resumerevision'] = 'Haere tonu te arotake';
$string['returntocourse'] = 'Hoki ki te akoranga';
$string['revisionfinished'] = 'Kua oti te arotake: {$a->matched} o {$a->count} kua tika, {$a->firsttime} i tika tuatahi.';
$string['revisionheading'] = 'Ngā kupu uaua';
$string['revisionnotyet'] = 'Whakaotia tētahi whakaharatau katoa i te tuatahi. Kātahi ka wātea te arotake i ngā kupu uaua.';
$string['revisionsubtitle'] = 'Arotake i ngā kupu uaua';
$string['revisionunfinished'] = 'Kei te haere tonu tētahi wāhanga: whakaotia kia wātea ai te arotake.';
$string['sessionclosed'] = 'Kua mutu tēnei wāhanga whakaharatau.';
$string['sessionfinished'] = 'Kua oti: {$a->matched} o {$a->count} kua tika, {$a->firsttime} i tika tuatahi.';
$string['startagain'] = 'Tīmata anō';
$string['startagaininfo'] = 'Ka mutu te wāhanga o nāianei, ka tīmata he wāhanga hou me ngā kāri katoa.';
$string['startheading'] = 'Whakaharatau i ngā kupu';
$string['startintro'] = 'Ngā kupu: {$a}. Whakarongo ki ia kupu, kōwhiria te rekoata ōrite.';
$string['startpractice'] = 'Tīmata';
$string['submit'] = 'Tuku';
$string['suggestrevisit'] = 'Whakaharatau anō i ngā kupu uaua kia mau ai.';
$string['summaryheading'] = '{$a}: ngā kupu katoa';
$string['summaryintro'] = 'Pāwhiria he pikitia kia rongo i tōna kupu.';
$string['summarylocked'] = 'Whakaotia tētahi whakaharatau katoa kia kite i ngā kupu katoa.';
$string['textsupportchoice'] = 'Whakaaturia ngā kupu tuhituhi i tēnei wāhanga';
$string['textsupportchoice_desc'] = 'Ka kite tō kaiako i tēnei.';
$string['trendheading'] = 'I tika tuatahi, ia wāhanga';
$string['trendpoint'] = '{$a->label}: {$a->right} o {$a->answered} i tika tuatahi';
$string['viewsummary'] = 'Tirohia ngā kupu katoa';
$string['yourprogress'] = 'Tō ahu whakamua';
