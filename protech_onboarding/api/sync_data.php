<?php
/**
 * POST JSON (session + CSRF): manual operations from the dashboard.
 *   {action:'sync',   storeCode, date?}      fetch Protech -> newbms_device_sensor_logs_today
 *   {action:'rollup', storeCode, date}       today -> newbms_device_sensor_logs_daily for one date
 *   {action:'store_flags', storeCodeId, SyncEnabled?, RollupEnabled?, IsActive?, StoreName?}
 */
require __DIR__ . '/../core/bootstrap.php';

po_api(function () {
    $action = (string) po_in('action');
    $who = 'MANUAL:' . Auth::label();
    if ($action === 'store_flags') {
        $in = po_input();
        unset($in['action'], $in['storeCodeId']);
        return ['store' => po_app('onboarding')->updateStore((int) po_in('storeCodeId'), $in, Auth::userId())];
    }
    $code = Protech_model::validStoreCode(po_in('storeCode'));
    Auth::closeSession();
    if ($action === 'sync') {
        return ['results' => po_app('sync')->sync($code, po_date(po_in('date')), $who)];
    }
    if ($action === 'rollup') {
        $date = po_date(po_in('date'));
        if (!$date) {
            throw new InvalidArgumentException('Choose a date');
        }
        if ($date->format('Y-m-d') === date('Y-m-d')) {
            throw new InvalidArgumentException('Today is not finished yet - roll up a past date');
        }
        return ['results' => po_app('rollup')->rollup($date, $code, $who)];
    }
    throw new InvalidArgumentException('Unknown action');
}, true);
