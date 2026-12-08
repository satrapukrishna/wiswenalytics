<?php
/** GET JSON ?sensor=ID[&from=&to=] : daily summaries (rollup rows); default last 30 days. */
require __DIR__ . '/../core/bootstrap.php';

po_api(function () {
    Auth::closeSession();
    $to = po_date(po_get('to')) ?: new DateTime('today');
    $from = po_date(po_get('from')) ?: (clone $to)->modify('-29 day');
    if ($from > $to) {
        throw new InvalidArgumentException('From date must not be after to date');
    }
    if ($from->diff($to)->days > 366) {
        throw new InvalidArgumentException('History is limited to one year');
    }
    return po_app('monitor')->history((int) po_get('sensor'), $from->format('Y-m-d'), $to->format('Y-m-d'));
});
