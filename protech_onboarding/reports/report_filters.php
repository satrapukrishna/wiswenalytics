<?php
/**
 * GET JSON
 *   ?action=options&store=&category=&type=&device=   cascading lists: devices and sensors of the store
 *   ?action=preview&kind=daily|raw&store=&...&from=&to=   first 500 report rows
 */
require __DIR__ . '/../core/bootstrap.php';

po_api(function () {
    Auth::closeSession();
    $reports = po_app('reports');
    if (po_get('action') === 'preview') {
        $f = $reports->filters($_GET, po_config('monitor.max_range_days', 31));
        list($headers, $types) = $reports->headers($f['kind']);
        $rows = [];
        $limit = 500;
        $reports->each($f, function ($r) use (&$rows) {
            $rows[] = $r;
        }, $limit + 1);
        $more = count($rows) > $limit;
        return ['filters' => $f, 'headers' => $headers, 'types' => $types, 'rows' => array_slice($rows, 0, $limit), 'more' => $more];
    }
    $store = (int) po_get('store');
    if (!$store) {
        return ['devices' => [], 'sensors' => []];
    }
    $devices = po_app('monitor')->devices($store, po_get('category'), po_get('type'));
    $sensors = [];
    if (po_get('device')) {
        foreach (po_app('sensors')->search(['device' => (int) po_get('device'), 'status' => 'active']) as $s) {
            $sensors[] = ['SensorID' => $s['SensorID'], 'Label' => $s['SensorName'] . ' · ' . $s['LineName'] . ($s['UomName'] ? ' (' . $s['UomName'] . ')' : '')];
        }
    }
    return ['devices' => $devices, 'sensors' => $sensors];
});
