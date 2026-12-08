<?php
/** GET JSON ?sensor=ID : readings of the last 7 days (today included) with gap analysis. */
require __DIR__ . '/../core/bootstrap.php';

po_api(function () {
    Auth::closeSession();
    return po_app('monitor')->readings((int) po_get('sensor'), '7D');
});
