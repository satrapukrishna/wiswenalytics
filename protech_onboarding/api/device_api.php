<?php
/**
 * Read-only JSON API for other Wenalytics components. Disabled unless app_config 'device_api_key' is set.
 * Auth: header "X-Api-Key: <key>" (or ?key=).
 *   ?action=stores
 *   ?action=devices&store=CODE
 *   ?action=sensors&store=CODE[&device=DEVICECODE]     sensors with latest reading + connectivity
 *   ?action=readings&sensor=ID&from=Y-m-d&to=Y-m-d     readings (max monitor.max_range_days)
 */
require __DIR__ . '/../core/bootstrap.php';

$key = (string) po_config('device_api_key', '');
$given = isset($_SERVER['HTTP_X_API_KEY']) ? (string) $_SERVER['HTTP_X_API_KEY'] : (string) po_get('key', '');
if ($key === '') {
    po_json_error('API disabled (set device_api_key in config/app_config.local.php)', 403);
}
if (!hash_equals($key, $given)) {
    po_json_error('Invalid API key', 401);
}

try {
    $db = po_app('db');
    $m = po_app('monitor');
    $store = function () {
        $s = po_app('onboarding')->storeByCode(Protech_model::validStoreCode(po_get('store')));
        if (!$s) {
            throw new InvalidArgumentException('Unknown store');
        }
        return $s;
    };
    switch (po_get('action')) {
        case 'stores':
            $data = array_map(function ($s) {
                return ['StoreCode' => $s['StoreCode'], 'StoreName' => $s['StoreName'], 'SyncEnabled' => (int) $s['SyncEnabled'],
                    'LastSyncAt' => $s['LastSyncAt'], 'LastSyncStatus' => $s['LastSyncStatus']];
            }, po_app('onboarding')->stores(true));
            break;
        case 'devices':
            $data = $m->devices((int) $store()['StoreCodeID']);
            break;
        case 'sensors':
            $s = $store();
            $data = [];
            foreach ($m->devices((int) $s['StoreCodeID']) as $d) {
                if (po_get('device') && po_get('device') !== $d['DeviceCode']) {
                    continue;
                }
                $st = $m->status((int) $d['DeviceID']);
                foreach ($st['sensors'] as $x) {
                    $data[] = ['DeviceCode' => $d['DeviceCode'], 'DeviceName' => $d['DeviceName'], 'DeviceType' => $d['DeviceType'],
                        'SensorID' => (int) $x['SensorID'], 'Sensor' => $x['Label'], 'SensorType' => $x['SensorTypeCode'], 'Line' => $x['LineName'],
                        'Uom' => $x['UomName'], 'LastReading' => $x['LastReading'] === null ? null : (float) $x['LastReading'],
                        'LastTxnDate' => $x['LastTxnDate'], 'Status' => $x['ConnectivityStatus']];
                }
            }
            break;
        case 'readings':
            $r = $m->readings((int) po_get('sensor'), 'CUSTOM', po_get('from', date('Y-m-d')), po_get('to', date('Y-m-d')));
            $data = ['summary' => $r['summary'], 'readings' => $r['readings']];
            break;
        default:
            throw new InvalidArgumentException('Unknown action');
    }
    po_json(['ok' => true, 'data' => $data]);
} catch (InvalidArgumentException $e) {
    po_json_error($e->getMessage(), 422);
} catch (Throwable $e) {
    po_log('device_api: ' . $e->getMessage());
    po_json_error('Server error', 500);
}
