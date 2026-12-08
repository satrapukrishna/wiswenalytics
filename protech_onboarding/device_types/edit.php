<?php
require __DIR__ . '/../core/bootstrap.php';
Auth::requireUser();
$model = po_app('device_types');
$id = (int) po_get('id');
$row = $model->find($id);
if (!$row) {
    po_flash('warning', 'Device type not found.');
    po_redirect('device_types/');
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    Auth::requireCsrf();
    $row = array_merge($row, array_intersect_key($_POST, $row), ['IsActive' => !empty($_POST['IsActive'])]);
    try {
        $model->update($id, $_POST, Auth::userId());
        po_flash('success', 'Device type saved. Existing device codes keep their prefix.');
        po_redirect('device_types/');
    } catch (InvalidArgumentException $e) {
        po_flash('danger', $e->getMessage());
    }
}
$cats = po_app('categories')->all();
$title = 'Edit device type ' . $row['DeviceTypeCode'];
po_layout_start($title, 'device_types');
require __DIR__ . '/_form.php';
po_layout_end();
