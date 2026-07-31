<?php
defined('MOODLE_INTERNAL') || die();

$tasks = [
    [
        'classname'   => '\local_downalert\task\check_health',
        'blocking'    => 0,
        'minute'      => '*/5',
        'hour'        => '*',
        'day'         => '*',
        'month'       => '*',
        'dayofweek'   => '*',
        'disabled'    => 0,
    ],
    [
        // Register with the AI Grader platform daily so the server monitor
        // can discover all sites automatically.
        'classname'   => '\local_downalert\task\register_with_platform',
        'blocking'    => 0,
        'minute'      => '30',
        'hour'        => '3',
        'day'         => '*',
        'month'       => '*',
        'dayofweek'   => '*',
        'disabled'    => 0,
    ],
];
