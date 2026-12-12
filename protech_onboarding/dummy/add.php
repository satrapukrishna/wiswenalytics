<?php
/** 2. Add Dummy Device */
require __DIR__ . '/../core/bootstrap.php';
require __DIR__ . '/_tabs.php';
Auth::requireUser();
$row = ['StoreCode' => po_get('store', ''), 'DeviceName' => '', 'StationId' => '', 'CategoryID' => '', 'DeviceTypeID' => '', 'Description' => '', 'Status' => 'ACTIVE'];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    Auth::requireCsrf();
    $row = array_merge($row, array_intersect_key($_POST, $row));
    try {
        $id = po_app('dummy')->createDevice($_POST, po_dummy_user());
        $d = po_app('dummy')->device($id);
        po_flash('success', "Dummy device {$d['DeviceName']} ({$d['DeviceCode']}) created. Add its sensors below.");
        po_redirect('dummy/sensors.php?device=' . $id);
    } catch (InvalidArgumentException $e) {
        po_flash('danger', $e->getMessage());
    }
}
$title = 'Add dummy device';
po_layout_start('Dummy Device Management', 'dummy');
po_dummy_tabs('add');
require __DIR__ . '/_form.php';
po_layout_end();
