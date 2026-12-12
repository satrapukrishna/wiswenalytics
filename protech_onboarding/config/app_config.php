<?php
/**
 * Protech Device Onboarding - application settings (no secrets here).
 * Secrets live in database.php and api_config.php (both git-ignored).
 * Optional per-server overrides: create app_config.local.php returning an array
 * with only the keys to change; it is merged over this file and git-ignored.
 */
return [

    'app_name' => 'Protech Devices',
    'timezone' => 'Asia/Kolkata',

    // ------------------------------------------------------------ Authentication
    'auth' => [
        // 'wenalytics' = reuse the Wenalytics (CodeIgniter 3) login session, read-only.
        // 'local'      = standalone login using 'local_users' below.
        'mode' => 'local',

        // Who may open the module (wenalytics mode). A user passes if their role is
        // listed OR their user_id is listed.
        'allowed_roles'    => ['superadmin'],
        'allowed_user_ids' => [],          // e.g. [27] to allow the Mumbai client login

        // Wenalytics session settings (must match application/config/config.php)
        'wenalytics' => [
            'base_url'        => null,          // null = auto-detect (parent folder of this module)
            'login_path'      => 'Admin',       // where to send users who are not logged in
            'cookie_name'     => 'ci_session',  // $config['sess_cookie_name']
            'save_path'       => null,          // $config['sess_save_path']; null = PHP session.save_path
            'expiration'      => 72000,         // $config['sess_expiration'] (seconds)
        ],

        // Only for mode = 'local': username => password_hash(...)
        'local_users' => [],
    ],

    // ---------------------------------------------------------------- Cron
    'cron' => [
        'interval_minutes'          => 5,       // 2 or 5 (cron entry itself runs every minute)
        'yesterday_catchup_minutes' => 60,      // after midnight, also re-sync yesterday for this long
        'rollup_time'               => '01:15', // nightly rollup runs on the first cron run after this time
        'today_retention_days'      => 2,       // raw rows kept in newbms_device_sensor_logs_today after rollup
        'insert_chunk'              => 500,
        // Also keep every raw Protech JSON response in newbms_api_raw_payloads, for audits/debugging.
        // Large: about 3.5 MB per call for an 89-sensor store (~1 GB/day at a 5-minute interval).
        'store_raw_payloads'        => false,
        // Shared secret for URL-triggered cron: cron/protech_sync_cron.php?key=...
        // Empty = URL trigger disabled (CLI only).
        'cron_key'                  => '',
    ],

    // Read-only JSON API for other apps (api/device_api.php?key=...). Empty = disabled.
    'device_api_key' => '',

    // -------------------------------------------------------- Sensor monitor
    'monitor' => [
        'online_minutes'        => 120,   // ONLINE when last reading is at most this old
        'offline_minutes'       => 1440,  // OFFLINE up to this age, DISCONNECTED beyond
        'default_interval_min'  => 10,    // expected reading interval when it cannot be detected
        'max_range_days'        => 31,    // custom range limit
        'page_size'             => 100,
    ],

    // ------------------------------------------- Dummy devices / virtual sensors
    // Simulation only: stored in newbms_protech_dummy_* tables, never sent to Protech.
    'dummy' => [
        'snapshot_minutes'      => 5,    // cron/dummy_snapshot_cron.php records every dummy sensor this often
        'retention_days'        => 90,   // dummy reading history kept this long
        'default_stale_minutes' => 120,  // mapped real sensor counts as unavailable when its reading is older
    ],

    // ------------------------------------------- Onboarding type suggestions
    // Ordered rules; first match wins. 'field' is a Protech row field.
    // 'sensor_type' = newbms_device_sensor_types.SensorTypeCode, 'device_type' = newbms_devicetypes.DeviceTypeCode.
    'sensor_type_rules' => [
        ['field' => 'LineConnected', 'regex' => '/TripStatus$/i',            'sensor_type' => 'motor_trip_status', 'device_type' => 'MC'],
        ['field' => 'LineConnected', 'regex' => '/^Motor.*ON\s*Status/i',     'sensor_type' => 'motor_status',      'device_type' => 'MC'],
        ['field' => 'LineConnected', 'regex' => '/FLS?$/',                   'sensor_type' => 'fs',                'device_type' => 'WS'],
        ['field' => 'LineConnected', 'regex' => '/VLS?$/',                   'sensor_type' => 'vs',                'device_type' => 'SV'],
        ['field' => 'LineConnected', 'regex' => '/(_RHT|Run\s*Time|Running\s*Time)/i', 'sensor_type' => 'run_hours', 'device_type' => 'SW'],
        ['field' => 'LineConnected', 'regex' => '/Unit\s*Status/i',          'sensor_type' => 'unit_status',       'device_type' => 'SW'],
        ['field' => 'LineConnected', 'regex' => '/^kWh$/i',                  'sensor_type' => 'kwh',               'device_type' => 'EM'],
        ['field' => 'LineConnected', 'regex' => '/^kW$/i',                   'sensor_type' => 'kw',                'device_type' => 'EM'],
        ['field' => 'LineConnected', 'regex' => '/^(PF|Power\s*Factor)$/i',  'sensor_type' => 'pf',                'device_type' => 'EM'],
        ['field' => 'LineConnected', 'regex' => '/^Voltage/i',               'sensor_type' => 'voltage',           'device_type' => 'EM'],
        ['field' => 'LineConnected', 'regex' => '/^Current/i',               'sensor_type' => 'current',           'device_type' => 'EM'],
        ['field' => 'LineConnected', 'regex' => '/Footfall/i',               'sensor_type' => 'footfall',          'device_type' => null],
        ['field' => 'LineConnected', 'regex' => '/Temp/i',                   'sensor_type' => 'temperature',       'device_type' => null],
        ['field' => 'LineConnected', 'regex' => '/Humid/i',                  'sensor_type' => 'humidity',          'device_type' => null],
        ['field' => 'UomName',       'regex' => '/^Level$/i',                'sensor_type' => 'water_level',       'device_type' => 'WL'],
        ['field' => 'UomName',       'regex' => '/^Status$/i',               'sensor_type' => 'unit_status',       'device_type' => null],
    ],
];
