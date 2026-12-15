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
 * Teacher: every marked answer, by class, with a search by learner name.
 *
 * Also opened from a cell of the learners × school tips grid, to show one learner's answers behind that result.
 *
 * @package    mod_aispeakwrite
 * @copyright  2026 LMS Hosting Services
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require(__DIR__ . '/../../config.php');

use mod_aispeakwrite\output\teacher;

$id = required_param('id', PARAM_INT);
$groupid = optional_param('group', -1, PARAM_INT);
$search = trim(optional_param('q', '', PARAM_TEXT));
$userid = optional_param('user', 0, PARAM_INT);
$rule = optional_param('rule', '', PARAM_TEXT);
$page = optional_param('page', 0, PARAM_INT);
$cm = get_coursemodule_from_id('aispeakwrite', $id, 0, false, MUST_EXIST);
$course = $DB->get_record('course', ['id' => $cm->course], '*', MUST_EXIST);
$instance = $DB->get_record('aispeakwrite', ['id' => $cm->instance], '*', MUST_EXIST);

require_login($course, false, $cm);
$context = context_module::instance($cm->id);
require_capability('mod/aispeakwrite:viewreports', $context);
$rule = preg_match('/^(tip|grammar|content):[a-z0-9-]{1,60}$/', $rule) ? $rule : '';

$params = ['id' => $cm->id];
if ($groupid >= 0) {
    $params['group'] = $groupid;
}
if ($search !== '') {
    $params['q'] = $search;
}
if ($userid) {
    $params['user'] = $userid;
}
if ($rule !== '') {
    $params['rule'] = $rule;
}
$url = new moodle_url('/mod/aispeakwrite/submissions.php', $params);
$PAGE->set_url($url, ['page' => $page]);
$PAGE->set_title(format_string($instance->name) . ': ' . get_string('submissions', 'mod_aispeakwrite'));
$PAGE->set_heading(format_string($course->fullname));
$PAGE->add_body_class('asw-page');

$data = teacher::submissions($instance, $cm, $context, $groupid, $search, $userid, $rule, $page, $url);

echo $OUTPUT->header();
echo $OUTPUT->render_from_template('mod_aispeakwrite/submissions', $data);
echo $OUTPUT->paging_bar($data['total'], $page, teacher::PERPAGE, $url);
echo $OUTPUT->footer();
