<?php
/** Edit a dummy device */
require __DIR__ . '/../core/bootstrap.php';
require __DIR__ . '/_tabs.php';
Auth::requireUser();
$id = (int) po_get('id');
$row = po_app('dummy')->device($id);
if (!$row) {
    po_flash('warning', 'Dummy device not found.');
    po_redirect('dummy/');
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    Auth::requireCsrf();
    $row = array_merge($row, array_intersect_key($_POST, $row));
    try {
        po_app('dummy')->updateDevice($id, $_POST, po_dummy_user());
        po_flash('success', 'Dummy device saved.');
        po_redirect('dummy/');
    } catch (InvalidArgumentException $e) {
        po_flash('danger', $e->getMessage());
    }
}
$title = 'Edit dummy device';
po_layout_start('Dummy Device Management', 'dummy');
po_dummy_tabs('list', $id);
require __DIR__ . '/_form.php';
po_layout_end();
