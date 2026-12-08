<?php
/** GET JSON: dashboard KPIs, stores, recent runs, cron health. */
require __DIR__ . '/../core/bootstrap.php';

po_api(function () {
    $db = po_app('db');
    $online = (int) po_config('monitor.online_minutes', 120);
    // Counts are limited to the PROTECH vendor's store codes (a shared NIFT tenant may hold other vendors).
    $vendor = (int) po_app('onboarding')->vendorId();
    $active = "FROM {sensors} s JOIN {devices} d ON d.DeviceID = s.DeviceID JOIN {stores} sc ON sc.VendorStoreCodeID = d.VendorStoreCodeID
               WHERE sc.VendorID = $vendor AND sc.IsActive = 1 AND COALESCE(s.IsActive, 1) = 1 AND d.IsActive = 1";
    $kpi = $db->row(
        "SELECT (SELECT COUNT(*) FROM {stores} WHERE VendorID = $vendor AND IsActive = 1) AS Stores,
                (SELECT COUNT(*) FROM {devices} d JOIN {stores} sc ON sc.VendorStoreCodeID = d.VendorStoreCodeID
                  WHERE sc.VendorID = $vendor AND sc.IsActive = 1 AND d.IsActive = 1) AS Devices,
                (SELECT COUNT(*) $active) AS Sensors,
                (SELECT COUNT(*) $active AND s.LastTxnDate >= NOW() - INTERVAL $online MINUTE) AS Online,
                (SELECT COUNT(*) $active AND s.LastTxnDate >= CURDATE()) AS SensorsReportingToday,
                (SELECT COUNT(*) FROM {categories} WHERE IsActive = 1) AS Categories,
                (SELECT COUNT(*) FROM {device_types} WHERE IsActive = 1) AS DeviceTypes"
    );
    // Raw readings timestamped today for those sensors (index on DeviceProtechSensorID, TxnDate).
    $kpi['ReadingsToday'] = (int) $db->value(
        "SELECT COUNT(*) FROM {logs_today} lt JOIN {sensors} s ON s.DeviceProtechSensorID = lt.DeviceProtechSensorID
           JOIN {devices} d ON d.DeviceID = s.DeviceID JOIN {stores} sc ON sc.VendorStoreCodeID = d.VendorStoreCodeID
          WHERE sc.VendorID = $vendor AND lt.TxnDate >= CURDATE()"
    );
    $logs = po_app('logs');
    $cron = $logs->lastCron();
    $interval = (int) po_config('cron.interval_minutes', 5);
    $cronHealth = 'NEVER';
    if ($cron) {
        $age = (time() - strtotime($cron['StartedAt'])) / 60;
        $cronHealth = $age <= $interval * 3 ? ($cron['Status'] === 'FAILED' ? 'FAILING' : 'OK') : 'LATE';
    }
    return [
        'kpi'      => $kpi,
        'today'    => $logs->todayTotals(),
        'stores'   => po_app('onboarding')->stores(),
        'runs'     => $logs->recent(15),
        'cron'     => $cron,
        'cronHealth' => $cronHealth,
        'interval' => $interval,
        'serverTime' => date('Y-m-d H:i:s'),
    ];
});
