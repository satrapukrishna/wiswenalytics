<?php
/**
 * Client (tenant) settings. Copy to client.php (git-ignored) for each deployment.
 *
 * table_prefix: every table of the module is <table_prefix> + a NIFT BMS base name, e.g.
 *   'nift_'     -> nift_newbms_devices, nift_newbms_device_sensors, nift_newbms_device_sensor_logs_today, ...
 *   'abc_'      -> abc_newbms_devices, ...
 *   'MAfzjAaP_' -> the existing NIFT Mumbai tenant tables (case must match on Linux servers)
 * Rule: starts with a letter, then letters/digits, ends with "_" (max 33 characters).
 * After changing it run:  php database/install.php
 */
return [
    'client_code'  => 'client',          // short label (logs, file names)
    'client_name'  => 'Client Name',     // shown in the module header
    'table_prefix' => 'client_',
];
