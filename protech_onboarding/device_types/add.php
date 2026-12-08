<?php
require __DIR__ . '/../core/bootstrap.php';
Auth::requireUser();
$row = ['CategoryID' => (int) po_get('category'), 'DeviceTypeCode' => '', 'DeviceType' => '', 'DisplayOrder' => 0, 'IsActive' => 1];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    Auth::requireCsrf();
    $row = array_merge($row, array_intersect_key($_POST, $row), ['IsActive' => !empty($_POST['IsActive'])]);
    try {
        po_app('device_types')->create($_POST, Auth::userId());
        po_flash('success', 'Device type created.');
        po_redirect('device_types/');
    } catch (InvalidArgumentException $e) {
        po_flash('danger', $e->getMessage());
    }
}
$cats = po_app('categories')->all();
$title = 'Add device type';
po_layout_start($title, 'device_types');
require __DIR__ . '/_form.php';
po_layout_end();
