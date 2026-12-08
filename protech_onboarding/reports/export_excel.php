<?php
/**
 * GET: stream an .xlsx file.
 *   mode=monitor&device=ID[&sensor=ID]&range=1D|7D|15D|30D|CUSTOM[&from&to]
 *        -> "Summary" (one row per sensor) + "Readings" sheets, as in the NIFT sensor monitor
 *   mode=report&kind=daily|raw&store=ID[&category&type&device&sensor]&from&to
 */
require __DIR__ . '/../core/bootstrap.php';
Auth::requireUser();
Auth::closeSession();
@set_time_limit(900);
@ini_set('memory_limit', '512M');

$fail = function ($msg) {
    http_response_code(422);
    header('Content-Type: text/html; charset=utf-8');
    echo '<!DOCTYPE html><meta charset="utf-8"><title>Export</title><div style="font-family:sans-serif;margin:2rem"><h4>Export not possible</h4><p>'
        . po_h($msg) . '</p><p><a href="javascript:history.back()">Back</a></p></div>';
    exit;
};
$safe = function ($v) {
    return trim(preg_replace('/[^A-Za-z0-9_\-]+/', '_', (string) $v), '_');
};

try {
    $x = new Excel_export();
    if (po_get('mode') === 'monitor') {
        $m = po_app('monitor');
        $device = $m->device((int) po_get('device'));
        $win = $m->window(po_get('range', '1D'), po_get('from'), po_get('to'));
        $status = $m->status((int) $device['DeviceID']);
        $sensors = $status['sensors'];
        if (po_get('sensor')) {
            $sensors = array_values(array_filter($sensors, function ($s) {
                return (int) $s['SensorID'] === (int) po_get('sensor');
            }));
            if (!$sensors) {
                throw new InvalidArgumentException('Sensor not found on this device');
            }
        }
        // Pass 1: summary (analysis per sensor, readings discarded to keep memory flat)
        $summary = [];
        $total = 0;
        foreach ($sensors as $s) {
            $a = $m->analyse($s['SensorID'], $m->load($s['SensorID'], $win['start'], $win['end']), $win);
            $summary[] = [$s, $a['summary']];
            $total += $a['summary']['Readings'];
        }
        $period = $win['fromDate'] . ($win['toDate'] !== $win['fromDate'] ? ' to ' . $win['toDate'] : '') . ' (' . $win['range'] . ')';
        $x->sheet('Summary',
            ['Store Code', 'Device Name', 'Device ID', 'Meter ID', 'Meter Name', 'Sensor ID', 'Sensor Name', 'UOM', 'Readings in Period',
                'Expected Interval (min)', 'First Reading', 'Last Reading', 'Last Received Timestamp', 'Connectivity Status', 'Missing Intervals', 'Total Missing Duration'],
            ['string', 'string', 'string', 'int', 'string', 'int', 'string', 'string', 'int', 'int', 'datetime', 'datetime', 'datetime', 'string', 'int', 'string'],
            [['Store', $device['StoreCode']], ['Device', $device['DeviceName'] . ' (' . $device['DeviceCode'] . ')'], ['Period', $period],
                ['Sensors / Readings', count($sensors) . ' / ' . $total],
                ['Missing data rule', 'gap > 1.5 x expected interval (median gap); missing = gap - expected'],
                ['Exported at', date('Y-m-d H:i:s') . ' by ' . Auth::label()]]
        );
        foreach ($summary as $row) {
            list($s, $sm) = $row;
            $missing = $sm['TotalMissingText'] . ($sm['MissingAtEndText'] ? ($sm['TotalMissingText'] ? ' + ' : '') . $sm['MissingAtEndText'] . ' at end' : '');
            $x->row([$device['StoreCode'], $device['DeviceName'], $device['DeviceCode'], $s['MeterID'], $s['MeterName'] ?: $s['MeterSerial'], $s['SensorID'],
                $s['Label'], $s['UomName'], $sm['Readings'], $sm['ExpectedIntervalMinutes'], $sm['First'], $sm['Last'], $s['LastTxnDate'],
                $s['ConnectivityStatus'], $sm['MissingIntervals'], $missing]);
        }
        // Pass 2: readings
        $x->sheet('Readings',
            ['Store Code', 'Device Name', 'Device ID', 'Meter ID', 'Sensor Name', 'Sensor Reading', 'Reading Timestamp', 'Last Received Timestamp', 'Connectivity Status', 'Missing Data Duration'],
            ['string', 'string', 'string', 'int', 'string', 'number', 'datetime', 'datetime', 'string', 'string']
        );
        foreach ($sensors as $s) {
            $a = $m->analyse($s['SensorID'], $m->load($s['SensorID'], $win['start'], $win['end']), $win);
            foreach (array_reverse($a['readings']) as $r) {
                $x->row([$device['StoreCode'], $device['DeviceName'], $device['DeviceCode'], $s['MeterID'], $s['Label'], $r['Reading'], $r['TxnDate'],
                    $s['LastTxnDate'], $s['ConnectivityStatus'], $r['MissingText']]);
            }
        }
        $name = 'Protech_' . $safe($device['StoreCode']) . '_' . $safe($device['DeviceCode'])
            . (count($sensors) === 1 && po_get('sensor') ? '_' . $safe($sensors[0]['Label']) : '') . '_' . $win['fromDate'] . '_' . $win['toDate'] . '.xlsx';
        $x->download($name);
    }

    // mode=report
    $reports = po_app('reports');
    $f = $reports->filters($_GET, po_config('monitor.max_range_days', 31));
    $store = po_app('onboarding')->storeById($f['store']);
    if (!$store) {
        throw new InvalidArgumentException('Unknown store');
    }
    list($headers, $types) = $reports->headers($f['kind']);
    $x->sheet(Report_model::KINDS[$f['kind']], $headers, $types, [
        ['Store', $store['StoreCode'] . ($store['StoreName'] ? ' · ' . $store['StoreName'] : '')],
        ['Report', Report_model::KINDS[$f['kind']]],
        ['Period', $f['fromDate'] . ' to ' . $f['toDate']],
        ['Exported at', date('Y-m-d H:i:s') . ' by ' . Auth::label()],
    ]);
    $reports->each($f, function ($r) use ($x) {
        $x->row($r);
    });
    $x->download('Protech_' . $safe($store['StoreCode']) . '_' . ($f['kind'] === 'raw' ? 'Readings' : 'Daily') . '_' . $f['fromDate'] . '_' . $f['toDate'] . '.xlsx');
} catch (InvalidArgumentException $e) {
    $fail($e->getMessage());
} catch (Throwable $e) {
    po_log('export_excel: ' . get_class($e) . ': ' . $e->getMessage());
    $fail('Export failed: ' . $e->getMessage());
}
