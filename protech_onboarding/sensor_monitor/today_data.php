<?php
/**
 * GET JSON
 *   ?store=ID[&category=&type=]  devices of a store
 *   ?device=ID                   live status of the device's sensors (latest reading, ONLINE/OFFLINE/DISCONNECTED)
 *   ?sensor=ID                   today's readings of one sensor with gap analysis
 */
require __DIR__ . '/../core/bootstrap.php';

po_api(function () {
    Auth::closeSession();
    $m = po_app('monitor');
    if (po_get('sensor')) {
        return $m->readings((int) po_get('sensor'), '1D');
    }
    if (po_get('device')) {
        return $m->status((int) po_get('device'));
    }
    if (po_get('store')) {
        return ['devices' => $m->devices((int) po_get('store'), po_get('category'), po_get('type'))];
    }
    throw new InvalidArgumentException('Choose a store');
});
