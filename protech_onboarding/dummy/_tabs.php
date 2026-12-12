<?php
/** Dummy Device Management: section tabs + helpers shared by the dummy/ pages. */
defined('PO_ROOT') || exit;

function po_dummy_tabs($active, $deviceId = null)
{
    $q = $deviceId ? '?device=' . (int) $deviceId : '';
    $tabs = [
        'list'     => ['Dummy Device List', 'dummy/', 'list-ul'],
        'add'      => ['Add Dummy Device', 'dummy/add.php', 'plus-circle'],
        'sensors'  => ['Dummy Sensor Configuration', 'dummy/sensors.php' . $q, 'broadcast'],
        'mappings' => ['Virtual Sensor Mapping', 'dummy/mappings.php', 'shuffle'],
        'defaults' => ['Default Value Configuration', 'dummy/defaults.php' . $q, 'sliders'],
        'manual'   => ['Manual Reading Update', 'dummy/manual.php' . $q, 'pencil-square'],
        'monitor'  => ['Dummy Device Monitor', 'dummy/monitor.php' . $q, 'activity'],
    ];
    echo '<div class="alert alert-info py-1 px-2 small mb-2"><i class="bi bi-box"></i> <strong>Simulation only.</strong> ',
        'Dummy devices and virtual sensors are stored separately, are never sent to Protech and never change real device data.</div>';
    echo '<ul class="nav nav-tabs mb-3 small flex-nowrap overflow-auto">';
    foreach ($tabs as $k => $t) {
        echo '<li class="nav-item"><a class="nav-link text-nowrap' . ($k === $active ? ' active' : '') . '" href="' . po_h(po_url($t[1])) . '">',
            '<i class="bi bi-' . po_h($t[2]) . '"></i> ' . po_h($t[0]) . '</a></li>';
    }
    echo '</ul>';
}

/** GET form with a dummy-device dropdown (auto-submits). */
function po_dummy_device_picker(array $devices, $selected, $page)
{
    echo '<form class="card card-body py-2 mb-3" method="get" action="' . po_h(po_url('dummy/' . $page)) . '"><div class="row g-2 align-items-end">',
        '<div class="col-md-6"><label class="form-label small mb-0">Dummy device</label>',
        '<select class="form-select form-select-sm" name="device" onchange="this.form.submit()"><option value="">Choose a dummy device…</option>';
    foreach ($devices as $d) {
        echo '<option value="' . (int) $d['DummyDeviceID'] . '"' . ((int) $selected === (int) $d['DummyDeviceID'] ? ' selected' : '') . '>',
            po_h($d['DeviceName'] . ' · ' . $d['DeviceCode'] . ' · store ' . $d['StoreCode'] . ' · ' . $d['SensorCount'] . ' sensors' . ($d['Status'] !== 'ACTIVE' ? ' (inactive)' : '')), '</option>';
    }
    echo '</select></div></div></form>';
}

/** Coloured badge for where a value comes from. */
function po_source_badge($source, $title = '')
{
    $map = ['LIVE' => 'success', 'DEFAULT' => 'secondary', 'MANUAL' => 'primary', 'MAPPED' => 'info', 'FALLBACK' => 'warning',
        'UNAVAILABLE' => 'danger', 'INACTIVE' => 'light border'];
    $c = isset($map[$source]) ? $map[$source] : 'secondary';
    return '<span class="badge text-bg-' . $c . '"' . ($title ? ' title="' . po_h($title) . '"' : '') . '>' . po_h($source) . '</span>';
}

function po_num_txt($v)
{
    return $v === null || $v === '' ? '' : Dummy_device_model::fmt($v);
}

function po_dummy_user()
{
    $u = Auth::user();
    return $u ? $u : 'web';
}
