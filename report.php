<?php
// This file is part of Moodle - http://moodle.org/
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
// along with Moodle.  If not, see <http://www.gnu.org/licenses/>.

/**
 * Site Down Alert health report: the server monitor's latest results for this server.
 *
 * @package    local_downalert
 * @copyright  2026 LMS Labs
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../config.php');
require_once($CFG->libdir . '/adminlib.php');

require_login();
admin_externalpage_setup('local_downalert_report');

$PAGE->set_title(get_string('report_title', 'local_downalert'));
$PAGE->set_heading(get_string('report_title', 'local_downalert'));

$context = \local_downalert\local\report::export(\local_downalert\local\status_store::load(), time());

echo $OUTPUT->header();
echo $OUTPUT->render_from_template('local_downalert/report', $context);
echo $OUTPUT->footer();
