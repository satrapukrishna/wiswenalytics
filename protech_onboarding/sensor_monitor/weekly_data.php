<?php
/** GET JSON ?sensor=ID : readings of the last 7 days (today included) with gap analysis. Dummy sensors ("D<id>"): recorded history. */
require __DIR__ . '/../core/bootstrap.php';

po_api(function () {
    Auth::closeSession();
    if (($d = Dummy_device_model::dummyId(po_get('sensor'))) !== null) {
        return po_app('dummy_readings')->monitorReadings($d, '7D');
    }
    return po_app('monitor')->readings((int) po_get('sensor'), '7D');
});
