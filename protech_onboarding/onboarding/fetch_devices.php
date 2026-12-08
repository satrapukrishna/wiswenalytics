<?php
/**
 * POST JSON {storeCode, date?}: fetch Protech data for a store and list its distinct sensors
 * with onboarding status and suggested types. The list is cached in the module session so
 * register_devices.php only accepts sensors that were really discovered.
 */
require __DIR__ . '/../core/bootstrap.php';

po_api(function () {
    $code = Protech_model::validStoreCode(po_in('storeCode'));
    $date = po_date(po_in('date'));
    Auth::closeSession(); // do not hold the session lock during the slow Protech call
    $model = po_app('onboarding');
    $result = $model->discover($code, $date);

    Auth::startSession();
    $cache = [];
    foreach ($result['sensors'] as $s) {
        $cache[$s['key']] = $s;
    }
    $_SESSION['po_discovered'] = [$code => $cache]; // keep only the latest store
    Auth::closeSession();

    $result['store'] = $model->storeByCode($code);
    return $result;
}, true);
