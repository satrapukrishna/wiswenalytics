<?php
require __DIR__ . '/../core/bootstrap.php';
Auth::requireUser();
$row = ['CategoryCode' => '', 'CategoryName' => '', 'Description' => '', 'DisplayOrder' => 0, 'IsActive' => 1];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    Auth::requireCsrf();
    $row = array_merge($row, array_intersect_key($_POST, $row), ['IsActive' => !empty($_POST['IsActive'])]);
    try {
        po_app('categories')->create($_POST, Auth::userId());
        po_flash('success', 'Category ' . strtoupper(trim($_POST['CategoryCode'])) . ' created.');
        po_redirect('categories/');
    } catch (InvalidArgumentException $e) {
        po_flash('danger', $e->getMessage());
    }
}
$title = 'Add category';
po_layout_start($title, 'categories');
require __DIR__ . '/_form.php';
po_layout_end();
