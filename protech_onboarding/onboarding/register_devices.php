<?php
/**
 * POST JSON {storeCode, groupByMeter, selections:[{key, DeviceTypeID, SensorTypeID?, DeviceName?}]}
 * Registers the selected sensors (one transaction). Re-registering is a no-op.
 */
require __DIR__ . '/../core/bootstrap.php';

po_api(function () {
    $code = Protech_model::validStoreCode(po_in('storeCode'));
    Auth::startSession();
    $discovered = isset($_SESSION['po_discovered'][$code]) ? $_SESSION['po_discovered'][$code] : null;
    Auth::closeSession();
    if (!$discovered) {
        throw new InvalidArgumentException('Fetch the store from Protech first (the list has expired).');
    }
    $selections = po_in('selections', []);
    if (!is_array($selections)) {
        throw new InvalidArgumentException('Invalid selection');
    }
    $result = po_app('onboarding')->register($code, $discovered, $selections, (bool) po_in('groupByMeter'), Auth::userId());
    po_log('register ' . $code . ' by ' . Auth::label() . ': ' . json_encode($result['counts']));
    return $result;
}, true);
