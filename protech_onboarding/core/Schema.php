<?php
/**
 * Table names. SQL in models uses logical names in braces, e.g. "SELECT * FROM {sensors}";
 * Database::run() turns them into the client's physical names: <table_prefix> + base name,
 * e.g. prefix "nift_" -> `nift_newbms_device_sensors`. The base names follow the
 * NIFT Mumbai BMS architecture ({slug}_newbms_*), so NIFT BMS code can read the same tables.
 */
class Schema
{
    const TABLES = [
        // NIFT BMS tables (structure identical to NIFT; never altered by this module)
        'vendors'        => 'newbms_vendors',
        'stores'         => 'newbms_vendor_storecodes',
        'categories'     => 'newbms_categories',
        'device_types'   => 'newbms_devicetypes',
        'devices'        => 'newbms_devices',
        'meters'         => 'newbms_device_meterdetails',
        'sensor_types'   => 'newbms_device_sensor_types',
        'sensors'        => 'newbms_device_sensors',
        'logs_today'     => 'newbms_device_sensor_logs_today',
        'logs_daily'     => 'newbms_device_sensor_logs_daily',
        'api_batches'    => 'newbms_api_pull_batches',
        'api_payloads'   => 'newbms_api_raw_payloads',
        'cronlogs'       => 'newbms_cronlogs',
        // Module-only side tables (same prefix)
        'protech_stores' => 'newbms_protech_stores',
        'sync_runs'      => 'newbms_protech_sync_runs',
        'cron_runs'      => 'newbms_protech_cron_runs',
        'migrations'     => 'newbms_protech_migrations',
        // Dummy devices / virtual sensors (simulation only; never mixed with real Protech data)
        'dummy_devices'    => 'newbms_protech_dummy_devices',
        'dummy_sensors'    => 'newbms_protech_dummy_sensors',
        'virtual_mappings' => 'newbms_protech_virtual_mappings',
        'dummy_readings'   => 'newbms_protech_dummy_readings',
    ];

    /**
     * Tables of the frozen baseline (database/tables.sql = schema version 1, migration 0001).
     * Tables added later are created by their own migration, never by the baseline.
     */
    const BASELINE_TABLES = ['vendors', 'stores', 'categories', 'device_types', 'devices', 'meters', 'sensor_types', 'sensors',
        'logs_today', 'logs_daily', 'api_batches', 'api_payloads', 'cronlogs', 'protech_stores', 'sync_runs', 'cron_runs', 'migrations'];

    /** Tables owned by this module. All others are shared NIFT BMS tables (additive changes only). */
    const MODULE_TABLES = ['protech_stores', 'sync_runs', 'cron_runs', 'migrations',
        'dummy_devices', 'dummy_sensors', 'virtual_mappings', 'dummy_readings'];

    public static function isModuleTable($logical)
    {
        return in_array($logical, self::MODULE_TABLES, true);
    }

    /** Prefix rule: letters/digits ending with "_", e.g. nift_, abc_, MAfzjAaP_ (max 33 chars). */
    const PREFIX_PATTERN = '/^[A-Za-z][A-Za-z0-9]{0,31}_$/';

    public static function validPrefix($prefix)
    {
        return is_string($prefix) && preg_match(self::PREFIX_PATTERN, $prefix) === 1;
    }

    /** Physical (unquoted) table name. */
    public static function name($logical, $prefix)
    {
        if (!isset(self::TABLES[$logical])) {
            throw new InvalidArgumentException("Unknown table '$logical'");
        }
        return $prefix . self::TABLES[$logical];
    }
}
