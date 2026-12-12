<?php
/**
 * JSON actions of Dummy Device Management (?action=...).
 *  GET : overview[&device=], history&sensor=&range=[&from=&to=], dummy_sensors[&device=], actual_devices&store=,
 *        actual_sensors&device=, preview&target=&SourceKind=&SourceSensorID=&Method=&Multiplier=&ValueOffset=&ClampToRange=&StaleMinutes=
 *  POST (CSRF): manual_update {sensor, value, note, use_manual}, toggle_mapping {id, on}, map_device {dummy_device, kind, source_device, apply}, snapshot
 * Reads real devices/sensors only; writes only to the dummy tables.
 */
require __DIR__ . '/../core/bootstrap.php';
require __DIR__ . '/_tabs.php';

const PO_DUMMY_POST = ['manual_update', 'toggle_mapping', 'map_device', 'snapshot'];
$action = (string) po_get('action', '');

po_api(function () use ($action) {
    $rs = po_app('dummy_readings');
    $mp = po_app('mappings');
    if (!in_array($action, PO_DUMMY_POST, true)) {
        Auth::closeSession();
    }
    switch ($action) {
        case 'overview':
            return $rs->overview(po_get('device') ? (int) po_get('device') : null);
        case 'history':
            return $rs->monitorReadings((int) po_get('sensor'), strtoupper((string) po_get('range', '1D')), po_get('from'), po_get('to'));
        case 'dummy_sensors':
            return ['sensors' => po_app('dummy')->sensors(po_get('device') ? (int) po_get('device') : null)];
        case 'actual_devices':
            return ['devices' => $mp->actualDevices((int) po_get('store'))];
        case 'actual_sensors':
            return ['sensors' => $mp->actualSensors((int) po_get('device'))];
        case 'preview':
            $r = $rs->preview((int) po_get('target'), $_GET);
            return ['result' => $r];
        case 'manual_update':
            return ['result' => $rs->manualUpdate((int) po_in('sensor'), po_in('value'), trim((string) po_in('note', '')), po_dummy_user(), (bool) po_in('use_manual', true))];
        case 'toggle_mapping':
            $mp->setEnabled((int) po_in('id'), (bool) po_in('on'));
            return ['enabled' => (bool) po_in('on')];
        case 'map_device':
            return $mp->mapDevice((int) po_in('dummy_device'), po_in('kind'), (int) po_in('source_device'), (bool) po_in('apply'), po_dummy_user());
        case 'snapshot':
            $u = po_dummy_user();
            return ['snapshot' => $rs->snapshot(is_array($u) ? 'web:' . $u['name'] : 'web')];
        default:
            throw new InvalidArgumentException('Unknown action');
    }
}, in_array($action, PO_DUMMY_POST, true));
