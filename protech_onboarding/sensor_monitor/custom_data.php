<?php
/** GET JSON ?sensor=ID&range=15D|30D|CUSTOM[&from=Y-m-d&to=Y-m-d] : readings in the period (custom <= max_range_days). Dummy sensors ("D<id>"): recorded history. */
require __DIR__ . '/../core/bootstrap.php';

po_api(function () {
    Auth::closeSession();
    $range = strtoupper((string) po_get('range', 'CUSTOM'));
    if (!in_array($range, ['1D', '7D', '15D', '30D', 'CUSTOM'], true)) {
        throw new InvalidArgumentException('Unknown range');
    }
    if (($d = Dummy_device_model::dummyId(po_get('sensor'))) !== null) {
        return po_app('dummy_readings')->monitorReadings($d, $range, po_get('from'), po_get('to'));
    }
    return po_app('monitor')->readings((int) po_get('sensor'), $range, po_get('from'), po_get('to'));
});
