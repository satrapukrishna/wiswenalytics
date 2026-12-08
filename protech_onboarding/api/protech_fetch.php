<?php
/**
 * POST JSON (session + CSRF) {storeCode, date?, limit?}: raw Protech ConsumptionData preview
 * for troubleshooting. Nothing is stored.
 */
require __DIR__ . '/../core/bootstrap.php';

po_api(function () {
    $code = Protech_model::validStoreCode(po_in('storeCode'));
    $date = po_date(po_in('date')) ?: new DateTime('today');
    $limit = max(1, min(1000, (int) po_in('limit', 100)));
    Auth::closeSession();
    $t = microtime(true);
    $rows = po_app('protech')->fetch($code, $date);
    return [
        'storeCode' => $code,
        'queryDate' => $date->format('Y-m-d'),
        'rowCount'  => count($rows),
        'seconds'   => round(microtime(true) - $t, 2),
        'rows'      => array_slice($rows, 0, $limit),
    ];
}, true);
