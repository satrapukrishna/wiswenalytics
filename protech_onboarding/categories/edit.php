<?php
require __DIR__ . '/../core/bootstrap.php';
Auth::requireUser();
$model = po_app('categories');
$id = (int) po_get('id');
$row = $model->find($id);
if (!$row) {
    po_flash('warning', 'Category not found.');
    po_redirect('categories/');
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    Auth::requireCsrf();
    $row = array_merge($row, array_intersect_key($_POST, $row), ['IsActive' => !empty($_POST['IsActive'])]);
    try {
        $model->update($id, $_POST, Auth::userId());
        po_flash('success', 'Category saved.');
        po_redirect('categories/');
    } catch (InvalidArgumentException $e) {
        po_flash('danger', $e->getMessage());
    }
}
$title = 'Edit category ' . $row['CategoryCode'];
po_layout_start($title, 'categories');
require __DIR__ . '/_form.php';
po_layout_end();
