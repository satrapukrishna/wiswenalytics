<?php
/**
 * Health check for monitoring. CLI: prints JSON, exit 0 = OK, 1 = LATE/FAILING/NEVER.
 * URL: cron/sync_status.php?key=<cron.cron_key>   (or a logged-in user session)
 */
require __DIR__ . '/../core/bootstrap.php';

if (PHP_SAPI !== 'cli') {
    $key = (string) po_config('cron.cron_key', '');
    if ($key === '' || !hash_equals($key, (string) po_get('key', ''))) {
        Auth::requireUser(true);
    }
}
$logs = po_app('logs');
$db = po_app('db');
$interval = (int) po_config('cron.interval_minutes', 5);
$last = $logs->lastCron();
$health = 'NEVER';
if ($last) {
    $age = (time() - strtotime($last['StartedAt'])) / 60;
    $health = $age > $interval * 3 ? 'LATE' : ($last['Status'] === 'FAILED' ? 'FAILING' : 'OK');
}
$payload = [
    'ok'         => $health === 'OK',
    'health'     => $health,
    'interval'   => $interval,
    'lastCron'   => $last,
    'today'      => $logs->todayTotals(),
    'stores'     => array_map(function ($s) {
        return ['StoreCode' => $s['StoreCode'], 'SyncEnabled' => (int) $s['SyncEnabled'], 'LastSyncAt' => $s['LastSyncAt'], 'LastSyncStatus' => $s['LastSyncStatus']];
    }, po_app('onboarding')->stores(true)),
    'lastRollup' => $db->value("SELECT MAX(QueryDate) FROM {sync_runs} WHERE RunType = 'ROLLUP' AND Status = 'SUCCESS'"),
    'serverTime' => date('Y-m-d H:i:s'),
];
if (PHP_SAPI === 'cli') {
    echo json_encode($payload, JSON_PRETTY_PRINT) . PHP_EOL;
    exit($health === 'OK' ? 0 : 1);
}
po_json($payload);
