<?php
/** GET JSON ?sensor=ID&range=15D|30D|CUSTOM[&from=Y-m-d&to=Y-m-d] : readings in the period (custom <= max_range_days). */
require __DIR__ . '/../core/bootstrap.php';

po_api(function () {
    Auth::closeSession();
    $range = strtoupper((string) po_get('range', 'CUSTOM'));
    if (!in_array($range, ['1D', '7D', '15D', '30D', 'CUSTOM'], true)) {
        throw new InvalidArgumentException('Unknown range');
    }
    return po_app('monitor')->readings((int) po_get('sensor'), $range, po_get('from'), po_get('to'));
});
