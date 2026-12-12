<?php
/**
 * GET JSON
 *   ?store=ID|code:XXX[&category=&type=&kind=ALL|ACTUAL|DUMMY]  devices of a store (dummy devices have IDs "D<id>")
 *   ?device=ID                   live status of the device's sensors (latest reading, ONLINE/OFFLINE/DISCONNECTED)
 *   ?sensor=ID                   today's readings of one sensor with gap analysis
 * Real devices/sensors (numeric IDs) take the same path as before; "D<id>" goes to the dummy service.
 */
require __DIR__ . '/../core/bootstrap.php';

po_api(function () {
    Auth::closeSession();
    $m = po_app('monitor');
    if (po_get('sensor')) {
        if (($d = Dummy_device_model::dummyId(po_get('sensor'))) !== null) {
            return po_app('dummy_readings')->monitorReadings($d, '1D');
        }
        return $m->readings((int) po_get('sensor'), '1D');
    }
    if (po_get('device')) {
        if (($d = Dummy_device_model::dummyId(po_get('device'))) !== null) {
            return po_app('dummy_readings')->monitorStatus($d);
        }
        return $m->status((int) po_get('device'));
    }
    if (po_get('store')) {
        $store = (string) po_get('store');
        $kind = strtoupper((string) po_get('kind', 'ALL'));
        $devices = [];
        $code = null;
        if (strpos($store, 'code:') === 0) {
            $code = Protech_model::validStoreCode(substr($store, 5));
        } else {
            if ($kind !== 'DUMMY') {
                $devices = $m->devices((int) $store, po_get('category'), po_get('type'));
            }
            $code = po_app('db')->value('SELECT StoreCode FROM {stores} WHERE VendorStoreCodeID = ?', [(int) $store]);
        }
        if ($kind !== 'ACTUAL' && $code !== null) {
            $devices = array_merge($devices, po_app('dummy')->monitorDevices($code, po_get('category'), po_get('type')));
        }
        return ['devices' => $devices];
    }
    throw new InvalidArgumentException('Choose a store');
});
