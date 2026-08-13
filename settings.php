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

if ($hassiteconfig) {
    // ── Health Report external page ───────────────────────────────────────────
    $ADMIN->add('reports', new admin_externalpage(
        'local_downalert_report',
        get_string('report_title', 'local_downalert'),
        new moodle_url('/local/downalert/report.php'),
        'moodle/site:config'
    ));

    $settings = new admin_settingpage('local_downalert', get_string('pluginname', 'local_downalert'));

    // ── Report link shortcut ──────────────────────────────────────────────────
    $report_url = (new moodle_url('/local/downalert/report.php'))->out();
    $settings->add(new admin_setting_heading(
        'local_downalert/report_link_heading',
        get_string('report_title', 'local_downalert'),
        '<a href="' . $report_url . '" class="btn btn-primary btn-sm">'
        . get_string('report_view', 'local_downalert') . '</a>'
        . ' &nbsp;<span style="font-size:0.88em;color:#6b7280;">'
        . get_string('report_desc', 'local_downalert') . '</span>'
    ));

    // ── Server Monitor Setup Instructions ────────────────────────────────────
    $settings->add(new admin_setting_heading(
        'local_downalert/setup_heading',
        get_string('settings_setup_heading', 'local_downalert'),
        get_string('settings_setup_desc', 'local_downalert')
    ));

    // ── Alert & API key ───────────────────────────────────────────────────────
    $settings->add(new admin_setting_heading(
        'local_downalert/alert_heading',
        get_string('settings_alert_heading', 'local_downalert'),
        ''
    ));

    $settings->add(new admin_setting_configtext(
        'local_downalert/platform_api_key',
        get_string('settings_api_key', 'local_downalert'),
        get_string('settings_api_key_desc', 'local_downalert'),
        '',
        PARAM_ALPHANUMEXT
    ));

    $settings->add(new admin_setting_configtext(
        'local_downalert/alert_email',
        get_string('settings_email', 'local_downalert'),
        get_string('settings_email_desc', 'local_downalert'),
        '',
        PARAM_EMAIL
    ));

    $settings->add(new admin_setting_configtext(
        'local_downalert/alert_from',
        get_string('settings_from', 'local_downalert'),
        get_string('settings_from_desc', 'local_downalert'),
        'noreply@moodle.example.com',
        PARAM_EMAIL
    ));

    $settings->add(new admin_setting_configtext(
        'local_downalert/cooldown_minutes',
        get_string('settings_cooldown', 'local_downalert'),
        get_string('settings_cooldown_desc', 'local_downalert'),
        '30',
        PARAM_INT
    ));

    // ── Health Endpoint ───────────────────────────────────────────────────────
    $settings->add(new admin_setting_heading(
        'local_downalert/health_heading',
        get_string('settings_health_heading', 'local_downalert'),
        get_string('settings_health_heading_desc', 'local_downalert')
    ));

    $settings->add(new admin_setting_configtext(
        'local_downalert/health_token',
        get_string('settings_token', 'local_downalert'),
        get_string('settings_token_desc', 'local_downalert'),
        '',
        PARAM_ALPHANUMEXT
    ));

    // ── Thresholds ────────────────────────────────────────────────────────────
    $settings->add(new admin_setting_heading(
        'local_downalert/thresholds_heading',
        get_string('settings_thresholds_heading', 'local_downalert'),
        ''
    ));

    $settings->add(new admin_setting_configtext(
        'local_downalert/disk_warn_pct',
        get_string('settings_disk_warn', 'local_downalert'),
        get_string('settings_disk_warn_desc', 'local_downalert'),
        '85',
        PARAM_INT
    ));

    $settings->add(new admin_setting_configtext(
        'local_downalert/mem_warn_pct',
        get_string('settings_mem_warn', 'local_downalert'),
        get_string('settings_mem_warn_desc', 'local_downalert'),
        '85',
        PARAM_INT
    ));

    $settings->add(new admin_setting_configtext(
        'local_downalert/db_warn_ms',
        get_string('settings_db_warn_ms', 'local_downalert'),
        get_string('settings_db_warn_ms_desc', 'local_downalert'),
        '500',
        PARAM_INT
    ));

    $ADMIN->add('localplugins', $settings);
}
