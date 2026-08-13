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
 * local_downalert file.
 *
 * @package    local_downalert
 * @copyright  2026 LMS-Labs
 * @license    http://www.gnu.org/licenses/gpl-3.0.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

function xmldb_local_downalert_install() {
    global $DB;

    $dbman = $DB->get_manager();

    $table = new xmldb_table('local_downalert_alerts');
    $table->add_field('id',          XMLDB_TYPE_INTEGER, '10',    null, XMLDB_NOTNULL, XMLDB_SEQUENCE);
    $table->add_field('checkname',   XMLDB_TYPE_CHAR,    '100',   null, XMLDB_NOTNULL, null, '');
    $table->add_field('status',      XMLDB_TYPE_CHAR,    '20',    null, XMLDB_NOTNULL, null, 'ok');
    $table->add_field('message',     XMLDB_TYPE_TEXT,    null,    null, null,          null, null);
    $table->add_field('emailsent',   XMLDB_TYPE_INTEGER, '1',     null, XMLDB_NOTNULL, null, '0');
    $table->add_field('timecreated', XMLDB_TYPE_INTEGER, '10',    null, XMLDB_NOTNULL, null, '0');

    $table->add_key('primary', XMLDB_KEY_PRIMARY, ['id']);
    $table->add_index('checkname_time', XMLDB_INDEX_NOTUNIQUE, ['checkname', 'timecreated']);

    if (!$dbman->table_exists($table)) {
        $dbman->create_table($table);
    }

    // Auto-generate a secure health token so admins never need to set one manually.
    // The token is stored in Moodle config and sent to the AI Grader platform during
    // site registration so the server monitor can authenticate ping requests.
    $existing = get_config('local_downalert', 'health_token');
    if (empty($existing)) {
        set_config('health_token', bin2hex(random_bytes(16)), 'local_downalert');
    }

    return true;
}
