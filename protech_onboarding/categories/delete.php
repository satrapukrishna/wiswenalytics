<?php
/** POST only: delete an unused category (refused while device types use it). */
require __DIR__ . '/../core/bootstrap.php';
Auth::requireUser();
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    po_redirect('categories/');
}
Auth::requireCsrf();
try {
    po_app('categories')->delete((int) po_in('id'));
    po_flash('success', 'Category deleted.');
} catch (InvalidArgumentException $e) {
    po_flash('danger', $e->getMessage());
} catch (DomainException $e) {
    po_flash('warning', $e->getMessage());
}
po_redirect('categories/');
